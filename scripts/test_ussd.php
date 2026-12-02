<?php
declare(strict_types=1);

require dirname(__DIR__) . '/config/bootstrap.php';

use DiMaria\Database;
use DiMaria\Gateways\SnippeGateway;

$snippe = new SnippeGateway();
$charge = $snippe->charge([
    'amount_tzs' => 500,
    'phone' => '+255655065009',
    'customer_name' => 'Emmanuel Veroson',
    'email' => 'emmanuelveroson@gmail.com',
    'tenant_id' => 1,
    'package_id' => 1,
    'order_id' => 'INV-USSD-' . time(),
    'description' => 'INVITEES NETWORK USSD test',
    'idempotency_key' => 'invu' . substr((string) time(), -10),
]);

echo json_encode($charge, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";

if (!empty($charge['ok']) && !empty($charge['reference'])) {
    $pdo = Database::pdo();
    $pdo->prepare(
        'INSERT INTO payments (tenant_id, package_id, gateway, amount_tzs, status, external_ref, phone, meta_json)
         VALUES (1, 1, ?, 500, ?, ?, ?, ?)'
    )->execute([
        'snippe',
        (($charge['status'] ?? '') === 'pending') ? 'pending' : 'paid',
        $charge['reference'],
        '255655065009',
        json_encode($charge),
    ]);
    echo 'saved payment ref=' . $charge['reference'] . "\n";
}
