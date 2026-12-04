<?php
declare(strict_types=1);

define('APP_ROOT', dirname(__DIR__, 2));
date_default_timezone_set('Africa/Kampala');

class UserError extends Exception {}

const METHODS = ['cash' => 'Cash', 'bank' => 'Bank', 'mobile_money' => 'Mobile Money'];
const METHOD_ACCOUNT = ['cash' => '1010', 'bank' => '1020', 'mobile_money' => '1030'];
const TERMS = ['Term 1', 'Term 2', 'Term 3', 'Full Year'];
const ROLES = [
    'administrator'   => 'Administrator',
    'finance_manager' => 'Finance Manager',
    'finance_staff'   => 'Finance Staff',
    'auditor'         => 'Auditor',
];
const PERMS = [
    'view'     => ['administrator', 'finance_manager', 'finance_staff', 'auditor'],
    'record'   => ['administrator', 'finance_manager', 'finance_staff'], // enter income, fees, drafts, bills
    'approve'  => ['administrator', 'finance_manager'],                  // approve, pay, reverse, journals
    'payroll'  => ['administrator', 'finance_manager'],                  // staff + payroll changes
    'admin'    => ['administrator'],                                     // users, settings, backups
];

/* ---------- environment ---------- */
function load_env(): void
{
    $f = APP_ROOT . '/.env';
    if (!is_file($f)) return;
    foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) continue;
        [$k, $v] = explode('=', $line, 2);
        $v = trim($v);
        if (strlen($v) >= 2 && ($v[0] === '"' || $v[0] === "'") && substr($v, -1) === $v[0]) $v = substr($v, 1, -1);
        $_ENV[trim($k)] = $v;
    }
}
function env(string $k, ?string $d = null): ?string
{
    return $_ENV[$k] ?? (getenv($k) !== false ? getenv($k) : $d);
}

/* ---------- database ---------- */
function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=%s',
        env('DB_HOST', 'localhost'), env('DB_PORT', '5432'), env('DB_NAME', 'postgres'), env('DB_SSLMODE', 'require'));
    $pdo = new PDO($dsn, env('DB_USER', 'postgres'), env('DB_PASSWORD', ''), [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        // emulated prepares keep this working through Supabase's transaction pooler.
        // Never pass PHP false as a parameter; use 0/1.
        PDO::ATTR_EMULATE_PREPARES   => true,
    ]);
    return $pdo;
}
function q(string $sql, array $p = []): PDOStatement { $s = db()->prepare($sql); $s->execute($p); return $s; }
function rows(string $sql, array $p = []): array { return q($sql, $p)->fetchAll(); }
function row(string $sql, array $p = []): ?array { $r = q($sql, $p)->fetch(); return $r === false ? null : $r; }
function val(string $sql, array $p = []): mixed { $r = q($sql, $p)->fetch(PDO::FETCH_NUM); return $r === false ? null : $r[0]; }
function tx(callable $fn): mixed
{
    $pdo = db();
    if ($pdo->inTransaction()) return $fn();
    $pdo->beginTransaction();
    try { $r = $fn(); $pdo->commit(); return $r; }
    catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function uuid_ok(?string $s): bool { return $s !== null && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $s) === 1; }

/* ---------- money (integer cents; no floats in accounting maths) ---------- */
function to_cents(mixed $v): int
{
    $s = str_replace([',', ' '], '', trim((string)$v));
    if ($s === '') return 0;
    if (!preg_match('/^-?\d+(\.\d{1,2})?$/', $s)) throw new UserError("Invalid amount: $v");
    return (int) round(((float)$s) * 100);
}
function from_cents(int $c): string { return number_format($c / 100, 2, '.', ''); }
function amount_in(string $key, bool $positive = true): string
{
    $c = to_cents($_POST[$key] ?? '');
    if ($positive && $c <= 0) throw new UserError('Amount must be greater than zero.');
    if ($c < 0) throw new UserError('Amount cannot be negative.');
    return from_cents($c);
}
function fmt(mixed $n): string
{
    $f = (float)$n;
    return number_format($f, abs($f - round($f)) < 0.005 ? 0 : 2);
}

