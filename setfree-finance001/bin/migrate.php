<?php
// Usage: php bin/migrate.php   (applies database/migrations/*.sql once each, in name order)
declare(strict_types=1);
require __DIR__ . '/../app/lib/core.php';
load_env();
$pdo = db();
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (name text PRIMARY KEY, applied_at timestamptz NOT NULL DEFAULT now())');
$pdo->exec('ALTER TABLE schema_migrations ENABLE ROW LEVEL SECURITY');
$done = array_column(rows('SELECT name FROM schema_migrations'), 'name');
$files = glob(APP_ROOT . '/database/migrations/*.sql');
sort($files);
foreach ($files as $f) {
    $name = basename($f);
    if (in_array($name, $done, true)) { echo "skip   $name\n"; continue; }
    echo "apply  $name ... ";
    $pdo->beginTransaction();
    try {
        $pdo->exec(file_get_contents($f));
        q('INSERT INTO schema_migrations (name) VALUES (?)', [$name]);
        $pdo->commit();
        echo "ok\n";
    } catch (Throwable $e) {
        $pdo->rollBack();
        fwrite(STDERR, "FAILED: " . $e->getMessage() . "\n");
        exit(1);
    }
}
echo "Migrations complete.\n";
