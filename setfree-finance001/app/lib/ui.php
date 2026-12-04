<?php
declare(strict_types=1);

function nav_items(): array
{
    return [
        ['dashboard', 'Dashboard', 'bi-speedometer2', 'view'],
        ['income', 'Income', 'bi-cash-coin', 'view'],
        ['income&group=school', 'Other Income', 'bi-bag-plus', 'view'],
        ['fees', 'School Fees', 'bi-mortarboard', 'view'],
        ['expenses', 'Expenses', 'bi-receipt', 'view'],
        ['creditors', 'Creditors', 'bi-people', 'view'],
        ['staff', 'Staff', 'bi-person-badge', 'view'],
        ['payroll', 'Payroll', 'bi-wallet2', 'view'],
        ['reports', 'Reports', 'bi-graph-up', 'view'],
        ['accounts', 'Accounts', 'bi-journal-text', 'view'],
        ['audit', 'Audit Trail', 'bi-shield-check', 'view'],
        ['settings', 'Settings', 'bi-gear', 'admin'],
    ];
}

function page_start(string $title, bool $print = false): void
{
    $nonce = $GLOBALS['csp_nonce'] ?? '';
    $r = get('r', 'dashboard');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<title>' . h($title) . ' | ' . h(org_name()) . '</title>';
    echo '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">';
    echo '<link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">';
    echo '<link href="assets/css/app.css" rel="stylesheet"></head><body' . ($print ? ' class="print-doc"' : '') . '>';
    if ($print) { echo '<div class="doc-wrap">'; return; }
    echo '<div class="app-shell"><aside class="sidebar" id="sidebar"><div class="brand"><span class="brand-mark">S</span><div><strong>SETFREE</strong><small>MINISTRIES EA</small></div></div><nav>';
    foreach (nav_items() as [$route, $label, $icon, $perm]) {
        if (!can($perm)) continue;
        $base = explode('&', $route)[0];
        $active = $base === $r && (!str_contains($route, 'group') || get('group') === 'school') && !($base === 'income' && !str_contains($route, 'group') && get('group') === 'school');
        echo '<a class="nav-link-s' . ($active ? ' active' : '') . '" href="index.php?r=' . h($route) . '"><i class="bi ' . $icon . '"></i><span>' . h($label) . '</span></a>';
    }
    echo '</nav></aside><div class="main"><header class="topbar"><button class="btn btn-sm btn-outline-secondary d-lg-none" id="menuBtn" type="button"><i class="bi bi-list"></i></button>';
    echo '<div class="fw-semibold">' . h($title) . '</div><div class="ms-auto d-flex align-items-center gap-3"><span class="small text-muted d-none d-md-inline">' . h(user()['name'] ?? '') . ' · ' . h(ROLES[user()['role'] ?? ''] ?? '') . '</span>';
    echo '<a class="btn btn-sm btn-outline-secondary" href="index.php?r=auth&a=logout"><i class="bi bi-box-arrow-right"></i> Logout</a></div></header><main class="content">';
    foreach (flash() as [$type, $msg]) echo '<div class="alert alert-' . ($type === 'error' ? 'danger' : h($type)) . ' alert-dismissible fade show">' . h($msg) . '<button class="btn-close" data-bs-dismiss="alert"></button></div>';
}

function page_end(bool $print = false): void
{
    $nonce = $GLOBALS['csp_nonce'] ?? '';
    echo $print ? '</div>' : '</main></div></div>';
    echo '<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>';
    echo '<script src="assets/js/app.js"></script>';
    foreach ($GLOBALS['page_scripts'] ?? [] as $s) echo '<script nonce="' . h($nonce) . '">' . $s . '</script>';
    echo '</body></html>';
}
function add_script(string $js): void { $GLOBALS['page_scripts'][] = $js; }

/** Print-ready document header carrying the organization name. */
function doc_header(string $title, string $no = '', string $date = ''): void
{
    $o = row('SELECT * FROM organization WHERE id = 1') ?: ['name' => 'SETFREE MINISTRIES EA'];
    echo '<div class="doc-head"><div><h2>' . h(strtoupper($o['name'])) . '</h2><div class="small">' . h(trim(($o['address'] ?? '') . ' ' . ($o['phone'] ?? ''))) . '</div></div>';
    echo '<div class="text-end"><h4>' . h($title) . '</h4>' . ($no ? '<div>No: <strong>' . h($no) . '</strong></div>' : '') . ($date ? '<div>Date: ' . h($date) . '</div>' : '') . '</div></div>';
    echo '<div class="no-print mb-3"><button class="btn btn-primary btn-sm" data-print><i class="bi bi-printer"></i> Print / Save as PDF</button> <a class="btn btn-outline-secondary btn-sm" href="#" data-back>Back</a></div>';
}

