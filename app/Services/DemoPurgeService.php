<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;

/**
 * Removes seed / empty test tenants so Super Admin counts match a fresh production start.
 * Never deletes the Super Admin user.
 */
final class DemoPurgeService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
    }

    public function run(): array
    {
        $demoSlugs = ['mlimani-wifi', 'partner', 'partner-1', 'partner-2'];
        $demoEmails = [
            'owner@mlimani.wifi',
            'reseller@mlimani.wifi',
            'agent@invitees.network',
            'agent@dimaria.wifi',
            'admin@dimaria.wifi',
            'admin@invitees.network',
        ];

        $tenants = $this->db->query('SELECT id, name, slug, wallet_balance FROM tenants')->fetchAll();
        $removed = [];
        $zeroed = [];

        foreach ($tenants as $t) {
            $id = (int) $t['id'];
            $slug = (string) ($t['slug'] ?? '');
            $name = (string) ($t['name'] ?? '');
            $isDemo = in_array($slug, $demoSlugs, true)
                || stripos($name, 'demo') !== false
                || strcasecmp($name, 'Partner') === 0;

            if ($isDemo) {
                $this->deleteTenant($id);
                $removed[] = [
                    'id' => $id,
                    'name' => $name,
                    'slug' => $slug,
                    'wallet_was' => (float) ($t['wallet_balance'] ?? 0),
                ];
            } elseif ((float) ($t['wallet_balance'] ?? 0) > 0) {
                // No real payouts yet — clear leftover fake seed balances on remaining tenants
                $pays = $this->db->prepare(
                    "SELECT COUNT(*) FROM payments WHERE tenant_id = ? AND status IN ('paid','success','completed')"
                );
                $pays->execute([$id]);
                $paidCount = (int) $pays->fetchColumn();
                if ($paidCount === 0) {
                    $this->db->prepare('UPDATE tenants SET wallet_balance = 0 WHERE id = ?')->execute([$id]);
                    $zeroed[] = ['id' => $id, 'name' => $name, 'wallet_was' => (float) $t['wallet_balance']];
                }
            }
        }

        // Remove leftover demo non-superadmin users
        foreach ($demoEmails as $email) {
            $stmt = $this->db->prepare("DELETE FROM users WHERE email = ? AND role <> 'superadmin'");
            $stmt->execute([$email]);
        }

        $left = (int) $this->db->query('SELECT COUNT(*) FROM tenants')->fetchColumn();
        $walletSum = (float) $this->db->query('SELECT COALESCE(SUM(wallet_balance),0) FROM tenants')->fetchColumn();

        return [
            'removed_tenants' => $removed,
            'zeroed_wallets' => $zeroed,
            'tenants_remaining' => $left,
            'wallet_balance_all' => $walletSum,
        ];
    }

    private function deleteTenant(int $tenantId): void
    {
        // Order matters when FK RESTRICT exists (vouchers → packages)
        $tables = [
            'ticket_messages' => null, // via tickets
            'tickets' => 'tenant_id',
            'wallet_transactions' => 'tenant_id',
            'payments' => 'tenant_id',
            'vouchers' => 'tenant_id',
            'customers' => 'tenant_id',
            'payment_gateways' => 'tenant_id',
            'packages' => 'tenant_id',
            'routers' => 'tenant_id',
            'sites' => 'tenant_id',
            'agent_installs' => 'tenant_id',
        ];

        // ticket messages for this tenant's tickets
        try {
            $this->db->exec(
                "DELETE FROM ticket_messages WHERE ticket_id IN (SELECT id FROM tickets WHERE tenant_id = {$tenantId})"
            );
        } catch (\Throwable $e) {
            // ignore if table missing
        }

        foreach ($tables as $table => $col) {
            if ($col === null) {
                continue;
            }
            try {
                $this->db->prepare("DELETE FROM {$table} WHERE {$col} = ?")->execute([$tenantId]);
            } catch (\Throwable $e) {
                // continue — some tables may not exist on older installs
            }
        }

        try {
            $this->db->prepare("UPDATE users SET tenant_id = NULL WHERE tenant_id = ? AND role = 'superadmin'")
                ->execute([$tenantId]);
            $this->db->prepare("DELETE FROM users WHERE tenant_id = ?")->execute([$tenantId]);
        } catch (\Throwable $e) {
            // ignore
        }

        $this->db->prepare('DELETE FROM tenants WHERE id = ?')->execute([$tenantId]);
    }
}
