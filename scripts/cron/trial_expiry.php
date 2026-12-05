<?php
declare(strict_types=1);

/**
 * Legacy cron name — now runs session expiry so existing host schedules stay useful.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI only\n";
    exit(1);
}

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';

use DiMaria\Services\SessionExpiryService;

$res = (new SessionExpiryService())->run();
echo 'INVITEES NETWORK session expiry: customers=' . $res['customers'] . ' sessions=' . $res['sessions'] . "\n";
exit(0);