/* ---------- request helpers ---------- */
function h(mixed $s): string { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function redirect(string $url): never { header('Location: ' . $url); exit; }
function url(string $r, string $a = 'index', array $extra = []): string
{
    return 'index.php?' . http_build_query(array_merge(['r' => $r, 'a' => $a], $extra));
}
function post(string $k, string $d = ''): string { return trim((string)($_POST[$k] ?? $d)); }
function get(string $k, string $d = ''): string { return trim((string)($_GET[$k] ?? $d)); }
function is_post(): bool { return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'; }
function flash(?string $msg = null, string $type = 'success'): array
{
    if ($msg !== null) { $_SESSION['flash'][] = [$type, $msg]; return []; }
    $f = $_SESSION['flash'] ?? []; unset($_SESSION['flash']); return $f;
}
function date_in(string $key): string
{
    $d = post($key);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4)))
        throw new UserError('Please enter a valid date.');
    return $d;
}
function method_in(string $key = 'method'): string
{
    $m = post($key);
    if (!isset(METHODS[$m])) throw new UserError('Choose a payment method.');
    return $m;
}
function client_token(): string { return bin2hex(random_bytes(16)); }

/* ---------- CSRF ---------- */
function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function csrf_field(): string { return '<input type="hidden" name="_csrf" value="' . h(csrf_token()) . '">'; }
function csrf_check(): void
{
    $t = $_POST['_csrf'] ?? '';
    if (!is_string($t) || !hash_equals(csrf_token(), $t)) { http_response_code(419); exit('Security token expired. Go back, refresh the page and try again.'); }
}

