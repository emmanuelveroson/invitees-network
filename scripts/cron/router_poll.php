<?php
declare(strict_types=1);

/**
 * Poll MikroTik health via RouterOS API and update DB.
 * Cron: every 5 minutes
 *   php /path/to/scripts/cron/router_poll.php
 */

require_once dirname(__DIR__, 2) . '/config/bootstrap.php';

use DiMaria\Database;
use DiMaria\Services\RouterService;

$pdo = Database::pdo();
$svc = new RouterService($pdo);

// Auto-register MikroTik from env before poll
$tenantId = (int) env('MIKROTIK_TENANT_ID', 1);
$svc->ensureEnvRouter($tenantId);

$routers = $pdo->query("SELECT * FROM routers WHERE vendor = 'mikrotik'")->fetchAll();

foreach ($routers as $r) {
    if (trim((string) ($r['host'] ?? '')) === '') {
        echo "Router #{$r['id']} {$r['name']}: skipped (no host)\n";
        continue;
    }
    $health = $svc->pollOne($r);
    echo "Router #{$r['id']} {$r['name']}: {$health['message']}\n";
}
echo 'Polled ' . count($routers) . " router(s)\n";
