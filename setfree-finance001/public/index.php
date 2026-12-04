<?php
declare(strict_types=1);

require __DIR__ . '/../app/lib/core.php';
require __DIR__ . '/../app/lib/payroll.php';
require __DIR__ . '/../app/lib/ui.php';
load_env();

$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
session_name('sfm_session');
session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
ini_set('session.use_strict_mode', '1');
session_start();

$GLOBALS['csp_nonce'] = base64_encode(random_bytes(16));
header("Content-Security-Policy: default-src 'self'; script-src 'self' https://cdn.jsdelivr.net 'nonce-{$GLOBALS['csp_nonce']}'; "
     . "style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; font-src 'self' https://cdn.jsdelivr.net; img-src 'self' data:; frame-ancestors 'none'; form-action 'self'");
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
if ($https) header('Strict-Transport-Security: max-age=31536000');

// Idle session expiry (30 minutes)
$idle = (int) env('SESSION_IDLE_MINUTES', '30') * 60;
if (user() && time() - ($_SESSION['last'] ?? 0) > $idle) {
    session_unset(); session_destroy(); session_start();
    flash('Your session expired. Please sign in again.', 'warning');
}
if (user()) $_SESSION['last'] = time();

$routes = ['auth', 'dashboard', 'income', 'fees', 'expenses', 'creditors', 'staff', 'payroll', 'reports', 'accounts', 'audit', 'settings', 'files'];
$r = get('r', 'dashboard');
$a = get('a', 'index');
if (!in_array($r, $routes, true) || !preg_match('/^[a-z_]+$/', $a)) { http_response_code(404); exit('Not found'); }

if ($r !== 'auth') require_login();
if (is_post()) csrf_check();

try {
    require __DIR__ . "/../app/controllers/$r.php";
} catch (UserError $e) {
    // Controllers normally catch these themselves and re-render their form.
    flash($e->getMessage(), 'error');
    redirect($_SERVER['HTTP_REFERER'] ?? 'index.php');
} catch (PDOException $e) {
    app_log($e->getMessage());
    $msg = $e->getCode() === '23505'
        ? 'Duplicate record: that receipt, reference or submission already exists.'
        : (env('APP_DEBUG') === '1' ? $e->getMessage() : 'The database rejected this operation. No changes were saved.');
    flash($msg, 'error');
    redirect($_SERVER['HTTP_REFERER'] ?? 'index.php');
} catch (Throwable $e) {
    app_log($e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    exit(env('APP_DEBUG') === '1' ? h($e->getMessage()) : 'Something went wrong. The error has been logged.');
}
