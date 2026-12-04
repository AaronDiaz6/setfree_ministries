<?php
// Usage: php tests/run_tests.php
// Part 1 (no database): money maths and payroll calculations.
// Part 2 (needs .env + migrated database): ledger integrity, fee, creditor and payroll rules.
//   Part 2 runs inside ONE transaction that is ROLLED BACK at the end, so it leaves no data behind.
declare(strict_types=1);
require __DIR__ . '/../app/lib/core.php';
require __DIR__ . '/../app/lib/payroll.php';
load_env();

$pass = 0; $fail = 0;
function ok(bool $cond, string $name): void { global $pass, $fail; if ($cond) { $pass++; echo "  PASS  $name\n"; } else { $fail++; echo "  FAIL  $name\n"; } }
function same(mixed $a, mixed $b, string $name): void { ok($a === $b, $name . ($a === $b ? '' : ' (got ' . var_export($a, true) . ', expected ' . var_export($b, true) . ')')); }
function throws(callable $fn, string $name): void
{
    $db = db(); $sp = 'sp' . random_int(1, 1e9);
    $db->exec("SAVEPOINT $sp");
    try { $fn(); $db->exec("ROLLBACK TO SAVEPOINT $sp"); ok(false, "$name (expected an error, none raised)"); }
    catch (Throwable $e) { $db->exec("ROLLBACK TO SAVEPOINT $sp"); ok(true, $name); }
}

echo "== Part 1: pure logic ==\n";
same(to_cents('1,234.50'), 123450, 'to_cents parses thousands separators');
same(from_cents(123456), '1234.56', 'from_cents formats');
try { to_cents('12abc'); ok(false, 'rejects junk amounts'); } catch (UserError $e) { ok(true, 'rejects junk amounts'); }

$rules = ['nssf_employee_rate' => 0.05, 'nssf_employer_rate' => 0.10, 'paye_deducts_lst' => true, 'surcharge_threshold' => null, 'surcharge_rate' => null,
          'bands' => [['lower_bound' => 0, 'rate' => 0, 'base_tax' => 0], ['lower_bound' => 235000, 'rate' => 0.10, 'base_tax' => 0],
                      ['lower_bound' => 335000, 'rate' => 0.20, 'base_tax' => 10000], ['lower_bound' => 410000, 'rate' => 0.30, 'base_tax' => 25000]]];
$c = payroll_compute(['basic' => '500000'], $rules);
same($c['gross'], 50000000, 'payroll: gross 500,000');
same($c['paye'], 5200000, 'payroll: PAYE 52,000 on 500,000');
same($c['nssf_employee'], 2500000, 'payroll: employee NSSF 5%');
same($c['nssf_employer'], 5000000, 'payroll: employer NSSF 10%');
same($c['net_pay'], 42300000, 'payroll: net 423,000');
$c = payroll_compute(['basic' => '250000', 'allowances' => '50000', 'lst' => '10000', 'savings' => '5000', 'advance' => '20000'], $rules);
same($c['paye_base'], 29000000, 'payroll: PAYE base subtracts LST when configured');
same($c['paye'], 550000, 'payroll: PAYE 5,500 on 290,000');
same($c['net_pay'], 30000000 - 1000000 - 1500000 - 550000 - 500000 - 2000000, 'payroll: net after statutory, savings, advance');
same(paye_for(33500000, $rules), 1000000, 'PAYE continuous at 335,000 band boundary');
same(paye_for(41000000, $rules), 2500000, 'PAYE continuous at 410,000 band boundary');
$r2 = $rules; $r2['surcharge_threshold'] = 833333; $r2['surcharge_rate'] = 0.10;
same(paye_for(100000000, $r2) - paye_for(100000000, $rules), (int) round(0.10 * (100000000 - 83333300)), 'PAYE surcharge applies above its threshold');
$neg = payroll_compute(['basic' => '100000', 'advance' => '90000'], $rules);
ok($neg['net_pay'] < 0, 'payroll: negative net is detectable (blocked at review)');

