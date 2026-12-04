<?php
// Routes: login, logout, forgot, reset (token link issued by an administrator)

function auth_shell(string $title, callable $body): void
{
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . h($title) . '</title>';
    echo '<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"><link href="assets/css/app.css" rel="stylesheet"></head><body>';
    echo '<div class="login-wrap"><div class="card login-card p-4"><div class="text-center mb-3"><span class="brand-mark mx-auto text-white mb-2">S</span><h4 class="mb-0">SETFREE MINISTRIES EA</h4><div class="text-muted small">Finance Management System</div></div>';
    foreach (flash() as [$t, $m]) echo '<div class="alert alert-' . ($t === 'error' ? 'danger' : h($t)) . '">' . h($m) . '</div>';
    $body();
    echo '</div></div><script src="assets/js/app.js"></script></body></html>';
}

switch ($a) {
    case 'logout':
        if (user()) audit('logout', 'user', user()['id']);
        session_unset(); session_destroy();
        redirect('index.php?r=auth&a=login');

    case 'forgot':
        auth_shell('Forgot password', function () {
            echo '<p class="small">For security, passwords are reset by an administrator. Ask your Setfree Ministries EA finance administrator to issue you a one-time reset link (valid for 1 hour).</p><a href="index.php?r=auth&a=login" class="btn btn-outline-secondary w-100">Back to sign in</a>';
        });
        break;

    case 'reset':
        $token = get('token');
        $hash = hash('sha256', $token);
        $pr = row('SELECT pr.*, u.email FROM password_resets pr JOIN users u ON u.id = pr.user_id
                   WHERE token_hash = ? AND used_at IS NULL AND expires_at > now() AND u.is_active', [$hash]);
        if (!$pr) { flash('This reset link is invalid or has expired.', 'error'); redirect('index.php?r=auth&a=login'); }
        if (is_post()) {
            try {
                $p1 = $_POST['password'] ?? ''; $p2 = $_POST['password2'] ?? '';
                if ($p1 !== $p2) throw new UserError('Passwords do not match.');
                password_policy($p1);
                tx(function () use ($p1, $pr) {
                    q('UPDATE users SET password_hash = ?, failed_attempts = 0, locked_until = NULL WHERE id = ?', [password_hash($p1, PASSWORD_DEFAULT), $pr['user_id']]);
                    q('UPDATE password_resets SET used_at = now() WHERE id = ?', [$pr['id']]);
                });
                audit('password_reset_completed', 'user', $pr['user_id']);
                flash('Password updated. You can sign in now.');
                redirect('index.php?r=auth&a=login');
            } catch (UserError $e) { flash($e->getMessage(), 'error'); redirect('index.php?r=auth&a=reset&token=' . urlencode($token)); }
        }
        auth_shell('Reset password', function () use ($token, $pr) {
            echo '<form method="post" action="index.php?r=auth&a=reset&token=' . h(urlencode($token)) . '">' . csrf_field();
            echo '<p class="small text-muted">Setting a new password for ' . h($pr['email']) . '</p>';
            echo '<div class="mb-2"><label class="form-label small">New password</label><input class="form-control" type="password" name="password" required minlength="10" autocomplete="new-password"></div>';
            echo '<div class="mb-3"><label class="form-label small">Repeat password</label><input class="form-control" type="password" name="password2" required autocomplete="new-password"></div>';
            echo '<button class="btn btn-primary w-100">Save new password</button></form>';
        });
        break;

    case 'login':
    default:
        if (user()) redirect('index.php?r=dashboard');
        if (is_post()) {
            try {
                login_attempt(post('email'), $_POST['password'] ?? '');
                redirect('index.php?r=dashboard');
            } catch (UserError $e) { flash($e->getMessage(), 'error'); redirect('index.php?r=auth&a=login'); }
        }
        auth_shell('Sign in', function () {
            echo '<form method="post" action="index.php?r=auth&a=login">' . csrf_field();
            echo '<div class="mb-2"><label class="form-label small">Email</label><input class="form-control" type="email" name="email" required autofocus autocomplete="username"></div>';
            echo '<div class="mb-3"><label class="form-label small">Password</label><input class="form-control" type="password" name="password" required autocomplete="current-password"></div>';
            echo '<button class="btn btn-primary w-100">Sign in</button></form>';
            echo '<div class="text-center mt-3"><a class="small" href="index.php?r=auth&a=forgot">Forgot password?</a></div>';
        });
}
