<?php
// Detailed Expenses worksheet: heads/codes, items, vouchers, approval and payment workflow.

switch ($a) {
    case 'add':
        require_perm('record');
        $id = tx(function () {
            [$head, $item] = head_item_in();
            $payee = post('payee'); $desc = post('description');
            if ($payee === '' || $desc === '') throw new UserError('Payee and description are required.');
            $date = date_in('expense_date'); $amount = amount_in('amount'); $method = method_in();
            $status = post('save_as') === 'pending' ? 'pending' : 'draft';
            $doc = save_upload('document');
            $id = (string) val('INSERT INTO expenses (voucher_no, head_id, item_id, payee, expense_date, description, amount, method, reference, document_path, approval_status, client_token, created_by)
                VALUES (next_doc_no(\'EXP\', CAST(? AS date)), ?,?,?,?,?,?,?,?,?,?,?,?) RETURNING id',
                [$date, $head['id'], $item, $payee, $date, $desc, $amount, $method, post('reference') ?: null, $doc, $status, post('client_token'), user()['id']]);
            audit('expense_created', 'expense', $id, ['amount' => $amount, 'status' => $status]);
            return $id;
        });
        flash('Expense saved.');
        redirect(url('expenses'));

    case 'submit':
        require_perm('record');
        $n = q("UPDATE expenses SET approval_status = 'pending' WHERE id = ? AND approval_status IN ('draft','rejected') AND (created_by = ? OR ? = 1)", [post('id'), user()['id'], can('approve') ? 1 : 0])->rowCount();
        if (!$n) throw new UserError('Only the creator can submit a draft.');
        audit('expense_submitted', 'expense', post('id'));
        flash('Submitted for approval.');
        redirect(url('expenses'));

    case 'approve':
    case 'reject':
        require_perm('approve');
        tx(function () use ($a) {
            $e = row('SELECT * FROM expenses WHERE id = ? FOR UPDATE', [post('id')]);
            if (!$e || $e['approval_status'] !== 'pending') throw new UserError('This expense is not awaiting approval.');
            if ($a === 'approve' && $e['created_by'] === user()['id'] && user()['role'] !== 'administrator')
                throw new UserError('You cannot approve an expense you created. Ask another approver.');
            q('UPDATE expenses SET approval_status = ?, approved_by = ?, approved_at = now() WHERE id = ?', [$a === 'approve' ? 'approved' : 'rejected', user()['id'], $e['id']]);
            audit('expense_' . $a . 'd', 'expense', $e['id']);
        });
        flash($a === 'approve' ? 'Expense approved.' : 'Expense rejected.');
        redirect(url('expenses'));

    case 'pay':
        require_perm('approve');
        tx(function () {
            $e = row('SELECT e.*, h.account_id FROM expenses e JOIN expense_heads h ON h.id = e.head_id WHERE e.id = ? FOR UPDATE OF e', [post('id')]);
            if (!$e || $e['approval_status'] !== 'approved' || $e['payment_status'] !== 'unpaid') throw new UserError('Only approved, unpaid expenses can be paid.');
            $date = date_in('paid_on');
            $je = post_journal($date, 'Expense ' . $e['voucher_no'] . ': ' . $e['description'], $e['reference'], 'expense', $e['id'], [
                ['acct' => (string) val('SELECT code FROM accounts WHERE id = ?', [$e['account_id']]), 'dr' => $e['amount'], 'memo' => $e['payee'], 'item' => $e['item_id']],
                ['acct' => METHOD_ACCOUNT[$e['method']], 'cr' => $e['amount'], 'memo' => $e['payee']],
            ]);
            q("UPDATE expenses SET payment_status = 'paid', paid_by = ?, paid_at = now(), journal_entry_id = ? WHERE id = ?", [user()['id'], $je, $e['id']]);
            audit('expense_paid', 'expense', $e['id'], ['amount' => $e['amount']]);
        });
        flash('Expense paid and posted to the ledger.');
        redirect(url('expenses'));

    case 'reverse':
        require_perm('approve');
        tx(function () {
            $e = row('SELECT * FROM expenses WHERE id = ? FOR UPDATE', [post('id')]);
            if (!$e || $e['payment_status'] !== 'paid') throw new UserError('Only paid expenses can be reversed.');
            if (post('reason') === '') throw new UserError('Give a reason.');
            reverse_journal($e['journal_entry_id'], post('reason'));
            q("UPDATE expenses SET payment_status = 'reversed' WHERE id = ?", [$e['id']]);
            audit('expense_reversed', 'expense', $e['id'], ['reason' => post('reason')]);
        });
        flash('Expense reversed.');
        redirect(url('expenses'));

    case 'delete_draft':
        require_perm('record');
        $n = q("DELETE FROM expenses WHERE id = ? AND approval_status IN ('draft','rejected') AND payment_status = 'unpaid' AND created_by = ?", [post('id'), user()['id']])->rowCount();
        if (!$n) throw new UserError('Only your own unposted drafts can be deleted.');
        audit('expense_draft_deleted', 'expense', post('id'));
        flash('Draft deleted.');
        redirect(url('expenses'));

    case 'voucher':
        $e = row('SELECT e.*, h.code, h.name AS head, i.name AS item, c.name AS by_name, a.name AS appr FROM expenses e JOIN expense_heads h ON h.id = e.head_id
                  LEFT JOIN expense_items i ON i.id = e.item_id LEFT JOIN users c ON c.id = e.created_by LEFT JOIN users a ON a.id = e.approved_by WHERE e.id = ?', [get('id')]);
        if (!$e) { http_response_code(404); exit('Not found'); }
        page_start('Voucher', true); doc_header($e['payment_status'] === 'paid' ? 'PAYMENT VOUCHER' : 'EXPENSE VOUCHER', $e['voucher_no'], $e['expense_date']);
        echo '<table class="table table-bordered"><tr><th width="30%">Payee</th><td>' . h($e['payee']) . '</td></tr><tr><th>Expense head</th><td>' . h($e['code'] . ' ' . $e['head']) . ($e['item'] ? ' / ' . h($e['item']) : '') . '</td></tr>';
        echo '<tr><th>Description</th><td>' . h($e['description']) . '</td></tr><tr><th>Amount (UGX)</th><td><strong>' . fmt($e['amount']) . '</strong></td></tr><tr><th>Method / reference</th><td>' . h(METHODS[$e['method']]) . ' ' . h($e['reference']) . '</td></tr>';
        echo '<tr><th>Approval / payment</th><td>' . h(ucfirst($e['approval_status'])) . ' / ' . h(ucfirst($e['payment_status'])) . '</td></tr></table>';
        echo '<div class="sig"><div>Prepared by: ' . h($e['by_name']) . '</div><div>Approved by: ' . h($e['appr'] ?? '') . '</div><div>Payee signature</div></div>';
        page_end(true);
        break;

    default:
        [$fy, $from, $to] = report_range();
        $where = 'e.expense_date BETWEEN ? AND ?'; $p = [$from, $to];
        if (uuid_ok(get('head_id'))) { $where .= ' AND e.head_id = ?'; $p[] = get('head_id'); }
        if (in_array(get('st'), ['draft', 'pending', 'approved', 'rejected'], true)) { $where .= ' AND e.approval_status = ?'; $p[] = get('st'); }
        if (get('s') !== '') { $where .= ' AND (e.payee ILIKE ? OR e.description ILIKE ? OR e.voucher_no ILIKE ?)'; $l = '%' . get('s') . '%'; array_push($p, $l, $l, $l); }
        [$data, $total, $page, $per] = paged("SELECT e.*, h.code, h.name AS head, i.name AS item FROM expenses e JOIN expense_heads h ON h.id = e.head_id LEFT JOIN expense_items i ON i.id = e.item_id WHERE $where ORDER BY e.expense_date DESC, e.created_at DESC", $p);
        $sum = (string) val("SELECT coalesce(sum(e.amount),0) FROM expenses e WHERE $where AND e.payment_status = 'paid'", $p);
        page_start('Expenses');
        echo '<form class="row g-2 mb-3" method="get"><input type="hidden" name="r" value="expenses">' . f_input('s', 'Search payee / voucher / description', get('s'), 'text', '', 'col-md-3');
        echo f_select('head_id', 'Head', opts('SELECT id, code || \' - \' || name FROM expense_heads ORDER BY code'), get('head_id'), '', 'col-md-3') . f_select('st', 'Approval', ['draft' => 'Draft', 'pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected'], get('st'), '', 'col-md-2');
        echo f_input('from', 'From', $from, 'date', '', 'col-md-2') . f_input('to', 'To', $to, 'date', '', 'col-md-2') . '<div class="col-12"><button class="btn btn-primary">Filter</button></div></form>';
        if (can('record')) {
            echo '<div class="card p-3 mb-3 no-print"><h6>New expense</h6><form method="post" enctype="multipart/form-data" class="row g-2" action="' . h(url('expenses', 'add')) . '">' . csrf_field() . '<input type="hidden" name="client_token" value="' . client_token() . '">';
            echo f_head_item() . f_input('payee', 'Payee / supplier', '', 'text', 'required maxlength="150"', 'col-md-3') . f_input('expense_date', 'Date', date('Y-m-d'), 'date', 'required', 'col-md-3');
            echo f_input('amount', 'Amount (UGX)', '', 'text', 'required inputmode="decimal"', 'col-md-3') . f_select('method', 'Method', METHODS, 'cash', 'required', 'col-md-3', false) . f_input('reference', 'Reference', '', 'text', '', 'col-md-3');
            echo f_input('description', 'Description', '', 'text', 'required', 'col-md-6') . '<div class="col-md-3"><label class="form-label small mb-1">Receipt / document (PDF, JPG, PNG)</label><input class="form-control" type="file" name="document" accept=".pdf,.jpg,.jpeg,.png"></div>';
            echo f_select('save_as', 'Save as', ['draft' => 'Draft', 'pending' => 'Submit for approval'], 'pending', '', 'col-md-3', false) . '<div class="col-12"><button class="btn btn-primary">Save expense</button></div></form></div>';
        }
        echo '<div class="card p-3"><div class="d-flex justify-content-between"><h6>Expense vouchers</h6><strong>Paid in range: UGX ' . fmt($sum) . '</strong></div><div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Voucher</th><th>Date</th><th>Head</th><th>Payee</th><th>Description</th><th class="num">Amount</th><th>Approval</th><th>Payment</th><th></th></tr></thead><tbody>';
        foreach ($data as $d) {
            $f = fn($act, $label, $cls, $confirm = '', $extra = '') => '<form method="post" class="d-inline" action="' . h(url('expenses', $act)) . '"' . ($confirm ? ' data-confirm="' . h($confirm) . '"' : '') . '>' . csrf_field() . '<input type="hidden" name="id" value="' . h($d['id']) . '">' . $extra . '<button class="btn btn-sm ' . $cls . '"' . ($act === 'reverse' ? ' data-ask-reason' : '') . '>' . $label . '</button></form> ';
            echo '<tr><td>' . h($d['voucher_no']) . '</td><td>' . h($d['expense_date']) . '</td><td>' . h($d['code'] . ' ' . $d['head']) . ($d['item'] ? '<div class="small text-muted">' . h($d['item']) . '</div>' : '') . '</td><td>' . h($d['payee']) . '</td><td>' . h($d['description']) . '</td><td class="num">' . fmt($d['amount']) . '</td><td>' . badge($d['approval_status']) . '</td><td>' . badge($d['payment_status']) . '</td><td class="text-nowrap">';
            echo '<a class="btn btn-sm btn-outline-primary" href="' . h(url('expenses', 'voucher', ['id' => $d['id']])) . '">Voucher</a> ';
            if ($d['document_path']) echo '<a class="btn btn-sm btn-outline-secondary" target="_blank" href="' . h(url('files', 'expense', ['id' => $d['id']])) . '">Doc</a> ';
            if (in_array($d['approval_status'], ['draft', 'rejected'], true) && can('record')) echo $f('submit', 'Submit', 'btn-outline-success') . $f('delete_draft', 'Delete', 'btn-outline-danger', 'Delete this draft?');
            if ($d['approval_status'] === 'pending' && can('approve')) echo $f('approve', 'Approve', 'btn-success', 'Approve this expense?') . $f('reject', 'Reject', 'btn-outline-danger', 'Reject this expense?');
            if ($d['approval_status'] === 'approved' && $d['payment_status'] === 'unpaid' && can('approve')) echo $f('pay', 'Pay', 'btn-primary', 'Pay and post this expense?', '<input type="hidden" name="paid_on" value="' . h(date('Y-m-d')) . '">');
            if ($d['payment_status'] === 'paid' && can('approve')) echo $f('reverse', 'Reverse', 'btn-outline-danger', 'Reverse this payment?', '<input type="hidden" name="reason" value="">');
            echo '</td></tr>';
        }
        echo '</tbody></table></div>' . pager($total, $page, $per) . '</div>';
        page_end();
}
