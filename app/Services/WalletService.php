<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use DiMaria\Gateways\SnippeGateway;
use PDO;
use RuntimeException;

final class WalletService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
        SchemaMigrator::run($this->db);
    }

    public function balance(int $tenantId): float
    {
        $stmt = $this->db->prepare('SELECT wallet_balance FROM tenants WHERE id = ?');
        $stmt->execute([$tenantId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('Tenant not found.');
        }
        return (float) $row['wallet_balance'];
    }

    public function history(int $tenantId, int $limit = 50): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM wallet_transactions WHERE tenant_id = ? ORDER BY id DESC LIMIT ?'
        );
        $stmt->bindValue(1, $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * @return array<string,mixed>
     */
    public function withdraw(
        int $tenantId,
        float $amount,
        ?int $userId = null,
        string $note = '',
        ?string $phone = null,
        ?string $recipientName = null
    ): array {
        if ($amount <= 0) {
            throw new RuntimeException('Amount must be greater than zero.');
        }

        $fees = new PlatformFees($this->db);
        $min = $fees->withdrawMinTzs();
        if ($amount < $min) {
            throw new RuntimeException('Minimum withdrawal is TZS ' . number_format($min, 0, '.', ',') . '.');
        }

        $feePercent = $fees->withdrawPercent();
        $fee = round($amount * ($feePercent / 100), 2);
        $net = round($amount - $fee, 2);
        if ($net < 5000 && $fees->payoutMode() === 'auto') {
            throw new RuntimeException('After fees, net payout must be at least TZS 5,000 for mobile money.');
        }

        $payoutPhone = $this->normalizePhone((string) ($phone ?? ''));
        $actor = $this->loadUser($userId);
        if ($payoutPhone === '' && $actor) {
            $payoutPhone = $this->normalizePhone((string) ($actor['phone'] ?? ''));
        }
        $name = trim((string) ($recipientName ?? ''));
        if ($name === '' && $actor) {
            $name = (string) ($actor['full_name'] ?? 'Business Owner');
        }
        if ($name === '') {
            $name = 'Business Owner';
        }

        $mode = $fees->payoutMode();
        $auto = $mode === 'auto';
        $approvalMin = $fees->withdrawApprovalMinTzs();
        $needsApproval = $auto && $approvalMin > 0 && $amount >= $approvalMin;
        if ($auto && $payoutPhone === '') {
            throw new RuntimeException('Mobile money phone is required for automatic payout.');
        }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('SELECT wallet_balance FROM tenants WHERE id = ?');
            if (Database::driver() === 'mysql') {
                $stmt = $this->db->prepare('SELECT wallet_balance FROM tenants WHERE id = ? FOR UPDATE');
            }
            $stmt->execute([$tenantId]);
            $row = $stmt->fetch();
            if (!$row) {
                throw new RuntimeException('Tenant not found.');
            }
            $balance = (float) $row['wallet_balance'];
            if ($balance < $amount) {
                throw new RuntimeException('Insufficient wallet balance.');
            }

            $newBalance = round($balance - $amount, 2);
            $this->db->prepare('UPDATE tenants SET wallet_balance = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                ->execute([$newBalance, $tenantId]);

            $ref = 'WD-' . strtoupper(bin2hex(random_bytes(4)));
            if ($needsApproval) {
                $status = 'pending_approval';
            } elseif ($auto) {
                $status = 'pending';
            } else {
                $status = 'completed';
            }
            $noteText = $note !== '' ? $note : ($needsApproval
                ? 'Awaiting finance approval before mobile money payout'
                : ($auto ? 'Automatic mobile money payout' : 'Withdrawal recorded (ledger)'));

            $ins = $this->db->prepare(
                'INSERT INTO wallet_transactions
                 (tenant_id, type, amount, fee, net_amount, balance_after, reference, note, status, created_by, payout_phone, external_ref, payout_meta)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL)'
            );
            $ins->execute([
                $tenantId,
                'withdraw',
                $amount,
                $fee,
                $net,
                $newBalance,
                $ref,
                $noteText,
                $status,
                $userId,
                $payoutPhone !== '' ? $payoutPhone : null,
            ]);
            $txId = (int) $this->db->lastInsertId();

            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        $result = [
            'id' => $txId,
            'reference' => $ref,
            'amount' => $amount,
            'fee' => $fee,
            'fee_percent' => $feePercent,
            'net' => $net,
            'balance' => $newBalance,
            'status' => $status,
            'payout_mode' => $mode,
            'payout_phone' => $payoutPhone !== '' ? $payoutPhone : null,
            'external_ref' => null,
            'message' => $auto
                ? 'Withdrawal submitted for automatic mobile money payout.'
                : 'Withdrawal recorded on ledger.',
        ];

        (new AuditService($this->db))->log(
            'wallet.withdraw',
            $userId,
            $tenantId,
            'wallet_transaction',
            (string) $txId,
            [
                'reference' => $ref,
                'amount' => $amount,
                'net' => $net,
                'mode' => $mode,
                'phone' => $payoutPhone,
            ]
        );

        if ($needsApproval) {
            $result['message'] = 'Withdrawal awaiting finance approval (amount at/above threshold).';
            $this->notifyWithdraw($tenantId, $actor, $result, null);
            return $result;
        }

        if (!$auto) {
            $this->notifyWithdraw($tenantId, $actor, $result, true);
            return $result;
        }

        return $this->disbursePendingWithdraw($txId, $tenantId, $amount, $net, $ref, $payoutPhone, $name, $actor, $result);
    }

    /**
     * Approve a pending_approval withdrawal and start mobile-money payout.
     *
     * @return array<string,mixed>
     */
    public function approveWithdraw(int $txId, int $approverId): array
    {
        $stmt = $this->db->prepare("SELECT * FROM wallet_transactions WHERE id = ? AND type = 'withdraw' LIMIT 1");
        $stmt->execute([$txId]);
        $tx = $stmt->fetch();
        if (!$tx) {
            throw new RuntimeException('Withdrawal not found.');
        }
        if ((string) ($tx['status'] ?? '') !== 'pending_approval') {
            throw new RuntimeException('Withdrawal is not awaiting approval.');
        }

        $this->db->prepare(
            "UPDATE wallet_transactions SET status = 'pending', note = ?, payout_meta = ? WHERE id = ?"
        )->execute([
            trim((string) ($tx['note'] ?? '') . ' | approved'),
            json_encode(['approved_by' => $approverId, 'approved_at' => date('c')], JSON_UNESCAPED_UNICODE),
            $txId,
        ]);

        (new AuditService($this->db))->log(
            'wallet.withdraw.approve',
            $approverId,
            (int) $tx['tenant_id'],
            'wallet_transaction',
            (string) $txId
        );

        $actor = $this->loadUser(isset($tx['created_by']) ? (int) $tx['created_by'] : null);
        $name = $actor['full_name'] ?? 'Business Owner';
        $result = [
            'id' => $txId,
            'reference' => (string) $tx['reference'],
            'amount' => (float) $tx['amount'],
            'fee' => (float) $tx['fee'],
            'net' => (float) $tx['net_amount'],
            'status' => 'pending',
            'payout_phone' => $tx['payout_phone'] ?? null,
        ];

        return $this->disbursePendingWithdraw(
            $txId,
            (int) $tx['tenant_id'],
            (float) $tx['amount'],
            (float) $tx['net_amount'],
            (string) $tx['reference'],
            (string) ($tx['payout_phone'] ?? ''),
            (string) $name,
            $actor,
            $result
        );
    }

    /** Reject pending_approval and refund wallet. */
    public function rejectWithdraw(int $txId, int $actorId, string $reason = ''): array
    {
        $stmt = $this->db->prepare("SELECT * FROM wallet_transactions WHERE id = ? AND type = 'withdraw' LIMIT 1");
        $stmt->execute([$txId]);
        $tx = $stmt->fetch();
        if (!$tx || (string) ($tx['status'] ?? '') !== 'pending_approval') {
            throw new RuntimeException('Withdrawal is not awaiting approval.');
        }
        $this->failAndRefund(
            $txId,
            (int) $tx['tenant_id'],
            (float) $tx['amount'],
            $reason !== '' ? $reason : 'Rejected by finance',
            ['rejected_by' => $actorId]
        );
        (new AuditService($this->db))->log(
            'wallet.withdraw.reject',
            $actorId,
            (int) $tx['tenant_id'],
            'wallet_transaction',
            (string) $txId,
            ['reason' => $reason]
        );
        return ['id' => $txId, 'status' => 'failed'];
    }

    /** @return list<array<string,mixed>> */
    public function pendingApprovals(int $limit = 50): array
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM wallet_transactions WHERE type = 'withdraw' AND status = 'pending_approval' ORDER BY id DESC LIMIT ?"
        );
        $stmt->bindValue(1, max(1, min(200, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /**
     * @param array<string,mixed>|null $actor
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function disbursePendingWithdraw(
        int $txId,
        int $tenantId,
        float $amount,
        float $net,
        string $ref,
        string $payoutPhone,
        string $name,
        ?array $actor,
        array $result
    ): array {
        $gateway = new SnippeGateway();
        if (!$gateway->configured()) {
            $this->failAndRefund($txId, $tenantId, $amount, 'Payout gateway not configured');
            throw new RuntimeException('Automatic payout is enabled but the payout gateway is not configured.');
        }

        $bal = $gateway->balance();
        $available = (int) ($bal['available'] ?? 0);
        $floatMin = (new PlatformFees($this->db))->floatAlertMinTzs();
        if ($available > 0 && $available < (int) round($net)) {
            $this->failAndRefund($txId, $tenantId, $amount, 'Insufficient payout float');
            throw new RuntimeException('Payout float is too low. Top up the payment balance and try again.');
        }
        if ($available > 0 && $available < $floatMin) {
            // soft alert — still attempt if enough for this payout
            (new AuditService($this->db))->log('payments.float.low', null, null, 'float', (string) $available, [
                'available' => $available,
                'threshold' => $floatMin,
            ]);
        }

        $payout = $gateway->disburse([
            'amount_tzs' => $net,
            'phone' => $payoutPhone,
            'recipient_name' => $name,
            'narration' => 'INVITEES withdraw ' . $ref,
            'idempotency_key' => $ref,
            'metadata' => [
                'wallet_tx_id' => (string) $txId,
                'tenant_id' => (string) $tenantId,
                'local_reference' => $ref,
            ],
        ]);

        if (empty($payout['ok'])) {
            $msg = (string) ($payout['message'] ?? 'Payout failed');
            $this->failAndRefund($txId, $tenantId, $amount, $msg);
            $this->notifyWithdraw($tenantId, $actor, array_merge($result, ['status' => 'failed', 'message' => $msg]), false);
            throw new RuntimeException($msg);
        }

        $ext = (string) ($payout['reference'] ?? '');
        $remoteStatus = strtolower((string) ($payout['status'] ?? 'pending'));
        $finalStatus = $remoteStatus === 'completed' ? 'completed' : 'pending';
        $meta = json_encode($payout['raw'] ?? $payout, JSON_UNESCAPED_UNICODE);
        $this->db->prepare(
            'UPDATE wallet_transactions SET status = ?, external_ref = ?, payout_meta = ? WHERE id = ?'
        )->execute([$finalStatus, $ext !== '' ? $ext : null, $meta, $txId]);

        $result['status'] = $finalStatus;
        $result['external_ref'] = $ext !== '' ? $ext : null;
        $result['message'] = $finalStatus === 'completed'
            ? 'Mobile money payout completed.'
            : 'Mobile money payout submitted. You will be notified when it completes.';

        if ($finalStatus === 'completed') {
            $this->notifyWithdraw($tenantId, $actor, $result, true);
        } else {
            $this->notifyWithdraw($tenantId, $actor, $result, null);
        }

        return $result;
    }

    /**
     * Apply payout webhook / status sync for a wallet withdrawal.
     *
     * @return array<string,mixed>|null
     */
    public function applyPayoutUpdate(string $externalRef, string $status, array $event = []): ?array
    {
        $status = strtolower(trim($status));
        if (str_starts_with($status, 'payout.')) {
            $status = substr($status, strlen('payout.'));
        }

        $stmt = $this->db->prepare(
            "SELECT * FROM wallet_transactions WHERE external_ref = ? AND type = 'withdraw' LIMIT 1"
        );
        $stmt->execute([$externalRef]);
        $tx = $stmt->fetch();
        if (!$tx) {
            // Fallback: metadata local_reference inside event
            $meta = $event['data']['metadata'] ?? ($event['metadata'] ?? []);
            $local = (string) ($meta['local_reference'] ?? '');
            if ($local !== '') {
                $stmt = $this->db->prepare(
                    "SELECT * FROM wallet_transactions WHERE reference = ? AND type = 'withdraw' LIMIT 1"
                );
                $stmt->execute([$local]);
                $tx = $stmt->fetch();
            }
        }
        if (!$tx) {
            return null;
        }

        $current = (string) ($tx['status'] ?? '');
        if (in_array($current, ['completed', 'failed', 'cancelled'], true) && $current === $status) {
            return ['id' => (int) $tx['id'], 'status' => $current, 'unchanged' => true];
        }

        if ($status === 'completed' && $current !== 'completed') {
            $this->db->prepare(
                'UPDATE wallet_transactions SET status = ?, payout_meta = ? WHERE id = ?'
            )->execute(['completed', json_encode($event, JSON_UNESCAPED_UNICODE), (int) $tx['id']]);
            (new AuditService($this->db))->log(
                'wallet.payout.completed',
                isset($tx['created_by']) ? (int) $tx['created_by'] : null,
                (int) $tx['tenant_id'],
                'wallet_transaction',
                (string) $tx['id'],
                ['external_ref' => $externalRef]
            );
            $actor = $this->loadUser(isset($tx['created_by']) ? (int) $tx['created_by'] : null);
            $this->notifyWithdraw((int) $tx['tenant_id'], $actor, [
                'reference' => $tx['reference'],
                'net' => (float) $tx['net_amount'],
                'amount' => (float) $tx['amount'],
                'status' => 'completed',
                'payout_phone' => $tx['payout_phone'] ?? null,
            ], true);
            return ['id' => (int) $tx['id'], 'status' => 'completed'];
        }

        if (in_array($status, ['failed', 'reversed', 'cancelled'], true) && $current === 'pending') {
            $this->failAndRefund(
                (int) $tx['id'],
                (int) $tx['tenant_id'],
                (float) $tx['amount'],
                'Payout ' . $status,
                $event
            );
            $actor = $this->loadUser(isset($tx['created_by']) ? (int) $tx['created_by'] : null);
            $this->notifyWithdraw((int) $tx['tenant_id'], $actor, [
                'reference' => $tx['reference'],
                'net' => (float) $tx['net_amount'],
                'amount' => (float) $tx['amount'],
                'status' => 'failed',
                'message' => 'Payout ' . $status,
                'payout_phone' => $tx['payout_phone'] ?? null,
            ], false);
            return ['id' => (int) $tx['id'], 'status' => 'failed'];
        }

        return ['id' => (int) $tx['id'], 'status' => $current];
    }

    public function credit(int $tenantId, float $amount, string $type = 'credit', string $note = '', ?int $userId = null): void
    {
        // Normalize legacy 'sale' → credit for MySQL ENUM safety
        if ($type === 'sale') {
            $type = 'credit';
        }
        if (!in_array($type, ['credit', 'debit', 'withdraw', 'fee', 'commission'], true)) {
            $type = 'credit';
        }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('SELECT wallet_balance FROM tenants WHERE id = ?');
            $stmt->execute([$tenantId]);
            $row = $stmt->fetch();
            if (!$row) {
                throw new RuntimeException('Tenant not found.');
            }
            $delta = $amount;
            if ($type === 'commission' && $amount < 0) {
                $type = 'debit';
                $delta = abs($amount);
                $newBalance = round((float) $row['wallet_balance'] - $delta, 2);
                if ($newBalance < 0) {
                    $newBalance = 0.0;
                }
                $storeAmount = $delta;
                $net = -$delta;
            } elseif ($amount < 0) {
                $type = 'debit';
                $delta = abs($amount);
                $newBalance = round((float) $row['wallet_balance'] - $delta, 2);
                $storeAmount = $delta;
                $net = -$delta;
            } else {
                $newBalance = round((float) $row['wallet_balance'] + $amount, 2);
                $storeAmount = $amount;
                $net = $amount;
            }
            $this->db->prepare('UPDATE tenants SET wallet_balance = ? WHERE id = ?')->execute([$newBalance, $tenantId]);
            $this->db->prepare(
                'INSERT INTO wallet_transactions
                 (tenant_id, type, amount, fee, net_amount, balance_after, reference, note, status, created_by)
                 VALUES (?, ?, ?, 0, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $tenantId,
                $type,
                $storeAmount,
                $net,
                $newBalance,
                strtoupper($type) . '-' . bin2hex(random_bytes(3)),
                $note,
                'completed',
                $userId,
            ]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function failAndRefund(int $txId, int $tenantId, float $amount, string $reason, array $event = []): void
    {
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('SELECT status, amount FROM wallet_transactions WHERE id = ?');
            if (Database::driver() === 'mysql') {
                $stmt = $this->db->prepare('SELECT status, amount FROM wallet_transactions WHERE id = ? FOR UPDATE');
            }
            $stmt->execute([$txId]);
            $tx = $stmt->fetch();
            if (!$tx || (string) $tx['status'] === 'failed') {
                $this->db->commit();
                return;
            }
            if (!in_array((string) $tx['status'], ['pending', 'pending_approval'], true)) {
                $this->db->commit();
                return;
            }

            $balStmt = $this->db->prepare('SELECT wallet_balance FROM tenants WHERE id = ?');
            if (Database::driver() === 'mysql') {
                $balStmt = $this->db->prepare('SELECT wallet_balance FROM tenants WHERE id = ? FOR UPDATE');
            }
            $balStmt->execute([$tenantId]);
            $bal = (float) ($balStmt->fetchColumn() ?: 0);
            $restored = round($bal + $amount, 2);
            $this->db->prepare('UPDATE tenants SET wallet_balance = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?')
                ->execute([$restored, $tenantId]);
            $this->db->prepare(
                'UPDATE wallet_transactions SET status = ?, note = ?, balance_after = ?, payout_meta = ? WHERE id = ?'
            )->execute([
                'failed',
                'Payout failed: ' . $reason . ' (refunded)',
                $restored,
                json_encode($event !== [] ? $event : ['reason' => $reason], JSON_UNESCAPED_UNICODE),
                $txId,
            ]);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        (new AuditService($this->db))->log(
            'wallet.payout.failed',
            null,
            $tenantId,
            'wallet_transaction',
            (string) $txId,
            ['reason' => $reason]
        );
    }

    /**
     * @param array<string,mixed>|null $actor
     * @param array<string,mixed> $result
     * @param bool|null $ok true=pass, false=fail, null=submitted
     */
    private function notifyWithdraw(int $tenantId, ?array $actor, array $result, ?bool $ok): void
    {
        if (!$actor) {
            return;
        }
        $phone = $this->normalizePhone((string) ($actor['phone'] ?? ''));
        $email = trim((string) ($actor['email'] ?? ''));
        $ref = (string) ($result['reference'] ?? '');
        $net = number_format((float) ($result['net'] ?? 0), 0, '.', ',');
        if ($ok === true) {
            $subject = 'Withdrawal paid - INVITEES NETWORK';
            $text = "Withdrawal {$ref} succeeded. Net TZS {$net} sent to mobile money.";
        } elseif ($ok === false) {
            $subject = 'Withdrawal failed - INVITEES NETWORK';
            $text = 'Withdrawal ' . $ref . ' failed. ' . ((string) ($result['message'] ?? 'Funds were returned to your wallet.'));
        } else {
            $subject = 'Withdrawal submitted - INVITEES NETWORK';
            $text = "Withdrawal {$ref} submitted. Net TZS {$net} is being sent to mobile money.";
        }

        (new NotificationService($this->db))->alert(
            [
                'user_id' => isset($actor['id']) ? (int) $actor['id'] : null,
                'phone' => $phone !== '' ? $phone : null,
                'email' => $email !== '' ? $email : null,
            ],
            $subject,
            $text
        );
    }

    private function loadUser(?int $userId): ?array
    {
        if (!$userId) {
            return null;
        }
        try {
            $stmt = $this->db->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
            $stmt->execute([$userId]);
            $row = $stmt->fetch();
            return $row ?: null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/[\s\-()]/', '', $phone) ?? '';
        $phone = ltrim($phone, '+');
        if (str_starts_with($phone, '0') && strlen($phone) === 10) {
            return '255' . substr($phone, 1);
        }
        if (str_starts_with($phone, '255') === false && preg_match('/^\d{9}$/', $phone)) {
            return '255' . $phone;
        }
        return $phone;
    }
}
