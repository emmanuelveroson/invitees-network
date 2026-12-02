<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use DiMaria\Gateways\PaymentGatewayInterface;
use DiMaria\Gateways\SnippeGateway;
use DiMaria\Gateways\StubGateway;
use PDO;
use RuntimeException;

final class PaymentService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
    }

    public function listGateways(?int $tenantId): array
    {
        if ($tenantId === null) {
            $stmt = $this->db->query('SELECT * FROM payment_gateways WHERE tenant_id IS NULL ORDER BY fallback_order');
            return $stmt->fetchAll();
        }
        $stmt = $this->db->prepare('SELECT * FROM payment_gateways WHERE tenant_id = ? ORDER BY fallback_order');
        $stmt->execute([$tenantId]);
        $rows = $stmt->fetchAll();
        $this->ensureSnippeRow($tenantId, $rows);
        $stmt->execute([$tenantId]);
        return $stmt->fetchAll();
    }

    public function updateGateways(int $tenantId, array $items): void
    {
        $upd = $this->db->prepare(
            'UPDATE payment_gateways
             SET is_enabled = ?, is_primary = ?, fallback_order = ?
             WHERE tenant_id = ? AND code = ?'
        );
        foreach ($items as $item) {
            $upd->execute([
                !empty($item['is_enabled']) ? 1 : 0,
                !empty($item['is_primary']) ? 1 : 0,
                (int) ($item['fallback_order'] ?? 99),
                $tenantId,
                $item['code'],
            ]);
        }
    }

    public function chargeWithFallback(int $tenantId, array $payload): array
    {
        $payload['tenant_id'] = $tenantId;
        $gateways = $this->orderedEnabled($tenantId);
        if (!$gateways) {
            // Prefer Snippe even if not yet in DB row
            $snippe = new SnippeGateway();
            if ($snippe->configured()) {
                $gateways = [['code' => 'snippe']];
            } else {
                throw new RuntimeException('No payment gateway enabled.');
            }
        }

        $errors = [];
        foreach ($gateways as $row) {
            $gateway = $this->makeGateway((string) $row['code']);
            $result = $gateway->charge($payload);
            if (!empty($result['ok'])) {
                $status = (($result['status'] ?? '') === 'pending') ? 'pending' : 'paid';
                $meta = [
                    'raw' => $result['raw'] ?? null,
                    'push' => $result['push'] ?? null,
                ];
                $ins = $this->db->prepare(
                    'INSERT INTO payments (tenant_id, package_id, gateway, amount_tzs, status, external_ref, phone, meta_json, paid_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                $ins->execute([
                    $tenantId,
                    $payload['package_id'] ?? null,
                    $gateway->code(),
                    (int) ($payload['amount_tzs'] ?? 0),
                    $status,
                    $result['reference'] ?? null,
                    $payload['phone'] ?? null,
                    json_encode($meta),
                    $status === 'paid' ? date('Y-m-d H:i:s') : null,
                ]);
                return [
                    'payment_id' => (int) $this->db->lastInsertId(),
                    'gateway' => $gateway->code(),
                    'reference' => $result['reference'] ?? null,
                    'status' => $status,
                    'message' => $result['message'] ?? 'OK',
                    'push' => $result['push'] ?? null,
                ];
            }
            $errors[] = ($result['message'] ?? 'failed') . ' via ' . $gateway->code();
        }

        throw new RuntimeException('All gateways failed: ' . implode('; ', $errors));
    }

    public function markSnippeWebhook(array $event): ?array
    {
        $data = $event['data'] ?? $event;
        $reference = (string) ($data['reference'] ?? '');
        $status = (string) ($data['status'] ?? ($event['event'] ?? ''));
        if (str_starts_with($status, 'payment.')) {
            $status = substr($status, strlen('payment.'));
        }
        if ($reference === '') {
            return null;
        }

        $map = [
            'completed' => 'paid',
            'failed' => 'failed',
            'voided' => 'failed',
            'expired' => 'failed',
            'cancelled' => 'failed',
            'pending' => 'pending',
        ];
        $dbStatus = $map[$status] ?? null;
        if (!$dbStatus) {
            return null;
        }

        $stmt = $this->db->prepare('SELECT * FROM payments WHERE external_ref = ? LIMIT 1');
        $stmt->execute([$reference]);
        $payment = $stmt->fetch();
        if (!$payment) {
            return null;
        }

        $wasPaid = ($payment['status'] ?? '') === 'paid';
        $this->db->prepare(
            'UPDATE payments SET status = ?, paid_at = CASE WHEN ? = \'paid\' THEN CURRENT_TIMESTAMP ELSE paid_at END, meta_json = ? WHERE id = ?'
        )->execute([$dbStatus, $dbStatus, json_encode($event), (int) $payment['id']]);

        $voucherCode = null;
        if ($dbStatus === 'paid' && !$wasPaid) {
            $fulfill = $this->fulfillPaidPayment((int) $payment['id']);
            $voucherCode = $fulfill['voucher_code'] ?? null;
        }

        return [
            'payment_id' => (int) $payment['id'],
            'status' => $dbStatus,
            'reference' => $reference,
            'voucher_code' => $voucherCode,
        ];
    }

    public function syncReference(string $reference): array
    {
        $snippe = new SnippeGateway();
        $remote = $snippe->verify($reference);
        $status = (string) ($remote['status'] ?? 'unknown');
        if ($status === 'completed') {
            $this->markSnippeWebhook([
                'data' => array_merge($remote['data'] ?? [], [
                    'reference' => $reference,
                    'status' => 'completed',
                ]),
            ]);
        } elseif (in_array($status, ['failed', 'voided', 'expired', 'cancelled'], true)) {
            $this->markSnippeWebhook([
                'data' => [
                    'reference' => $reference,
                    'status' => $status,
                ],
            ]);
        }

        $stmt = $this->db->prepare('SELECT * FROM payments WHERE external_ref = ? LIMIT 1');
        $stmt->execute([$reference]);
        $payment = $stmt->fetch() ?: null;
        $meta = [];
        if ($payment && !empty($payment['meta_json'])) {
            $decoded = json_decode((string) $payment['meta_json'], true);
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        }

        return [
            'remote' => $remote,
            'payment' => $payment,
            'voucher_code' => $meta['voucher_code'] ?? null,
        ];
    }

    private function fulfillPaidPayment(int $paymentId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM payments WHERE id = ? LIMIT 1');
        $stmt->execute([$paymentId]);
        $payment = $stmt->fetch();
        if (!$payment) {
            return [];
        }

        $meta = [];
        if (!empty($payment['meta_json'])) {
            $decoded = json_decode((string) $payment['meta_json'], true);
            if (is_array($decoded)) {
                $meta = $decoded;
            }
        }
        if (!empty($meta['voucher_code'])) {
            return ['voucher_code' => $meta['voucher_code']];
        }

        $tenantId = (int) $payment['tenant_id'];
        $packageId = (int) ($payment['package_id'] ?? 0);
        $amount = (float) ($payment['amount_tzs'] ?? 0);
        $code = null;

        $duration = 60;
        if ($packageId > 0) {
            $pkg = $this->db->prepare('SELECT duration_minutes FROM packages WHERE id = ? AND tenant_id = ?');
            $pkg->execute([$packageId, $tenantId]);
            $duration = (int) ($pkg->fetchColumn() ?: 60);
            $codes = (new VoucherService($this->db))->generate($tenantId, $packageId, 1, null);
            $code = $codes[0] ?? null;
        }

        if ($amount > 0) {
            (new WalletService($this->db))->credit(
                $tenantId,
                $amount,
                'sale',
                'Snippe payment ' . ($payment['external_ref'] ?? ('#' . $paymentId))
            );
        }

        $grant = null;
        if ($code) {
            $meta['voucher_code'] = $code;
            $grant = (new RouterService($this->db))->grantSession(
                $tenantId,
                $code,
                $code,
                $duration,
                null,
                'payment:' . ($payment['external_ref'] ?? $paymentId)
            );
            $meta['mikrotik'] = $grant;
            $this->db->prepare('UPDATE payments SET meta_json = ? WHERE id = ?')
                ->execute([json_encode($meta), $paymentId]);

            $phone = (string) ($payment['phone'] ?? '');
            if ($phone !== '') {
                (new SmsService())->send(
                    $phone,
                    "INVITEES NETWORK: malipo yamethibitishwa. Voucher yako: {$code}"
                );
            }
        }

        return ['voucher_code' => $code, 'mikrotik' => $grant];
    }

    private function orderedEnabled(int $tenantId): array
    {
        $this->ensureSnippeRow($tenantId);
        $stmt = $this->db->prepare(
            'SELECT * FROM payment_gateways WHERE tenant_id = ? AND is_enabled = 1 ORDER BY is_primary DESC, fallback_order ASC'
        );
        $stmt->execute([$tenantId]);
        return $stmt->fetchAll();
    }

    private function makeGateway(string $code): PaymentGatewayInterface
    {
        return match ($code) {
            'snippe' => new SnippeGateway(),
            default => new StubGateway($code),
        };
    }

    private function ensureSnippeRow(int $tenantId, ?array $existing = null): void
    {
        if ($existing === null) {
            $stmt = $this->db->prepare('SELECT id FROM payment_gateways WHERE tenant_id = ? AND code = ? LIMIT 1');
            $stmt->execute([$tenantId, 'snippe']);
            if ($stmt->fetch()) {
                return;
            }
        } else {
            foreach ($existing as $row) {
                if (($row['code'] ?? '') === 'snippe') {
                    return;
                }
            }
        }

        $enabled = (new SnippeGateway())->configured() ? 1 : 0;
        $this->db->prepare(
            'INSERT INTO payment_gateways (tenant_id, code, is_enabled, is_primary, fallback_order) VALUES (?, ?, ?, ?, ?)'
        )->execute([$tenantId, 'snippe', $enabled, $enabled, 0]);
    }
}
