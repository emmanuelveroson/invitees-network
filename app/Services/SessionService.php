<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;
use RuntimeException;

final class SessionService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
    }

    public function listLive(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            "SELECT c.*, p.name AS package_name, v.code AS voucher_code,
                    CAST((julianday(c.session_ends_at) - julianday('now')) * 1440 AS INTEGER) AS remaining_minutes
             FROM customers c
             LEFT JOIN packages p ON p.id = c.package_id
             LEFT JOIN vouchers v ON v.redeemed_by_device = c.device_mac AND v.tenant_id = c.tenant_id AND v.status = 'redeemed'
             WHERE c.tenant_id = ? AND c.status = 'active'
               AND (c.session_ends_at IS NULL OR c.session_ends_at > CURRENT_TIMESTAMP)
             ORDER BY c.id DESC LIMIT 200"
        );
        // SQLite-friendly remaining calc may fail on MySQL — fallback query below
        try {
            $stmt->execute([$tenantId]);
            $rows = $stmt->fetchAll();
            if ($rows) {
                return array_map([$this, 'normalize'], $rows);
            }
        } catch (\Throwable $e) {
            // fall through
        }

        $stmt = $this->db->prepare(
            "SELECT c.*, p.name AS package_name
             FROM customers c
             LEFT JOIN packages p ON p.id = c.package_id
             WHERE c.tenant_id = ? AND c.status = 'active'
             ORDER BY c.id DESC LIMIT 200"
        );
        $stmt->execute([$tenantId]);
        return array_map([$this, 'normalize'], $stmt->fetchAll());
    }

    public function disconnect(int $tenantId, int $customerId, ?int $actorId = null): array
    {
        $stmt = $this->db->prepare('SELECT * FROM customers WHERE id = ? AND tenant_id = ?');
        $stmt->execute([$customerId, $tenantId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('Session not found.');
        }
        $this->db->prepare("UPDATE customers SET status = 'disconnected', session_ends_at = CURRENT_TIMESTAMP WHERE id = ?")
            ->execute([$customerId]);

        $mac = (string) ($row['device_mac'] ?? '');
        $kick = null;
        if ($mac !== '') {
            // Best-effort MikroTik note via grant with 1s limit not available; record only
            $kick = ['ok' => true, 'message' => 'Marked disconnected; client will drop at next RADIUS/API check'];
        }
        return ['customer_id' => $customerId, 'kick' => $kick];
    }

    public function adjustMinutes(int $tenantId, int $customerId, int $minutes, string $reason, ?int $actorId = null): array
    {
        if ($minutes === 0) {
            throw new RuntimeException('Minutes cannot be zero.');
        }
        $stmt = $this->db->prepare('SELECT * FROM customers WHERE id = ? AND tenant_id = ?');
        $stmt->execute([$customerId, $tenantId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('Session not found.');
        }
        $base = !empty($row['session_ends_at']) ? strtotime((string) $row['session_ends_at']) : time();
        if ($base === false) {
            $base = time();
        }
        $ends = date('Y-m-d H:i:s', $base + ($minutes * 60));
        $this->db->prepare('UPDATE customers SET session_ends_at = ?, status = ? WHERE id = ?')
            ->execute([$ends, 'active', $customerId]);

        $this->db->prepare(
            'INSERT INTO session_adjustments (tenant_id, customer_id, minutes, reason, created_by) VALUES (?, ?, ?, ?, ?)'
        )->execute([$tenantId, $customerId, $minutes, $reason !== '' ? $reason : 'manual adjust', $actorId]);

        return ['customer_id' => $customerId, 'session_ends_at' => $ends, 'minutes' => $minutes];
    }

    public function blockMac(int $tenantId, string $mac, string $reason, ?int $actorId = null): array
    {
        $mac = strtoupper(str_replace('-', ':', trim($mac)));
        if ($mac === '') {
            throw new RuntimeException('MAC required.');
        }
        $this->db->prepare(
            'INSERT INTO blocked_devices (tenant_id, mac, reason, created_by) VALUES (?, ?, ?, ?)'
        )->execute([$tenantId, $mac, $reason, $actorId]);
        $this->db->prepare("UPDATE customers SET status = 'blocked' WHERE tenant_id = ? AND device_mac = ?")
            ->execute([$tenantId, $mac]);
        return ['mac' => $mac];
    }

    public function unblock(int $tenantId, int $blockId): void
    {
        $stmt = $this->db->prepare('SELECT * FROM blocked_devices WHERE id = ? AND tenant_id = ?');
        $stmt->execute([$blockId, $tenantId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('Block not found.');
        }
        $this->db->prepare('DELETE FROM blocked_devices WHERE id = ?')->execute([$blockId]);
        $this->db->prepare("UPDATE customers SET status = 'active' WHERE tenant_id = ? AND device_mac = ?")
            ->execute([$tenantId, $row['mac']]);
    }

    public function blocked(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM blocked_devices WHERE tenant_id = ? ORDER BY id DESC');
        $stmt->execute([$tenantId]);
        return $stmt->fetchAll();
    }

    public function adjustments(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM session_adjustments WHERE tenant_id = ? ORDER BY id DESC LIMIT 100');
        $stmt->execute([$tenantId]);
        return $stmt->fetchAll();
    }

    private function normalize(array $row): array
    {
        $ends = $row['session_ends_at'] ?? null;
        $remaining = null;
        if ($ends) {
            $remaining = max(0, (int) floor((strtotime((string) $ends) - time()) / 60));
        }
        $row['remaining_minutes'] = $remaining;
        return $row;
    }
}
