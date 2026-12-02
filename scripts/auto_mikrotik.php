<?php
declare(strict_types=1);

/**
 * Auto-register / refresh MikroTik from env and optionally provision portal + poll.
 *
 * Env:
 *   MIKROTIK_HOST=192.168.88.1   (or host:8728)
 *   MIKROTIK_USER=admin
 *   MIKROTIK_PASS=...
 *   MIKROTIK_TENANT_ID=1
 *   MIKROTIK_NAME=Core-Auto
 *   MIKROTIK_AUTO_PROVISION=true
 */

require_once dirname(__DIR__) . '/config/bootstrap.php';

use DiMaria\Database;
use DiMaria\Services\RouterService;

$host = trim((string) env('MIKROTIK_HOST', ''));
if ($host === '') {
    echo "MIKROTIK_HOST not set — skip auto MikroTik\n";
    exit(0);
}

$user = trim((string) env('MIKROTIK_USER', 'admin'));
$pass = (string) env('MIKROTIK_PASS', '');
$tenantId = (int) env('MIKROTIK_TENANT_ID', 1);
$name = trim((string) env('MIKROTIK_NAME', 'Core-Auto'));
$autoProvision = (bool) env('MIKROTIK_AUTO_PROVISION', true);

$pdo = Database::pdo();
$svc = new RouterService($pdo);

// Ensure tenant exists
$t = $pdo->prepare('SELECT id FROM tenants WHERE id = ?');
$t->execute([$tenantId]);
if (!$t->fetch()) {
    $first = $pdo->query('SELECT id FROM tenants ORDER BY id ASC LIMIT 1')->fetchColumn();
    if ($first) {
        $tenantId = (int) $first;
    } else {
        fwrite(STDERR, "No tenant for MikroTik auto-register\n");
        exit(1);
    }
}

$existing = $pdo->prepare('SELECT * FROM routers WHERE tenant_id = ? AND host = ? LIMIT 1');
$existing->execute([$tenantId, $host]);
$row = $existing->fetch();

if ($row) {
    $pdo->prepare(
        'UPDATE routers SET name = ?, api_user = ?, api_pass_enc = ?, vendor = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
    )->execute([$name, $user, $pass, 'mikrotik', (int) $row['id']]);
    $router = $svc->get((int) $row['id']);
    echo "Updated MikroTik router #{$row['id']} ({$host})\n";
} else {
    $router = $svc->create($tenantId, [
        'name' => $name,
        'host' => $host,
        'api_user' => $user,
        'api_pass' => $pass,
        'vendor' => 'mikrotik',
    ]);
    echo "Created MikroTik router #{$router['id']} ({$host})\n";
}

$full = $svc->get((int) $router['id']);
if ($full) {
    $health = $svc->pollOne($full);
    echo "Poll: {$health['message']}\n";
    if ($autoProvision) {
        $portal = rtrim((string) env('APP_URL', ''), '/') . '/pages/portal.html?tenant_id=' . $tenantId;
        $prov = $svc->clientFor($full)->pushHotspotDefaults($portal);
        echo "Provision: {$prov['message']}\n";
    }
}

echo "MikroTik auto done\n";
