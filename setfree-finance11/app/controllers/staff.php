<?php
// Salaries1 / Salaries / None Teaching Staff worksheets -> staff register, salary configuration,
// savings / advance / loan deductions and salary schedules.

function staff_nav(string $active): void
{
    $tabs = ['index' => 'Teaching staff', 'non' => 'Non-teaching staff', 'schedule' => 'Salary schedules'];
    echo '<ul class="nav nav-pills mb-3 no-print">';
    foreach ($tabs as $k => $v) echo '<li class="nav-item"><a class="nav-link py-1' . ($k === $active ? ' active' : '') . '" href="' . h(url('staff', $k)) . '">' . h($v) . '</a></li>';
    echo '</ul>';
}

switch ($a) {
    case 'add':
    case 'edit':
        require_perm('payroll');
        if (is_post()) {
            tx(function () use ($a) {
                if (post('full_name') === '') throw new UserError('Staff name is required.');
                if (!in_array(post('category'), ['teaching', 'non_teaching'], true)) throw new UserError('Choose a staff category.');
                $vals = [post('full_name'), post('category'), post('phone') ?: null, post('nssf_no') ?: null, post('tin') ?: null,
                         amount_in('basic_salary', false), amount_in('allowances', false), amount_in('overtime', false), amount_in('lst_monthly', false), post('hired_on') ?: null];
                if ($a === 'add') {
                    $no = post('staff_no') ?: (string) val("SELECT next_doc_no('STF')");
                    $id = (string) val('INSERT INTO staff (staff_no, full_name, category, phone, nssf_no, tin, basic_salary, allowances, overtime, lst_monthly, hired_on) VALUES (?,?,?,?,?,?,?,?,?,?,?) RETURNING id', array_merge([$no], $vals));
                    audit('staff_added', 'staff', $id, ['name' => post('full_name')]);
                } else {
                    $old = row('SELECT * FROM staff WHERE id = ?', [post('id')]);
                    if (!$old) throw new UserError('Staff member not found.');
                    q('UPDATE staff SET full_name=?, category=?, phone=?, nssf_no=?, tin=?, basic_salary=?, allowances=?, overtime=?, lst_monthly=?, hired_on=?, is_active=? WHERE id=?',
                        array_merge($vals, [post('is_active', '1') === '1' ? 1 : 0, $old['id']]));
                    audit('staff_updated', 'staff', $old['id'], ['old_basic' => $old['basic_salary'], 'new_basic' => $vals[5]]);
                }
            });
            flash('Staff record saved.');
            redirect(url('staff'));
        }
        $s = $a === 'edit' ? row('SELECT * FROM staff WHERE id = ?', [get('id')]) : null;
        page_start($s ? 'Edit staff' : 'Add staff');
        echo '<div class="card p-3"><form method="post" class="row g-2" action="' . h(url('staff', $a)) . '">' . csrf_field() . ($s ? '<input type="hidden" name="id" value="' . h($s['id']) . '">' : '');
        echo f_input('full_name', 'Full name', $s['full_name'] ?? '', 'text', 'required') . f_select('category', 'Category', ['teaching' => 'Teaching', 'non_teaching' => 'Non-teaching'], $s['category'] ?? get('category'), 'required') . ($s ? '' : f_input('staff_no', 'Staff no. (blank = auto)', ''));
        echo f_input('phone', 'Phone', $s['phone'] ?? '') . f_input('nssf_no', 'NSSF no.', $s['nssf_no'] ?? '') . f_input('tin', 'TIN', $s['tin'] ?? '') . f_input('hired_on', 'Date hired', $s['hired_on'] ?? '', 'date');
        echo f_input('basic_salary', 'Basic salary (UGX / month)', $s['basic_salary'] ?? '0') . f_input('allowances', 'Allowances', $s['allowances'] ?? '0') . f_input('overtime', 'Overtime', $s['overtime'] ?? '0') . f_input('lst_monthly', 'Local Service Tax (monthly)', $s['lst_monthly'] ?? '0');
        if ($s) echo f_select('is_active', 'Status', ['1' => 'Active', '0' => 'Inactive'], $s['is_active'] ? '1' : '0', '', 'col-md-4', false);
        echo '<div class="col-12"><button class="btn btn-primary">Save</button> <a class="btn btn-outline-secondary" href="' . h(url('staff')) . '">Cancel</a></div></form></div>';
        page_end();
        break;

    case 'deduction':
        require_perm('payroll');
        tx(function () {
            $kind = post('kind');
            if (!in_array($kind, ['savings', 'advance', 'loan'], true)) throw new UserError('Choose savings, advance or loan.');
            if (!val('SELECT 1 FROM staff WHERE id = ?', [post('staff_id')])) throw new UserError('Staff member not found.');
            q('INSERT INTO staff_deductions (staff_id, kind, monthly_amount, balance, is_active, note) VALUES (?,?,?,?,1,?)
               ON CONFLICT (staff_id, kind) DO UPDATE SET monthly_amount = EXCLUDED.monthly_amount, balance = EXCLUDED.balance, is_active = 1, note = EXCLUDED.note',
              [post('staff_id'), $kind, amount_in('monthly_amount', false), amount_in('balance', false), post('note') ?: null]);
            audit('staff_deduction_set', 'staff', post('staff_id'), ['kind' => $kind, 'monthly' => post('monthly_amount'), 'balance' => post('balance')]);
        });
        flash('Deduction saved.');
        redirect(url('staff', 'deductions', ['id' => post('staff_id')]));

    case 'deductions':
        $s = row('SELECT * FROM staff WHERE id = ?', [get('id')]);
        if (!$s) { http_response_code(404); exit('Not found'); }
        page_start('Savings, advances and loans');
        echo '<h5>' . h($s['full_name']) . '</h5>';
        $d = []; foreach (rows('SELECT * FROM staff_deductions WHERE staff_id = ?', [$s['id']]) as $x) $d[$x['kind']] = $x;
        echo '<div class="row g-3">';
        foreach (['savings' => 'Savings (balance = total saved)', 'advance' => 'Salary advance (balance = still owed)', 'loan' => 'Loan (balance = still owed)'] as $k => $label) {
            echo '<div class="col-lg-4"><div class="card p-3"><h6>' . h($label) . '</h6>';
            if (can('payroll')) {
                echo '<form method="post" class="row g-2" action="' . h(url('staff', 'deduction')) . '">' . csrf_field() . '<input type="hidden" name="staff_id" value="' . h($s['id']) . '"><input type="hidden" name="kind" value="' . h($k) . '">';
                echo f_input('monthly_amount', 'Monthly deduction', $d[$k]['monthly_amount'] ?? '0', 'text', '', 'col-6') . f_input('balance', 'Balance', $d[$k]['balance'] ?? '0', 'text', '', 'col-6') . f_input('note', 'Note', $d[$k]['note'] ?? '', 'text', '', 'col-12') . '<div class="col-12"><button class="btn btn-primary btn-sm">Save</button></div></form>';
            } else echo '<div>Monthly ' . fmt($d[$k]['monthly_amount'] ?? 0) . ' / balance ' . fmt($d[$k]['balance'] ?? 0) . '</div>';
            echo '</div></div>';
        }
        echo '</div><p class="mt-3"><a href="' . h(url('staff')) . '">&larr; Back to staff</a></p>';
        page_end();
        break;

    case 'schedule':
        // Workbook layout: Salaries1 (gross schedule) and Salaries (taxed schedule) from a payroll run.
        $runs = opts("SELECT id, 'Payroll ' || period_year || '-' || lpad(period_month::text,2,'0') || ' (' || status || ')' FROM payroll_runs WHERE status <> 'reversed' ORDER BY period_year DESC, period_month DESC");
        $rid = uuid_ok(get('run')) ? get('run') : (array_key_first($runs) ?? null);
        page_start('Salary schedules'); staff_nav('schedule');
        echo '<form class="row g-2 mb-3" method="get"><input type="hidden" name="r" value="staff"><input type="hidden" name="a" value="schedule">' . f_select('run', 'Payroll run', $runs, $rid, 'data-autosubmit', 'col-md-4', false) . '<div class="col-md-3 d-flex align-items-end"><button type="button" class="btn btn-outline-secondary" data-print>Print</button></div></form>';
        if (!$rid) echo '<div class="alert alert-info">No payroll run yet. Schedules are produced from prepared payroll.</div>';
        else foreach (['teaching' => 'Teaching staff', 'non_teaching' => 'Non-teaching staff'] as $cat => $title) {
            $L = rows('SELECT l.*, s.full_name FROM payroll_lines l JOIN staff s ON s.id = l.staff_id WHERE l.run_id = ? AND l.category = ? ORDER BY s.full_name', [$rid, $cat]);
            echo '<div class="card p-3 mb-3"><h6>' . h($title) . ' - gross and taxed salary schedule</h6><div class="table-responsive"><table class="table table-sm"><thead><tr><th>#</th><th>Names</th><th class="num">Salaries</th><th class="num">Allowances</th><th class="num">Overtime</th><th class="num">NSSF</th><th class="num">PAYE</th><th class="num">LST</th></tr></thead><tbody>';
            $t = array_fill(0, 6, 0); $i = 0;
            foreach ($L as $l) { $i++; $v = [$l['basic'], $l['allowances'], $l['overtime'], $l['nssf_employee'], $l['paye'], $l['lst']]; foreach ($v as $k => $x) $t[$k] += $x;
                echo '<tr><td>' . $i . '</td><td>' . h($l['full_name']) . '</td>' . implode('', array_map(fn($x) => '<td class="num">' . fmt($x) . '</td>', $v)) . '</tr>'; }
            echo '<tr class="fw-bold"><td></td><td>Total</td>' . implode('', array_map(fn($x) => '<td class="num">' . fmt($x) . '</td>', $t)) . '</tr></tbody></table></div></div>';
        }
        page_end();
        break;

    default: // index (teaching) / non (non-teaching)
        $cat = $a === 'non' ? 'non_teaching' : 'teaching';
        $data = rows('SELECT s.*, coalesce((SELECT balance FROM staff_deductions d WHERE d.staff_id = s.id AND kind = \'advance\'),0) AS adv FROM staff s WHERE s.category = ? ORDER BY s.is_active DESC, s.full_name', [$cat]);
        page_start($cat === 'teaching' ? 'Teaching staff' : 'Non-teaching staff'); staff_nav($cat === 'teaching' ? 'index' : 'non');
        if (can('payroll')) echo '<p><a class="btn btn-primary btn-sm" href="' . h(url('staff', 'add', ['category' => $cat])) . '">Add staff member</a></p>';
        echo '<div class="card p-3"><div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>No.</th><th>Name</th><th>NSSF no.</th><th class="num">Basic</th><th class="num">Allowances</th><th class="num">Overtime</th><th class="num">LST</th><th>Status</th><th></th></tr></thead><tbody>';
        foreach ($data as $s) echo '<tr><td>' . h($s['staff_no']) . '</td><td>' . h($s['full_name']) . '</td><td>' . h($s['nssf_no']) . '</td><td class="num">' . fmt($s['basic_salary']) . '</td><td class="num">' . fmt($s['allowances']) . '</td><td class="num">' . fmt($s['overtime']) . '</td><td class="num">' . fmt($s['lst_monthly']) . '</td><td>' . badge($s['is_active'] ? 'active' : 'closed') . '</td><td class="text-nowrap"><a class="btn btn-sm btn-outline-primary" href="' . h(url('payroll', 'history', ['staff_id' => $s['id']])) . '">History</a> <a class="btn btn-sm btn-outline-secondary" href="' . h(url('staff', 'deductions', ['id' => $s['id']])) . '">Savings / advances</a> ' . (can('payroll') ? '<a class="btn btn-sm btn-outline-secondary" href="' . h(url('staff', 'edit', ['id' => $s['id']])) . '">Edit</a>' : '') . '</td></tr>';
        echo '</tbody></table></div></div>';
        page_end();
}
