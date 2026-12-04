# Setfree Ministries EA - Finance Management System

PHP 8.1+, PostgreSQL (Supabase), PDO, Bootstrap 5, Chart.js. Built from `Finance_Template.xlsx`.

> **Status: written but not yet executed.** This code was produced in an environment with no PHP, no PostgreSQL and no internet, so it has only had a bracket-balance check. It has never been run. Step 6 below (`php tests/run_tests.php`) is the first real test. Expect to fix some small errors on first run, and please test every screen before relying on it for real money.

## Workbook -> module map

| Worksheet | Module |
|---|---|
| General Summary | Dashboard (enrolment by class, income, expenditure, cash, outstanding fees and creditors, staff counts, charts) |
| Income and Expenditure | Reports > Income & Expenditure (donors, fees by class, other income, expense heads with %) |
| School Fees Payment | School Fees (Baby Class, Middle, Top, P.1 to P.7; unlimited students; instalments 1 to 12; receipts; statements) |
| Other Income | Other Income (Admissions, Uniform, Sweater, Medical, P.7 Registration, plus Donors, Well wishers, Others) |
| Detailed Expenses | Expenses (codes 100 to 290 and their items; add heads/items under Settings > Categories) |
| Creditors | Creditors (credit purchases are liabilities, not cash expense, until paid) |
| Salaries1 / Salaries / None Teaching Staff | Staff + Staff > Salary schedules |
| Payroll | Payroll (prepare, review, approve, pay, payslips, summary, history) |

Workbook typos were corrected in the seed data (e.g. "Communiations" is "Communications"). The workbook's Income & Expenditure row for Utilities pointed at the Garden Tools code cell; the system links each head to its own account instead.

## Setup

1. **Requirements:** PHP 8.1+ with `pdo_pgsql`, `fileinfo`, `mbstring` (`sudo apt install php php-pgsql php-mbstring` on Kali).
2. **Supabase:** Project Settings > Database > Connection string. Use the *Session pooler* or *Direct* host, port 5432.
3. **Configure:** `cp .env.example .env`, edit the `DB_*` values. Never commit `.env`.
4. **Create tables + seed:** `php bin/migrate.php` (safe to re-run; applies each file once). The migration turns on Row Level Security with **no policies** and revokes `anon`/`authenticated`, so the Supabase public API cannot read any table. Only your server-side PDO connection can.
   If you already created tables by hand, the migration will fail on "already exists". Back them up, then either drop the empty tables or rename conflicting ones first. It does not touch tables it did not create.
5. **First administrator:** `php bin/create-admin.php "Your Name" you@example.org` (prompts for the password; also creates the current calendar year as the first financial year).
6. **Run tests:** `php tests/run_tests.php` (Part 2 runs in a transaction that is rolled back).
7. **Start:** `php -S localhost:8000 -t public` then open http://localhost:8000.
8. **Before the first payroll:** log in as administrator > Settings > Tax rules. The workbook's rates are loaded but marked **UNVERIFIED**. Check PAYE bands, NSSF rates and the PAYE surcharge against current URA/NSSF guidance, edit or add a rule set, then mark it verified. Payroll refuses to run otherwise.

## Roles

| Role | Can do |
|---|---|
| Administrator | Everything, including users, settings, tax rules, closing a year, CSV export |
| Finance Manager | Record, approve, pay, reverse, payroll, journals, period control |
| Finance Staff | Record income, fees, expense drafts, credit bills and payments; read reports |
| Auditor | Read-only everywhere, including the audit trail |

Controls: the creator of an expense or payroll cannot approve it (administrators excepted); posted ledger entries cannot be edited or deleted (database triggers); corrections are reversing entries; every important action is written to the append-only audit trail.

## Accounting notes

- Every posting is a balanced journal entry (checked in PHP and again by deferred database triggers at COMMIT). Postings need an open accounting period.
- School fees: invoice = Dr Fees Receivable / Cr School Fees (income when invoiced); payment = Dr Cash/Bank / Cr Fees Receivable. The I&E report shows invoiced and collected side by side.
- Credit purchase = Dr expense / Cr Accounts Payable; payment = Dr Accounts Payable / Cr cash.
- Payroll pay = Dr Salaries (5100) and employer NSSF (5110); Cr PAYE, NSSF, LST, savings payable, advances receivable, cash. Remitting PAYE/NSSF/LST to URA/NSSF is a manual journal (Accounts > Journals): Dr the payable account, Cr bank.
- Opening balances: post a manual journal (Dr cash/bank, Cr Accumulated Fund 3010) dated in the first open period.
- PAYE here follows the workbook method (subtract LST before PAYE) only if the rule set says so; this is configurable and must be verified.

## Security features implemented

Password hashing (bcrypt via `password_hash`), lockout after 5 failures (15 minutes), session regeneration, 30-minute idle expiry, CSRF tokens on every POST, prepared statements everywhere, output escaping, Content-Security-Policy, secure uploads (type sniffing, random names, stored outside the web root, served only to signed-in users), admin-issued one-time password reset links (1 hour). Email delivery is not implemented, so an administrator gives the reset link to the user.

## Deploying

Point the web root at `public/`. Keep `.env`, `storage/` and `app/` outside the web root or denied (Apache `.htaccess` files are included; for nginx deny those paths). Make `storage/` writable by the PHP user. Use HTTPS (session cookies become `Secure` automatically). Set `APP_DEBUG=0`. Bootstrap and Chart.js load from the jsDelivr CDN; vendor them locally if the school's internet is unreliable.

## Backups

- Full: `pg_dump "postgresql://postgres:PASSWORD@HOST:5432/postgres" --no-owner -Fc -f setfree-$(date +%F).dump`. Restore with `pg_restore`. Schedule with cron and copy off the server. Supabase's own backups also apply depending on your plan.
- Per table CSV: Settings > Backup / export (administrator only).
- Nobody can delete the database from the app; records are reversed, not deleted.

## Known limits

- PDF output is "Print / Save as PDF" from the browser using print styles. No server-side PDF library.
- No email sending; no bank-statement import. Reconciliation is manual ticking.
- Expense-document upload is available at entry only. Drafts cannot be edited (delete and re-enter).
- Browser-tested: none. See the status note at the top.