echo "\n== Part 2: database ==\n";
if (!env('DB_HOST') || env('DB_HOST') === 'db.YOUR-PROJECT-REF.supabase.co') {
    echo "  SKIP  no database configured (.env). Part 2 not run.\n";
    echo "\n$pass passed, $fail failed\n"; exit($fail ? 1 : 0);
}
try { db(); } catch (Throwable $e) { echo "  FAIL  cannot connect: " . $e->getMessage() . "\n"; exit(1); }
ok(true, 'database connection');
$db = db();
$db->beginTransaction();
try {
    $needed = ['journal_entries', 'journal_lines', 'accounts', 'classes', 'students', 'fee_invoices', 'fee_payments', 'supplier_bills', 'payroll_runs'];
    foreach ($needed as $t) ok((bool) val('SELECT to_regclass(?)', ["public.$t"]), "table $t exists");
    ok((int) val('SELECT count(*) FROM classes') === 10, 'ten classes seeded (Baby Class ... P.7)');
    ok((int) val("SELECT count(*) FROM expense_heads") >= 20, 'expense heads seeded');

    $fyId = create_financial_year('TEST-FY', '2099-01-01', '2099-12-31');
    ok((int) val('SELECT count(*) FROM accounting_periods WHERE fy_id = ?', [$fyId]) === 12, 'financial year creates 12 monthly periods');

    // Ledger
    $je = post_journal('2099-02-10', 'Test receipt', 'T1', 'test', null, [['acct' => '1010', 'dr' => '1000.00'], ['acct' => '4120', 'cr' => '1000.00']]);
    $db->exec('SET CONSTRAINTS ALL IMMEDIATE'); $db->exec('SET CONSTRAINTS ALL DEFERRED');
    ok(uuid_ok($je), 'balanced journal posts');
    throws(fn() => post_journal('2099-02-10', 'Bad', null, 'test', null, [['acct' => '1010', 'dr' => '100'], ['acct' => '4120', 'cr' => '90']]), 'PHP rejects unbalanced journal');
    throws(function () use ($db) {
        $id = (string) val("INSERT INTO journal_entries (entry_no, entry_date, description) VALUES ('RAW-1', '2099-02-11', 'raw') RETURNING id");
        q('INSERT INTO journal_lines (entry_id, account_id, debit, credit) VALUES (?,?,?,0)', [$id, account_id('1010'), '50']);
        q('INSERT INTO journal_lines (entry_id, account_id, debit, credit) VALUES (?,?,0,?)', [$id, account_id('4120'), '40']);
        $db->exec('SET CONSTRAINTS ALL IMMEDIATE');
    }, 'DATABASE rejects an unbalanced entry even if PHP is bypassed');
    throws(fn() => q("UPDATE journal_lines SET debit = 5 WHERE entry_id = ?", [$je]), 'posted journal lines cannot be edited');
    throws(fn() => q('DELETE FROM journal_entries WHERE id = ?', [$je]), 'posted journal entries cannot be deleted');
    throws(fn() => post_journal('2098-06-01', 'Outside year', null, 'test', null, [['acct' => '1010', 'dr' => '10'], ['acct' => '4120', 'cr' => '10']]), 'posting outside any open period is rejected');
    $rev = reverse_journal($je, 'test reversal', '2099-02-12');
    ok(uuid_ok($rev) && val('SELECT status FROM journal_entries WHERE id = ?', [$je]) === 'reversed', 'reversal posts and marks original reversed');
    throws(fn() => reverse_journal($je, 'twice', '2099-02-12'), 'an entry cannot be reversed twice');
    q("UPDATE accounting_periods SET status = 'closed' WHERE period_start = '2099-03-01'");
    throws(fn() => post_journal('2099-03-05', 'Closed period', null, 'test', null, [['acct' => '1010', 'dr' => '10'], ['acct' => '4120', 'cr' => '10']]), 'closed period rejects postings');

    // Document numbers
    $n1 = val("SELECT next_doc_no('TST', DATE '2099-01-01')"); $n2 = val("SELECT next_doc_no('TST', DATE '2099-01-01')");
    ok($n1 !== $n2, 'document numbers are unique and sequential');

    // Fees
    $class = val("SELECT id FROM classes WHERE name = 'P.1'");
    $stu = (string) val("INSERT INTO students (admission_no, full_name, class_id) VALUES ('T-ADM-1', 'Test Pupil', ?) RETURNING id", [$class]);
    $inv = (string) val("INSERT INTO fee_invoices (invoice_no, student_id, class_id, fy_id, term, amount) VALUES ('T-INV-1', ?, ?, ?, 'Term 1', 500000) RETURNING id", [$stu, $class, $fyId]);
    throws(fn() => q("INSERT INTO fee_invoices (invoice_no, student_id, class_id, fy_id, term, amount) VALUES ('T-INV-2', ?, ?, ?, 'Term 1', 1) ", [$stu, $class, $fyId]), 'duplicate open invoice for same student/term rejected');
    q("INSERT INTO fee_payments (receipt_no, invoice_id, student_id, instalment_no, paid_on, amount, method, reference) VALUES ('T-R1', ?, ?, 1, '2099-02-01', 200000, 'bank', 'REF-1')", [$inv, $stu]);
    same((float) val('SELECT balance FROM v_invoice_balances WHERE id = ?', [$inv]), 300000.0, 'partial payment leaves correct balance');
    throws(fn() => q("INSERT INTO fee_payments (receipt_no, invoice_id, student_id, instalment_no, paid_on, amount, method, reference) VALUES ('T-R2', ?, ?, 2, '2099-02-02', 100, 'bank', 'REF-1')", [$inv, $stu]), 'duplicate bank reference rejected');
    throws(fn() => q("INSERT INTO fee_payments (receipt_no, invoice_id, student_id, instalment_no, paid_on, amount, method) VALUES ('T-R1', ?, ?, 2, '2099-02-02', 100, 'cash')", [$inv, $stu]), 'duplicate receipt number rejected');

    // Creditors: credit purchase is a liability, not cash
    $sup = (string) val("INSERT INTO suppliers (name) VALUES ('Test Supplier') RETURNING id");
    $head = row("SELECT * FROM expense_heads WHERE code = '130'");
    $bill = (string) val("INSERT INTO supplier_bills (bill_no, supplier_id, head_id, bill_date, description, amount) VALUES ('T-B1', ?, ?, '2099-02-03', 'Rice', 80000) RETURNING id", [$sup, $head['id']]);
    $cashBefore = (float) val("SELECT coalesce(sum(debit - credit),0) FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE a.code = '1010'");
    post_journal('2099-02-03', 'Credit purchase', 'T-B1', 'test', null, [['acct' => '5130', 'dr' => '80000'], ['acct' => '2010', 'cr' => '80000']]);
    $cashAfter = (float) val("SELECT coalesce(sum(debit - credit),0) FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE a.code = '1010'");
    same($cashAfter, $cashBefore, 'credit purchase does not reduce cash');
    q("INSERT INTO bill_payments (payment_no, bill_id, paid_on, amount, method) VALUES ('T-P1', ?, '2099-02-04', 30000, 'cash')", [$bill]);
    same((float) val('SELECT balance FROM v_bill_balances WHERE id = ?', [$bill]), 50000.0, 'creditor partial payment leaves correct balance');

    // Payroll
    $rs = (string) val("INSERT INTO tax_rule_sets (name, effective_from, nssf_employee_rate, nssf_employer_rate, is_verified) VALUES ('T-RULES', '2099-01-01', 0.05, 0.10, true) RETURNING id");
    q("INSERT INTO payroll_runs (run_no, period_year, period_month, rule_set_id) VALUES ('T-RUN-1', 2099, 2, ?)", [$rs]);
    throws(fn() => q("INSERT INTO payroll_runs (run_no, period_year, period_month, rule_set_id) VALUES ('T-RUN-2', 2099, 2, ?)", [$rs]), 'second payroll for the same month rejected');

    // Whole-ledger check
    $diff = val('SELECT coalesce(sum(debit),0) - coalesce(sum(credit),0) FROM journal_lines');
    same((float) $diff, 0.0, 'trial balance: total debits equal total credits');
} catch (Throwable $e) {
    $fail++; echo "  FAIL  unexpected error: " . $e->getMessage() . "\n";
} finally {
    if ($db->inTransaction()) $db->rollBack();
    echo "  (all test data rolled back)\n";
}
echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
