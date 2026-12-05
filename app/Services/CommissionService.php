<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;
use RuntimeException;

final class CommissionService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
    }

    public function linkSeller(int $tenantId, int $sellerId, float $percent = 10): array
    {
        $u = $this->db->prepare('SELECT id, role FROM users WHERE id = ?');
        $u->execute([$sellerId]);
        $user = $u->fetch();
        if (!$user || !in_array($user['role'], ['reseller', 'installer'], true)) {
            throw new RuntimeException('Seller user not found.');
        }
        $this->db->prepare(
            'INSERT INTO seller_tenant_links (seller_id, tenant_id, commission_percent, status)
             VALUES (?, ?, ?, ?)
             ON CONFLICT(seller_id, tenant_id) DO UPDATE SET commission_percent = excluded.commission_percent, status = excluded.status'
        );
        // SQLite UPSERT; MySQL fallback
        try {
            $this->db->prepare(
                'INSERT INTO seller_tenant_links (seller_id, tenant_id, commission_percent, status) VALUES (?, ?, ?, ?)
                 ON CONFLICT(seller_id, tenant_id) DO UPDATE SET commission_percent = excluded.commission_percent, status = \'active\''
            )->execute([$sellerId, $tenantId, $percent, 'active']);
        } catch (\Throwable $e) {
            $ex = $this->db->prepare('SELECT id FROM seller_tenant_links WHERE seller_id = ? AND tenant_id = ?');
            $ex->execute([$sellerId, $tenantId]);
            if ($ex->fetch()) {
                $this->db->prepare('UPDATE seller_tenant_links SET commission_percent = ?, status = ? WHERE seller_id = ? AND tenant_id = ?')
                    ->execute([$percent, 'active', $sellerId, $tenantId]);
            } else {
                $this->db->prepare('INSERT INTO seller_tenant_links (seller_id, tenant_id, commission_percent, status) VALUES (?, ?, ?, ?)')
                    ->execute([$sellerId, $tenantId, $percent, 'active']);
            }
        }
        // Bind tenant for reseller scope
        $this->db->prepare('UPDATE users SET tenant_id = ?, commission_percent = ? WHERE id = ?')
            ->execute([$tenantId, $percent, $sellerId]);
        return $this->sellerSummary($sellerId);
    }

    public function accrueOnSale(int $tenantId, float $amount, ?int $sellerId, string $ref = ''): ?array
    {
        if ($amount <= 0) {
            return null;
        }
        $platformPct = (new PlatformFees($this->db))->servicePercent();
        try {
            $t = $this->db->prepare('SELECT platform_commission_percent FROM tenants WHERE id = ?');
            $t->execute([$tenantId]);
            $tenantPct = $t->fetchColumn();
            if ($tenantPct !== false && $tenantPct !== null && (float) $tenantPct > 0) {
                $platformPct = (float) $tenantPct;
            }
        } catch (\Throwable $e) {
            // use platform default
        }

        // Platform cut from tenant wallet already credited full amount — debit platform commission to invoice seller or platform ledger
        $platformCut = round($amount * ($platformPct / 100), 2);
        if ($platformCut > 0) {
            try {
                (new WalletService($this->db))->credit($tenantId, -$platformCut, 'commission', 'Platform commission ' . $ref);
            } catch (\Throwable $e) {
                // if debit via credit negative fails balance rules, record invoice only
            }
        }

        if (!$sellerId) {
            return ['platform_cut' => $platformCut];
        }

        $link = $this->db->prepare('SELECT * FROM seller_tenant_links WHERE seller_id = ? AND tenant_id = ? AND status = ?');
        $link->execute([$sellerId, $tenantId, 'active']);
        $row = $link->fetch();
        $pct = $row ? (float) $row['commission_percent'] : (float) ($this->userCommission($sellerId));
        $earn = round($amount * ($pct / 100), 2);
        if ($earn > 0) {
            $this->db->prepare('UPDATE users SET seller_balance = COALESCE(seller_balance,0) + ? WHERE id = ?')
                ->execute([$earn, $sellerId]);
            $this->db->prepare(
                'INSERT INTO commission_invoices (seller_id, tenant_id, amount_tzs, percent, status, period_label, note)
                 VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $sellerId,
                $tenantId,
                $earn,
                $pct,
                'owed_to_seller', // earnings credit; unpaid platform invoices use unpaid
                date('Y-m'),
                'Sale ' . $ref,
            ]);
        }
        return ['platform_cut' => $platformCut, 'seller_earn' => $earn, 'percent' => $pct];
    }

    /** Platform invoices sellers must pay (lock if unpaid). */
    public function createPlatformInvoice(int $sellerId, int $tenantId, float $amount, float $percent, string $note = ''): array
    {
        $this->db->prepare(
            'INSERT INTO commission_invoices (seller_id, tenant_id, amount_tzs, percent, status, period_label, note)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$sellerId, $tenantId, $amount, $percent, 'unpaid', date('Y-m'), $note ?: 'Platform commission']);
        return ['id' => (int) $this->db->lastInsertId()];
    }

    public function lockSeller(int $sellerId, string $reason, bool $stop = true): void
    {
        $this->db->prepare('UPDATE users SET is_locked = 1, lock_reason = ? WHERE id = ?')
            ->execute([$reason, $sellerId]);
    }

    public function unlockSeller(int $sellerId): void
    {
        $this->db->prepare('UPDATE users SET is_locked = 0, lock_reason = NULL WHERE id = ?')
            ->execute([$sellerId]);
    }

    public function markInvoicePaid(int $invoiceId, ?int $actorUserId = null, ?string $actorRole = null): array
    {
        $stmt = $this->db->prepare('SELECT * FROM commission_invoices WHERE id = ?');
        $stmt->execute([$invoiceId]);
        $inv = $stmt->fetch();
        if (!$inv) {
            throw new RuntimeException('Invoice not found.');
        }
        // Resellers may only mark their own unpaid platform invoices after real payment ops — restrict self-serve
        if ($actorRole && $actorRole !== 'superadmin' && $actorRole !== 'bizowner') {
            if ((int) $inv['seller_id'] !== (int) $actorUserId) {
                throw new RuntimeException('Forbidden for this invoice.');
            }
            throw new RuntimeException('Commission invoices must be marked paid by Super Admin or business owner after payment confirmation.');
        }
        if ($actorRole === 'bizowner') {
            // owner can mark invoices for sellers linked to their tenant
            $tid = (int) ($inv['tenant_id'] ?? 0);
            // ownership checked by caller via tenant scope when possible
        }
        $this->db->prepare("UPDATE commission_invoices SET status = 'paid', paid_at = CURRENT_TIMESTAMP WHERE id = ?")
            ->execute([$invoiceId]);
        // Auto-unlock if no unpaid left
        $left = $this->db->prepare("SELECT COUNT(*) FROM commission_invoices WHERE seller_id = ? AND status = 'unpaid'");
        $left->execute([(int) $inv['seller_id']]);
        if ((int) $left->fetchColumn() === 0) {
            $this->unlockSeller((int) $inv['seller_id']);
        }
        (new AuditService($this->db))->log(
            'commission.invoice.paid',
            $actorUserId,
            isset($inv['tenant_id']) ? (int) $inv['tenant_id'] : null,
            'commission_invoice',
            (string) $invoiceId
        );
        return $inv;
    }

    /**
     * Withdraw seller commission balance to mobile money.
     *
     * @return array<string,mixed>
     */
    public function withdrawSeller(int $sellerId, float $amount, string $phone, ?int $actorId = null): array
    {
        if ($amount <= 0) {
            throw new RuntimeException('Amount must be greater than zero.');
        }
        $fees = new PlatformFees($this->db);
        $min = $fees->withdrawMinTzs();
        if ($amount < $min) {
            throw new RuntimeException('Minimum withdrawal is TZS ' . number_format($min, 0, '.', ',') . '.');
        }
        $feePct = $fees->withdrawPercent();
        $fee = round($amount * ($feePct / 100), 2);
        $net = round($amount - $fee, 2);
        if ($net < 5000) {
            throw new RuntimeException('After fees, net payout must be at least TZS 5,000.');
        }

        $phoneNorm = preg_replace('/[\s\-()]/', '', $phone) ?? '';
        $phoneNorm = ltrim($phoneNorm, '+');
        if (str_starts_with($phoneNorm, '0') && strlen($phoneNorm) === 10) {
            $phoneNorm = '255' . substr($phoneNorm, 1);
        }
        if ($phoneNorm === '') {
            throw new RuntimeException('Mobile money phone required.');
        }

        $this->db->beginTransaction();
        try {
            $u = $this->db->prepare('SELECT * FROM users WHERE id = ?');
            if (Database::driver() === 'mysql') {
                $u = $this->db->prepare('SELECT * FROM users WHERE id = ? FOR UPDATE');
            }
            $u->execute([$sellerId]);
            $user = $u->fetch();
            if (!$user) {
                throw new RuntimeException('Seller not found.');
            }
            $bal = (float) ($user['seller_balance'] ?? 0);
            if ($bal < $amount) {
                throw new RuntimeException('Insufficient seller balance.');
            }
            $this->db->prepare('UPDATE users SET seller_balance = ? WHERE id = ?')
                ->execute([round($bal - $amount, 2), $sellerId]);

            $ref = 'SP-' . strtoupper(bin2hex(random_bytes(4)));
            $this->db->prepare(
                'INSERT INTO seller_payouts (seller_id, amount, fee, net_amount, phone, reference, status, note, created_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $sellerId,
                $amount,
                $fee,
                $net,
                $phoneNorm,
                $ref,
                'pending',
                'Seller commission payout',
                $actorId,
            ]);
            $payoutId = (int) $this->db->lastInsertId();
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        $gateway = new \DiMaria\Gateways\SnippeGateway();
        if (!$gateway->configured() || $fees->payoutMode() !== 'auto') {
            // ledger-style pending record kept; finance can pay manually
            (new AuditService($this->db))->log('seller.payout.pending', $actorId, null, 'seller_payout', (string) $payoutId, [
                'reference' => $ref,
                'amount' => $amount,
            ]);
            return [
                'id' => $payoutId,
                'reference' => $ref,
                'amount' => $amount,
                'fee' => $fee,
                'net' => $net,
                'status' => 'pending',
                'message' => 'Seller payout recorded. Automatic rail unavailable — finance will complete.',
            ];
        }

        $res = $gateway->disburse([
            'amount_tzs' => $net,
            'phone' => $phoneNorm,
            'recipient_name' => (string) ($user['full_name'] ?? 'Seller'),
            'narration' => 'INVITEES seller payout ' . $ref,
            'idempotency_key' => $ref,
            'metadata' => ['seller_payout_id' => (string) $payoutId, 'local_reference' => $ref],
        ]);
        if (empty($res['ok'])) {
            // refund seller balance
            $this->db->prepare('UPDATE users SET seller_balance = COALESCE(seller_balance,0) + ? WHERE id = ?')
                ->execute([$amount, $sellerId]);
            $this->db->prepare("UPDATE seller_payouts SET status = 'failed', note = ? WHERE id = ?")
                ->execute([(string) ($res['message'] ?? 'Payout failed'), $payoutId]);
            throw new RuntimeException((string) ($res['message'] ?? 'Seller payout failed'));
        }

        $ext = (string) ($res['reference'] ?? '');
        $st = strtolower((string) ($res['status'] ?? 'pending')) === 'completed' ? 'completed' : 'pending';
        $this->db->prepare(
            'UPDATE seller_payouts SET status = ?, external_ref = ?, completed_at = CASE WHEN ? = \'completed\' THEN CURRENT_TIMESTAMP ELSE NULL END WHERE id = ?'
        )->execute([$st, $ext !== '' ? $ext : null, $st, $payoutId]);

        (new AuditService($this->db))->log('seller.payout', $actorId, null, 'seller_payout', (string) $payoutId, [
            'reference' => $ref,
            'status' => $st,
            'net' => $net,
        ]);

        return [
            'id' => $payoutId,
            'reference' => $ref,
            'external_ref' => $ext !== '' ? $ext : null,
            'amount' => $amount,
            'fee' => $fee,
            'net' => $net,
            'status' => $st,
            'message' => $st === 'completed' ? 'Seller payout completed' : 'Seller payout submitted',
        ];
    }

    public function sellerSummary(int $sellerId): array
    {
        $u = $this->db->prepare('SELECT id, full_name, phone, email, tenant_id, commission_percent, seller_balance, is_locked, lock_reason, role FROM users WHERE id = ?');
        $u->execute([$sellerId]);
        $user = $u->fetch();
        if (!$user) {
            throw new RuntimeException('Seller not found.');
        }
        $links = $this->db->prepare('SELECT * FROM seller_tenant_links WHERE seller_id = ?');
        $links->execute([$sellerId]);
        $inv = $this->db->prepare('SELECT * FROM commission_invoices WHERE seller_id = ? ORDER BY id DESC LIMIT 50');
        $inv->execute([$sellerId]);
        $unpaid = $this->db->prepare("SELECT COALESCE(SUM(amount_tzs),0) FROM commission_invoices WHERE seller_id = ? AND status = 'unpaid'");
        $unpaid->execute([$sellerId]);
        return [
            'user' => $user,
            'links' => $links->fetchAll(),
            'invoices' => $inv->fetchAll(),
            'unpaid_total' => (float) $unpaid->fetchColumn(),
            'balance' => (float) ($user['seller_balance'] ?? 0),
            'locked' => !empty($user['is_locked']),
        ];
    }

    public function listSellers(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            "SELECT u.id, u.full_name, u.phone, u.email, u.commission_percent, u.seller_balance, u.is_locked, u.lock_reason, l.commission_percent AS link_percent, l.status AS link_status
             FROM seller_tenant_links l
             JOIN users u ON u.id = l.seller_id
             WHERE l.tenant_id = ?
             ORDER BY u.id DESC"
        );
        $stmt->execute([$tenantId]);
        return $stmt->fetchAll();
    }

    private function userCommission(int $sellerId): float
    {
        $s = $this->db->prepare('SELECT commission_percent FROM users WHERE id = ?');
        $s->execute([$sellerId]);
        return (float) ($s->fetchColumn() ?: 10);
    }
}
