<?php
// General Summary worksheet -> dashboard. Every figure is read from the database.
[$fy, $from, $to] = report_range();

$income  = ledger_total('income', $from, $to);
$expense = ledger_total('expense', $from, $to);
$net     = (float)$income - (float)$expense;

$cash = rows("SELECT a.code, a.name, coalesce(sum(x.debit - x.credit),0) AS bal FROM accounts a
              LEFT JOIN (SELECT l.account_id, l.debit, l.credit FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id WHERE e.entry_date <= ?) x
              ON x.account_id = a.id WHERE a.is_cash GROUP BY a.code, a.name ORDER BY a.code", [$to]);
$cashTotal = array_sum(array_map(fn($c) => (float)$c['bal'], $cash));

$feesOut   = (string) val('SELECT coalesce(sum(balance),0) FROM v_invoice_balances');
$creditors = (string) val('SELECT coalesce(sum(balance),0) FROM v_bill_balances');
$students  = (int) val("SELECT count(*) FROM students WHERE status = 'active'");
$teach     = (int) val("SELECT count(*) FROM staff WHERE is_active AND category = 'teaching'");
$nonteach  = (int) val("SELECT count(*) FROM staff WHERE is_active AND category = 'non_teaching'");
$newReg    = (int) val("SELECT count(*) FROM students WHERE admitted_on BETWEEN ? AND ?", [$from, $to]);

$byClass = rows("SELECT c.name, count(s.id) AS n FROM classes c LEFT JOIN students s ON s.class_id = c.id AND s.status = 'active' GROUP BY c.name, c.sort_order ORDER BY c.sort_order");

$incomeSrc = rows("SELECT a.name, sum(l.credit - l.debit) AS amt FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
                   JOIN accounts a ON a.id = l.account_id WHERE a.type = 'income' AND e.entry_date BETWEEN ? AND ?
                   GROUP BY a.name HAVING sum(l.credit - l.debit) <> 0 ORDER BY 2 DESC", [$from, $to]);
$expCats = rows("SELECT a.code || ' ' || a.name AS name, sum(l.debit - l.credit) AS amt FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
                 JOIN accounts a ON a.id = l.account_id WHERE a.type = 'expense' AND e.entry_date BETWEEN ? AND ?
                 GROUP BY a.code, a.name HAVING sum(l.debit - l.credit) <> 0 ORDER BY a.code", [$from, $to]);
$trend = rows("SELECT to_char(date_trunc('month', e.entry_date), 'YYYY-MM') AS m,
                      sum(CASE WHEN a.type = 'income' THEN l.credit - l.debit ELSE 0 END) AS inc,
                      sum(CASE WHEN a.type = 'expense' THEN l.debit - l.credit ELSE 0 END) AS exp
               FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id JOIN accounts a ON a.id = l.account_id
               WHERE a.type IN ('income','expense') AND e.entry_date BETWEEN ? AND ? GROUP BY 1 ORDER BY 1", [$from, $to]);

page_start('Dashboard');
if (!$fy) {
    echo '<div class="alert alert-warning">No financial year exists yet. ' . (can('accounts') ? '<a href="' . h(url('accounts', 'years')) . '">Create one</a> to begin posting.' : 'Ask an administrator to create one.') . '</div>';
}
echo '<div class="d-flex flex-wrap justify-content-between align-items-center mb-2"><h5 class="mb-0">' . h($fy['name'] ?? 'No financial year') . ' &middot; ' . h($from) . ' to ' . h($to) . '</h5></div>';
range_form('dashboard');

$card = fn($label, $value, $cls = '') => '<div class="col-6 col-lg-3"><div class="card stat ' . $cls . ' p-3 h-100"><div class="l">' . h($label) . '</div><div class="v">' . h($value) . '</div></div></div>';
echo '<div class="row g-3 mb-3">';
echo $card('Total income (UGX)', fmt($income), '') . $card('Total expenditure (UGX)', fmt($expense), 'gold');
echo $card($net >= 0 ? 'Net surplus (UGX)' : 'Net deficit (UGX)', fmt(abs($net)), $net >= 0 ? '' : 'red') . $card('Cash and bank (UGX)', fmt($cashTotal), 'navy');
echo $card('Outstanding school fees', fmt($feesOut), 'red') . $card('Outstanding creditors', fmt($creditors), 'red');
echo $card('Active students', (string)$students, 'navy') . $card('New admissions in period', (string)$newReg, 'navy');
echo $card('Teaching staff', (string)$teach, 'gold') . $card('Non-teaching staff', (string)$nonteach, 'gold');
echo '</div>';

echo '<div class="row g-3 mb-3"><div class="col-lg-4"><div class="card p-3 h-100"><h6>Cash and bank balances</h6><table class="table table-sm mb-0">';
foreach ($cash as $c) echo '<tr><td>' . h($c['name']) . '</td><td class="num">' . fmt($c['bal']) . '</td></tr>';
echo '</table></div></div><div class="col-lg-4"><div class="card p-3 h-100"><h6>School enrolment by class</h6><table class="table table-sm mb-0">';
foreach ($byClass as $c) echo '<tr><td>' . h($c['name']) . '</td><td class="num">' . (int)$c['n'] . '</td></tr>';
echo '<tr class="fw-bold"><td>Total</td><td class="num">' . $students . '</td></tr></table></div></div>';
echo '<div class="col-lg-4"><div class="card p-3 h-100"><h6>Income by source</h6><canvas id="cInc" height="220"></canvas>' . ($incomeSrc ? '' : '<div class="text-muted small">No income posted in this period.</div>') . '</div></div></div>';
echo '<div class="row g-3"><div class="col-lg-6"><div class="card p-3"><h6>Expenditure by category</h6><canvas id="cExp" height="260"></canvas></div></div>';
echo '<div class="col-lg-6"><div class="card p-3"><h6>Monthly trend</h6><canvas id="cTr" height="260"></canvas></div></div></div>';

$j = fn($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);
echo '<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.3/dist/chart.umd.min.js"></script>';
add_script('
const pal=["#0f9d6b","#c9a227","#13335c","#7fb069","#d1495b","#00798c","#edae49","#66a182","#8d6a9f","#3d5a80"];
const inc=' . $j(array_column($incomeSrc, 'amt')) . ', incL=' . $j(array_column($incomeSrc, 'name')) . ';
const exp=' . $j(array_column($expCats, 'amt')) . ', expL=' . $j(array_column($expCats, 'name')) . ';
const tr=' . $j($trend) . ';
if(window.Chart){
new Chart(document.getElementById("cInc"),{type:"doughnut",data:{labels:incL,datasets:[{data:inc.map(Number),backgroundColor:pal}]},options:{plugins:{legend:{position:"bottom"}}}});
new Chart(document.getElementById("cExp"),{type:"bar",data:{labels:expL,datasets:[{label:"UGX",data:exp.map(Number),backgroundColor:"#c9a227"}]},options:{indexAxis:"y",plugins:{legend:{display:false}}}});
new Chart(document.getElementById("cTr"),{type:"line",data:{labels:tr.map(x=>x.m),datasets:[{label:"Income",data:tr.map(x=>Number(x.inc)),borderColor:"#0f9d6b",tension:.3},{label:"Expenditure",data:tr.map(x=>Number(x.exp)),borderColor:"#c9a227",tension:.3}]}});
}');
page_end();
