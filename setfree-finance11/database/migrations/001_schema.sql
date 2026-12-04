-- Setfree Ministries EA Finance System: schema (PostgreSQL 14+, Supabase compatible)
CREATE EXTENSION IF NOT EXISTS pgcrypto;

CREATE TABLE organization (
  id smallint PRIMARY KEY DEFAULT 1 CHECK (id = 1),
  name text NOT NULL, address text, phone text, email text,
  currency char(3) NOT NULL DEFAULT 'UGX',
  created_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE users (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  name text NOT NULL,
  email text NOT NULL,
  password_hash text NOT NULL,
  role text NOT NULL CHECK (role IN ('administrator','finance_manager','finance_staff','auditor')),
  is_active boolean NOT NULL DEFAULT true,
  failed_attempts int NOT NULL DEFAULT 0,
  locked_until timestamptz,
  last_login_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX users_email_uq ON users (lower(email));

CREATE TABLE password_resets (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  user_id uuid NOT NULL REFERENCES users(id) ON DELETE CASCADE,
  token_hash text NOT NULL UNIQUE,
  expires_at timestamptz NOT NULL,
  used_at timestamptz,
  created_by uuid REFERENCES users(id),
  created_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE financial_years (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  name text NOT NULL UNIQUE,
  start_date date NOT NULL, end_date date NOT NULL,
  status text NOT NULL DEFAULT 'open' CHECK (status IN ('open','closed')),
  CHECK (end_date > start_date)
);
CREATE TABLE accounting_periods (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  fy_id uuid NOT NULL REFERENCES financial_years(id),
  period_start date NOT NULL UNIQUE, period_end date NOT NULL,
  status text NOT NULL DEFAULT 'open' CHECK (status IN ('open','closed')),
  CHECK (period_end >= period_start)
);

CREATE TABLE accounts (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  code text NOT NULL UNIQUE, name text NOT NULL,
  type text NOT NULL CHECK (type IN ('asset','liability','equity','income','expense')),
  parent_id uuid REFERENCES accounts(id),
  is_cash boolean NOT NULL DEFAULT false,
  is_active boolean NOT NULL DEFAULT true,
  is_system boolean NOT NULL DEFAULT false,
  created_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE classes (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  name text NOT NULL UNIQUE, sort_order int NOT NULL
);

CREATE TABLE expense_heads (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  code text NOT NULL UNIQUE, name text NOT NULL,
  account_id uuid NOT NULL REFERENCES accounts(id),
  is_active boolean NOT NULL DEFAULT true
);
CREATE TABLE expense_items (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  head_id uuid NOT NULL REFERENCES expense_heads(id),
  name text NOT NULL, is_active boolean NOT NULL DEFAULT true,
  UNIQUE (head_id, name)
);

-- Document numbering (receipts, vouchers, journals): transaction-safe, no gaps on rollback
CREATE TABLE doc_sequences (
  prefix text NOT NULL, yr int NOT NULL, last_value bigint NOT NULL DEFAULT 0,
  PRIMARY KEY (prefix, yr)
);
CREATE OR REPLACE FUNCTION next_doc_no(p text, d date DEFAULT current_date) RETURNS text
LANGUAGE plpgsql AS $$
DECLARE y int := extract(year FROM d)::int; n bigint;
BEGIN
  INSERT INTO doc_sequences(prefix, yr, last_value) VALUES (p, y, 1)
  ON CONFLICT (prefix, yr) DO UPDATE SET last_value = doc_sequences.last_value + 1
  RETURNING last_value INTO n;
  RETURN p || '-' || y || '-' || lpad(n::text, 5, '0');
END $$;

-- ===== Double-entry ledger =====
CREATE TABLE journal_entries (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  entry_no text NOT NULL UNIQUE,
  entry_date date NOT NULL,
  description text NOT NULL, reference text,
  source_type text, source_id uuid,
  status text NOT NULL DEFAULT 'posted' CHECK (status IN ('posted','reversed')),
  reverses_id uuid REFERENCES journal_entries(id),
  reversed_by_id uuid REFERENCES journal_entries(id),
  created_by uuid REFERENCES users(id),
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX je_date_idx ON journal_entries(entry_date);
CREATE INDEX je_source_idx ON journal_entries(source_type, source_id);

CREATE TABLE journal_lines (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  entry_id uuid NOT NULL REFERENCES journal_entries(id),
  account_id uuid NOT NULL REFERENCES accounts(id),
  debit numeric(18,2) NOT NULL DEFAULT 0 CHECK (debit >= 0),
  credit numeric(18,2) NOT NULL DEFAULT 0 CHECK (credit >= 0),
  memo text,
  item_id uuid REFERENCES expense_items(id),
  class_id uuid REFERENCES classes(id),
  CHECK (debit = 0 OR credit = 0),
  CHECK (debit > 0 OR credit > 0)
);
CREATE INDEX jl_entry_idx ON journal_lines(entry_id);
CREATE INDEX jl_account_idx ON journal_lines(account_id);

-- Posting only into an open accounting period
CREATE OR REPLACE FUNCTION trg_je_period() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  IF NOT EXISTS (SELECT 1 FROM accounting_periods
                 WHERE NEW.entry_date BETWEEN period_start AND period_end AND status = 'open') THEN
    RAISE EXCEPTION 'No open accounting period covers %', NEW.entry_date;
  END IF;
  RETURN NEW;
END $$;
CREATE TRIGGER je_period BEFORE INSERT ON journal_entries FOR EACH ROW EXECUTE FUNCTION trg_je_period();

-- Posted entries are immutable; only the posted -> reversed marking is allowed
CREATE OR REPLACE FUNCTION trg_je_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  IF TG_OP = 'DELETE' THEN
    RAISE EXCEPTION 'Journal entries cannot be deleted; post a reversal instead';
  END IF;
  IF OLD.status = 'posted' AND NEW.status = 'reversed' AND NEW.reversed_by_id IS NOT NULL
     AND (NEW.entry_no, NEW.entry_date, NEW.description, NEW.reference, NEW.source_type, NEW.source_id, NEW.created_by)
         IS NOT DISTINCT FROM
         (OLD.entry_no, OLD.entry_date, OLD.description, OLD.reference, OLD.source_type, OLD.source_id, OLD.created_by) THEN
    RETURN NEW;
  END IF;
  RAISE EXCEPTION 'Posted journal entries cannot be edited; post a reversal instead';
END $$;
CREATE TRIGGER je_immutable BEFORE UPDATE OR DELETE ON journal_entries FOR EACH ROW EXECUTE FUNCTION trg_je_immutable();

CREATE OR REPLACE FUNCTION trg_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN RAISE EXCEPTION '% on % is not allowed (append-only table)', TG_OP, TG_TABLE_NAME; END $$;
CREATE TRIGGER jl_immutable BEFORE UPDATE OR DELETE ON journal_lines FOR EACH ROW EXECUTE FUNCTION trg_immutable();

-- Balanced entries only (checked at COMMIT)
CREATE OR REPLACE FUNCTION trg_jl_balanced() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE d numeric; c numeric; n int;
BEGIN
  SELECT coalesce(sum(debit),0), coalesce(sum(credit),0), count(*) INTO d, c, n
  FROM journal_lines WHERE entry_id = NEW.entry_id;
  IF d <> c OR n < 2 THEN
    RAISE EXCEPTION 'Journal entry % is not balanced (debits %, credits %, lines %)', NEW.entry_id, d, c, n;
  END IF;
  RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER jl_balanced AFTER INSERT ON journal_lines
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION trg_jl_balanced();

CREATE OR REPLACE FUNCTION trg_je_has_lines() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
  IF (SELECT count(*) FROM journal_lines WHERE entry_id = NEW.id) < 2 THEN
    RAISE EXCEPTION 'Journal entry % has fewer than two lines', NEW.entry_no;
  END IF;
  RETURN NULL;
END $$;
CREATE CONSTRAINT TRIGGER je_has_lines AFTER INSERT ON journal_entries
  DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION trg_je_has_lines();

-- Bank/cash reconciliation
CREATE TABLE reconciliations (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  account_id uuid NOT NULL REFERENCES accounts(id),
  statement_date date NOT NULL,
  statement_balance numeric(18,2) NOT NULL,
  book_balance numeric(18,2) NOT NULL,
  reconciled_by uuid REFERENCES users(id),
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE reconciled_lines (
  line_id uuid PRIMARY KEY REFERENCES journal_lines(id),
  reconciliation_id uuid NOT NULL REFERENCES reconciliations(id)
);

-- ===== Students and school fees =====
CREATE TABLE students (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  admission_no text NOT NULL UNIQUE,
  full_name text NOT NULL,
  class_id uuid NOT NULL REFERENCES classes(id),
  guardian_name text, guardian_phone text,
  admitted_on date,
  status text NOT NULL DEFAULT 'active' CHECK (status IN ('active','left','graduated')),
  created_by uuid REFERENCES users(id),
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX students_name_idx ON students (lower(full_name));

CREATE TABLE fee_structures (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  fy_id uuid NOT NULL REFERENCES financial_years(id),
  class_id uuid NOT NULL REFERENCES classes(id),
  term text NOT NULL CHECK (term IN ('Term 1','Term 2','Term 3','Full Year')),
  amount numeric(18,2) NOT NULL CHECK (amount >= 0),
  UNIQUE (fy_id, class_id, term)
);
CREATE TABLE fee_invoices (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  invoice_no text NOT NULL UNIQUE,
  student_id uuid NOT NULL REFERENCES students(id),
  class_id uuid NOT NULL REFERENCES classes(id),
  fy_id uuid NOT NULL REFERENCES financial_years(id),
  term text NOT NULL CHECK (term IN ('Term 1','Term 2','Term 3','Full Year')),
  description text,
  amount numeric(18,2) NOT NULL CHECK (amount > 0),
  status text NOT NULL DEFAULT 'open' CHECK (status IN ('open','reversed')),
  journal_entry_id uuid REFERENCES journal_entries(id),
  created_by uuid REFERENCES users(id),
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX fee_invoice_open_uq ON fee_invoices(student_id, fy_id, term) WHERE status = 'open';

CREATE TABLE fee_payments (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  receipt_no text NOT NULL UNIQUE,
  invoice_id uuid NOT NULL REFERENCES fee_invoices(id),
  student_id uuid NOT NULL REFERENCES students(id),
  instalment_no smallint NOT NULL CHECK (instalment_no BETWEEN 1 AND 12),
  paid_on date NOT NULL,
  amount numeric(18,2) NOT NULL CHECK (amount > 0),
  method text NOT NULL CHECK (method IN ('cash','bank','mobile_money')),
  reference text,
  status text NOT NULL DEFAULT 'posted' CHECK (status IN ('posted','reversed')),
  journal_entry_id uuid REFERENCES journal_entries(id),
  client_token text UNIQUE,
  created_by uuid REFERENCES users(id),
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX fee_pay_ref_uq ON fee_payments(method, reference)
  WHERE reference IS NOT NULL AND reference <> '' AND status = 'posted' AND method <> 'cash';

CREATE VIEW v_invoice_balances AS
SELECT i.*, coalesce(p.paid, 0) AS paid, i.amount - coalesce(p.paid, 0) AS balance
FROM fee_invoices i
LEFT JOIN (SELECT invoice_id, sum(amount) AS paid FROM fee_payments WHERE status = 'posted' GROUP BY invoice_id) p
  ON p.invoice_id = i.id
WHERE i.status = 'open';

-- ===== Other income / donations =====
CREATE TABLE income_categories (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  code text NOT NULL UNIQUE, name text NOT NULL,
  grp text NOT NULL CHECK (grp IN ('school','donation','other')),
  account_id uuid NOT NULL REFERENCES accounts(id),
  is_active boolean NOT NULL DEFAULT true
);
CREATE TABLE income_records (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  receipt_no text NOT NULL UNIQUE,
  category_id uuid NOT NULL REFERENCES income_categories(id),
  student_id uuid REFERENCES students(id),
  class_id uuid REFERENCES classes(id),
  payer text NOT NULL,
  income_date date NOT NULL,
  amount numeric(18,2) NOT NULL CHECK (amount > 0),
  method text NOT NULL CHECK (method IN ('cash','bank','mobile_money')),
  reference text, notes text,
  status text NOT NULL DEFAULT 'posted' CHECK (status IN ('posted','reversed')),
  journal_entry_id uuid REFERENCES journal_entries(id),
  client_token text UNIQUE,
  created_by uuid REFERENCES users(id),
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX income_ref_uq ON income_records(method, reference)
  WHERE reference IS NOT NULL AND reference <> '' AND status = 'posted' AND method <> 'cash';

-- ===== Expenses =====
CREATE TABLE suppliers (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  name text NOT NULL UNIQUE, phone text, email text, address text,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE expenses (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  voucher_no text NOT NULL UNIQUE,
  head_id uuid NOT NULL REFERENCES expense_heads(id),
  item_id uuid REFERENCES expense_items(id),
  payee text NOT NULL,
  expense_date date NOT NULL,
  description text NOT NULL,
  amount numeric(18,2) NOT NULL CHECK (amount > 0),
  method text NOT NULL CHECK (method IN ('cash','bank','mobile_money')),
  reference text,
  document_path text,
  approval_status text NOT NULL DEFAULT 'draft' CHECK (approval_status IN ('draft','pending','approved','rejected')),
  payment_status text NOT NULL DEFAULT 'unpaid' CHECK (payment_status IN ('unpaid','paid','reversed')),
  created_by uuid REFERENCES users(id),
  approved_by uuid REFERENCES users(id), approved_at timestamptz,
  paid_by uuid REFERENCES users(id), paid_at timestamptz,
  journal_entry_id uuid REFERENCES journal_entries(id),
  client_token text UNIQUE,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX expenses_date_idx ON expenses(expense_date);

-- ===== Creditors =====
CREATE TABLE supplier_bills (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  bill_no text NOT NULL UNIQUE,
  supplier_id uuid NOT NULL REFERENCES suppliers(id),
  supplier_ref text,
  head_id uuid NOT NULL REFERENCES expense_heads(id),
  item_id uuid REFERENCES expense_items(id),
  bill_date date NOT NULL, due_date date,
  description text NOT NULL,
  amount numeric(18,2) NOT NULL CHECK (amount > 0),
  status text NOT NULL DEFAULT 'open' CHECK (status IN ('open','reversed')),
  journal_entry_id uuid REFERENCES journal_entries(id),
  client_token text UNIQUE,
  created_by uuid REFERENCES users(id),
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX bill_supplier_ref_uq ON supplier_bills(supplier_id, supplier_ref)
  WHERE supplier_ref IS NOT NULL AND supplier_ref <> '' AND status = 'open';
CREATE TABLE bill_payments (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  payment_no text NOT NULL UNIQUE,
  bill_id uuid NOT NULL REFERENCES supplier_bills(id),
  paid_on date NOT NULL,
  amount numeric(18,2) NOT NULL CHECK (amount > 0),
  method text NOT NULL CHECK (method IN ('cash','bank','mobile_money')),
  reference text,
  status text NOT NULL DEFAULT 'posted' CHECK (status IN ('posted','reversed')),
  journal_entry_id uuid REFERENCES journal_entries(id),
  client_token text UNIQUE,
  created_by uuid REFERENCES users(id),
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE VIEW v_bill_balances AS
SELECT b.*, coalesce(p.paid, 0) AS paid, b.amount - coalesce(p.paid, 0) AS balance
FROM supplier_bills b
LEFT JOIN (SELECT bill_id, sum(amount) AS paid FROM bill_payments WHERE status = 'posted' GROUP BY bill_id) p
  ON p.bill_id = b.id
WHERE b.status = 'open';

-- ===== Staff and payroll =====
CREATE TABLE staff (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  staff_no text NOT NULL UNIQUE,
  full_name text NOT NULL,
  category text NOT NULL CHECK (category IN ('teaching','non_teaching')),
  phone text, nssf_no text, tin text,
  basic_salary numeric(18,2) NOT NULL DEFAULT 0 CHECK (basic_salary >= 0),
  allowances numeric(18,2) NOT NULL DEFAULT 0 CHECK (allowances >= 0),
  overtime numeric(18,2) NOT NULL DEFAULT 0 CHECK (overtime >= 0),
  lst_monthly numeric(18,2) NOT NULL DEFAULT 0 CHECK (lst_monthly >= 0),
  hired_on date,
  is_active boolean NOT NULL DEFAULT true,
  created_at timestamptz NOT NULL DEFAULT now()
);
-- savings: balance = total saved; advance/loan: balance = outstanding amount
CREATE TABLE staff_deductions (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  staff_id uuid NOT NULL REFERENCES staff(id),
  kind text NOT NULL CHECK (kind IN ('savings','advance','loan')),
  monthly_amount numeric(18,2) NOT NULL DEFAULT 0 CHECK (monthly_amount >= 0),
  balance numeric(18,2) NOT NULL DEFAULT 0 CHECK (balance >= 0),
  is_active boolean NOT NULL DEFAULT true,
  note text,
  UNIQUE (staff_id, kind)
);
CREATE TABLE tax_rule_sets (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  name text NOT NULL,
  effective_from date NOT NULL, effective_to date,
  nssf_employee_rate numeric(7,4) NOT NULL, nssf_employer_rate numeric(7,4) NOT NULL,
  paye_deducts_lst boolean NOT NULL DEFAULT false,
  surcharge_threshold numeric(18,2), surcharge_rate numeric(7,4),
  source_note text,
  is_verified boolean NOT NULL DEFAULT false,
  verified_by uuid REFERENCES users(id), verified_at timestamptz,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE paye_bands (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  rule_set_id uuid NOT NULL REFERENCES tax_rule_sets(id) ON DELETE CASCADE,
  lower_bound numeric(18,2) NOT NULL,
  rate numeric(7,4) NOT NULL,
  base_tax numeric(18,2) NOT NULL DEFAULT 0,
  UNIQUE (rule_set_id, lower_bound)
);
CREATE TABLE payroll_runs (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  run_no text NOT NULL UNIQUE,
  period_year int NOT NULL, period_month int NOT NULL CHECK (period_month BETWEEN 1 AND 12),
  rule_set_id uuid NOT NULL REFERENCES tax_rule_sets(id),
  method text NOT NULL DEFAULT 'bank' CHECK (method IN ('cash','bank','mobile_money')),
  status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','reviewed','approved','paid','reversed')),
  created_by uuid REFERENCES users(id),
  reviewed_by uuid REFERENCES users(id), approved_by uuid REFERENCES users(id), paid_by uuid REFERENCES users(id),
  paid_on date,
  journal_entry_id uuid REFERENCES journal_entries(id),
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE UNIQUE INDEX payroll_period_uq ON payroll_runs(period_year, period_month) WHERE status <> 'reversed';
CREATE TABLE payroll_lines (
  id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
  run_id uuid NOT NULL REFERENCES payroll_runs(id) ON DELETE CASCADE,
  staff_id uuid NOT NULL REFERENCES staff(id),
  category text NOT NULL,
  basic numeric(18,2) NOT NULL, allowances numeric(18,2) NOT NULL, overtime numeric(18,2) NOT NULL,
  gross numeric(18,2) NOT NULL, lst numeric(18,2) NOT NULL, paye_base numeric(18,2) NOT NULL,
  nssf_employee numeric(18,2) NOT NULL, nssf_employer numeric(18,2) NOT NULL, paye numeric(18,2) NOT NULL,
  total_statutory numeric(18,2) NOT NULL,
  savings numeric(18,2) NOT NULL DEFAULT 0, advance numeric(18,2) NOT NULL DEFAULT 0, loan numeric(18,2) NOT NULL DEFAULT 0,
  net_pay numeric(18,2) NOT NULL,
  UNIQUE (run_id, staff_id)
);

-- ===== Audit trail (append-only) =====
CREATE TABLE audit_logs (
  id bigserial PRIMARY KEY,
  user_id uuid, user_name text,
  action text NOT NULL, entity text, entity_id text,
  details jsonb, ip text,
  created_at timestamptz NOT NULL DEFAULT now()
);
CREATE TRIGGER audit_immutable BEFORE UPDATE OR DELETE ON audit_logs FOR EACH ROW EXECUTE FUNCTION trg_immutable();

-- ===== Lock down the Supabase public API: RLS on, no policies, no anon/authenticated access =====
DO $$
DECLARE t record;
BEGIN
  FOR t IN SELECT tablename FROM pg_tables WHERE schemaname = 'public' LOOP
    EXECUTE format('ALTER TABLE public.%I ENABLE ROW LEVEL SECURITY', t.tablename);
  END LOOP;
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'anon') THEN
    EXECUTE 'REVOKE ALL ON ALL TABLES IN SCHEMA public FROM anon';
    EXECUTE 'REVOKE ALL ON ALL FUNCTIONS IN SCHEMA public FROM anon';
  END IF;
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'authenticated') THEN
    EXECUTE 'REVOKE ALL ON ALL TABLES IN SCHEMA public FROM authenticated';
    EXECUTE 'REVOKE ALL ON ALL FUNCTIONS IN SCHEMA public FROM authenticated';
  END IF;
END $$;
