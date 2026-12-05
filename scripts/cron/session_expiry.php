<?php
declare(strict_types=1);

/**
 * CLI cron: expire due customer / wifi sessions.
 * Example: php scripts/cron/session_expiry.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';

use DiMaria\Services\SessionExpiryService;

try {
    $res = (new SessionExpiryService())->run();
    echo 'OK customers=' . $res['customers'] . ' sessions=' . $res['sessions'] . "\n";
    exit(0);
} catch (Throwable $e) {
    fwrite(STDERR, 'FAIL ' . $e->getMessage() . "\n");
    exit(1);
}
