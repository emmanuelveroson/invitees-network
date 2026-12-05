<?php
declare(strict_types=1);

/**
 * One-time setup: create .env, database schema, and seed accounts.
 * Usage: php scripts/setup.php
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Forbidden: run from CLI only.\n";
    exit(1);
}

$root = dirname(__DIR__);
require_once $root . '/config/bootstrap.php';

use DiMaria\Database;

echo "INVITEES NETWORK setup\n=======================\n";

$envPath = $root . '/.env';
if (!is_file($envPath)) {
    copy($root . '/.env.example', $envPath);
    echo "Created .env from .env.example\n";
    dimaria_load_env($envPath);
} else {
    echo ".env already exists\n";
}

$driver = (string) env('DB_DRIVER', 'sqlite');
$schemaFile = $driver === 'sqlite'
    ? $root . '/sql/schema.sqlite.sql'
    : $root . '/sql/schema.sql';

if (!is_file($schemaFile)) {
    fwrite(STDERR, "Schema file missing: {$schemaFile}\n");
    exit(1);
}

$pdo = Database::pdo();
\DiMaria\Services\SchemaMigrator::run($pdo);
$sql = file_get_contents($schemaFile);
if ($sql === false) {
    fwrite(STDERR, "Unable to read schema.\n");
    exit(1);
}

if ($driver === 'sqlite') {
    $pdo->exec($sql);
} else {
    foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
        if ($statement === '' || str_starts_with($statement, '--') || str_starts_with($statement, 'SET ')) {
            if (str_starts_with(strtoupper($statement), 'SET ')) {
                $pdo->exec($statement);
            }
            continue;
        }
        $pdo->exec($statement);
    }
}
echo "Schema applied ({$driver})\n";

require_once $root . '/scripts/seed.php';
echo "Done. Start API with: php -S 0.0.0.0:8080 -t . router.php\n";
