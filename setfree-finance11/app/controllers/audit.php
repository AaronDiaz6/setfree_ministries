<?php
// Audit trail (read-only for everyone; the table is append-only at database level).
require_perm('view');
$where = '1=1'; $p = [];
if (get('s') !== '') { $where .= ' AND (action ILIKE ? OR user_name ILIKE ? OR entity ILIKE ? OR details::text ILIKE ?)'; $l = '%' . get('s') . '%'; array_push($p, $l, $l, $l, $l); }
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', get('from'))) { $where .= ' AND created_at >= CAST(? AS date)'; $p[] = get('from'); }
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', get('to'))) { $where .= ' AND created_at < CAST(? AS date) + 1'; $p[] = get('to'); }
[$data, $total, $page, $per] = paged("SELECT * FROM audit_logs WHERE $where ORDER BY id DESC", $p, 50);
page_start('Audit Trail');
echo '<form class="row g-2 mb-3" method="get"><input type="hidden" name="r" value="audit">' . f_input('s', 'Search action / user / details', get('s'), 'text', '', 'col-md-4') . f_input('from', 'From', get('from'), 'date', '', 'col-md-2') . f_input('to', 'To', get('to'), 'date', '', 'col-md-2') . '<div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary">Filter</button></div></form>';
echo '<div class="card p-3"><div class="table-responsive"><table class="table table-sm" style="font-size:.85rem"><thead><tr><th>When</th><th>User</th><th>Action</th><th>Entity</th><th>Details</th><th>IP</th></tr></thead><tbody>';
foreach ($data as $d) echo '<tr><td class="text-nowrap">' . h(substr($d['created_at'], 0, 19)) . '</td><td>' . h($d['user_name']) . '</td><td>' . h($d['action']) . '</td><td>' . h($d['entity']) . '</td><td class="small">' . h($d['details']) . '</td><td>' . h($d['ip']) . '</td></tr>';
echo '</tbody></table></div>' . pager($total, $page, $per) . '</div>';
page_end();
