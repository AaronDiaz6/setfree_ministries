<?php
// Income and Expenditure, General Ledger, Trial Balance, Detailed Expenses. All figures come from the ledger.

function rep_nav(string $active): void
{
    $tabs = ['index' => 'Income & Expenditure', 'ledger' => 'General ledger', 'trial' => 'Trial balance', 'detailed' => 'Detailed expenses'];
    echo '<ul class="nav nav-pills mb-3 no-print">';
    foreach ($tabs as $k => $v) echo '<li class="nav-item"><a class="nav-link py-1' . ($k === $active ? ' active' : '') . '" href="' . h(url('reports', $k, array_filter(['fy' => get('fy'), 'from' => get('from'), 'to' => get('to')]))) . '">' . h($v) . '</a></li>';
    echo '<li class="nav-item"><a class="nav-link py-1" href="' . h(url('fees', 'outstanding')) . '">Fees outstanding</a></li><li class="nav-item"><a class="nav-link py-1" href="' . h(url('creditors', 'report')) . '">Creditors</a></li><li class="nav-item"><a class="nav-link py-1" href="' . h(url('payroll')) . '">Payroll reports</a></li>';
    echo '<li class="nav-item ms-auto"><button class="btn btn-sm btn-outline-secondary" data-print>Print</button></li></ul>';
}
function acct_sum(string $code, string $from, string $to): string
{
    return (string) val("SELECT coalesce(sum(CASE WHEN a.type = 'income' THEN l.credit - l.debit ELSE l.debit - l.credit END),0) FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
                         JOIN accounts a ON a.id = l.account_id WHERE a.code = ? AND e.entry_date BETWEEN ? AND ?", [$code, $from, $to]);
}

switch ($a) {
    case 'ledger':
        [$fy, $from, $to] = report_range();
        $acc = row('SELECT * FROM accounts WHERE id = ?', [get('account_id')]);
        page_start('General ledger'); rep_nav('ledger');
        echo '<form class="row g-2 mb-3 no-print" method="get"><input type="hidden" name="r" value="reports"><input type="hidden" name="a" value="ledger">' . f_select('account_id', 'Account', opts("SELECT id, code || ' - ' || name FROM accounts ORDER BY code"), get('account_id'), 'required', 'col-md-4') . f_input('from', 'From', $from, 'date', '', 'col-md-2') . f_input('to', 'To', $to, 'date', '', 'col-md-2') . '<div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary">Show</button></div></form>';
        if ($acc) {
            $debitNormal = in_array($acc['type'], ['asset', 'expense'], true);
            $open = (float) val('SELECT coalesce(sum(l.debit - l.credit),0) FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id WHERE l.account_id = ? AND e.entry_date < ?', [$acc['id'], $from]);
            $L = rows('SELECT e.entry_no, e.entry_date, e.description, e.reference, l.memo, l.debit, l.credit FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id WHERE l.account_id = ? AND e.entry_date BETWEEN ? AND ? ORDER BY e.entry_date, e.created_at, e.entry_no', [$acc['id'], $from, $to]);
            echo '<div class="card p-3"><h6>' . h($acc['code'] . ' ' . $acc['name']) . ' (' . h($acc['type']) . ')</h6><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Date</th><th>Entry</th><th>Description</th><th class="num">Debit</th><th class="num">Credit</th><th class="num">Balance</th></tr></thead><tbody>';
            $bal = $open; echo '<tr class="table-light"><td colspan="5">Opening balance</td><td class="num">' . fmt($debitNormal ? $bal : -$bal) . '</td></tr>';
            foreach ($L as $l) { $bal += (float)$l['debit'] - (float)$l['credit']; echo '<tr><td>' . h($l['entry_date']) . '</td><td>' . h($l['entry_no']) . '</td><td>' . h($l['description']) . '</td><td class="num">' . fmt($l['debit']) . '</td><td class="num">' . fmt($l['credit']) . '</td><td class="num">' . fmt($debitNormal ? $bal : -$bal) . '</td></tr>'; }
            echo '<tr class="fw-bold"><td colspan="5">Closing balance</td><td class="num">' . fmt($debitNormal ? $bal : -$bal) . '</td></tr></tbody></table></div></div>';
        }
        page_end();
        break;

    case 'trial':
        [$fy, $from, $to] = report_range();
        $T = rows('SELECT a.code, a.name, a.type, coalesce(sum(l.debit),0) AS dr, coalesce(sum(l.credit),0) AS cr FROM accounts a
                   LEFT JOIN (SELECT l.* FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id WHERE e.entry_date <= ?) l ON l.account_id = a.id
                   GROUP BY a.code, a.name, a.type ORDER BY a.code', [$to]);
        page_start('Trial balance'); rep_nav('trial');
        echo '<form class="row g-2 mb-3 no-print" method="get"><input type="hidden" name="r" value="reports"><input type="hidden" name="a" value="trial">' . f_input('to', 'As at', $to, 'date', '', 'col-md-3') . '<div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary">Apply</button></div></form>';
        echo '<div class="card p-3"><h6>Trial balance as at ' . h($to) . '</h6><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Code</th><th>Account</th><th class="num">Debit</th><th class="num">Credit</th></tr></thead><tbody>';
        $td = $tc = 0;
        foreach ($T as $t) { $net = to_cents($t['dr']) - to_cents($t['cr']); if ($net == 0) continue; $d = max($net, 0); $c = max(-$net, 0); $td += $d; $tc += $c; echo '<tr><td>' . h($t['code']) . '</td><td>' . h($t['name']) . '</td><td class="num">' . ($d ? fmt($d / 100) : '') . '</td><td class="num">' . ($c ? fmt($c / 100) : '') . '</td></tr>'; }
        echo '<tr class="fw-bold"><td colspan="2">Totals</td><td class="num">' . fmt($td / 100) . '</td><td class="num">' . fmt($tc / 100) . '</td></tr></tbody></table></div>';
        echo $td === $tc ? '<div class="alert alert-success mb-0">Trial balance is in balance.</div>' : '<div class="alert alert-danger mb-0">OUT OF BALANCE - investigate immediately.</div>';
        echo '</div>';
        page_end();
        break;

    case 'detailed':
        [$fy, $from, $to] = report_range();
        $D = rows("SELECT h.code, h.name AS head, coalesce(i.name, '(no item)') AS item, sum(l.debit - l.credit) AS amt FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
                   JOIN accounts a ON a.id = l.account_id JOIN expense_heads h ON h.account_id = a.id LEFT JOIN expense_items i ON i.id = l.item_id
                   WHERE e.entry_date BETWEEN ? AND ? GROUP BY h.code, h.name, i.name HAVING sum(l.debit - l.credit) <> 0 ORDER BY h.code, i.name", [$from, $to]);
        page_start('Detailed expenses'); rep_nav('detailed'); range_form('reports', 'detailed');
        echo '<div class="card p-3"><h6>Detailed expenses ' . h($from) . ' to ' . h($to) . '</h6><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Code</th><th>Head</th><th>Item</th><th class="num">Amount</th></tr></thead><tbody>';
        $cur = null; $sub = 0; $tot = 0; $flush = function () use (&$cur, &$sub) { if ($cur !== null) echo '<tr class="table-light fw-bold"><td></td><td colspan="2">Total ' . h($cur) . '</td><td class="num">' . fmt($sub / 100) . '</td></tr>'; };
        foreach ($D as $d) { if ($cur !== $d['code']) { $flush(); $cur = $d['code']; $sub = 0; } $c = to_cents($d['amt']); $sub += $c; $tot += $c; echo '<tr><td>' . h($d['code']) . '</td><td>' . h($d['head']) . '</td><td>' . h($d['item']) . '</td><td class="num">' . fmt($d['amt']) . '</td></tr>'; }
        $flush(); echo '<tr class="fw-bold"><td colspan="3">TOTAL EXPENDITURE</td><td class="num">' . fmt($tot / 100) . '</td></tr></tbody></table></div></div>';
        page_end();
        break;

    default: // Income and Expenditure
        [$fy, $from, $to] = report_range();
        page_start('Income and Expenditure'); rep_nav('index'); range_form('reports');
        echo '<div class="card p-3"><div class="doc-head"><div><h4>' . h(strtoupper(org_name())) . '</h4><div>Income and Expenditure Statement</div></div><div class="text-end">' . h($from) . ' to ' . h($to) . '</div></div>';
        echo '<div class="row g-4"><div class="col-lg-6"><h6>INCOME</h6><table class="table table-sm"><tbody>';
        $totInc = 0;
        foreach (['4100', '4110', '4120'] as $c) { $v = to_cents(acct_sum($c, $from, $to)); $totInc += $v; echo '<tr><td>' . h((string) val('SELECT name FROM accounts WHERE code = ?', [$c])) . '</td><td class="num">' . fmt($v / 100) . '</td></tr>'; }
        echo '<tr class="table-light"><td colspan="2"><strong>School fees (invoiced / collected) by class</strong></td></tr>';
        $feeRows = rows("SELECT c.name, coalesce((SELECT sum(l.credit - l.debit) FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id JOIN accounts a ON a.id = l.account_id WHERE a.code = '4010' AND l.class_id = c.id AND e.entry_date BETWEEN ? AND ?),0) AS inv,
                         coalesce((SELECT sum(p.amount) FROM fee_payments p JOIN fee_invoices i ON i.id = p.invoice_id WHERE i.class_id = c.id AND p.status = 'posted' AND p.paid_on BETWEEN ? AND ?),0) AS col
                         FROM classes c ORDER BY c.sort_order", [$from, $to, $from, $to]);
        $fi = 0; $fc = 0;
        foreach ($feeRows as $f) { $fi += to_cents($f['inv']); $fc += to_cents($f['col']); echo '<tr><td>' . h($f['name']) . '</td><td class="num">' . fmt($f['inv']) . ' / <span class="text-success">' . fmt($f['col']) . '</span></td></tr>'; }
        $totInc += $fi;
        echo '<tr class="fw-semibold"><td>Total school fees (income recognised on invoicing)</td><td class="num">' . fmt($fi / 100) . ' / ' . fmt($fc / 100) . '</td></tr>';
        echo '<tr class="table-light"><td colspan="2"><strong>Other income</strong></td></tr>';
        foreach (['4020', '4030', '4040', '4050', '4060'] as $c) { $v = to_cents(acct_sum($c, $from, $to)); $totInc += $v; echo '<tr><td>' . h((string) val('SELECT name FROM accounts WHERE code = ?', [$c])) . '</td><td class="num">' . fmt($v / 100) . '</td></tr>'; }
        // any other income accounts added by the administrator
        foreach (rows("SELECT a.code, a.name FROM accounts a WHERE a.type = 'income' AND a.code NOT IN ('4010','4020','4030','4040','4050','4060','4100','4110','4120') ORDER BY a.code") as $x) { $v = to_cents(acct_sum($x['code'], $from, $to)); $totInc += $v; echo '<tr><td>' . h($x['name']) . '</td><td class="num">' . fmt($v / 100) . '</td></tr>'; }
        echo '<tr class="fw-bold"><td>TOTAL INCOME</td><td class="num">' . fmt($totInc / 100) . '</td></tr></tbody></table></div>';
        echo '<div class="col-lg-6"><h6>EXPENDITURE</h6><table class="table table-sm"><thead><tr><th>Code</th><th>Head</th><th class="num">Amount</th><th class="num">%</th></tr></thead><tbody>';
        $E = rows("SELECT h.code, h.name, coalesce(sum(l.debit - l.credit),0) AS amt FROM expense_heads h LEFT JOIN accounts a ON a.id = h.account_id
                   LEFT JOIN (SELECT l.* FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id WHERE e.entry_date BETWEEN ? AND ?) l ON l.account_id = a.id GROUP BY h.code, h.name ORDER BY h.code", [$from, $to]);
        $totExp = array_sum(array_map(fn($e) => to_cents($e['amt']), $E));
        foreach ($E as $e) { $c = to_cents($e['amt']); echo '<tr><td>' . h($e['code']) . '</td><td>' . h($e['name']) . '</td><td class="num">' . fmt($c / 100) . '</td><td class="num">' . ($totExp ? number_format($c / $totExp * 100, 1) : '0.0') . '</td></tr>'; }
        echo '<tr class="fw-bold"><td colspan="2">TOTAL EXPENDITURE</td><td class="num">' . fmt($totExp / 100) . '</td><td></td></tr></tbody></table></div></div>';
        $net = $totInc - $totExp;
        echo '<div class="alert ' . ($net >= 0 ? 'alert-success' : 'alert-danger') . ' mt-3 mb-0 fs-5">' . ($net >= 0 ? 'NET SURPLUS: ' : 'NET DEFICIT: ') . 'UGX ' . fmt(abs($net) / 100) . '</div>';
        echo '<div class="small text-muted mt-2">Fees are recognised when invoiced (accrual); the second figure is cash actually collected in the period. Credit purchases are expenses when billed and appear as liabilities until paid.</div></div>';
        page_end();
}