/* ---------- auth ---------- */
function user(): ?array { return $_SESSION['user'] ?? null; }
function can(string $perm): bool { return user() && in_array(user()['role'], PERMS[$perm] ?? [], true); }
function require_login(): void
{
    if (!user()) redirect('index.php?r=auth&a=login');
}
function require_perm(string $perm): void
{
    require_login();
    if (!can($perm)) { http_response_code(403); page_start('Access denied'); echo '<div class="alert alert-danger">Your role does not allow this action.</div>'; page_end(); exit; }
}
function login_attempt(string $email, string $password): void
{
    $u = row('SELECT * FROM users WHERE lower(email) = lower(?)', [$email]);
    if ($u && $u['locked_until'] && strtotime($u['locked_until']) > time())
        throw new UserError('Account temporarily locked. Try again in a few minutes.');
    if (!$u || !$u['is_active'] || !password_verify($password, $u['password_hash'])) {
        if ($u) {
            q('UPDATE users SET failed_attempts = failed_attempts + 1,
                 locked_until = CASE WHEN failed_attempts + 1 >= 5 THEN now() + interval \'15 minutes\' ELSE locked_until END
               WHERE id = ?', [$u['id']]);
        }
        audit('login_failed', 'user', $u['id'] ?? null, ['email' => $email]);
        throw new UserError('Incorrect email or password.');
    }
    q('UPDATE users SET failed_attempts = 0, locked_until = NULL, last_login_at = now() WHERE id = ?', [$u['id']]);
    session_regenerate_id(true);
    $_SESSION['user'] = ['id' => $u['id'], 'name' => $u['name'], 'role' => $u['role'], 'email' => $u['email']];
    $_SESSION['last'] = time();
    audit('login', 'user', $u['id']);
}
function password_policy(string $p): void
{
    if (strlen($p) < 10 || !preg_match('/[A-Za-z]/', $p) || !preg_match('/\d/', $p))
        throw new UserError('Password must be at least 10 characters and contain letters and numbers.');
}

/* ---------- audit ---------- */
function audit(string $action, ?string $entity = null, ?string $entityId = null, array $details = []): void
{
    try {
        q('INSERT INTO audit_logs (user_id, user_name, action, entity, entity_id, details, ip) VALUES (?,?,?,?,?,?,?)', [
            user()['id'] ?? null, user()['name'] ?? null, $action, $entity, $entityId,
            $details ? json_encode($details, JSON_UNESCAPED_UNICODE) : null, $_SERVER['REMOTE_ADDR'] ?? null,
        ]);
    } catch (Throwable $e) { app_log('audit failed: ' . $e->getMessage()); }
}
function app_log(string $m): void
{
    @file_put_contents(APP_ROOT . '/storage/logs/app.log', date('c') . ' ' . $m . "\n", FILE_APPEND);
}

/* ---------- ledger ---------- */
function account_id(string $code): string
{
    static $cache = [];
    if (!isset($cache[$code])) {
        $id = val('SELECT id FROM accounts WHERE code = ? AND is_active', [$code]);
        if (!$id) throw new UserError("Account $code is missing or inactive.");
        $cache[$code] = $id;
    }
    return $cache[$code];
}
/**
 * Post a balanced journal entry. $lines: [['acct'=>'1010','dr'=>'100.00','cr'=>'0','memo'=>..,'item'=>uuid,'class'=>uuid], ...]
 * Runs in a transaction; database triggers re-check balance and open period at COMMIT.
 */
function post_journal(string $date, string $desc, ?string $ref, ?string $srcType, ?string $srcId, array $lines, ?string $reverses = null): string
{
    return tx(function () use ($date, $desc, $ref, $srcType, $srcId, $lines, $reverses) {
        $dr = 0; $cr = 0; $clean = [];
        foreach ($lines as $l) {
            $d = to_cents($l['dr'] ?? 0); $c = to_cents($l['cr'] ?? 0);
            if ($d < 0 || $c < 0) throw new UserError('Negative journal amounts are not allowed.');
            if ($d === 0 && $c === 0) continue;
            if ($d > 0 && $c > 0) throw new UserError('A journal line cannot have both debit and credit.');
            $dr += $d; $cr += $c; $clean[] = [$l, $d, $c];
        }
        if (count($clean) < 2) throw new UserError('A journal entry needs at least two lines.');
        if ($dr !== $cr) throw new UserError('Journal is not balanced: debits ' . fmt($dr / 100) . ' vs credits ' . fmt($cr / 100) . '.');
        $id = (string) val('INSERT INTO journal_entries (entry_no, entry_date, description, reference, source_type, source_id, reverses_id, created_by)
                            VALUES (next_doc_no(\'JV\', CAST(? AS date)), ?, ?, ?, ?, ?, ?, ?) RETURNING id',
            [$date, $date, $desc, $ref ?: null, $srcType, $srcId, $reverses, user()['id'] ?? null]);
        foreach ($clean as [$l, $d, $c]) {
            q('INSERT INTO journal_lines (entry_id, account_id, debit, credit, memo, item_id, class_id) VALUES (?,?,?,?,?,?,?)', [
                $id, account_id($l['acct']), from_cents($d), from_cents($c), $l['memo'] ?? null, $l['item'] ?? null, $l['class'] ?? null,
            ]);
        }
        return $id;
    });
}
/** Reverse a posted entry with an equal and opposite entry (never edits or deletes the original). */
function reverse_journal(string $entryId, string $reason, ?string $date = null): string
{
    return tx(function () use ($entryId, $reason, $date) {
        $e = row('SELECT * FROM journal_entries WHERE id = ? FOR UPDATE', [$entryId]);
        if (!$e) throw new UserError('Journal entry not found.');
        if ($e['status'] !== 'posted' || $e['reverses_id']) throw new UserError('Only an unreversed, original entry can be reversed.');
        $date = $date ?: date('Y-m-d');
        $lines = [];
        foreach (rows('SELECT l.*, a.code FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE entry_id = ?', [$entryId]) as $l) {
            $lines[] = ['acct' => $l['code'], 'dr' => $l['credit'], 'cr' => $l['debit'], 'memo' => 'Reversal: ' . $l['memo'], 'item' => $l['item_id'], 'class' => $l['class_id']];
        }
        $new = post_journal($date, "Reversal of {$e['entry_no']}: $reason", $e['reference'], $e['source_type'], $e['source_id'], $lines, $entryId);
        q('UPDATE journal_entries SET status = \'reversed\', reversed_by_id = ? WHERE id = ?', [$new, $entryId]);
        audit('journal_reversed', 'journal_entry', $entryId, ['reason' => $reason, 'reversal' => $new]);
        return $new;
    });
}
function create_financial_year(string $name, string $start, string $end): string
{
    return tx(function () use ($name, $start, $end) {
        if ($end <= $start) throw new UserError('Financial year must end after it starts.');
        $id = (string) val('INSERT INTO financial_years (name, start_date, end_date) VALUES (?,?,?) RETURNING id', [$name, $start, $end]);
        $d = new DateTimeImmutable($start);
        $last = new DateTimeImmutable($end);
        while ($d <= $last) {
            $pe = min($d->modify('last day of this month'), $last);
            q('INSERT INTO accounting_periods (fy_id, period_start, period_end) VALUES (?,?,?)', [$id, $d->format('Y-m-d'), $pe->format('Y-m-d')]);
            $d = $pe->modify('+1 day');
        }
        return $id;
    });
}
/** Current/selected financial year row (GET fy=uuid, else the open year containing today, else latest). */
function current_fy(): ?array
{
    $id = get('fy');
    if (uuid_ok($id) && ($r = row('SELECT * FROM financial_years WHERE id = ?', [$id]))) return $r;
    return row('SELECT * FROM financial_years ORDER BY (CURRENT_DATE BETWEEN start_date AND end_date) DESC, start_date DESC LIMIT 1');
}
function report_range(): array
{
    $fy = current_fy();
    $from = get('from') ?: ($fy['start_date'] ?? date('Y-01-01'));
    $to = get('to') ?: ($fy ? min($fy['end_date'], date('Y-m-d')) : date('Y-m-d'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to)) { $from = date('Y-01-01'); $to = date('Y-m-d'); }
    return [$fy, $from, $to];
}
function ledger_total(string $type, string $from, string $to): string
{
    $sign = $type === 'income' ? 'l.credit - l.debit' : 'l.debit - l.credit';
    return (string) val("SELECT coalesce(sum($sign),0) FROM journal_lines l JOIN journal_entries e ON e.id = l.entry_id
                          JOIN accounts a ON a.id = l.account_id WHERE a.type = ? AND e.entry_date BETWEEN ? AND ?", [$type, $from, $to]);
}
function org_name(): string { static $n = null; return $n ??= (string)(val('SELECT name FROM organization WHERE id = 1') ?: 'SETFREE MINISTRIES EA'); }

/* ---------- pagination ---------- */
function paged(string $sql, array $p, int $per = 25): array
{
    $page = max(1, (int)($_GET['p'] ?? 1));
    $total = (int) val("SELECT count(*) FROM ($sql) t", $p);
    $data = rows("$sql LIMIT $per OFFSET " . (($page - 1) * $per), $p);
    return [$data, $total, $page, $per];
}
function pager(int $total, int $page, int $per): string
{
    $pages = (int) ceil($total / $per);
    if ($pages <= 1) return '<div class="text-muted small mt-2">' . $total . ' record(s)</div>';
    $q = $_GET; $out = '<nav class="mt-3"><ul class="pagination pagination-sm flex-wrap">';
    for ($i = max(1, $page - 3); $i <= min($pages, $page + 3); $i++) {
        $q['p'] = $i;
        $out .= '<li class="page-item' . ($i === $page ? ' active' : '') . '"><a class="page-link" href="index.php?' . h(http_build_query($q)) . '">' . $i . '</a></li>';
    }
    return $out . '</ul><div class="text-muted small">' . $total . ' record(s), page ' . $page . ' of ' . $pages . '</div></nav>';
}

/* ---------- secure upload ---------- */
function save_upload(string $field): ?string
{
    if (empty($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) return null;
    $f = $_FILES[$field];
    if ($f['error'] !== UPLOAD_ERR_OK) throw new UserError('File upload failed.');
    if ($f['size'] > 5 * 1024 * 1024) throw new UserError('File too large (max 5 MB).');
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
    $ext = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'][$mime] ?? null;
    if (!$ext) throw new UserError('Only PDF, JPG or PNG documents are allowed.');
    $name = bin2hex(random_bytes(16)) . '.' . $ext;
    $dir = APP_ROOT . '/storage/uploads';
    if (!is_dir($dir)) mkdir($dir, 0750, true);
    if (!move_uploaded_file($f['tmp_name'], "$dir/$name")) throw new UserError('Could not store the uploaded file.');
    return $name;
}
