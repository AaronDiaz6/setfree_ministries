<?php
// Creditors worksheet: goods and services bought on credit. A credit purchase is recorded as
// Dr expense / Cr Accounts Payable; cash only leaves when the bill is paid (Dr AP / Cr cash).

function cred_nav(string $active): void
{
    $tabs = ['index' => 'Bills', 'suppliers' => 'Suppliers', 'report' => 'Creditors report'];
    echo '<ul class="nav nav-pills mb-3 no-print">';
    foreach ($tabs as $k => $v) echo '<li class="nav-item"><a class="nav-link py-1' . ($k === $active ? ' active' : '') . '" href="' . h(url('creditors', $k)) . '">' . h($v) . '</a></li>';
    echo '</ul>';
}

switch ($a) {
    case 'supplier_add':
        require_perm('record');
        tx(function () {
            if (post('name') === '') throw new UserError('Supplier name is required.');
            $id = (string) val('INSERT INTO suppliers (name, phone, email, address) VALUES (?,?,?,?) RETURNING id', [post('name'), post('phone') ?: null, post('email') ?: null, post('address') ?: null]);
            audit('supplier_added', 'supplier', $id, ['name' => post('name')]);
        });
        flash('Supplier added.');
        redirect(url('creditors', 'suppliers'));

    case 'suppliers':
        page_start('Suppliers'); cred_nav('suppliers');
        if (can('record')) {
            echo '<div class="card p-3 mb-3"><form method="post" class="row g-2" action="' . h(url('creditors', 'supplier_add')) . '">' . csrf_field() . f_input('name', 'Supplier name', '', 'text', 'required', 'col-md-3') . f_input('phone', 'Phone', '', 'text', '', 'col-md-2') . f_input('email', 'Email', '', 'email', '', 'col-md-3') . f_input('address', 'Address', '', 'text', '', 'col-md-3') . '<div class="col-md-1 d-flex align-items-end"><button class="btn btn-primary">Add</button></div></form></div>';
        }
        echo '<div class="card p-3"><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Supplier</th><th>Phone</th><th>Email</th><th class="num">Owed</th><th></th></tr></thead><tbody>';
        foreach (rows('SELECT s.*, coalesce((SELECT sum(balance) FROM v_bill_balances b WHERE b.supplier_id = s.id),0) AS owed FROM suppliers s ORDER BY s.name') as $s)
            echo '<tr><td>' . h($s['name']) . '</td><td>' . h($s['phone']) . '</td><td>' . h($s['email']) . '</td><td class="num">' . fmt($s['owed']) . '</td><td><a class="btn btn-sm btn-outline-primary" href="' . h(url('creditors', 'statement', ['id' => $s['id']])) . '">Statement</a></td></tr>';
        echo '</tbody></table></div></div>';
        page_end();
        break;

    case 'bill_add':
        require_perm('record');
        tx(function () {
            if (!uuid_ok(post('supplier_id'))) throw new UserError('Choose a supplier.');
            [$head, $item] = head_item_in();
            $date = date_in('bill_date'); $amount = amount_in('amount');
            $due = post('due_date') ?: null;
            if ($due && $due < $date) throw new UserError('Due date cannot be before the bill date.');
            if (post('description') === '') throw new UserError('Describe the goods or services.');
            $id = (string) val('INSERT INTO supplier_bills (bill_no, supplier_id, supplier_ref, head_id, item_id, bill_date, due_date, description, amount, client_token, created_by)
                VALUES (next_doc_no(\'BILL\', CAST(? AS date)), ?,?,?,?,?,?,?,?,?,?) RETURNING id',
                [$date, post('supplier_id'), post('supplier_ref') ?: null, $head['id'], $item, $date, $due, post('description'), $amount, post('client_token'), user()['id']]);
            $je = post_journal($date, 'Credit purchase: ' . post('description'), post('supplier_ref') ?: null, 'supplier_bill', $id, [
                ['acct' => (string) val('SELECT code FROM accounts WHERE id = ?', [$head['account_id']]), 'dr' => $amount, 'item' => $item, 'memo' => 'Bought on credit'],
                ['acct' => '2010', 'cr' => $amount, 'memo' => 'Creditor'],
            ]);
            q('UPDATE supplier_bills SET journal_entry_id = ? WHERE id = ?', [$je, $id]);
            audit('bill_recorded', 'supplier_bill', $id, ['amount' => $amount]);
        });
        flash('Credit purchase recorded as a liability.');
        redirect(url('creditors'));

    case 'bill_pay':
        require_perm('record');
        tx(function () {
            $b = row("SELECT * FROM supplier_bills WHERE id = ? AND status = 'open' FOR UPDATE", [post('bill_id')]);
            if (!$b) throw new UserError('Bill not found.');
            $amount = amount_in('amount'); $date = date_in('paid_on'); $method = method_in(); $ref = post('reference');
            if ($method !== 'cash' && $ref === '') throw new UserError('A reference is required for bank and mobile money payments.');
            $paid = (string) val("SELECT coalesce(sum(amount),0) FROM bill_payments WHERE bill_id = ? AND status = 'posted'", [$b['id']]);
            $bal = to_cents($b['amount']) - to_cents($paid);
            if (to_cents($amount) > $bal) throw new UserError('Payment exceeds the outstanding balance of ' . fmt($bal / 100) . '.');
            $id = (string) val('INSERT INTO bill_payments (payment_no, bill_id, paid_on, amount, method, reference, client_token, created_by)
                VALUES (next_doc_no(\'PAY\', CAST(? AS date)), ?,?,?,?,?,?,?) RETURNING id', [$date, $b['id'], $date, $amount, $method, $ref ?: null, post('client_token') ?: null, user()['id']]);
            $je = post_journal($date, 'Payment of bill ' . $b['bill_no'], $ref ?: null, 'bill_payment', $id, [
                ['acct' => '2010', 'dr' => $amount, 'memo' => 'Creditor payment'],
                ['acct' => METHOD_ACCOUNT[$method], 'cr' => $amount, 'memo' => 'Paid ' . $b['bill_no']],
            ]);
            q('UPDATE bill_payments SET journal_entry_id = ? WHERE id = ?', [$je, $id]);
            audit('bill_payment', 'bill_payment', $id, ['amount' => $amount]);
        });
        flash('Creditor payment recorded.');
        redirect(url('creditors'));

    case 'bill_reverse':
        require_perm('approve');
        tx(function () {
            $b = row("SELECT * FROM supplier_bills WHERE id = ? AND status = 'open' FOR UPDATE", [post('id')]);
            if (!$b) throw new UserError('Bill not found.');
            if (val("SELECT 1 FROM bill_payments WHERE bill_id = ? AND status = 'posted'", [$b['id']])) throw new UserError('Reverse the payments on this bill first.');
            if (post('reason') === '') throw new UserError('Give a reason.');
            reverse_journal($b['journal_entry_id'], post('reason'));
            q("UPDATE supplier_bills SET status = 'reversed' WHERE id = ?", [$b['id']]);
            audit('bill_reversed', 'supplier_bill', $b['id'], ['reason' => post('reason')]);
        });
        flash('Bill reversed.');
        redirect(url('creditors'));

    case 'payment_reverse':
        require_perm('approve');
        tx(function () {
            $p = row('SELECT * FROM bill_payments WHERE id = ? FOR UPDATE', [post('id')]);
            if (!$p || $p['status'] !== 'posted') throw new UserError('Payment cannot be reversed.');
            if (post('reason') === '') throw new UserError('Give a reason.');
            reverse_journal($p['journal_entry_id'], post('reason'));
            q("UPDATE bill_payments SET status = 'reversed' WHERE id = ?", [$p['id']]);
            audit('bill_payment_reversed', 'bill_payment', $p['id'], ['reason' => post('reason')]);
        });
        flash('Payment reversed.');
        redirect(url('creditors'));

    case 'statement':
        $s = row('SELECT * FROM suppliers WHERE id = ?', [get('id')]);
        if (!$s) { http_response_code(404); exit('Not found'); }
        $b = rows("SELECT b.*, coalesce((SELECT sum(amount) FROM bill_payments p WHERE p.bill_id = b.id AND p.status = 'posted'),0) AS paid FROM supplier_bills b WHERE supplier_id = ? AND status = 'open' ORDER BY bill_date", [$s['id']]);
        $pay = rows("SELECT p.*, b.bill_no FROM bill_payments p JOIN supplier_bills b ON b.id = p.bill_id WHERE b.supplier_id = ? AND p.status = 'posted' ORDER BY p.paid_on", [$s['id']]);
        page_start('Supplier statement', true); doc_header('SUPPLIER STATEMENT', '', date('Y-m-d'));
        echo '<p><strong>' . h($s['name']) . '</strong> ' . h($s['phone']) . '</p><table class="table table-sm table-bordered"><tr><th>Bill</th><th>Date</th><th>Due</th><th>Description</th><th class="num">Amount</th><th class="num">Paid</th><th class="num">Balance</th></tr>';
        $t = 0; foreach ($b as $x) { $bal = (float)$x['amount'] - (float)$x['paid']; $t += $bal; echo '<tr><td>' . h($x['bill_no']) . '</td><td>' . h($x['bill_date']) . '</td><td>' . h($x['due_date']) . '</td><td>' . h($x['description']) . '</td><td class="num">' . fmt($x['amount']) . '</td><td class="num">' . fmt($x['paid']) . '</td><td class="num">' . fmt($bal) . '</td></tr>'; }
        echo '<tr class="fw-bold"><td colspan="6">Total outstanding</td><td class="num">' . fmt($t) . '</td></tr></table><h6>Payments</h6><table class="table table-sm table-bordered"><tr><th>Payment</th><th>Date</th><th>Bill</th><th>Method</th><th class="num">Amount</th></tr>';
        foreach ($pay as $x) echo '<tr><td>' . h($x['payment_no']) . '</td><td>' . h($x['paid_on']) . '</td><td>' . h($x['bill_no']) . '</td><td>' . h(METHODS[$x['method']]) . '</td><td class="num">' . fmt($x['amount']) . '</td></tr>';
        echo '</table>';
        page_end(true);
        break;

    case 'report':
        $data = rows("SELECT s.name, b.bill_no, b.bill_date, b.due_date, b.description, b.amount, b.paid, b.balance, (CURRENT_DATE - b.due_date) AS days_over
                      FROM v_bill_balances b JOIN suppliers s ON s.id = b.supplier_id WHERE b.balance > 0 ORDER BY s.name, b.due_date");
        page_start('Creditors report'); cred_nav('report');
        echo '<div class="card p-3"><div class="d-flex justify-content-between"><h6>Outstanding creditors</h6><button class="btn btn-sm btn-outline-secondary no-print" data-print>Print</button></div><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Supplier</th><th>Bill</th><th>Date</th><th>Due</th><th>Description</th><th class="num">Amount</th><th class="num">Paid</th><th class="num">Balance</th><th>Overdue</th></tr></thead><tbody>';
        $t = 0; foreach ($data as $d) { $t += (float)$d['balance']; $od = $d['due_date'] && (int)$d['days_over'] > 0; echo '<tr><td>' . h($d['name']) . '</td><td>' . h($d['bill_no']) . '</td><td>' . h($d['bill_date']) . '</td><td>' . h($d['due_date']) . '</td><td>' . h($d['description']) . '</td><td class="num">' . fmt($d['amount']) . '</td><td class="num">' . fmt($d['paid']) . '</td><td class="num">' . fmt($d['balance']) . '</td><td>' . ($od ? '<span class="badge text-bg-danger">' . (int)$d['days_over'] . ' days</span>' : '') . '</td></tr>'; }
        echo '<tr class="fw-bold"><td colspan="7">Total owed to creditors</td><td class="num">' . fmt($t) . '</td><td></td></tr></tbody></table></div></div>';
        page_end();
        break;

    default:
        $where = '1=1'; $p = [];
        if (get('s') !== '') { $where .= ' AND (s.name ILIKE ? OR b.bill_no ILIKE ? OR b.description ILIKE ?)'; $l = '%' . get('s') . '%'; array_push($p, $l, $l, $l); }
        [$data, $total, $page, $per] = paged("SELECT b.*, s.name AS supplier, h.code, coalesce(v.paid,0) AS paid FROM supplier_bills b JOIN suppliers s ON s.id = b.supplier_id JOIN expense_heads h ON h.id = b.head_id
              LEFT JOIN v_bill_balances v ON v.id = b.id WHERE $where ORDER BY b.bill_date DESC, b.created_at DESC", $p);
        page_start('Creditors'); cred_nav('index');
        echo '<form class="row g-2 mb-3" method="get"><input type="hidden" name="r" value="creditors">' . f_input('s', 'Search supplier / bill / description', get('s'), 'text', '', 'col-md-4') . '<div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary">Search</button></div></form>';
        if (can('record')) {
            echo '<div class="card p-3 mb-3 no-print"><h6>Record a credit purchase</h6><form method="post" class="row g-2" action="' . h(url('creditors', 'bill_add')) . '">' . csrf_field() . '<input type="hidden" name="client_token" value="' . client_token() . '">';
            echo f_select('supplier_id', 'Supplier', opts('SELECT id, name FROM suppliers ORDER BY name'), '', 'required', 'col-md-3') . f_head_item() . f_input('supplier_ref', 'Supplier invoice no.', '', 'text', '', 'col-md-3');
            echo f_input('bill_date', 'Bill date', date('Y-m-d'), 'date', 'required', 'col-md-3') . f_input('due_date', 'Due date', '', 'date', '', 'col-md-3') . f_input('amount', 'Amount (UGX)', '', 'text', 'required', 'col-md-3') . f_input('description', 'Goods / services', '', 'text', 'required', 'col-md-3');
            echo '<div class="col-12"><button class="btn btn-primary">Record bill</button> <a class="small" href="' . h(url('creditors', 'suppliers')) . '">Add a supplier first</a></div></form></div>';
        }
        echo '<div class="card p-3"><div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Bill</th><th>Supplier</th><th>Date</th><th>Due</th><th>Description</th><th class="num">Amount</th><th class="num">Balance</th><th>Status</th><th></th></tr></thead><tbody>';
        foreach ($data as $d) {
            $bal = $d['status'] === 'open' ? (float)$d['amount'] - (float)$d['paid'] : 0;
            echo '<tr><td>' . h($d['bill_no']) . '</td><td>' . h($d['supplier']) . '</td><td>' . h($d['bill_date']) . '</td><td>' . h($d['due_date']) . '</td><td>' . h($d['description']) . '</td><td class="num">' . fmt($d['amount']) . '</td><td class="num">' . fmt($bal) . '</td><td>' . ($d['status'] === 'reversed' ? badge('reversed') : ($bal <= 0 ? badge('paid') : ((float)$d['paid'] > 0 ? '<span class="badge text-bg-info">Part paid</span>' : badge('open')))) . '</td><td style="min-width:260px">';
            if ($d['status'] === 'open' && $bal > 0 && can('record')) {
                echo '<form method="post" class="d-flex gap-1 mb-1" action="' . h(url('creditors', 'bill_pay')) . '">' . csrf_field() . '<input type="hidden" name="bill_id" value="' . h($d['id']) . '"><input type="hidden" name="client_token" value="' . client_token() . '"><input type="hidden" name="paid_on" value="' . h(date('Y-m-d')) . '">';
                echo '<input class="form-control form-control-sm" name="amount" placeholder="Amount" value="' . h(fmt($bal) === '' ? '' : (string)$bal) . '" style="width:90px"><select class="form-select form-select-sm" name="method" style="width:90px">';
                foreach (METHODS as $k => $v) echo '<option value="' . h($k) . '">' . h($v) . '</option>';
                echo '</select><input class="form-control form-control-sm" name="reference" placeholder="Ref" style="width:70px"><button class="btn btn-sm btn-primary">Pay</button></form>';
            }
            if ($d['status'] === 'open' && can('approve') && (float)$d['paid'] == 0.0) echo '<form method="post" class="d-inline" action="' . h(url('creditors', 'bill_reverse')) . '" data-confirm="Reverse this bill?">' . csrf_field() . '<input type="hidden" name="id" value="' . h($d['id']) . '"><input type="hidden" name="reason" value=""><button class="btn btn-sm btn-outline-danger" data-ask-reason>Reverse bill</button></form> ';
            echo '<a class="btn btn-sm btn-outline-secondary" href="' . h(url('creditors', 'statement', ['id' => $d['supplier_id']])) . '">Statement</a></td></tr>';
        }
        echo '</tbody></table></div>' . pager($total, $page, $per) . '</div>';
        page_end();
}
