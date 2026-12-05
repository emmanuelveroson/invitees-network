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
                $promoId = isset($payload['promo_id']) ? (int) $payload['promo_id'] : 0;
                if ($promoId > 0) {
                    $meta['promo_id'] = $promoId;
                }
                $soldBy = isset($payload['sold_by']) ? (int) $payload['sold_by'] : null;
                try {
                    $ins = $this->db->prepare(
                        'INSERT INTO payments (tenant_id, package_id, gateway, amount_tzs, status, external_ref, phone, meta_json, paid_at, sold_by)
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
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
                        $soldBy,
                    ]);
                } catch (\Throwable $e) {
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
                }
                $paymentId = (int) $this->db->lastInsertId();
                if ($promoId > 0) {
                    try {
                        (new PortalPromoService($this->db))->trackEvent(
                            $tenantId,
                            $promoId,
                            'pay_start',
                            isset($payload['site_id']) ? (int) $payload['site_id'] : null,
                            isset($payload['session_key']) ? (string) $payload['session_key'] : null
                        );
                    } catch (\Throwable $e) {
                    }
                }
                if ($status === 'paid' && $promoId > 0) {
                    try {
                        (new PortalPromoService($this->db))->trackEvent($tenantId, $promoId, 'pay_paid');
                    } catch (\Throwable $e) {
                    }
                }
                return [
                    'payment_id' => $paymentId,
                    'gateway' => $gateway->code(),
                    'reference' => $result['reference'] ?? null,
                    'status' => $status,
                    'message' => $result['message'] ?? 'OK',
                    'push' => $result['push'] ?? null,
                ];
            }
            $errors[] = (string) ($result['message'] ?? 'failed');
        }

        throw new RuntimeException('Payment failed: ' . implode('; ', $errors));
    }

    public function markSnippeWebhook(array $event): ?array
    {
        $data = $event['data'] ?? $event;
        $object = (string) ($data['object'] ?? ($event['object'] ?? ''));
        $eventName = (string) ($event['event'] ?? ($event['type'] ?? ''));
        $reference = (string) ($data['reference'] ?? '');
        $status = (string) ($data['status'] ?? $eventName);

        // Payout / disbursement webhooks
        if (
            $object === 'payout'
            || str_starts_with($eventName, 'payout.')
            || str_starts_with($status, 'payout.')
            || (isset($data['channel']['type']) && (string) $data['channel']['type'] === 'mobile_money' && isset($data['recipient']))
        ) {
            if ($reference === '') {
                return null;
            }
            $wallet = new WalletService($this->db);
            $updated = $wallet->applyPayoutUpdate($reference, $status, $event);
            return $updated ? array_merge(['kind' => 'payout', 'reference' => $reference], $updated) : null;
        }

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
            // Might still be a payout without object tag
            $wallet = new WalletService($this->db);
            $asPayout = $wallet->applyPayoutUpdate($reference, $status, $event);
            return $asPayout ? array_merge(['kind' => 'payout', 'reference' => $reference], $asPayout) : null;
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
            'kind' => 'payment',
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
        $soldBy = isset($payment['sold_by']) ? (int) $payment['sold_by'] : null;
        if ($packageId > 0) {
            $pkg = $this->db->prepare('SELECT duration_minutes FROM packages WHERE id = ? AND tenant_id = ?');
            $pkg->execute([$packageId, $tenantId]);
            $duration = (int) ($pkg->fetchColumn() ?: 60);
            $gen = (new VoucherService($this->db))->generate($tenantId, $packageId, 1, $soldBy ?: null);
            $code = is_array($gen) ? (($gen['codes'][0] ?? null)) : null;
        }

        if ($amount > 0) {
            (new WalletService($this->db))->credit(
                $tenantId,
                $amount,
                'credit',
                'Mobile money payment ' . ($payment['external_ref'] ?? ('#' . $paymentId))
            );
            try {
                (new CommissionService($this->db))->accrueOnSale(
                    $tenantId,
                    $amount,
                    $soldBy ?: null,
                    (string) ($payment['external_ref'] ?? ('#' . $paymentId))
                );
            } catch (\Throwable $e) {
                // commission optional if tables mid-migrate
            }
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
            $settings = (new PortalSettingsService($this->db))->get($tenantId);
            if ($phone !== '' && !empty($settings['sms_auto'])) {
                $brand = (string) ($settings['brand_name'] ?? 'INVITEES NETWORK');
                $tpl = (string) ($settings['sms_template'] ?? 'INVITEES NETWORK: malipo yamethibitishwa. Voucher yako: {code}');
                $msg = str_replace(['{code}', '{brand}'], [$code, $brand], $tpl);
                (new SmsService())->send($phone, $msg);
            }

            $promoId = (int) ($meta['promo_id'] ?? 0);
            if ($promoId > 0) {
                try {
                    (new PortalPromoService($this->db))->trackEvent($tenantId, $promoId, 'pay_paid');
                } catch (\Throwable $e) {
                }
            }
        }

        return ['voucher_code' => $code, 'mikrotik' => $grant];
    }

    public function listOrders(int $tenantId, ?string $status = null, int $limit = 100): array
    {
        $sql = 'SELECT * FROM payments WHERE tenant_id = ?';
        $params = [$tenantId];
        if ($status && $status !== 'all') {
            if ($status === 'attention') {
                $sql .= " AND status IN ('pending','failed')";
            } else {
                $sql .= ' AND status = ?';
                $params[] = $status;
            }
        }
        $sql .= ' ORDER BY id DESC LIMIT ' . max(1, min(500, $limit));
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    public function manageOrder(int $tenantId, int $id, string $op, array $extra = [], ?array $actor = null): array
    {
        $stmt = $this->db->prepare('SELECT * FROM payments WHERE id = ? AND tenant_id = ?');
        $stmt->execute([$id, $tenantId]);
        $pay = $stmt->fetch();
        if (!$pay) {
            throw new RuntimeException('Order not found.');
        }
        $role = (string) ($actor['role'] ?? '');
        return match ($op) {
            'recheck' => $this->syncReference((string) ($pay['external_ref'] ?? '')),
            'fail' => $this->setOrderStatus($id, 'failed'),
            'cancel' => $this->setOrderStatus($id, 'cancelled'),
            'confirm' => $this->forcePaid($id, $actor),
            'refund' => $this->refundPayment($id, (string) ($extra['reason'] ?? ''), $actor),
            'note' => $this->setOrderNote($id, (string) ($extra['note'] ?? '')),
            'set_status' => $this->setOrderStatus($id, (string) ($extra['to'] ?? 'pending')),
            default => throw new RuntimeException('Unknown op'),
        };
    }

    /**
     * Reverse a paid payment: debit wallet, mark refunded, void unused voucher when possible.
     *
     * @param array<string,mixed>|null $actor
     * @return array<string,mixed>
     */
    public function refundPayment(int $paymentId, string $reason = '', ?array $actor = null): array
    {
        $stmt = $this->db->prepare('SELECT * FROM payments WHERE id = ? LIMIT 1');
        $stmt->execute([$paymentId]);
        $pay = $stmt->fetch();
        if (!$pay) {
            throw new RuntimeException('Payment not found.');
        }
        $status = (string) ($pay['status'] ?? '');
        if (!in_array($status, ['paid', 'success', 'completed'], true)) {
            throw new RuntimeException('Only paid payments can be refunded.');
        }
        if (!empty($pay['refunded_at'])) {
            throw new RuntimeException('Payment already refunded.');
        }

        $amount = (float) ($pay['amount_tzs'] ?? 0);
        $tenantId = (int) $pay['tenant_id'];
        $meta = json_decode((string) ($pay['meta_json'] ?? '{}'), true) ?: [];
        $code = (string) ($meta['voucher_code'] ?? '');

        // Debit tenant wallet for original amount (commission already separated)
        (new WalletService($this->db))->credit(
            $tenantId,
            -$amount,
            'debit',
            'Refund payment #' . $paymentId . ($reason !== '' ? (': ' . $reason) : ''),
            isset($actor['id']) ? (int) $actor['id'] : null
        );

        if ($code !== '') {
            try {
                $this->db->prepare(
                    "UPDATE vouchers SET status = 'void' WHERE code = ? AND tenant_id = ? AND status IN ('available','issued')"
                )->execute([$code, $tenantId]);
            } catch (\Throwable $e) {
            }
        }

        try {
            $this->db->prepare(
                "UPDATE payments SET status = 'refunded', refunded_at = CURRENT_TIMESTAMP, refund_amount = ?, note = ? WHERE id = ?"
            )->execute([$amount, $reason !== '' ? $reason : 'Refunded', $paymentId]);
        } catch (\Throwable $e) {
            $meta['refunded'] = true;
            $meta['refund_reason'] = $reason;
            $meta['refund_amount'] = $amount;
            $this->db->prepare("UPDATE payments SET status = 'refunded', meta_json = ? WHERE id = ?")
                ->execute([json_encode($meta), $paymentId]);
        }

        (new AuditService($this->db))->log(
            'payment.refund',
            isset($actor['id']) ? (int) $actor['id'] : null,
            $tenantId,
            'payment',
            (string) $paymentId,
            ['amount' => $amount, 'reason' => $reason]
        );

        return [
            'payment_id' => $paymentId,
            'status' => 'refunded',
            'amount' => $amount,
            'voucher_voided' => $code !== '',
        ];
    }

    private function setOrderStatus(int $id, string $status): array
    {
        $this->db->prepare('UPDATE payments SET status = ? WHERE id = ?')->execute([$status, $id]);
        return ['payment_id' => $id, 'status' => $status];
    }

    private function setOrderNote(int $id, string $note): array
    {
        try {
            $this->db->prepare('UPDATE payments SET note = ? WHERE id = ?')->execute([$note, $id]);
        } catch (\Throwable $e) {
            $stmt = $this->db->prepare('SELECT meta_json FROM payments WHERE id = ?');
            $stmt->execute([$id]);
            $meta = json_decode((string) ($stmt->fetchColumn() ?: '{}'), true) ?: [];
            $meta['note'] = $note;
            $this->db->prepare('UPDATE payments SET meta_json = ? WHERE id = ?')->execute([json_encode($meta), $id]);
        }
        return ['payment_id' => $id, 'note' => $note];
    }

    /** @param array<string,mixed>|null $actor */
    private function forcePaid(int $id, ?array $actor = null): array
    {
        $role = (string) ($actor['role'] ?? '');
        if ($role !== 'superadmin') {
            throw new RuntimeException('Manual confirm is restricted to Super Admin. Use recheck against the payment gateway.');
        }
        $note = trim((string) ($actor['_confirm_note'] ?? ''));
        if ($note === '') {
            // allow when called with explicit note in actor bag from API
        }
        $this->db->prepare("UPDATE payments SET status = 'paid', paid_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$id]);
        $out = $this->fulfillPaidPayment($id) + ['payment_id' => $id, 'status' => 'paid'];
        (new AuditService($this->db))->log(
            'payment.force_paid',
            isset($actor['id']) ? (int) $actor['id'] : null,
            null,
            'payment',
            (string) $id,
            ['note' => $note]
        );
        return $out;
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
