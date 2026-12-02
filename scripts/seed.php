<?php
declare(strict_types=1);

use DiMaria\Database;

$pdo = Database::pdo();

$plans = [
    ['starter', 'Starter', 15000, 170000, 200, 1, 1, 2],
    ['business', 'Business', 25000, 280000, 400, 10, 10, 10],
    ['economic', 'Economic', 35000, 399000, 1000, 20, 16, 20],
];
$planStmt = $pdo->prepare(
    'INSERT OR IGNORE INTO plans (code, name, price_monthly, price_annual, customer_limit, router_limit, site_limit, staff_limit)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
);
if (Database::driver() === 'mysql') {
    $planStmt = $pdo->prepare(
        'INSERT IGNORE INTO plans (code, name, price_monthly, price_annual, customer_limit, router_limit, site_limit, staff_limit)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
}
foreach ($plans as $p) {
    $planStmt->execute($p);
}

$exists = $pdo->query("SELECT id FROM users WHERE role = 'superadmin' LIMIT 1")->fetch();
if ($exists) {
    echo "Seed skipped — superadmin already exists\n";
    return;
}

$password = password_hash('Password1!', PASSWORD_DEFAULT);

$pdo->prepare(
    'INSERT INTO users (tenant_id, role, full_name, email, phone, password_hash, phone_verified_at)
     VALUES (NULL, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)'
)->execute(['superadmin', 'INVITEES Super Admin', 'admin@dimaria.wifi', '255700000001', $password]);

$pdo->prepare(
    'INSERT INTO tenants (name, slug, plan_code, status, trial_ends_at, customer_limit, router_limit, site_limit, staff_limit, wallet_balance)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
)->execute([
    'INVITEES Demo Hotspot',
    'mlimani-wifi',
    'business',
    'active',
    date('Y-m-d H:i:s', time() + 30 * 86400),
    400, 10, 10, 10, 150000,
]);
$tenantId = (int) $pdo->lastInsertId();

$pdo->prepare(
    'INSERT INTO users (tenant_id, role, full_name, email, phone, password_hash, phone_verified_at)
     VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)'
)->execute([$tenantId, 'bizowner', 'Halima Owner', 'owner@mlimani.wifi', '255700000002', $password]);

$pdo->prepare(
    'INSERT INTO users (tenant_id, role, full_name, email, phone, password_hash, reference_number, commission_percent, phone_verified_at)
     VALUES (NULL, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)'
)->execute(['installer', 'Juma Agent', 'agent@dimaria.wifi', '255700000003', $password, 'REF-AG-4471', 1.00]);
$agentId = (int) $pdo->lastInsertId();

$pdo->prepare(
    'INSERT INTO agent_installs (agent_id, tenant_id, reference_number, commission_percent, status)
     VALUES (?, ?, ?, ?, ?)'
)->execute([$agentId, $tenantId, 'REF-AG-4471', 1.00, 'active']);
$pdo->prepare('UPDATE tenants SET agent_id = ? WHERE id = ?')->execute([$agentId, $tenantId]);

$pdo->prepare(
    'INSERT INTO users (tenant_id, role, full_name, email, phone, password_hash, phone_verified_at)
     VALUES (?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)'
)->execute([$tenantId, 'reseller', 'Asha Reseller', 'reseller@mlimani.wifi', '255700000004', $password]);

$pkgs = [
    ['Saa 1', 1000, 60, 0],
    ['Saa 3', 2000, 180, 1],
    ['Siku 1', 3000, 1440, 0],
    ['Siku 7', 10000, 10080, 0],
    ['Siku 30', 30000, 43200, 0],
];
$pkgStmt = $pdo->prepare(
    'INSERT INTO packages (tenant_id, name, price_tzs, duration_minutes, is_featured) VALUES (?, ?, ?, ?, ?)'
);
foreach ($pkgs as $p) {
    $pkgStmt->execute([$tenantId, $p[0], $p[1], $p[2], $p[3]]);
}

$gateways = [
    ['snippe', 1, 1, 0],
    ['selcom', 1, 0, 1],
    ['clickpesa', 1, 0, 2],
    ['azampay', 0, 0, 3],
    ['pesapal', 0, 0, 4],
];
$gStmt = $pdo->prepare(
    'INSERT INTO payment_gateways (tenant_id, code, is_enabled, is_primary, fallback_order) VALUES (?, ?, ?, ?, ?)'
);
foreach ($gateways as $g) {
    $gStmt->execute([$tenantId, $g[0], $g[1], $g[2], $g[3]]);
}

$pdo->prepare(
    'INSERT INTO sites (tenant_id, name, location) VALUES (?, ?, ?)'
)->execute([$tenantId, 'Mlimani Campus', 'Dar es Salaam']);
$siteId = (int) $pdo->lastInsertId();

$pdo->prepare(
    'INSERT INTO routers (tenant_id, site_id, name, vendor, host, status, tunnel_status, radius_status, live_sessions, bandwidth_mbps, bandwidth_cap_mbps, last_seen_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)'
)->execute([$tenantId, $siteId, 'Core-RB4011', 'mikrotik', '10.10.0.1', 'online', 'up', 'ok', 42, 85.5, 100]);

echo "Seeded demo accounts (password for all: Password1!)\n";
echo "  Super Admin : admin@dimaria.wifi\n";
echo "  Business    : owner@mlimani.wifi\n";
echo "  Agent       : agent@dimaria.wifi / REF-AG-4471\n";
echo "  Reseller    : reseller@mlimani.wifi\n";
