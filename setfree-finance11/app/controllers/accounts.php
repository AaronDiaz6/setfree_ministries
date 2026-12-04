<?php
// Chart of accounts, journals (manual entries, reversals), financial years and periods, reconciliation.

function acc_nav(string $active): void
{
    $tabs = ['index' => 'Chart of accounts', 'journals' => 'Journals', 'years' => 'Financial years & periods', 'recon' => 'Reconciliation'];
    echo '<ul class="nav nav-pills mb-3 no-print">';
    foreach ($tabs as $k => $v) echo '<li class="nav-item"><a class="nav-link py-1' . ($k === $active ? ' active' : '') . '" href="' . h(url('accounts', $k)) . '">' . h($v) . '</a></li>';
    echo '</ul>';
}

switch ($a) {
    case 'account_add':
        require_perm('admin');
        tx(function () {
            if (!preg_match('/^\d{4}$/', post('code'))) throw new UserError('Account code must be 4 digits.');
            if (post('name') === '' || !in_array(post('type'), ['asset', 'liability', 'equity', 'income', 'expense'], true)) throw new UserError('Name and type are required.');
            $id = (string) val('INSERT INTO accounts (code, name, type, is_cash) VALUES (?,?,?,?) RETURNING id', [post('code'), post('name'), post('type'), post('is_cash') === '1' ? 1 : 0]);
            audit('account_added', 'account', $id, ['code' => post('code')]);
        });
        flash('Account added.');
        redirect(url('accounts'));

    case 'journals':
        [$fy, $from, $to] = report_range();
        $where = 'e.entry_date BETWEEN ? AND ?'; $p = [$from, $to];
        if (get('s') !== '') { $where .= ' AND (e.entry_no ILIKE ? OR e.description ILIKE ? OR e.reference ILIKE ?)'; $l = '%' . get('s') . '%'; array_push($p, $l, $l, $l); }
        [$data, $total, $page, $per] = paged("SELECT e.*, (SELECT sum(debit) FROM journal_lines WHERE entry_id = e.id) AS amt FROM journal_entries e WHERE $where ORDER BY e.entry_date DESC, e.created_at DESC", $p);
        page_start('Journals'); acc_nav('journals'); range_form('accounts', 'journals');
        if (can('approve')) {
            $accts = opts("SELECT id, code || ' - ' || name FROM accounts WHERE is_active ORDER BY code");
            echo '<div class="card p-3 mb-3 no-print"><h6>Manual journal entry (must balance)</h6><form method="post" action="' . h(url('accounts', 'journal_add')) . '" class="row g-2">' . csrf_field();
            echo f_input('entry_date', 'Date', date('Y-m-d'), 'date', 'required', 'col-md-3') . f_input('description', 'Description', '', 'text', 'required', 'col-md-5') . f_input('reference', 'Reference', '', 'text', '', 'col-md-4');
            for ($i = 0; $i < 4; $i++) echo f_select("acct[$i]", 'Account', $accts, '', '', 'col-md-5') . f_input("dr[$i]", 'Debit', '', 'text', '', 'col-md-3') . f_input("cr[$i]", 'Credit', '', 'text', '', 'col-md-3');
            echo '<div class="col-12"><button class="btn btn-primary">Post journal</button></div></form></div>';
        }
        echo '<div class="card p-3"><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Entry</th><th>Date</th><th>Description</th><th>Source</th><th class="num">Amount</th><th>Status</th><th></th></tr></thead><tbody>';
        foreach ($data as $d) {
            echo '<tr><td>' . h($d['entry_no']) . '</td><td>' . h($d['entry_date']) . '</td><td>' . h($d['description']) . '</td><td>' . h($d['source_type'] ?? 'manual') . '</td><td class="num">' . fmt($d['amt']) . '</td><td>' . badge($d['reversed_by_id'] ? 'reversed' : ($d['reverses_id'] ? 'posted' : 'posted')) . ($d['reverses_id'] ? ' <span class="small text-muted">reversal</span>' : '') . '</td><td class="text-nowrap"><a class="btn btn-sm btn-outline-primary" href="' . h(url('accounts', 'journal', ['id' => $d['id']])) . '">View</a></td></tr>';
        }
        echo '</tbody></table></div>' . pager($total, $page, $per) . '</div>';
        page_end();
        break;

    case 'journal_add':
        require_perm('approve');
        $id = tx(function () {
            $lines = [];
            foreach (($_POST['acct'] ?? []) as $i => $aid) {
                if ($aid === '' || !uuid_ok($aid)) continue;
                $code = (string) val('SELECT code FROM accounts WHERE id = ?', [$aid]);
                $lines[] = ['acct' => $code, 'dr' => to_cents($_POST['dr'][$i] ?? 0) / 100, 'cr' => to_cents($_POST['cr'][$i] ?? 0) / 100, 'memo' => post('description')];
            }
            foreach ($lines as &$l) { $l['dr'] = number_format($l['dr'], 2, '.', ''); $l['cr'] = number_format($l['cr'], 2, '.', ''); } unset($l);
            if (post('description') === '') throw new UserError('Describe the journal.');
            $id = post_journal(date_in('entry_date'), post('description'), post('reference') ?: null, 'manual', null, $lines);
            audit('manual_journal', 'journal_entry', $id);
            return $id;
        });
        flash('Journal posted.');
        redirect(url('accounts', 'journal', ['id' => $id]));

    case 'journal_reverse':
        require_perm('approve');
        if (post('reason') === '') throw new UserError('Give a reason.');
        reverse_journal(post('id'), post('reason'));
        flash('Journal reversed by a new entry.');
        redirect(url('accounts', 'journals'));

    case 'journal':
        $e = row('SELECT e.*, u.name AS by_name FROM journal_entries e LEFT JOIN users u ON u.id = e.created_by WHERE e.id = ?', [get('id')]);
        if (!$e) { http_response_code(404); exit('Not found'); }
        $L = rows('SELECT l.*, a.code, a.name FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE entry_id = ? ORDER BY l.debit DESC, a.code', [$e['id']]);
        page_start('Journal ' . $e['entry_no']); acc_nav('journals');
        echo '<div class="card p-3"><div class="mb-2"><strong>' . h($e['entry_no']) . '</strong> ' . h($e['entry_date']) . ' ' . badge($e['reversed_by_id'] ? 'reversed' : 'posted') . '<div>' . h($e['description']) . '</div><div class="small text-muted">Source: ' . h($e['source_type'] ?? 'manual') . ' &middot; Ref: ' . h($e['reference']) . ' &middot; By: ' . h($e['by_name']) . '</div></div>';
        echo '<table class="table table-sm"><thead><tr><th>Account</th><th>Memo</th><th class="num">Debit</th><th class="num">Credit</th></tr></thead><tbody>';
        $d = $c = 0; foreach ($L as $l) { $d += to_cents($l['debit']); $c += to_cents($l['credit']); echo '<tr><td>' . h($l['code'] . ' ' . $l['name']) . '</td><td>' . h($l['memo']) . '</td><td class="num">' . ($l['debit'] > 0 ? fmt($l['debit']) : '') . '</td><td class="num">' . ($l['credit'] > 0 ? fmt($l['credit']) : '') . '</td></tr>'; }
        echo '<tr class="fw-bold"><td colspan="2">Totals</td><td class="num">' . fmt($d / 100) . '</td><td class="num">' . fmt($c / 100) . '</td></tr></tbody></table>';
        if ($e['status'] === 'posted' && !$e['reverses_id'] && can('approve')) echo '<form method="post" action="' . h(url('accounts', 'journal_reverse')) . '" data-confirm="Post a reversing entry?">' . csrf_field() . '<input type="hidden" name="id" value="' . h($e['id']) . '"><input type="hidden" name="reason" value=""><button class="btn btn-outline-danger btn-sm" data-ask-reason>Reverse this entry</button></form>';
        echo '<div class="small text-muted mt-2">Source-linked entries (receipts, payments, payroll) should be reversed from their own module so the source record is updated too.</div></div>';
        page_end();
        break;

    case 'year_add':
        require_perm('approve');
        tx(function () {
            if (post('name') === '') throw new UserError('Name the financial year.');
            $id = create_financial_year(post('name'), date_in('start_date'), date_in('end_date'));
            audit('financial_year_created', 'financial_year', $id, ['name' => post('name')]);
        });
        flash('Financial year and monthly periods created.');
        redirect(url('accounts', 'years'));

    case 'period_toggle':
        require_perm('approve');
        tx(function () {
            $new = post('status') === 'closed' ? 'closed' : 'open';
            q('UPDATE accounting_periods SET status = ? WHERE id = ?', [$new, post('id')]);
            audit('period_' . $new, 'accounting_period', post('id'));
        });
        flash('Period updated.');
        redirect(url('accounts', 'years'));

    case 'year_close':
        require_perm('admin');
        tx(function () {
            q("UPDATE financial_years SET status = 'closed' WHERE id = ?", [post('id')]);
            q("UPDATE accounting_periods SET status = 'closed' WHERE fy_id = ?", [post('id')]);
            audit('financial_year_closed', 'financial_year', post('id'));
        });
        flash('Financial year closed.');
        redirect(url('accounts', 'years'));

    case 'years':
        page_start('Financial years'); acc_nav('years');
        if (can('approve')) echo '<div class="card p-3 mb-3"><form method="post" class="row g-2" action="' . h(url('accounts', 'year_add')) . '">' . csrf_field() . f_input('name', 'Name (e.g. FY 2027)', '', 'text', 'required', 'col-md-3') . f_input('start_date', 'Start', '', 'date', 'required', 'col-md-3') . f_input('end_date', 'End', '', 'date', 'required', 'col-md-3') . '<div class="col-md-3 d-flex align-items-end"><button class="btn btn-primary">Create year</button></div></form></div>';
        foreach (rows('SELECT * FROM financial_years ORDER BY start_date DESC') as $y) {
            echo '<div class="card p-3 mb-3"><div class="d-flex justify-content-between"><h6>' . h($y['name']) . ' (' . h($y['start_date']) . ' to ' . h($y['end_date']) . ') ' . badge($y['status']) . '</h6>';
            if ($y['status'] === 'open' && can('admin')) echo btn_post(url('accounts', 'year_close'), 'Close year', 'btn-outline-danger', 'Close the whole year? No more postings will be allowed.', ['id' => $y['id']]);
            echo '</div><div class="d-flex flex-wrap gap-2">';
            foreach (rows('SELECT * FROM accounting_periods WHERE fy_id = ? ORDER BY period_start', [$y['id']]) as $pd) {
                echo '<div class="border rounded p-2 small">' . h(date('M Y', strtotime($pd['period_start']))) . ' ' . badge($pd['status']);
                if (can('approve')) echo ' ' . btn_post(url('accounts', 'period_toggle'), $pd['status'] === 'open' ? 'Close' : 'Reopen', 'btn-outline-secondary', '', ['id' => $pd['id'], 'status' => $pd['status'] === 'open' ? 'closed' : 'open']);
                echo '</div>';
            }
            echo '</div></div>';
        }
        page_end();
        break;

    case 'recon_save':
        require_perm('approve');
        $rid = tx(function () {
            $acct = row('SELECT * FROM accounts WHERE id = ? AND is_cash', [post('account_id')]);
            if (!$acct) throw new UserError('Choose a cash or bank account.');
            $date = date_in('statement_date'); $stmt = amount_in('statement_balance', false);
            $ids = array_filter((array)($_POST['line'] ?? []), 'uuid_ok');
            $book = (string) val('SELECT coalesce(sum(l.debit - l.credit),0) FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id WHERE l.account_id = ? AND e.entry_date <= ?', [$acct['id'], $date]);
            $rid = (string) val('INSERT INTO reconciliations (account_id, statement_date, statement_balance, book_balance, reconciled_by) VALUES (?,?,?,?,?) RETURNING id', [$acct['id'], $date, $stmt, $book, user()['id']]);
            foreach ($ids as $lid) q('INSERT INTO reconciled_lines (line_id, reconciliation_id) VALUES (?,?) ON CONFLICT DO NOTHING', [$lid, $rid]);
            audit('reconciliation_saved', 'reconciliation', $rid, ['lines' => count($ids)]);
            return $rid;
        });
        flash('Reconciliation saved.');
        redirect(url('accounts', 'recon', ['account_id' => post('account_id')]));

    case 'recon':
        $accts = opts('SELECT id, code || \' - \' || name FROM accounts WHERE is_cash ORDER BY code');
        $aid = uuid_ok(get('account_id')) ? get('account_id') : null;
        page_start('Reconciliation'); acc_nav('recon');
        echo '<form class="row g-2 mb-3" method="get"><input type="hidden" name="r" value="accounts"><input type="hidden" name="a" value="recon">' . f_select('account_id', 'Cash / bank account', $accts, $aid, 'data-autosubmit', 'col-md-4') . '</form>';
        if ($aid) {
            $L = rows('SELECT l.id, e.entry_date, e.entry_no, e.description, l.debit, l.credit FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
                       WHERE l.account_id = ? AND l.id NOT IN (SELECT line_id FROM reconciled_lines) ORDER BY e.entry_date, e.created_at', [$aid]);
            echo '<div class="card p-3"><form method="post" action="' . h(url('accounts', 'recon_save')) . '">' . csrf_field() . '<input type="hidden" name="account_id" value="' . h($aid) . '"><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Cleared</th><th>Date</th><th>Entry</th><th>Description</th><th class="num">Debit</th><th class="num">Credit</th></tr></thead><tbody>';
            foreach ($L as $l) echo '<tr><td><input type="checkbox" name="line[]" value="' . h($l['id']) . '"></td><td>' . h($l['entry_date']) . '</td><td>' . h($l['entry_no']) . '</td><td>' . h($l['description']) . '</td><td class="num">' . fmt($l['debit']) . '</td><td class="num">' . fmt($l['credit']) . '</td></tr>';
            echo '</tbody></table></div><div class="row g-2">' . f_input('statement_date', 'Statement date', date('Y-m-d'), 'date', 'required', 'col-md-3') . f_input('statement_balance', 'Statement closing balance', '', 'text', 'required', 'col-md-3');
            echo '<div class="col-md-3 d-flex align-items-end">' . (can('approve') ? '<button class="btn btn-primary">Save reconciliation</button>' : '') . '</div></div></form></div>';
            echo '<div class="card p-3 mt-3"><h6>Previous reconciliations</h6><table class="table table-sm"><tr><th>Date</th><th class="num">Statement</th><th class="num">Book</th><th class="num">Difference</th></tr>';
            foreach (rows('SELECT * FROM reconciliations WHERE account_id = ? ORDER BY statement_date DESC LIMIT 12', [$aid]) as $r) echo '<tr><td>' . h($r['statement_date']) . '</td><td class="num">' . fmt($r['statement_balance']) . '</td><td class="num">' . fmt($r['book_balance']) . '</td><td class="num">' . fmt((float)$r['statement_balance'] - (float)$r['book_balance']) . '</td></tr>';
            echo '</table></div>';
        }
        page_end();
        break;

    default:
        page_start('Chart of accounts'); acc_nav('index');
        if (can('admin')) echo '<div class="card p-3 mb-3"><form method="post" class="row g-2" action="' . h(url('accounts', 'account_add')) . '">' . csrf_field() . f_input('code', 'Code (4 digits)', '', 'text', 'required pattern="\d{4}"', 'col-md-2') . f_input('name', 'Name', '', 'text', 'required', 'col-md-4') . f_select('type', 'Type', ['asset' => 'Asset', 'liability' => 'Liability', 'equity' => 'Equity', 'income' => 'Income', 'expense' => 'Expense'], '', 'required', 'col-md-2') . f_select('is_cash', 'Cash/bank?', ['0' => 'No', '1' => 'Yes'], '0', '', 'col-md-2', false) . '<div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary">Add</button></div></form></div>';
        echo '<div class="card p-3"><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Code</th><th>Name</th><th>Type</th><th class="num">Balance (all time)</th></tr></thead><tbody>';
        foreach (rows('SELECT a.*, coalesce((SELECT sum(debit - credit) FROM journal_lines WHERE account_id = a.id),0) AS bal FROM accounts a ORDER BY a.code') as $a2) {
            $b = in_array($a2['type'], ['asset', 'expense'], true) ? $a2['bal'] : -(float)$a2['bal'];
            echo '<tr><td>' . h($a2['code']) . '</td><td>' . h($a2['name']) . ($a2['is_cash'] ? ' <span class="badge text-bg-info">cash</span>' : '') . '</td><td>' . h($a2['type']) . '</td><td class="num">' . fmt($b) . '</td></tr>';
        }
        echo '</tbody></table></div></div>';
        page_end();
}
