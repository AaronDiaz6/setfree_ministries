<?php
// Administrator only: organization, users, tax rules, income/expense categories, data export.
require_perm('admin');

const EXPORT_TABLES = ['journal_entries', 'journal_lines', 'accounts', 'income_records', 'expenses', 'students', 'fee_invoices', 'fee_payments',
                       'suppliers', 'supplier_bills', 'bill_payments', 'staff', 'payroll_runs', 'payroll_lines', 'audit_logs'];

function set_nav(string $active): void
{
    $tabs = ['index' => 'Organization', 'users' => 'Users', 'tax' => 'Tax rules', 'categories' => 'Categories', 'backup' => 'Backup / export'];
    echo '<ul class="nav nav-pills mb-3">';
    foreach ($tabs as $k => $v) echo '<li class="nav-item"><a class="nav-link py-1' . ($k === $active ? ' active' : '') . '" href="' . h(url('settings', $k)) . '">' . h($v) . '</a></li>';
    echo '</ul>';
}
function pct_in(string $key): string
{
    $v = str_replace('%', '', post($key));
    if (!is_numeric($v) || (float)$v < 0 || (float)$v > 100) throw new UserError('Enter a percentage between 0 and 100.');
    return number_format((float)$v / 100, 4, '.', '');
}

switch ($a) {
    case 'org_save':
        q('UPDATE organization SET name = ?, address = ?, phone = ?, email = ? WHERE id = 1', [post('name') ?: 'SETFREE MINISTRIES EA', post('address') ?: null, post('phone') ?: null, post('email') ?: null]);
        audit('organization_updated'); flash('Saved.'); redirect(url('settings'));

    case 'user_add':
        tx(function () {
            $email = strtolower(post('email'));
            if (!filter_var($email, FILTER_VALIDATE_EMAIL) || post('name') === '') throw new UserError('Name and a valid email are required.');
            if (!isset(ROLES[post('role')])) throw new UserError('Choose a role.');
            password_policy($_POST['password'] ?? '');
            $id = (string) val('INSERT INTO users (name, email, password_hash, role) VALUES (?,?,?,?) RETURNING id', [post('name'), $email, password_hash($_POST['password'], PASSWORD_DEFAULT), post('role')]);
            audit('user_created', 'user', $id, ['email' => $email, 'role' => post('role')]);
        });
        flash('User created.'); redirect(url('settings', 'users'));

    case 'user_update':
        tx(function () {
            $u = row('SELECT * FROM users WHERE id = ?', [post('id')]);
            if (!$u || !isset(ROLES[post('role')])) throw new UserError('Invalid user or role.');
            $active = post('is_active') === '1' ? 1 : 0;
            if ($u['id'] === user()['id'] && (!$active || post('role') !== 'administrator')) throw new UserError('You cannot demote or deactivate your own account.');
            q('UPDATE users SET role = ?, is_active = ? WHERE id = ?', [post('role'), $active, $u['id']]);
            audit('user_updated', 'user', $u['id'], ['role' => post('role'), 'active' => $active]);
        });
        flash('User updated.'); redirect(url('settings', 'users'));

    case 'reset_link':
        $link = tx(function () {
            $u = row('SELECT * FROM users WHERE id = ? AND is_active', [post('id')]);
            if (!$u) throw new UserError('User not found.');
            $token = bin2hex(random_bytes(24));
            q("INSERT INTO password_resets (user_id, token_hash, expires_at, created_by) VALUES (?,?, now() + interval '1 hour', ?)", [$u['id'], hash('sha256', $token), user()['id']]);
            audit('password_reset_issued', 'user', $u['id']);
            $base = rtrim(env('APP_URL', (($_SERVER['HTTPS'] ?? '') ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? 'localhost')), '/');
            return $base . '/index.php?r=auth&a=reset&token=' . $token;
        });
        flash('One-time reset link (valid 1 hour, shown once): ' . $link, 'warning'); redirect(url('settings', 'users'));

    case 'users':
        page_start('Users'); set_nav('users');
        echo '<div class="card p-3 mb-3"><h6>Add user</h6><form method="post" class="row g-2" action="' . h(url('settings', 'user_add')) . '">' . csrf_field() . f_input('name', 'Name', '', 'text', 'required', 'col-md-3') . f_input('email', 'Email', '', 'email', 'required', 'col-md-3') . f_select('role', 'Role', ROLES, '', 'required', 'col-md-2') . f_input('password', 'Initial password (min 10, letters+numbers)', '', 'password', 'required autocomplete="new-password"', 'col-md-3') . '<div class="col-md-1 d-flex align-items-end"><button class="btn btn-primary">Add</button></div></form></div>';
        echo '<div class="card p-3"><div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Active</th><th>Last login</th><th></th></tr></thead><tbody>';
        foreach (rows('SELECT * FROM users ORDER BY name') as $u) {
            echo '<tr><td>' . h($u['name']) . '</td><td>' . h($u['email']) . '</td><td>';
            $fid = 'u' . $u['id'];
            echo '<form id="' . h($fid) . '" method="post" action="' . h(url('settings', 'user_update')) . '">' . csrf_field() . '<input type="hidden" name="id" value="' . h($u['id']) . '"></form>';
            echo '<select form="' . h($fid) . '" class="form-select form-select-sm" name="role">';
            foreach (ROLES as $k => $v) echo '<option value="' . h($k) . '"' . ($k === $u['role'] ? ' selected' : '') . '>' . h($v) . '</option>';
            echo '</select></td><td><select form="' . h($fid) . '" class="form-select form-select-sm" name="is_active"><option value="1"' . ($u['is_active'] ? ' selected' : '') . '>Yes</option><option value="0"' . ($u['is_active'] ? '' : ' selected') . '>No</option></select></td><td class="small">' . h(substr((string)$u['last_login_at'], 0, 16)) . '</td><td class="text-nowrap"><button form="' . h($fid) . '" class="btn btn-sm btn-outline-primary">Save</button> ' . btn_post(url('settings', 'reset_link'), 'Reset link', 'btn-outline-secondary', 'Issue a one-time password reset link?', ['id' => $u['id']]) . '</td></tr>';
        }
        echo '</tbody></table></div></div>';
        page_end();
        break;

    case 'tax_add':
        tx(function () {
            if (post('name') === '') throw new UserError('Name the rule set.');
            $bands = [];
            foreach (preg_split('/\R/', trim($_POST['bands'] ?? '')) as $ln) {
                if (trim($ln) === '') continue;
                $parts = array_map('trim', explode(',', $ln));
                if (count($parts) !== 3 || !is_numeric($parts[0]) || !is_numeric(str_replace('%', '', $parts[1])) || !is_numeric($parts[2])) throw new UserError("Bad band line: $ln (use: lower_bound, rate %, base_tax)");
                $bands[] = [from_cents(to_cents($parts[0])), number_format((float)str_replace('%', '', $parts[1]) / 100, 4, '.', ''), from_cents(to_cents($parts[2]))];
            }
            if (!$bands) throw new UserError('Enter at least one PAYE band.');
            $id = (string) val('INSERT INTO tax_rule_sets (name, effective_from, effective_to, nssf_employee_rate, nssf_employer_rate, paye_deducts_lst, surcharge_threshold, surcharge_rate, source_note)
                                VALUES (?,?,?,?,?,?,?,?,?) RETURNING id', [post('name'), date_in('effective_from'), post('effective_to') ?: null, pct_in('nssf_ee'), pct_in('nssf_er'), post('paye_deducts_lst') === '1' ? 1 : 0,
                post('surcharge_threshold') !== '' ? amount_in('surcharge_threshold', false) : null, post('surcharge_rate') !== '' ? pct_in('surcharge_rate') : null, post('source_note') ?: null]);
            foreach ($bands as $b) q('INSERT INTO paye_bands (rule_set_id, lower_bound, rate, base_tax) VALUES (?,?,?,?)', [$id, $b[0], $b[1], $b[2]]);
            audit('tax_rules_added', 'tax_rule_set', $id);
        });
        flash('Rule set saved as UNVERIFIED. Check it, then verify it.'); redirect(url('settings', 'tax'));

    case 'tax_verify':
        q('UPDATE tax_rule_sets SET is_verified = ?, verified_by = ?, verified_at = now() WHERE id = ?', [post('verify') === '1' ? 1 : 0, user()['id'], post('id')]);
        audit(post('verify') === '1' ? 'tax_rules_verified' : 'tax_rules_unverified', 'tax_rule_set', post('id'));
        flash('Updated.'); redirect(url('settings', 'tax'));

    case 'tax':
        page_start('Tax rules'); set_nav('tax');
        echo '<div class="alert alert-warning">Statutory rates change. Only mark a rule set <strong>verified</strong> after confirming it against current URA (PAYE, LST) and NSSF guidance for the periods it covers. Payroll refuses to run without a verified set.</div>';
        echo '<div class="card p-3 mb-3"><h6>New rule set</h6><form method="post" class="row g-2" action="' . h(url('settings', 'tax_add')) . '">' . csrf_field();
        echo f_input('name', 'Name', '', 'text', 'required', 'col-md-4') . f_input('effective_from', 'Effective from', '', 'date', 'required', 'col-md-2') . f_input('effective_to', 'Effective to (blank = open)', '', 'date', '', 'col-md-2') . f_select('paye_deducts_lst', 'Subtract LST before PAYE?', ['1' => 'Yes (workbook method)', '0' => 'No'], '0', '', 'col-md-4', false);
        echo f_input('nssf_ee', 'NSSF employee %', '5', 'text', 'required', 'col-md-2') . f_input('nssf_er', 'NSSF employer %', '10', 'text', 'required', 'col-md-2') . f_input('surcharge_threshold', 'PAYE surcharge above (monthly UGX, optional)', '', 'text', '', 'col-md-4') . f_input('surcharge_rate', 'Surcharge %', '', 'text', '', 'col-md-2');
        echo f_text('bands', 'Monthly PAYE bands, one per line: lower_bound, rate %, base_tax   (tax = base_tax + rate x (income - lower_bound))', "0, 0, 0\n235000, 10, 0\n335000, 20, 10000\n410000, 30, 25000") . f_input('source_note', 'Source / verified against', '', 'text', '', 'col-md-12') . '<div class="col-12"><button class="btn btn-primary">Save rule set</button></div></form></div>';
        foreach (rows('SELECT * FROM tax_rule_sets ORDER BY effective_from DESC') as $t) {
            echo '<div class="card p-3 mb-2"><div class="d-flex justify-content-between flex-wrap"><div><strong>' . h($t['name']) . '</strong> ' . ($t['is_verified'] ? '<span class="badge text-bg-success">Verified</span>' : '<span class="badge text-bg-danger">Unverified</span>') . '<div class="small text-muted">From ' . h($t['effective_from']) . ' to ' . h($t['effective_to'] ?? 'open') . ' &middot; NSSF ' . ($t['nssf_employee_rate'] * 100) . '% / ' . ($t['nssf_employer_rate'] * 100) . '% &middot; LST ' . ($t['paye_deducts_lst'] ? 'subtracted before PAYE' : 'not subtracted') . '</div><div class="small">' . h($t['source_note']) . '</div></div>';
            echo btn_post(url('settings', 'tax_verify'), $t['is_verified'] ? 'Unverify' : 'Mark verified', $t['is_verified'] ? 'btn-outline-secondary' : 'btn-success', $t['is_verified'] ? '' : 'Confirm you have checked these rates against current statutory rules?', ['id' => $t['id'], 'verify' => $t['is_verified'] ? '0' : '1']) . '</div><div class="small mt-1">Bands: ';
            foreach (rows('SELECT * FROM paye_bands WHERE rule_set_id = ? ORDER BY lower_bound', [$t['id']]) as $b) echo '[' . fmt($b['lower_bound']) . '+: ' . ($b['rate'] * 100) . '% + ' . fmt($b['base_tax']) . '] ';
            echo '</div></div>';
        }
        page_end();
        break;

    case 'income_cat_add':
        tx(function () {
            $code = '4' . str_pad((string) ((int) val("SELECT coalesce(max(substr(code,2)::int),199) + 1 FROM accounts WHERE type = 'income' AND code ~ '^4[2-9][0-9]{2}$'")), 3, '0', STR_PAD_LEFT);
            if (post('name') === '' || !in_array(post('grp'), ['school', 'donation', 'other'], true)) throw new UserError('Name and group are required.');
            $acc = (string) val("INSERT INTO accounts (code, name, type) VALUES (?, ?, 'income') RETURNING id", [$code, post('name')]);
            $id = (string) val('INSERT INTO income_categories (code, name, grp, account_id) VALUES (?,?,?,?) RETURNING id', ['INC-' . $code, post('name'), post('grp'), $acc]);
            audit('income_category_added', 'income_category', $id, ['account' => $code]);
        });
        flash('Income category added.'); redirect(url('settings', 'categories'));

    case 'head_add':
        tx(function () {
            if (!preg_match('/^\d{3}$/', post('code')) || post('name') === '') throw new UserError('Head code must be 3 digits and a name is required.');
            $acc = (string) val("INSERT INTO accounts (code, name, type) VALUES (?, ?, 'expense') RETURNING id", ['5' . post('code'), post('name')]);
            $id = (string) val('INSERT INTO expense_heads (code, name, account_id) VALUES (?,?,?) RETURNING id', [post('code'), post('name'), $acc]);
            audit('expense_head_added', 'expense_head', $id);
        });
        flash('Expense head added.'); redirect(url('settings', 'categories'));

    case 'item_add':
        tx(function () {
            if (!uuid_ok(post('head_id')) || post('name') === '') throw new UserError('Choose a head and enter an item name.');
            $id = (string) val('INSERT INTO expense_items (head_id, name) VALUES (?,?) RETURNING id', [post('head_id'), post('name')]);
            audit('expense_item_added', 'expense_item', $id);
        });
        flash('Expense item added.'); redirect(url('settings', 'categories'));

    case 'categories':
        page_start('Categories'); set_nav('categories');
        echo '<div class="row g-3"><div class="col-lg-6"><div class="card p-3 mb-3"><h6>New income category</h6><form method="post" class="row g-2" action="' . h(url('settings', 'income_cat_add')) . '">' . csrf_field() . f_input('name', 'Name', '', 'text', 'required', 'col-md-6') . f_select('grp', 'Group', ['school' => 'School (Other Income)', 'donation' => 'Donation', 'other' => 'Other'], 'school', '', 'col-md-4', false) . '<div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary">Add</button></div></form></div>';
        echo '<div class="card p-3"><h6>Income categories</h6><table class="table table-sm">';
        foreach (rows('SELECT c.*, a.code AS acode FROM income_categories c JOIN accounts a ON a.id = c.account_id ORDER BY a.code') as $c) echo '<tr><td>' . h($c['acode']) . '</td><td>' . h($c['name']) . '</td><td>' . h($c['grp']) . '</td></tr>';
        echo '</table></div></div><div class="col-lg-6"><div class="card p-3 mb-3"><h6>New expense head</h6><form method="post" class="row g-2" action="' . h(url('settings', 'head_add')) . '">' . csrf_field() . f_input('code', 'Code (3 digits)', '', 'text', 'required pattern="\d{3}"', 'col-md-3') . f_input('name', 'Name', '', 'text', 'required', 'col-md-6') . '<div class="col-md-3 d-flex align-items-end"><button class="btn btn-primary">Add</button></div></form></div>';
        echo '<div class="card p-3 mb-3"><h6>New expense item</h6><form method="post" class="row g-2" action="' . h(url('settings', 'item_add')) . '">' . csrf_field() . f_select('head_id', 'Head', opts("SELECT id, code || ' - ' || name FROM expense_heads ORDER BY code"), '', 'required', 'col-md-5') . f_input('name', 'Item name', '', 'text', 'required', 'col-md-5') . '<div class="col-md-2 d-flex align-items-end"><button class="btn btn-primary">Add</button></div></form></div>';
        echo '<div class="card p-3"><h6>Expense heads</h6><table class="table table-sm">';
        foreach (rows('SELECT h.code, h.name, (SELECT count(*) FROM expense_items i WHERE i.head_id = h.id) AS n FROM expense_heads h ORDER BY h.code') as $h) echo '<tr><td>' . h($h['code']) . '</td><td>' . h($h['name']) . '</td><td>' . (int)$h['n'] . ' items</td></tr>';
        echo '</table></div></div></div>';
        page_end();
        break;

    case 'export':
        $t = get('table');
        if (!in_array($t, EXPORT_TABLES, true)) { http_response_code(400); exit('Unknown table'); }
        audit('data_exported', 'table', $t);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $t . '-' . date('Ymd-His') . '.csv"');
        $out = fopen('php://output', 'w');
        $st = db()->query("SELECT * FROM $t"); // $t is whitelisted above
        $first = true;
        while ($r = $st->fetch()) {
            if ($first) { fputcsv($out, array_keys($r)); $first = false; }
            // neutralise spreadsheet formula injection
            fputcsv($out, array_map(fn($v) => is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false && !is_numeric($v) ? "'" . $v : $v, $r));
        }
        fclose($out);
        exit;

    case 'backup':
        page_start('Backup / export'); set_nav('backup');
        echo '<div class="card p-3 mb-3"><h6>Full database backup</h6><p class="mb-0">Use <code>pg_dump</code> (or the Supabase dashboard backups) for a complete, restorable backup; see README &gt; Backups. The CSV exports below are for reporting and safekeeping of individual record sets.</p></div>';
        echo '<div class="card p-3"><h6>Export records (CSV)</h6><div class="d-flex flex-wrap gap-2">';
        foreach (EXPORT_TABLES as $t) echo '<a class="btn btn-outline-primary btn-sm" href="' . h(url('settings', 'export', ['table' => $t])) . '">' . h($t) . '</a>';
        echo '</div></div>';
        page_end();
        break;

    default:
        $o = row('SELECT * FROM organization WHERE id = 1') ?: [];
        page_start('Settings'); set_nav('index');
        echo '<div class="card p-3"><form method="post" class="row g-2" action="' . h(url('settings', 'org_save')) . '">' . csrf_field() . f_input('name', 'Organization name', $o['name'] ?? 'SETFREE MINISTRIES EA', 'text', 'required', 'col-md-6') . f_input('phone', 'Phone', $o['phone'] ?? '', 'text', '', 'col-md-3') . f_input('email', 'Email', $o['email'] ?? '', 'email', '', 'col-md-3') . f_input('address', 'Address', $o['address'] ?? '', 'text', '', 'col-md-12') . '<div class="col-12"><button class="btn btn-primary">Save</button></div></form></div>';
        page_end();
}
