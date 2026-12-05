<?php
declare(strict_types=1);

/**
 * CLI cron: create a database backup.
 * Example (daily 02:15): php scripts/cron/backup_db.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';

use DiMaria\Services\BackupService;

try {
    $meta = (new BackupService())->create(null);
    echo 'OK ' . $meta['file'] . ' (' . $meta['size'] . " bytes)\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL ' . $e->getMessage() . "\n");
    exit(1);
}