/* ----- form helpers ----- */
function f_input(string $name, string $label, mixed $val = '', string $type = 'text', string $attrs = '', string $col = 'col-md-4'): string
{
    $v = $_POST[$name] ?? $val;
    return '<div class="' . $col . '"><label class="form-label small mb-1">' . h($label) . '</label><input class="form-control" type="' . $type . '" name="' . h($name) . '" value="' . h($v) . '" ' . $attrs . '></div>';
}
function f_select(string $name, string $label, array $opts, mixed $sel = '', string $attrs = '', string $col = 'col-md-4', bool $blank = true): string
{
    $sel = (string)($_POST[$name] ?? $sel);
    $o = $blank ? '<option value="">-- select --</option>' : '';
    foreach ($opts as $k => $v) $o .= '<option value="' . h($k) . '"' . ((string)$k === $sel ? ' selected' : '') . '>' . h($v) . '</option>';
    return '<div class="' . $col . '"><label class="form-label small mb-1">' . h($label) . '</label><select class="form-select" name="' . h($name) . '" ' . $attrs . '>' . $o . '</select></div>';
}
function f_text(string $name, string $label, mixed $val = '', string $col = 'col-12'): string
{
    return '<div class="' . $col . '"><label class="form-label small mb-1">' . h($label) . '</label><textarea class="form-control" rows="2" name="' . h($name) . '">' . h($_POST[$name] ?? $val) . '</textarea></div>';
}
function opts(string $sql, array $p = []): array
{
    $o = [];
    foreach (rows($sql, $p) as $r) { $v = array_values($r); $o[$v[0]] = $v[1]; }
    return $o;
}
/** Small POST button (CSRF protected, optional confirm dialog). */
function btn_post(string $action, string $label, string $class = 'btn-outline-secondary', string $confirm = '', array $hidden = []): string
{
    $f = '<form method="post" action="' . h($action) . '" class="d-inline"' . ($confirm ? ' data-confirm="' . h($confirm) . '"' : '') . '>' . csrf_field();
    foreach ($hidden as $k => $v) $f .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    return $f . '<button class="btn btn-sm ' . $class . '">' . h($label) . '</button></form>';
}
function badge(string $s): string
{
    $c = ['posted' => 'success', 'paid' => 'success', 'approved' => 'info', 'pending' => 'warning', 'draft' => 'secondary', 'open' => 'primary',
          'reversed' => 'dark', 'rejected' => 'danger', 'unpaid' => 'warning', 'reviewed' => 'info', 'active' => 'success', 'closed' => 'dark'][$s] ?? 'secondary';
    return '<span class="badge text-bg-' . $c . '">' . h(ucfirst($s)) . '</span>';
}
function range_form(string $r, string $a = 'index', array $extra = []): void
{
    [$fy, $from, $to] = report_range();
    $fys = opts('SELECT id, name FROM financial_years ORDER BY start_date DESC');
    echo '<form class="row g-2 align-items-end mb-3 no-print" method="get"><input type="hidden" name="r" value="' . h($r) . '"><input type="hidden" name="a" value="' . h($a) . '">';
    foreach ($extra as $k => $v) echo '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    echo f_select('fy', 'Financial year', $fys, $fy['id'] ?? '', 'data-reset-dates', 'col-6 col-md-3', false);
    echo f_input('from', 'From', $from, 'date', '', 'col-6 col-md-2') . f_input('to', 'To', $to, 'date', '', 'col-6 col-md-2');
    echo '<div class="col-6 col-md-2"><button class="btn btn-primary w-100">Apply</button></div></form>';
}

/** Head + item selects; items are filtered by the chosen head in the browser (see app.js). */
function f_head_item(?string $head = '', ?string $item = ''): string
{
    $heads = opts('SELECT id, code || \' - \' || name FROM expense_heads WHERE is_active ORDER BY code');
    $out = f_select('head_id', 'Expense head', $heads, $head, 'required data-head-select', 'col-md-3');
    $out .= '<div class="col-md-3"><label class="form-label small mb-1">Item (optional)</label><select class="form-select" name="item_id" data-item-select><option value="">-- none --</option>';
    foreach (rows('SELECT i.id, i.name, i.head_id FROM expense_items i WHERE i.is_active ORDER BY i.name') as $i)
        $out .= '<option value="' . h($i['id']) . '" data-head="' . h($i['head_id']) . '"' . ((string)($_POST['item_id'] ?? $item) === $i['id'] ? ' selected' : '') . '>' . h($i['name']) . '</option>';
    return $out . '</select></div>';
}
/** Validate head/item pair from POST; returns [head row, item id|null]. */
function head_item_in(): array
{
    $head = row('SELECT * FROM expense_heads WHERE id = ? AND is_active', [post('head_id')]);
    if (!$head) throw new UserError('Choose an expense head.');
    $item = post('item_id') ?: null;
    if ($item && !val('SELECT 1 FROM expense_items WHERE id = ? AND head_id = ?', [$item, $head['id']])) throw new UserError('That item does not belong to the chosen expense head.');
    return [$head, $item];
}
