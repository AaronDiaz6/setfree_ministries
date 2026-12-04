<?php
// Income and Other Income worksheets: admissions, uniform, sweater, medical, P.7 registration, donors, well wishers, others.

switch ($a) {
    case 'add':
        require_perm('record');
        if (!is_post()) redirect(url('income'));
        $res = tx(function () {
            $cat = row('SELECT * FROM income_categories WHERE id = ? AND is_active', [post('category_id')]);
            if (!$cat) throw new UserError('Choose an income category.');
            $payer = post('payer');
            if ($payer === '') throw new UserError('Enter the payer or donor name.');
            $date = date_in('income_date'); $amount = amount_in('amount'); $method = method_in();
            $ref = post('reference');
            if ($method !== 'cash' && $ref === '') throw new UserError('A reference is required for bank and mobile money receipts.');
            $student = null; $class = null;
            if (post('admission_no') !== '') {
                $student = row('SELECT id, class_id, full_name FROM students WHERE admission_no = ?', [post('admission_no')]);
                if (!$student) throw new UserError('No student has that admission number.');
                $class = $student['class_id'];
            }
            $id = (string) val('INSERT INTO income_records (receipt_no, category_id, student_id, class_id, payer, income_date, amount, method, reference, notes, client_token, created_by)
                VALUES (next_doc_no(\'RCT\', CAST(? AS date)), ?,?,?,?,?,?,?,?,?,?,?) RETURNING id',
                [$date, $cat['id'], $student['id'] ?? null, $class, $payer, $date, $amount, $method, $ref ?: null, post('notes') ?: null, post('client_token'), user()['id']]);
            $je = post_journal($date, $cat['name'] . ' received from ' . $payer, $ref ?: null, 'income', $id, [
                ['acct' => METHOD_ACCOUNT[$method], 'dr' => $amount, 'memo' => $cat['name'], 'class' => $class],
                ['acct' => (string) val('SELECT code FROM accounts WHERE id = ?', [$cat['account_id']]), 'cr' => $amount, 'memo' => $payer, 'class' => $class],
            ]);
            q('UPDATE income_records SET journal_entry_id = ? WHERE id = ?', [$je, $id]);
            audit('income_recorded', 'income_record', $id, ['amount' => $amount, 'category' => $cat['name']]);
            return $id;
        });
        flash('Income recorded.');
        redirect(url('income', 'receipt', ['id' => $res]));

    case 'reverse':
        require_perm('approve');
        if (!is_post()) redirect(url('income'));
        tx(function () {
            $r = row('SELECT * FROM income_records WHERE id = ? FOR UPDATE', [post('id')]);
            if (!$r || $r['status'] !== 'posted') throw new UserError('Record cannot be reversed.');
            if (post('reason') === '') throw new UserError('Give a reason for the reversal.');
            reverse_journal($r['journal_entry_id'], post('reason'));
            q("UPDATE income_records SET status = 'reversed' WHERE id = ?", [$r['id']]);
            audit('income_reversed', 'income_record', $r['id'], ['reason' => post('reason')]);
        });
        flash('Receipt reversed. A reversing journal was posted.');
        redirect(url('income'));

    case 'receipt':
        $r = row('SELECT i.*, c.name AS category, s.full_name AS student, s.admission_no, cl.name AS class_name, u.name AS by_name
                  FROM income_records i JOIN income_categories c ON c.id = i.category_id LEFT JOIN students s ON s.id = i.student_id
                  LEFT JOIN classes cl ON cl.id = i.class_id LEFT JOIN users u ON u.id = i.created_by WHERE i.id = ?', [get('id')]);
        if (!$r) { http_response_code(404); exit('Not found'); }
        page_start('Receipt', true);
        doc_header('OFFICIAL RECEIPT', $r['receipt_no'], $r['income_date']);
        echo '<table class="table table-bordered"><tr><th width="30%">Received from</th><td>' . h($r['payer']) . '</td></tr>';
        if ($r['student']) echo '<tr><th>Student</th><td>' . h($r['student']) . ' (' . h($r['admission_no']) . ', ' . h($r['class_name']) . ')</td></tr>';
        echo '<tr><th>Being payment for</th><td>' . h($r['category']) . '</td></tr><tr><th>Amount (UGX)</th><td><strong>' . fmt($r['amount']) . '</strong></td></tr>';
        echo '<tr><th>Method / reference</th><td>' . h(METHODS[$r['method']]) . ' ' . h($r['reference']) . '</td></tr>';
        if ($r['notes']) echo '<tr><th>Notes</th><td>' . h($r['notes']) . '</td></tr>';
        echo '<tr><th>Status</th><td>' . h(strtoupper($r['status'])) . '</td></tr></table>';
        echo '<div class="sig"><div>Received by: ' . h($r['by_name']) . '</div><div>Payer signature</div></div>';
        page_end(true);
        break;

    default: // index
        $group = in_array(get('group'), ['school', 'donation', 'other'], true) ? get('group') : '';
        [$fy, $from, $to] = report_range();
        $where = 'i.income_date BETWEEN ? AND ?'; $p = [$from, $to];
        if ($group) { $where .= ' AND c.grp = ?'; $p[] = $group; }
        if (uuid_ok(get('category_id'))) { $where .= ' AND i.category_id = ?'; $p[] = get('category_id'); }
        if (get('s') !== '') { $where .= ' AND (i.payer ILIKE ? OR i.receipt_no ILIKE ? OR i.reference ILIKE ?)'; $like = '%' . get('s') . '%'; array_push($p, $like, $like, $like); }
        [$data, $total, $page, $per] = paged("SELECT i.*, c.name AS category FROM income_records i JOIN income_categories c ON c.id = i.category_id
                                              WHERE $where ORDER BY i.income_date DESC, i.created_at DESC", $p);
        $sum = (string) val("SELECT coalesce(sum(i.amount),0) FROM income_records i JOIN income_categories c ON c.id = i.category_id WHERE $where AND i.status = 'posted'", $p);
        $cats = opts('SELECT id, name FROM income_categories WHERE is_active' . ($group ? " AND grp = '$group'" : '') . ' ORDER BY code');

        page_start($group === 'school' ? 'Other Income' : 'Income');
        echo '<form class="row g-2 align-items-end mb-3" method="get"><input type="hidden" name="r" value="income">' . ($group ? '<input type="hidden" name="group" value="' . h($group) . '">' : '');
        echo f_input('s', 'Search payer / receipt / reference', get('s'), 'text', '', 'col-md-3') . f_select('category_id', 'Category', $cats, get('category_id'), '', 'col-md-2');
        echo f_input('from', 'From', $from, 'date', '', 'col-md-2') . f_input('to', 'To', $to, 'date', '', 'col-md-2');
        echo '<div class="col-md-3"><button class="btn btn-primary">Filter</button> <button type="button" class="btn btn-outline-secondary" data-print>Print report</button></div></form>';

        if (can('record')) {
            echo '<div class="card p-3 mb-3 no-print"><h6>Record income</h6><form method="post" action="' . h(url('income', 'add')) . '" class="row g-2">' . csrf_field();
            echo '<input type="hidden" name="client_token" value="' . client_token() . '">';
            echo f_select('category_id', 'Category', opts('SELECT id, name FROM income_categories WHERE is_active ORDER BY code'), '', 'required', 'col-md-3');
            echo f_input('payer', 'Payer / donor', '', 'text', 'required maxlength="150"', 'col-md-3') . f_input('admission_no', 'Admission no. (if from a student)', '', 'text', '', 'col-md-3');
            echo f_input('income_date', 'Date', date('Y-m-d'), 'date', 'required', 'col-md-3') . f_input('amount', 'Amount (UGX)', '', 'text', 'required inputmode="decimal"', 'col-md-3');
            echo f_select('method', 'Method', METHODS, 'cash', 'required', 'col-md-3', false) . f_input('reference', 'Reference (required for bank/mobile)', '', 'text', 'maxlength="100"', 'col-md-3');
            echo f_input('notes', 'Notes', '', 'text', '', 'col-md-3') . '<div class="col-12"><button class="btn btn-primary">Save and issue receipt</button></div></form></div>';
        }
        echo '<div class="card p-3"><div class="d-flex justify-content-between"><h6>Records</h6><strong>Total posted: UGX ' . fmt($sum) . '</strong></div><div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Receipt</th><th>Date</th><th>Category</th><th>Payer</th><th>Method</th><th class="num">Amount</th><th>Status</th><th class="no-print"></th></tr></thead><tbody>';
        foreach ($data as $d) {
            echo '<tr><td>' . h($d['receipt_no']) . '</td><td>' . h($d['income_date']) . '</td><td>' . h($d['category']) . '</td><td>' . h($d['payer']) . '</td><td>' . h(METHODS[$d['method']]) . '</td><td class="num">' . fmt($d['amount']) . '</td><td>' . badge($d['status']) . '</td><td class="no-print text-nowrap"><a class="btn btn-sm btn-outline-primary" href="' . h(url('income', 'receipt', ['id' => $d['id']])) . '">Receipt</a> ';
            if ($d['status'] === 'posted' && can('approve')) {
                echo '<form method="post" class="d-inline" action="' . h(url('income', 'reverse')) . '" data-confirm="Reverse this receipt?">' . csrf_field() . '<input type="hidden" name="id" value="' . h($d['id']) . '"><input type="hidden" name="reason" value="">';
                echo '<button class="btn btn-sm btn-outline-danger" data-ask-reason>Reverse</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>' . pager($total, $page, $per) . '</div>';
        page_end();
}
