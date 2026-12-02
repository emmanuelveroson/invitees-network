<?php
declare(strict_types=1);

/**
 * Live notify/payment smoke test.
 * Usage: php scripts/test_notify.php
 */
require dirname(__DIR__) . '/config/bootstrap.php';

use DiMaria\Gateways\SnippeGateway;
use DiMaria\Services\MailService;
use DiMaria\Services\PaymentService;
use DiMaria\Services\SmsService;

$phone = '+255655065009';
$email = 'emmanuelveroson@gmail.com';

echo "=== SMS ===\n";
$sms = (new SmsService())->send(
    $phone,
    'INVITEES NETWORK test: SMS channel OK. ' . date('H:i:s')
);
echo json_encode($sms, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n\n";

echo "=== EMAIL ===\n";
$mail = (new MailService())->send(
    $email,
    'INVITEES NETWORK — channel test',
    '<p>Habari Emmanuel,</p><p>This is a live email test from INVITEES NETWORK.</p><p>Time: ' . date('c') . '</p>',
    'INVITEES NETWORK email channel test at ' . date('c')
);
echo json_encode($mail, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n\n";

echo "=== SNIPPE USSD (TZS 500 package charge) ===\n";
$snippe = new SnippeGateway();
$charge = $snippe->charge([
    'amount_tzs' => 500,
    'phone' => $phone,
    'customer_name' => 'Emmanuel Veroson',
    'email' => $email,
    'tenant_id' => 1,
    'package_id' => 1,
    'order_id' => 'INV-TEST-' . time(),
    'description' => 'INVITEES NETWORK test package',
    'idempotency_key' => 'invussd' . substr((string) time(), -8),
]);
echo json_encode($charge, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n\n";

if (!empty($charge['ok']) && !empty($charge['reference'])) {
    // Persist via PaymentService so portal/status can track it
    try {
        $svc = new PaymentService();
        // Record manually if charge path already returned ok from gateway only
        $pdo = DiMaria\Database::pdo();
        $pdo->prepare(
            'INSERT INTO payments (tenant_id, package_id, gateway, amount_tzs, status, external_ref, phone, meta_json)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            1,
            1,
            'snippe',
            500,
            (($charge['status'] ?? '') === 'pending') ? 'pending' : 'paid',
            $charge['reference'],
            '255655065009',
            json_encode($charge['raw'] ?? []),
        ]);
        echo "Payment row saved id=" . $pdo->lastInsertId() . "\n";
    } catch (Throwable $e) {
        echo "Payment row note: " . $e->getMessage() . "\n";
    }

    echo "=== SNIPPE PUSH ===\n";
    $push = $snippe->push((string) $charge['reference']);
    echo json_encode($push, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
}

echo "\nDone.\n";
