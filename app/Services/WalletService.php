<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;
use RuntimeException;

final class WalletService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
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

    public function withdraw(int $tenantId, float $amount, ?int $userId = null, string $note = ''): array
    {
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
            $ins = $this->db->prepare(
                'INSERT INTO wallet_transactions
                 (tenant_id, type, amount, fee, net_amount, balance_after, reference, note, status, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $tenantId,
                'withdraw',
                $amount,
                $fee,
                $net,
                $newBalance,
                $ref,
                $note !== '' ? $note : 'Withdrawal via INVITEES Pay',
                'completed',
                $userId,
            ]);

            $this->db->commit();
            return [
                'reference' => $ref,
                'amount' => $amount,
                'fee' => $fee,
                'fee_percent' => $feePercent,
                'net' => $net,
                'balance' => $newBalance,
            ];
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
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
}
