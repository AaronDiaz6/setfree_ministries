<?php
// School Fees Payment worksheet -> students, fee structures, invoices, instalments, receipts, statements, balances.

function fees_nav(string $active): void
{
    $tabs = ['index' => 'Students', 'structures' => 'Fee structures', 'invoices' => 'Invoices', 'payments' => 'Payments', 'outstanding' => 'Outstanding by class'];
    echo '<ul class="nav nav-pills mb-3 no-print">';
    foreach ($tabs as $k => $v) echo '<li class="nav-item"><a class="nav-link py-1' . ($k === $active ? ' active' : '') . '" href="' . h(url('fees', $k)) . '">' . h($v) . '</a></li>';
    echo '</ul>';
}
function invoice_post(string $studentId, string $classId, string $fyId, string $term, string $amount, string $desc): string
{
    $fy = row('SELECT * FROM financial_years WHERE id = ?', [$fyId]);
    if (!$fy) throw new UserError('Choose a financial year.');
    $date = max(date('Y-m-d'), $fy['start_date']); if ($date > $fy['end_date']) $date = $fy['end_date'];
    $id = (string) val('INSERT INTO fee_invoices (invoice_no, student_id, class_id, fy_id, term, description, amount, created_by)
                        VALUES (next_doc_no(\'INV\', CAST(? AS date)), ?,?,?,?,?,?,?) RETURNING id', [$date, $studentId, $classId, $fyId, $term, $desc, $amount, user()['id']]);
    $je = post_journal($date, "School fees invoice $term", null, 'fee_invoice', $id, [
        ['acct' => '1100', 'dr' => $amount, 'class' => $classId, 'memo' => 'Fees receivable'],
        ['acct' => '4010', 'cr' => $amount, 'class' => $classId, 'memo' => 'School fees ' . $term],
    ]);
    q('UPDATE fee_invoices SET journal_entry_id = ? WHERE id = ?', [$je, $id]);
    return $id;
}

switch ($a) {
    case 'student_add':
    case 'student_edit':
        require_perm('record');
        if (is_post()) {
            tx(function () use ($a) {
                $name = post('full_name');
                if ($name === '') throw new UserError('Student name is required.');
                if (!uuid_ok(post('class_id'))) throw new UserError('Choose a class.');
                $adm = post('admission_no') ?: (string) val("SELECT next_doc_no('ADM')");
                $admitted = post('admitted_on') ?: null;
                if ($a === 'student_add') {
                    $id = (string) val('INSERT INTO students (admission_no, full_name, class_id, guardian_name, guardian_phone, admitted_on, created_by) VALUES (?,?,?,?,?,?,?) RETURNING id',
                        [$adm, $name, post('class_id'), post('guardian_name') ?: null, post('guardian_phone') ?: null, $admitted, user()['id']]);
                    audit('student_added', 'student', $id, ['admission_no' => $adm]);
                } else {
                    $id = post('id');
                    q('UPDATE students SET admission_no = ?, full_name = ?, class_id = ?, guardian_name = ?, guardian_phone = ?, admitted_on = ?, status = ? WHERE id = ?',
                        [$adm, $name, post('class_id'), post('guardian_name') ?: null, post('guardian_phone') ?: null, $admitted, post('status', 'active'), $id]);
                    audit('student_updated', 'student', $id);
                }
            });
            flash('Student saved.');
            redirect(url('fees'));
        }
        $s = $a === 'student_edit' ? row('SELECT * FROM students WHERE id = ?', [get('id')]) : null;
        page_start($s ? 'Edit student' : 'Register student');
        echo '<div class="card p-3"><form method="post" class="row g-2" action="' . h(url('fees', $a)) . '">' . csrf_field() . ($s ? '<input type="hidden" name="id" value="' . h($s['id']) . '">' : '');
        echo f_input('full_name', 'Full name', $s['full_name'] ?? '', 'text', 'required') . f_input('admission_no', 'Admission no. (blank = auto)', $s['admission_no'] ?? '') . f_select('class_id', 'Class', opts('SELECT id, name FROM classes ORDER BY sort_order'), $s['class_id'] ?? '', 'required');
        echo f_input('guardian_name', 'Guardian name', $s['guardian_name'] ?? '') . f_input('guardian_phone', 'Guardian phone', $s['guardian_phone'] ?? '') . f_input('admitted_on', 'Date admitted', $s['admitted_on'] ?? date('Y-m-d'), 'date');
        if ($s) echo f_select('status', 'Status', ['active' => 'Active', 'left' => 'Left', 'graduated' => 'Graduated'], $s['status'], '', 'col-md-4', false);
        echo '<div class="col-12"><button class="btn btn-primary">Save</button> <a class="btn btn-outline-secondary" href="' . h(url('fees')) . '">Cancel</a></div></form></div>';
        page_end();
        break;

    case 'structures':
        if (is_post()) {
            require_perm('approve');
            tx(function () {
                if (!uuid_ok(post('fy_id')) || !uuid_ok(post('class_id')) || !in_array(post('term'), TERMS, true)) throw new UserError('Choose year, class and term.');
                q('INSERT INTO fee_structures (fy_id, class_id, term, amount) VALUES (?,?,?,?)
                   ON CONFLICT (fy_id, class_id, term) DO UPDATE SET amount = EXCLUDED.amount', [post('fy_id'), post('class_id'), post('term'), amount_in('amount', false)]);
                audit('fee_structure_set', 'fee_structure', null, ['class' => post('class_id'), 'term' => post('term'), 'amount' => post('amount')]);
            });
            flash('Fee structure saved.');
            redirect(url('fees', 'structures', ['fy' => post('fy_id')]));
        }
        $fy = current_fy();
        page_start('Fee structures'); fees_nav('structures');
        echo '<form class="row g-2 mb-3" method="get"><input type="hidden" name="r" value="fees"><input type="hidden" name="a" value="structures">' . f_select('fy', 'Financial year', opts('SELECT id, name FROM financial_years ORDER BY start_date DESC'), $fy['id'] ?? '', 'data-autosubmit', 'col-md-3', false) . '</form>';
        if (can('approve') && $fy) {
            echo '<div class="card p-3 mb-3"><form method="post" class="row g-2" action="' . h(url('fees', 'structures')) . '">' . csrf_field() . '<input type="hidden" name="fy_id" value="' . h($fy['id']) . '">';
            echo f_select('class_id', 'Class', opts('SELECT id, name FROM classes ORDER BY sort_order'), '', 'required', 'col-md-3') . f_select('term', 'Term', array_combine(TERMS, TERMS), '', 'required', 'col-md-3') . f_input('amount', 'Amount (UGX)', '', 'text', 'required', 'col-md-3') . '<div class="col-md-3 d-flex align-items-end"><button class="btn btn-primary">Save</button></div></form></div>';
        }
        echo '<div class="card p-3"><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Class</th>';
        foreach (TERMS as $t) echo '<th class="num">' . h($t) . '</th>';
        echo '</tr></thead><tbody>';
        $fs = [];
        foreach (rows('SELECT class_id, term, amount FROM fee_structures WHERE fy_id = ?', [$fy['id'] ?? '00000000-0000-0000-0000-000000000000']) as $x) $fs[$x['class_id']][$x['term']] = $x['amount'];
        foreach (rows('SELECT id, name FROM classes ORDER BY sort_order') as $c) {
            echo '<tr><td>' . h($c['name']) . '</td>';
            foreach (TERMS as $t) echo '<td class="num">' . (isset($fs[$c['id']][$t]) ? fmt($fs[$c['id']][$t]) : '-') . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div></div>';
        page_end();
        break;

    case 'invoices':
        if (is_post()) {
            require_perm('record');
            $n = tx(function () {
                $term = post('term'); $fyId = post('fy_id');
                if (!in_array($term, TERMS, true) || !uuid_ok($fyId)) throw new UserError('Choose financial year and term.');
                $count = 0;
                if (post('mode') === 'student') {
                    $s = row('SELECT * FROM students WHERE admission_no = ? AND status = \'active\'', [post('admission_no')]);
                    if (!$s) throw new UserError('No active student with that admission number.');
                    $targets = [$s];
                } else {
                    if (!uuid_ok(post('class_id'))) throw new UserError('Choose a class.');
                    $targets = rows("SELECT * FROM students WHERE class_id = ? AND status = 'active' ORDER BY full_name", [post('class_id')]);
                    if (!$targets) throw new UserError('That class has no active students.');
                }
                foreach ($targets as $s) {
                    if (val("SELECT 1 FROM fee_invoices WHERE student_id = ? AND fy_id = ? AND term = ? AND status = 'open'", [$s['id'], $fyId, $term])) {
                        if (post('mode') === 'student') throw new UserError('That student already has an invoice for this term.');
                        continue;
                    }
                    $amt = post('amount') !== '' ? amount_in('amount') : val('SELECT amount FROM fee_structures WHERE fy_id = ? AND class_id = ? AND term = ?', [$fyId, $s['class_id'], $term]);
                    if (!$amt || (float)$amt <= 0) throw new UserError('No fee structure amount for ' . $term . ' for the class of ' . $s['full_name'] . '. Set it under Fee structures or enter an amount.');
                    invoice_post($s['id'], $s['class_id'], $fyId, $term, (string)$amt, post('description'));
                    $count++;
                }
                audit('invoices_generated', 'fee_invoice', null, ['count' => $count, 'term' => $term]);
                return $count;
            });
            flash("$n invoice(s) created.");
            redirect(url('fees', 'invoices'));
        }
        [$fy] = report_range();
        $where = '1=1'; $p = [];
        if (get('s') !== '') { $where .= ' AND (s.full_name ILIKE ? OR s.admission_no ILIKE ? OR i.invoice_no ILIKE ?)'; $l = '%' . get('s') . '%'; array_push($p, $l, $l, $l); }
        if (uuid_ok(get('class_id'))) { $where .= ' AND i.class_id = ?'; $p[] = get('class_id'); }
        [$data, $total, $page, $per] = paged("SELECT i.*, s.full_name, s.admission_no, c.name AS class_name, coalesce(b.paid,0) AS paid FROM fee_invoices i JOIN students s ON s.id = i.student_id JOIN classes c ON c.id = i.class_id
              LEFT JOIN v_invoice_balances b ON b.id = i.id WHERE $where ORDER BY i.created_at DESC", $p);
        page_start('Fee invoices'); fees_nav('invoices');
        echo '<form class="row g-2 mb-3" method="get"><input type="hidden" name="r" value="fees"><input type="hidden" name="a" value="invoices">' . f_input('s', 'Search', get('s'), 'text', '', 'col-md-3') . f_select('class_id', 'Class', opts('SELECT id, name FROM classes ORDER BY sort_order'), get('class_id'), '', 'col-md-3') . '<div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary">Filter</button></div></form>';
        if (can('record')) {
            echo '<div class="card p-3 mb-3 no-print"><h6>Create invoices</h6><form method="post" class="row g-2" action="' . h(url('fees', 'invoices')) . '">' . csrf_field();
            echo f_select('mode', 'For', ['class' => 'Whole class', 'student' => 'One student'], 'class', '', 'col-md-2', false) . f_select('class_id', 'Class (whole class)', opts('SELECT id, name FROM classes ORDER BY sort_order'), '', '', 'col-md-2') . f_input('admission_no', 'Admission no. (one student)', '', 'text', '', 'col-md-2');
            echo f_select('fy_id', 'Financial year', opts('SELECT id, name FROM financial_years ORDER BY start_date DESC'), $fy['id'] ?? '', 'required', 'col-md-2', false) . f_select('term', 'Term', array_combine(TERMS, TERMS), '', 'required', 'col-md-2') . f_input('amount', 'Amount (blank = fee structure)', '', 'text', '', 'col-md-2');
            echo f_input('description', 'Description', '', 'text', '', 'col-md-6') . '<div class="col-md-6 d-flex align-items-end"><button class="btn btn-primary">Create invoices</button></div></form></div>';
        }
        echo '<div class="card p-3"><div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Invoice</th><th>Student</th><th>Class</th><th>Term</th><th class="num">Amount</th><th class="num">Paid</th><th class="num">Balance</th><th>Status</th><th></th></tr></thead><tbody>';
        foreach ($data as $d) {
            $bal = $d['status'] === 'open' ? (float)$d['amount'] - (float)$d['paid'] : 0;
            echo '<tr><td>' . h($d['invoice_no']) . '</td><td>' . h($d['full_name']) . ' <span class="text-muted small">' . h($d['admission_no']) . '</span></td><td>' . h($d['class_name']) . '</td><td>' . h($d['term']) . '</td><td class="num">' . fmt($d['amount']) . '</td><td class="num">' . fmt($d['paid']) . '</td><td class="num">' . fmt($bal) . '</td><td>' . badge($d['status']) . '</td><td class="text-nowrap"><a class="btn btn-sm btn-outline-primary" href="' . h(url('fees', 'statement', ['id' => $d['student_id']])) . '">Statement</a> ';
            if ($d['status'] === 'open' && can('approve') && (float)$d['paid'] == 0.0) {
                echo '<form method="post" class="d-inline" action="' . h(url('fees', 'invoice_reverse')) . '" data-confirm="Cancel this invoice?">' . csrf_field() . '<input type="hidden" name="id" value="' . h($d['id']) . '"><input type="hidden" name="reason" value=""><button class="btn btn-sm btn-outline-danger" data-ask-reason>Cancel</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>' . pager($total, $page, $per) . '</div>';
        page_end();
        break;

    case 'invoice_reverse':
        require_perm('approve');
        tx(function () {
            $i = row('SELECT * FROM fee_invoices WHERE id = ? FOR UPDATE', [post('id')]);
            if (!$i || $i['status'] !== 'open') throw new UserError('Invoice cannot be cancelled.');
            if (val("SELECT 1 FROM fee_payments WHERE invoice_id = ? AND status = 'posted'", [$i['id']])) throw new UserError('Reverse the payments on this invoice first.');
            if (post('reason') === '') throw new UserError('Give a reason.');
            reverse_journal($i['journal_entry_id'], post('reason'));
            q("UPDATE fee_invoices SET status = 'reversed' WHERE id = ?", [$i['id']]);
            audit('invoice_reversed', 'fee_invoice', $i['id'], ['reason' => post('reason')]);
        });
        flash('Invoice cancelled and reversed.');
        redirect(url('fees', 'invoices'));

    case 'pay':
        require_perm('record');
        $rid = tx(function () {
            $inv = row('SELECT * FROM fee_invoices WHERE id = ? AND status = \'open\' FOR UPDATE', [post('invoice_id')]);
            if (!$inv) throw new UserError('Invoice not found or cancelled.');
            $amount = amount_in('amount'); $date = date_in('paid_on'); $method = method_in(); $ref = post('reference');
            if ($method !== 'cash' && $ref === '') throw new UserError('A reference is required for bank and mobile money payments.');
            $paid = (string) val("SELECT coalesce(sum(amount),0) FROM fee_payments WHERE invoice_id = ? AND status = 'posted'", [$inv['id']]);
            $bal = to_cents($inv['amount']) - to_cents($paid);
            if (to_cents($amount) > $bal) throw new UserError('Payment exceeds the outstanding balance of ' . fmt($bal / 100) . '.');
            $n = (int) val("SELECT count(*) FROM fee_payments WHERE invoice_id = ? AND status = 'posted'", [$inv['id']]);
            $inst = post('instalment_no') !== '' ? (int) post('instalment_no') : $n + 1;
            if ($inst < 1 || $inst > 12) throw new UserError('Instalment number must be between 1 and 12.');
            $id = (string) val('INSERT INTO fee_payments (receipt_no, invoice_id, student_id, instalment_no, paid_on, amount, method, reference, client_token, created_by)
                VALUES (next_doc_no(\'FRC\', CAST(? AS date)), ?,?,?,?,?,?,?,?,?) RETURNING id',
                [$date, $inv['id'], $inv['student_id'], $inst, $date, $amount, $method, $ref ?: null, post('client_token') ?: null, user()['id']]);
            $je = post_journal($date, 'School fees payment (' . $inv['term'] . ')', $ref ?: null, 'fee_payment', $id, [
                ['acct' => METHOD_ACCOUNT[$method], 'dr' => $amount, 'class' => $inv['class_id'], 'memo' => 'Fees received'],
                ['acct' => '1100', 'cr' => $amount, 'class' => $inv['class_id'], 'memo' => 'Fees receivable'],
            ]);
            q('UPDATE fee_payments SET journal_entry_id = ? WHERE id = ?', [$je, $id]);
            audit('fee_payment_recorded', 'fee_payment', $id, ['amount' => $amount]);
            return $id;
        });
        flash('Payment recorded.');
        redirect(url('fees', 'receipt', ['id' => $rid]));

    case 'payment_reverse':
        require_perm('approve');
        tx(function () {
            $p = row('SELECT * FROM fee_payments WHERE id = ? FOR UPDATE', [post('id')]);
            if (!$p || $p['status'] !== 'posted') throw new UserError('Payment cannot be reversed.');
            if (post('reason') === '') throw new UserError('Give a reason.');
            reverse_journal($p['journal_entry_id'], post('reason'));
            q("UPDATE fee_payments SET status = 'reversed' WHERE id = ?", [$p['id']]);
            audit('fee_payment_reversed', 'fee_payment', $p['id'], ['reason' => post('reason')]);
        });
        flash('Payment reversed.');
        redirect(url('fees', 'payments'));

    case 'receipt':
        $r = row('SELECT p.*, s.full_name, s.admission_no, c.name AS class_name, i.invoice_no, i.term, i.amount AS inv_amount, u.name AS by_name
                  FROM fee_payments p JOIN students s ON s.id = p.student_id JOIN fee_invoices i ON i.id = p.invoice_id JOIN classes c ON c.id = i.class_id LEFT JOIN users u ON u.id = p.created_by WHERE p.id = ?', [get('id')]);
        if (!$r) { http_response_code(404); exit('Not found'); }
        $paidTo = (string) val("SELECT coalesce(sum(amount),0) FROM fee_payments WHERE invoice_id = ? AND status = 'posted' AND created_at <= ?", [$r['invoice_id'], $r['created_at']]);
        page_start('Fee receipt', true); doc_header('SCHOOL FEES RECEIPT', $r['receipt_no'], $r['paid_on']);
        echo '<table class="table table-bordered"><tr><th width="30%">Student</th><td>' . h($r['full_name']) . ' (' . h($r['admission_no']) . ')</td></tr><tr><th>Class</th><td>' . h($r['class_name']) . '</td></tr>';
        echo '<tr><th>Invoice / term</th><td>' . h($r['invoice_no']) . ' - ' . h($r['term']) . '</td></tr><tr><th>Instalment no.</th><td>' . (int)$r['instalment_no'] . '</td></tr>';
        echo '<tr><th>Amount paid (UGX)</th><td><strong>' . fmt($r['amount']) . '</strong></td></tr><tr><th>Method / reference</th><td>' . h(METHODS[$r['method']]) . ' ' . h($r['reference']) . '</td></tr>';
        echo '<tr><th>Invoice total</th><td>' . fmt($r['inv_amount']) . '</td></tr><tr><th>Balance after this payment</th><td>' . fmt((float)$r['inv_amount'] - (float)$paidTo) . '</td></tr><tr><th>Status</th><td>' . h(strtoupper($r['status'])) . '</td></tr></table>';
        echo '<div class="sig"><div>Received by: ' . h($r['by_name']) . '</div><div>Parent / guardian</div></div>';
        page_end(true);
        break;

    case 'statement':
        $s = row('SELECT s.*, c.name AS class_name FROM students s JOIN classes c ON c.id = s.class_id WHERE s.id = ?', [get('id')]);
        if (!$s) { http_response_code(404); exit('Not found'); }
        $inv = rows('SELECT i.*, f.name AS fy_name FROM fee_invoices i JOIN financial_years f ON f.id = i.fy_id WHERE i.student_id = ? ORDER BY i.created_at', [$s['id']]);
        $pay = rows('SELECT p.*, i.term, i.invoice_no FROM fee_payments p JOIN fee_invoices i ON i.id = p.invoice_id WHERE p.student_id = ? ORDER BY p.paid_on, p.created_at', [$s['id']]);
        page_start('Fee statement', true); doc_header('STUDENT FEE STATEMENT', '', date('Y-m-d'));
        echo '<p><strong>' . h($s['full_name']) . '</strong> &middot; ' . h($s['admission_no']) . ' &middot; ' . h($s['class_name']) . '</p>';
        echo '<h6>Invoices</h6><table class="table table-sm table-bordered"><tr><th>Invoice</th><th>Year</th><th>Term</th><th class="num">Amount</th><th>Status</th></tr>';
        $totI = 0; foreach ($inv as $i) { if ($i['status'] === 'open') $totI += (float)$i['amount']; echo '<tr><td>' . h($i['invoice_no']) . '</td><td>' . h($i['fy_name']) . '</td><td>' . h($i['term']) . '</td><td class="num">' . fmt($i['amount']) . '</td><td>' . h($i['status']) . '</td></tr>'; }
        echo '</table><h6>Payments</h6><table class="table table-sm table-bordered"><tr><th>Receipt</th><th>Date</th><th>Term</th><th>Inst.</th><th>Method</th><th class="num">Amount</th><th>Status</th></tr>';
        $totP = 0; foreach ($pay as $p) { if ($p['status'] === 'posted') $totP += (float)$p['amount']; echo '<tr><td>' . h($p['receipt_no']) . '</td><td>' . h($p['paid_on']) . '</td><td>' . h($p['term']) . '</td><td>' . (int)$p['instalment_no'] . '</td><td>' . h(METHODS[$p['method']]) . '</td><td class="num">' . fmt($p['amount']) . '</td><td>' . h($p['status']) . '</td></tr>'; }
        echo '</table><p class="fs-5">Total invoiced: <strong>' . fmt($totI) . '</strong> &middot; Paid: <strong>' . fmt($totP) . '</strong> &middot; Balance: <strong>' . fmt($totI - $totP) . '</strong></p>';
        if (can('record')) {
            echo '<div class="no-print card p-3"><h6>Record payment</h6>';
            $open = rows('SELECT * FROM v_invoice_balances WHERE student_id = ? AND balance > 0 ORDER BY created_at', [$s['id']]);
            if (!$open) echo '<div class="text-muted">No invoice with an outstanding balance.</div>';
            foreach ($open as $o) {
                echo '<form method="post" class="row g-2 mb-2 border-bottom pb-2" action="' . h(url('fees', 'pay')) . '">' . csrf_field() . '<input type="hidden" name="invoice_id" value="' . h($o['id']) . '"><input type="hidden" name="client_token" value="' . client_token() . '">';
                echo '<div class="col-12 small"><strong>' . h($o['invoice_no']) . '</strong> ' . h($o['term']) . ' - balance ' . fmt($o['balance']) . '</div>';
                echo f_input('amount', 'Amount', '', 'text', 'required', 'col-6 col-md-2') . f_input('paid_on', 'Date', date('Y-m-d'), 'date', 'required', 'col-6 col-md-2') . f_select('method', 'Method', METHODS, 'cash', 'required', 'col-6 col-md-2', false);
                echo f_input('reference', 'Reference', '', 'text', '', 'col-6 col-md-2') . f_input('instalment_no', 'Instalment (1-12, blank=next)', '', 'number', 'min="1" max="12"', 'col-6 col-md-2') . '<div class="col-6 col-md-2 d-flex align-items-end"><button class="btn btn-primary w-100">Pay</button></div></form>';
            }
            echo '</div>';
        }
        page_end(true);
        break;

    case 'payments':
        $where = '1=1'; $p = [];
        if (get('s') !== '') { $where .= ' AND (s.full_name ILIKE ? OR s.admission_no ILIKE ? OR p.receipt_no ILIKE ? OR p.reference ILIKE ?)'; $l = '%' . get('s') . '%'; array_push($p, $l, $l, $l, $l); }
        [$data, $total, $page, $per] = paged("SELECT p.*, s.full_name, s.admission_no, i.term FROM fee_payments p JOIN students s ON s.id = p.student_id JOIN fee_invoices i ON i.id = p.invoice_id WHERE $where ORDER BY p.paid_on DESC, p.created_at DESC", $p);
        page_start('Fee payments'); fees_nav('payments');
        echo '<form class="row g-2 mb-3" method="get"><input type="hidden" name="r" value="fees"><input type="hidden" name="a" value="payments">' . f_input('s', 'Search student / receipt / reference', get('s'), 'text', '', 'col-md-4') . '<div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary">Search</button></div></form>';
        echo '<div class="card p-3"><div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Receipt</th><th>Date</th><th>Student</th><th>Term</th><th>Inst.</th><th>Method</th><th class="num">Amount</th><th>Status</th><th></th></tr></thead><tbody>';
        foreach ($data as $d) {
            echo '<tr><td>' . h($d['receipt_no']) . '</td><td>' . h($d['paid_on']) . '</td><td>' . h($d['full_name']) . ' <span class="text-muted small">' . h($d['admission_no']) . '</span></td><td>' . h($d['term']) . '</td><td>' . (int)$d['instalment_no'] . '</td><td>' . h(METHODS[$d['method']]) . '</td><td class="num">' . fmt($d['amount']) . '</td><td>' . badge($d['status']) . '</td><td class="text-nowrap"><a class="btn btn-sm btn-outline-primary" href="' . h(url('fees', 'receipt', ['id' => $d['id']])) . '">Receipt</a> ';
            if ($d['status'] === 'posted' && can('approve')) echo '<form method="post" class="d-inline" action="' . h(url('fees', 'payment_reverse')) . '" data-confirm="Reverse this payment?">' . csrf_field() . '<input type="hidden" name="id" value="' . h($d['id']) . '"><input type="hidden" name="reason" value=""><button class="btn btn-sm btn-outline-danger" data-ask-reason>Reverse</button></form>';
            echo '</td></tr>';
        }
        echo '</tbody></table></div>' . pager($total, $page, $per) . '</div>';
        page_end();
        break;

    case 'outstanding':
        $cls = uuid_ok(get('class_id')) ? get('class_id') : null;
        $data = rows('SELECT c.name AS class_name, s.full_name, s.admission_no, b.term, b.amount, b.paid, b.balance FROM v_invoice_balances b
                      JOIN students s ON s.id = b.student_id JOIN classes c ON c.id = b.class_id WHERE b.balance > 0' . ($cls ? ' AND b.class_id = ?' : '') . ' ORDER BY c.sort_order, s.full_name', $cls ? [$cls] : []);
        $sumC = rows('SELECT c.name, sum(b.amount) AS inv, sum(b.paid) AS paid, sum(b.balance) AS bal FROM v_invoice_balances b JOIN classes c ON c.id = b.class_id GROUP BY c.name, c.sort_order ORDER BY c.sort_order');
        page_start('Outstanding fees'); fees_nav('outstanding');
        echo '<form class="row g-2 mb-3" method="get"><input type="hidden" name="r" value="fees"><input type="hidden" name="a" value="outstanding">' . f_select('class_id', 'Class', opts('SELECT id, name FROM classes ORDER BY sort_order'), get('class_id'), 'data-autosubmit', 'col-md-3') . '<div class="col-md-3 d-flex align-items-end"><button type="button" class="btn btn-outline-secondary" data-print>Print</button></div></form>';
        echo '<div class="row g-3"><div class="col-lg-5"><div class="card p-3"><h6>Summary by class</h6><table class="table table-sm"><thead><tr><th>Class</th><th class="num">Invoiced</th><th class="num">Paid</th><th class="num">Balance</th></tr></thead><tbody>';
        $t = [0, 0, 0]; foreach ($sumC as $c) { $t[0] += $c['inv']; $t[1] += $c['paid']; $t[2] += $c['bal']; echo '<tr><td>' . h($c['name']) . '</td><td class="num">' . fmt($c['inv']) . '</td><td class="num">' . fmt($c['paid']) . '</td><td class="num">' . fmt($c['bal']) . '</td></tr>'; }
        echo '<tr class="fw-bold"><td>Total</td><td class="num">' . fmt($t[0]) . '</td><td class="num">' . fmt($t[1]) . '</td><td class="num">' . fmt($t[2]) . '</td></tr></tbody></table></div></div>';
        echo '<div class="col-lg-7"><div class="card p-3"><h6>Students with balances</h6><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Class</th><th>Student</th><th>Term</th><th class="num">Balance</th></tr></thead><tbody>';
        foreach ($data as $d) echo '<tr><td>' . h($d['class_name']) . '</td><td>' . h($d['full_name']) . ' <span class="text-muted small">' . h($d['admission_no']) . '</span></td><td>' . h($d['term']) . '</td><td class="num">' . fmt($d['balance']) . '</td></tr>';
        echo '</tbody></table></div></div></div></div>';
        page_end();
        break;

    default: // students
        $where = '1=1'; $p = [];
        if (get('s') !== '') { $where .= ' AND (s.full_name ILIKE ? OR s.admission_no ILIKE ? OR s.guardian_name ILIKE ?)'; $l = '%' . get('s') . '%'; array_push($p, $l, $l, $l); }
        if (uuid_ok(get('class_id'))) { $where .= ' AND s.class_id = ?'; $p[] = get('class_id'); }
        if (get('status', 'active') !== 'all') { $where .= ' AND s.status = ?'; $p[] = get('status', 'active'); }
        [$data, $total, $page, $per] = paged("SELECT s.*, c.name AS class_name, coalesce((SELECT sum(balance) FROM v_invoice_balances b WHERE b.student_id = s.id),0) AS bal
                                              FROM students s JOIN classes c ON c.id = s.class_id WHERE $where ORDER BY c.sort_order, s.full_name", $p);
        page_start('School Fees'); fees_nav('index');
        echo '<form class="row g-2 mb-3" method="get"><input type="hidden" name="r" value="fees">' . f_input('s', 'Search name / admission no. / guardian', get('s'), 'text', '', 'col-md-4') . f_select('class_id', 'Class', opts('SELECT id, name FROM classes ORDER BY sort_order'), get('class_id'), '', 'col-md-2');
        echo f_select('status', 'Status', ['active' => 'Active', 'left' => 'Left', 'graduated' => 'Graduated', 'all' => 'All'], get('status', 'active'), '', 'col-md-2', false) . '<div class="col-md-4 d-flex align-items-end gap-2"><button class="btn btn-primary">Search</button>' . (can('record') ? '<a class="btn btn-outline-primary" href="' . h(url('fees', 'student_add')) . '">Register student</a>' : '') . '</div></form>';
        echo '<div class="card p-3"><div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Adm. no.</th><th>Name</th><th>Class</th><th>Guardian</th><th class="num">Fee balance</th><th>Status</th><th></th></tr></thead><tbody>';
        foreach ($data as $d) echo '<tr><td>' . h($d['admission_no']) . '</td><td>' . h($d['full_name']) . '</td><td>' . h($d['class_name']) . '</td><td>' . h($d['guardian_name']) . ' ' . h($d['guardian_phone']) . '</td><td class="num">' . fmt($d['bal']) . '</td><td>' . badge($d['status']) . '</td><td class="text-nowrap"><a class="btn btn-sm btn-outline-primary" href="' . h(url('fees', 'statement', ['id' => $d['id']])) . '">Statement / pay</a> ' . (can('record') ? '<a class="btn btn-sm btn-outline-secondary" href="' . h(url('fees', 'student_edit', ['id' => $d['id']])) . '">Edit</a>' : '') . '</td></tr>';
        echo '</tbody></table></div>' . pager($total, $page, $per) . '</div>';
        page_end();
}
