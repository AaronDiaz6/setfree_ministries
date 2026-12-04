<?php
// Usage: php bin/create-admin.php "Full Name" admin@example.org
// Prompts for the password (hidden on Linux). Also creates the current calendar year as the first financial year if none exists.
declare(strict_types=1);
require __DIR__ . '/../app/lib/core.php';
load_env();
[$self, $name, $email] = $argv + [null, null, null];
if (!$name || !$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) { fwrite(STDERR, "Usage: php bin/create-admin.php \"Full Name\" email\n"); exit(1); }
echo 'Password (min 10 chars, letters + numbers): ';
system('stty -echo 2>/dev/null'); $pw = trim((string) fgets(STDIN)); system('stty echo 2>/dev/null'); echo "\n";
try { password_policy($pw); } catch (UserError $e) { fwrite(STDERR, $e->getMessage() . "\n"); exit(1); }
q('INSERT INTO users (name, email, password_hash, role) VALUES (?,?,?,?)', [$name, strtolower($email), password_hash($pw, PASSWORD_DEFAULT), 'administrator']);
echo "Administrator created.\n";
if (!val('SELECT 1 FROM financial_years LIMIT 1')) {
    $y = date('Y');
    create_financial_year("FY $y", "$y-01-01", "$y-12-31");
    echo "Created financial year FY $y with monthly periods. Adjust under Accounts > Financial years if your school year differs.\n";
}
