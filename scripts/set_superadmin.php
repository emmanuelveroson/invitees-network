<?php
declare(strict_types=1);

/**
 * Upsert the platform super admin.
 * Usage: php scripts/set_superadmin.php
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=UTF-8');
    echo "Forbidden: run from CLI only.\n";
    exit(1);
}
require dirname(__DIR__) . '/config/bootstrap.php';

use DiMaria\Database;

$email = 'emmanuelveroson@gmail.com';
$phone = '255655065009'; // 0655065009
$name = 'Emmanuel Veroson';
$password = 'Password1!@.666';

$pdo = Database::pdo();
$hash = password_hash($password, PASSWORD_DEFAULT);

$existing = $pdo->prepare("SELECT id, email FROM users WHERE role = 'superadmin' ORDER BY id ASC LIMIT 1");
$existing->execute();
$row = $existing->fetch(PDO::FETCH_ASSOC);

if ($row) {
    $pdo->prepare(
        'UPDATE users SET full_name = ?, email = ?, phone = ?, password_hash = ?, is_active = 1, phone_verified_at = COALESCE(phone_verified_at, CURRENT_TIMESTAMP) WHERE id = ?'
    )->execute([$name, $email, $phone, $hash, (int) $row['id']]);
    echo "Updated superadmin id={$row['id']} → {$email}\n";
} else {
    $pdo->prepare(
        'INSERT INTO users (tenant_id, role, full_name, email, phone, password_hash, phone_verified_at, is_active)
         VALUES (NULL, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, 1)'
    )->execute(['superadmin', $name, $email, $phone, $hash]);
    echo "Created superadmin → {$email}\n";
}

// Demote leftover demo superadmin email if a different row still exists
$pdo->prepare(
    "UPDATE users SET role = 'manager', is_active = 0 WHERE role = 'superadmin' AND email <> ? AND email LIKE '%@dimaria.wifi'"
)->execute([$email]);

echo "Done. Login with {$email}\n";
