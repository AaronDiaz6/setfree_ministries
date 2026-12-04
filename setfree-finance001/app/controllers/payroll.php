<?php
// Payroll worksheet: prepare -> review -> approve -> pay (posts to ledger), payslips, summaries, history.

function pr_item(string $headCode, string $name): ?string
{
    return val('SELECT i.id FROM expense_items i JOIN expense_heads h ON h.id = i.head_id WHERE h.code = ? AND i.name = ?', [$headCode, $name]);
}
function pr_line_insert(string $runId, array $staff, array $c): void
{
    q('INSERT INTO payroll_lines (run_id, staff_id, category, basic, allowances, overtime, gross, lst, paye_base, nssf_employee, nssf_employer, paye, total_statutory, savings, advance, loan, net_pay)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [$runId, $staff['id'], $staff['category'],
        from_cents($c['basic']), from_cents($c['allowances']), from_cents($c['overtime']), from_cents($c['gross']), from_cents($c['lst']), from_cents($c['paye_base']),
        from_cents($c['nssf_employee']), from_cents($c['nssf_employer']), from_cents($c['paye']), from_cents($c['total_statutory']),
        from_cents($c['savings']), from_cents($c['advance']), from_cents($c['loan']), from_cents($c['net_pay'])]);
}
function pr_rules_for_run(array $run): array
{
    $rs = row('SELECT * FROM tax_rule_sets WHERE id = ?', [$run['rule_set_id']]);
    $rs['bands'] = rows('SELECT lower_bound, rate, base_tax FROM paye_bands WHERE rule_set_id = ?', [$rs['id']]);
    return $rs;
}
function pr_nav(): void
{
    echo '<ul class="nav nav-pills mb-3 no-print"><li class="nav-item"><a class="nav-link py-1 active" href="' . h(url('payroll')) . '">Payroll runs</a></li><li class="nav-item"><a class="nav-link py-1" href="' . h(url('staff', 'schedule')) . '">Salary schedules</a></li></ul>';
}
function pr_run(string $id, bool $lock = false): array
{
    $r = row('SELECT * FROM payroll_runs WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''), [$id]);
    if (!$r) throw new UserError('Payroll run not found.');
    return $r;
}

switch ($a) {
    case 'prepare':
        require_perm('payroll');
        $id = tx(function () {
            $y = (int) post('year'); $m = (int) post('month'); $method = method_in();
            if ($y < 2000 || $y > 2100 || $m < 1 || $m > 12) throw new UserError('Choose a valid payroll month.');
            $rules = payroll_rules($y, $m); // throws unless a VERIFIED rule set covers the period
            if (val("SELECT 1 FROM payroll_runs WHERE period_year = ? AND period_month = ? AND status <> 'reversed'", [$y, $m])) throw new UserError('Payroll for that month already exists.');
            $staff = rows('SELECT * FROM staff WHERE is_active ORDER BY category, full_name');
            if (!$staff) throw new UserError('Add active staff first.');
            $id = (string) val('INSERT INTO payroll_runs (run_no, period_year, period_month, rule_set_id, method, created_by)
                                VALUES (next_doc_no(\'PAY-RUN\', CAST(? AS date)), ?,?,?,?,?) RETURNING id', [sprintf('%04d-%02d-01', $y, $m), $y, $m, $rules['id'], $method, user()['id']]);
            foreach ($staff as $s) {
                $d = []; foreach (rows('SELECT * FROM staff_deductions WHERE staff_id = ? AND is_active', [$s['id']]) as $x) $d[$x['kind']] = $x;
                $cap = fn($k) => isset($d[$k]) ? ($k === 'savings' ? $d[$k]['monthly_amount'] : from_cents(min(to_cents($d[$k]['monthly_amount']), to_cents($d[$k]['balance'])))) : 0;
                $c = payroll_compute(['basic' => $s['basic_salary'], 'allowances' => $s['allowances'], 'overtime' => $s['overtime'], 'lst' => $s['lst_monthly'],
                                      'savings' => $cap('savings'), 'advance' => $cap('advance'), 'loan' => $cap('loan')], $rules);
                pr_line_insert($id, $s, $c);
            }
            audit('payroll_prepared', 'payroll_run', $id, ['period' => "$y-$m"]);
            return $id;
        });
        flash('Payroll prepared. Review the calculations before approval.');
        redirect(url('payroll', 'view', ['id' => $id]));

    case 'line_update':
        require_perm('payroll');
        $rid = tx(function () {
            $l = row('SELECT * FROM payroll_lines WHERE id = ?', [post('line_id')]);
            if (!$l) throw new UserError('Line not found.');
            $run = pr_run($l['run_id'], true);
            if ($run['status'] !== 'draft') throw new UserError('Only draft payroll can be edited.');
            $in = []; foreach (['basic', 'allowances', 'overtime', 'lst', 'savings', 'advance', 'loan'] as $k) $in[$k] = amount_in($k, false);
            foreach (['advance', 'loan'] as $k) {
                $bal = (string) (val('SELECT balance FROM staff_deductions WHERE staff_id = ? AND kind = ?', [$l['staff_id'], $k]) ?? 0);
                if (to_cents($in[$k]) > to_cents($bal)) throw new UserError(ucfirst($k) . ' deduction exceeds the outstanding balance of ' . fmt($bal) . '.');
            }
            $c = payroll_compute($in, pr_rules_for_run($run));
            q('DELETE FROM payroll_lines WHERE id = ?', [$l['id']]);
            pr_line_insert($run['id'], ['id' => $l['staff_id'], 'category' => $l['category']], $c);
            audit('payroll_line_edited', 'payroll_run', $run['id'], ['staff' => $l['staff_id']]);
            return $run['id'];
        });
        flash('Line recalculated.');
        redirect(url('payroll', 'view', ['id' => $rid]));

    case 'review':
    case 'approve':
    case 'pay':
    case 'reverse':
    case 'delete':
        require_perm('payroll');
        $rid = post('id');
        tx(function () use ($a, $rid) {
            $run = pr_run($rid, true);
            $lines = rows('SELECT * FROM payroll_lines WHERE run_id = ?', [$run['id']]);
            if ($a === 'review') {
                if ($run['status'] !== 'draft') throw new UserError('Only draft payroll can be reviewed.');
                if (!$lines) throw new UserError('Payroll has no lines.');
                foreach ($lines as $l) if ((float)$l['net_pay'] < 0) throw new UserError('A net salary is negative. Fix the deductions first.');
                q("UPDATE payroll_runs SET status = 'reviewed', reviewed_by = ? WHERE id = ?", [user()['id'], $run['id']]);
            } elseif ($a === 'approve') {
                if ($run['status'] !== 'reviewed') throw new UserError('Payroll must be reviewed before approval.');
                if ($run['created_by'] === user()['id'] && user()['role'] !== 'administrator') throw new UserError('The person who prepared payroll cannot approve it.');
                q("UPDATE payroll_runs SET status = 'approved', approved_by = ? WHERE id = ?", [user()['id'], $run['id']]);
            } elseif ($a === 'delete') {
                if (!in_array($run['status'], ['draft', 'reviewed'], true)) throw new UserError('Only unapproved payroll can be deleted.');
                q('DELETE FROM payroll_runs WHERE id = ?', [$run['id']]);
            } elseif ($a === 'pay') {
                if ($run['status'] !== 'approved') throw new UserError('Only approved payroll can be paid.');
                $date = date_in('paid_on');
                $t = array_fill_keys(['basic_t', 'allow_t', 'ot_t', 'non_t', 'ner', 'paye', 'nssf', 'lst', 'sav', 'adv', 'net'], 0);
                foreach ($lines as $l) {
                    if ($l['category'] === 'teaching') { $t['basic_t'] += to_cents($l['basic']); $t['allow_t'] += to_cents($l['allowances']); $t['ot_t'] += to_cents($l['overtime']); }
                    else $t['non_t'] += to_cents($l['gross']);
                    $t['ner'] += to_cents($l['nssf_employer']); $t['paye'] += to_cents($l['paye']);
                    $t['nssf'] += to_cents($l['nssf_employee']) + to_cents($l['nssf_employer']); $t['lst'] += to_cents($l['lst']);
                    $t['sav'] += to_cents($l['savings']); $t['adv'] += to_cents($l['advance']) + to_cents($l['loan']); $t['net'] += to_cents($l['net_pay']);
                }
                $c = fn($x) => from_cents($x);
                $je = post_journal($date, 'Payroll ' . sprintf('%04d-%02d', $run['period_year'], $run['period_month']), $run['run_no'], 'payroll', $run['id'], [
                    ['acct' => '5100', 'dr' => $c($t['basic_t']), 'item' => pr_item('100', 'Salaries'), 'memo' => 'Teaching salaries'],
                    ['acct' => '5100', 'dr' => $c($t['allow_t']), 'item' => pr_item('100', 'Allowances'), 'memo' => 'Allowances'],
                    ['acct' => '5100', 'dr' => $c($t['ot_t']), 'item' => pr_item('100', 'Overtime'), 'memo' => 'Overtime'],
                    ['acct' => '5100', 'dr' => $c($t['non_t']), 'item' => pr_item('100', 'None teaching staff'), 'memo' => 'Non-teaching staff'],
                    ['acct' => '5110', 'dr' => $c($t['ner']), 'item' => pr_item('110', 'NSSF'), 'memo' => 'Employer NSSF'],
                    ['acct' => '2100', 'cr' => $c($t['paye']), 'memo' => 'PAYE payable'],
                    ['acct' => '2110', 'cr' => $c($t['nssf']), 'memo' => 'NSSF payable'],
                    ['acct' => '2120', 'cr' => $c($t['lst']), 'memo' => 'LST payable'],
                    ['acct' => '2130', 'cr' => $c($t['sav']), 'memo' => 'Staff savings'],
                    ['acct' => '1300', 'cr' => $c($t['adv']), 'memo' => 'Advances/loans recovered'],
                    ['acct' => METHOD_ACCOUNT[$run['method']], 'cr' => $c($t['net']), 'memo' => 'Net salaries paid'],
                ]);
                foreach ($lines as $l) {
                    if ((float)$l['savings'] > 0) q("INSERT INTO staff_deductions (staff_id, kind, monthly_amount, balance) VALUES (?, 'savings', ?, ?)
                        ON CONFLICT (staff_id, kind) DO UPDATE SET balance = staff_deductions.balance + EXCLUDED.balance", [$l['staff_id'], $l['savings'], $l['savings']]);
                    foreach (['advance', 'loan'] as $k) if ((float)$l[$k] > 0) q('UPDATE staff_deductions SET balance = balance - ? WHERE staff_id = ? AND kind = ?', [$l[$k], $l['staff_id'], $k]);
                }
                q("UPDATE payroll_runs SET status = 'paid', paid_by = ?, paid_on = ?, journal_entry_id = ? WHERE id = ?", [user()['id'], $date, $je, $run['id']]);
            } else { // reverse
                if ($run['status'] !== 'paid') throw new UserError('Only paid payroll can be reversed.');
                if (post('reason') === '') throw new UserError('Give a reason.');
                reverse_journal($run['journal_entry_id'], post('reason'));
                foreach ($lines as $l) {
                    q("UPDATE staff_deductions SET balance = greatest(balance - ?, 0) WHERE staff_id = ? AND kind = 'savings'", [$l['savings'], $l['staff_id']]);
                    foreach (['advance', 'loan'] as $k) if ((float)$l[$k] > 0) q('UPDATE staff_deductions SET balance = balance + ? WHERE staff_id = ? AND kind = ?', [$l[$k], $l['staff_id'], $k]);
                }
                q("UPDATE payroll_runs SET status = 'reversed' WHERE id = ?", [$run['id']]);
            }
            audit('payroll_' . $a, 'payroll_run', $run['id']);
        });
        flash('Done.');
        redirect($a === 'delete' ? url('payroll') : url('payroll', 'view', ['id' => $rid]));

    case 'payslip':
        $l = row('SELECT l.*, s.full_name, s.staff_no, s.nssf_no, s.tin, r.period_year, r.period_month, r.status, r.run_no FROM payroll_lines l JOIN staff s ON s.id = l.staff_id JOIN payroll_runs r ON r.id = l.run_id WHERE l.id = ?', [get('id')]);
        if (!$l) { http_response_code(404); exit('Not found'); }
        page_start('Payslip', true); doc_header('PAYSLIP - ' . strtoupper(date('F Y', strtotime(sprintf('%04d-%02d-01', $l['period_year'], $l['period_month'])))), $l['run_no']);
        echo '<p><strong>' . h($l['full_name']) . '</strong> &middot; ' . h($l['staff_no']) . ' &middot; NSSF ' . h($l['nssf_no']) . ' &middot; TIN ' . h($l['tin']) . '</p><table class="table table-bordered">';
        foreach ([['Basic salary', 'basic'], ['Allowances', 'allowances'], ['Overtime', 'overtime'], ['GROSS SALARY', 'gross'], ['Local Service Tax', 'lst'], ['PAYE taxable amount', 'paye_base'], ['NSSF (employee)', 'nssf_employee'], ['PAYE', 'paye'], ['Total statutory deductions', 'total_statutory'], ['Savings', 'savings'], ['Salary advance', 'advance'], ['Loan', 'loan'], ['NET SALARY', 'net_pay']] as [$lab, $k])
            echo '<tr' . (in_array($k, ['gross', 'net_pay'], true) ? ' class="fw-bold table-light"' : '') . '><td>' . h($lab) . '</td><td class="num">' . fmt($l[$k]) . '</td></tr>';
        echo '</table><div class="small text-muted">Status: ' . h(strtoupper($l['status'])) . '. Employer NSSF contribution: ' . fmt($l['nssf_employer']) . '</div>';
        page_end(true);
        break;

    case 'summary':
        $run = pr_run(get('id'));
        $L = rows('SELECT l.*, s.full_name FROM payroll_lines l JOIN staff s ON s.id = l.staff_id WHERE run_id = ? ORDER BY l.category DESC, s.full_name', [$run['id']]);
        page_start('Payroll summary', true); doc_header('PAYROLL SUMMARY - ' . date('F Y', strtotime(sprintf('%04d-%02d-01', $run['period_year'], $run['period_month']))), $run['run_no']);
        $cols = ['basic' => 'Basic', 'allowances' => 'Allow.', 'gross' => 'Gross', 'lst' => 'LST', 'paye_base' => 'PAYE base', 'nssf_employee' => 'NSSF 5%', 'paye' => 'PAYE', 'total_statutory' => 'Stat. ded.', 'savings' => 'Savings', 'advance' => 'Advance', 'loan' => 'Loan', 'net_pay' => 'Net'];
        echo '<div class="table-responsive"><table class="table table-sm table-bordered" style="font-size:.78rem"><thead><tr><th>Name</th>';
        foreach ($cols as $c) echo '<th class="num">' . h($c) . '</th>';
        echo '</tr></thead><tbody>'; $T = array_fill_keys(array_keys($cols), 0);
        foreach ($L as $l) { echo '<tr><td>' . h($l['full_name']) . '</td>'; foreach ($cols as $k => $_) { $T[$k] += to_cents($l[$k]); echo '<td class="num">' . fmt($l[$k]) . '</td>'; } echo '</tr>'; }
        echo '<tr class="fw-bold"><td>TOTAL</td>'; foreach ($T as $x) echo '<td class="num">' . fmt($x / 100) . '</td>'; echo '</tr></tbody></table></div>';
        echo '<div class="sig"><div>Prepared by</div><div>Approved by</div><div>Paid by</div></div>';
        page_end(true);
        break;

    case 'history':
        $s = row('SELECT * FROM staff WHERE id = ?', [get('staff_id')]);
        if (!$s) { http_response_code(404); exit('Not found'); }
        $L = rows("SELECT l.*, r.period_year, r.period_month, r.status FROM payroll_lines l JOIN payroll_runs r ON r.id = l.run_id WHERE l.staff_id = ? AND r.status <> 'reversed' ORDER BY r.period_year DESC, r.period_month DESC", [$s['id']]);
        page_start('Salary history');
        echo '<h5>' . h($s['full_name']) . '</h5><div class="card p-3"><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Month</th><th class="num">Gross</th><th class="num">Statutory</th><th class="num">Savings</th><th class="num">Advance/Loan</th><th class="num">Net</th><th>Status</th><th></th></tr></thead><tbody>';
        foreach ($L as $l) echo '<tr><td>' . sprintf('%04d-%02d', $l['period_year'], $l['period_month']) . '</td><td class="num">' . fmt($l['gross']) . '</td><td class="num">' . fmt($l['total_statutory']) . '</td><td class="num">' . fmt($l['savings']) . '</td><td class="num">' . fmt((float)$l['advance'] + (float)$l['loan']) . '</td><td class="num">' . fmt($l['net_pay']) . '</td><td>' . badge($l['status']) . '</td><td><a class="btn btn-sm btn-outline-primary" href="' . h(url('payroll', 'payslip', ['id' => $l['id']])) . '">Payslip</a></td></tr>';
        echo '</tbody></table></div></div>';
        page_end();
        break;

    case 'view':
        $run = pr_run(get('id'));
        $L = rows('SELECT l.*, s.full_name FROM payroll_lines l JOIN staff s ON s.id = l.staff_id WHERE run_id = ? ORDER BY l.category DESC, s.full_name', [$run['id']]);
        $editable = $run['status'] === 'draft' && can('payroll');
        page_start('Payroll ' . sprintf('%04d-%02d', $run['period_year'], $run['period_month'])); pr_nav();
        echo '<div class="d-flex flex-wrap gap-2 align-items-center mb-3"><h5 class="mb-0">' . h($run['run_no']) . '</h5>' . badge($run['status']);
        $act = fn($ac, $lab, $cls, $conf, $extra = '') => '<form method="post" class="d-inline" action="' . h(url('payroll', $ac)) . '" data-confirm="' . h($conf) . '">' . csrf_field() . '<input type="hidden" name="id" value="' . h($run['id']) . '">' . $extra . '<button class="btn btn-sm ' . $cls . '"' . ($ac === 'reverse' ? ' data-ask-reason' : '') . '>' . $lab . '</button></form>';
        if (can('payroll')) {
            if ($run['status'] === 'draft') echo $act('review', 'Mark reviewed', 'btn-info', 'Confirm you have reviewed all calculations?');
            if ($run['status'] === 'reviewed') echo $act('approve', 'Approve', 'btn-success', 'Approve this payroll?');
            if ($run['status'] === 'approved') echo $act('pay', 'Pay and post', 'btn-primary', 'Pay this payroll? This posts to the ledger.', '<input type="hidden" name="paid_on" value="' . h(date('Y-m-d')) . '">');
            if ($run['status'] === 'paid') echo $act('reverse', 'Reverse', 'btn-outline-danger', 'Reverse this paid payroll?', '<input type="hidden" name="reason" value="">');
            if (in_array($run['status'], ['draft', 'reviewed'], true)) echo $act('delete', 'Delete draft', 'btn-outline-danger', 'Delete this unapproved payroll?');
        }
        echo '<a class="btn btn-sm btn-outline-secondary" href="' . h(url('payroll', 'summary', ['id' => $run['id']])) . '">Print summary</a></div>';
        echo '<div class="card p-3"><div class="table-responsive"><table class="table table-sm align-middle" style="font-size:.85rem"><thead><tr><th>Name</th><th class="num">Basic</th><th class="num">Allow.</th><th class="num">Overtime</th><th class="num">Gross</th><th class="num">LST</th><th class="num">PAYE base</th><th class="num">NSSF</th><th class="num">PAYE</th><th class="num">Stat.</th><th class="num">Savings</th><th class="num">Advance</th><th class="num">Loan</th><th class="num">Net</th><th></th></tr></thead><tbody>';
        $tg = $tn = 0;
        foreach ($L as $l) {
            $tg += to_cents($l['gross']); $tn += to_cents($l['net_pay']);
            if ($editable) {
                $fid = 'f' . $l['id']; $fa = ' form="' . h($fid) . '"';
                echo '<tr><td><form id="' . h($fid) . '" method="post" action="' . h(url('payroll', 'line_update')) . '">' . csrf_field() . '<input type="hidden" name="line_id" value="' . h($l['id']) . '"></form>' . h($l['full_name']) . '</td>';
                foreach (['basic', 'allowances', 'overtime'] as $k) echo '<td><input' . $fa . ' class="form-control form-control-sm" style="width:90px" name="' . $k . '" value="' . h($l[$k]) . '"></td>';
                echo '<td class="num">' . fmt($l['gross']) . '</td><td><input' . $fa . ' class="form-control form-control-sm" style="width:80px" name="lst" value="' . h($l['lst']) . '"></td><td class="num">' . fmt($l['paye_base']) . '</td><td class="num">' . fmt($l['nssf_employee']) . '</td><td class="num">' . fmt($l['paye']) . '</td><td class="num">' . fmt($l['total_statutory']) . '</td>';
                foreach (['savings', 'advance', 'loan'] as $k) echo '<td><input' . $fa . ' class="form-control form-control-sm" style="width:80px" name="' . $k . '" value="' . h($l[$k]) . '"></td>';
                echo '<td class="num fw-bold' . ((float)$l['net_pay'] < 0 ? ' text-danger' : '') . '">' . fmt($l['net_pay']) . '</td><td><button' . $fa . ' class="btn btn-sm btn-outline-primary">Recalc</button></td></tr>';
            } else {
                echo '<tr><td>' . h($l['full_name']) . '</td>';
                foreach (['basic', 'allowances', 'overtime', 'gross', 'lst', 'paye_base', 'nssf_employee', 'paye', 'total_statutory', 'savings', 'advance', 'loan', 'net_pay'] as $k) echo '<td class="num">' . fmt($l[$k]) . '</td>';
                echo '<td><a class="btn btn-sm btn-outline-primary" href="' . h(url('payroll', 'payslip', ['id' => $l['id']])) . '">Payslip</a></td></tr>';
            }
        }
        echo '<tr class="fw-bold"><td>Total</td><td colspan="3"></td><td class="num">' . fmt($tg / 100) . '</td><td colspan="9"></td><td class="num">' . fmt($tn / 100) . '</td><td></td></tr></tbody></table></div></div>';
        page_end();
        break;

    default:
        $runs = rows('SELECT r.*, (SELECT sum(gross) FROM payroll_lines WHERE run_id = r.id) AS gross, (SELECT sum(net_pay) FROM payroll_lines WHERE run_id = r.id) AS net, (SELECT count(*) FROM payroll_lines WHERE run_id = r.id) AS n FROM payroll_runs r ORDER BY period_year DESC, period_month DESC');
        $ok = (int) val('SELECT count(*) FROM tax_rule_sets WHERE is_verified');
        page_start('Payroll'); pr_nav();
        if (!$ok) echo '<div class="alert alert-warning">No tax rule set is verified yet. An administrator must review the PAYE bands and NSSF rates in Settings &gt; Tax rules and mark them verified before payroll can be prepared.</div>';
        if (can('payroll')) {
            echo '<div class="card p-3 mb-3"><h6>Prepare monthly payroll</h6><form method="post" class="row g-2" action="' . h(url('payroll', 'prepare')) . '">' . csrf_field();
            echo f_input('year', 'Year', date('Y'), 'number', 'min="2000" max="2100" required', 'col-md-2') . f_select('month', 'Month', array_combine(range(1, 12), array_map(fn($m) => date('F', mktime(0, 0, 0, $m, 1)), range(1, 12))), (int)date('n'), 'required', 'col-md-3', false) . f_select('method', 'Pay from', METHODS, 'bank', '', 'col-md-3', false) . '<div class="col-md-3 d-flex align-items-end"><button class="btn btn-primary">Prepare payroll</button></div></form></div>';
        }
        echo '<div class="card p-3"><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Run</th><th>Month</th><th>Staff</th><th class="num">Gross</th><th class="num">Net</th><th>Status</th><th></th></tr></thead><tbody>';
        foreach ($runs as $r) echo '<tr><td>' . h($r['run_no']) . '</td><td>' . sprintf('%04d-%02d', $r['period_year'], $r['period_month']) . '</td><td>' . (int)$r['n'] . '</td><td class="num">' . fmt($r['gross'] ?? 0) . '</td><td class="num">' . fmt($r['net'] ?? 0) . '</td><td>' . badge($r['status']) . '</td><td><a class="btn btn-sm btn-outline-primary" href="' . h(url('payroll', 'view', ['id' => $r['id']])) . '">Open</a></td></tr>';
        echo '</tbody></table></div></div>';
        page_end();
}
