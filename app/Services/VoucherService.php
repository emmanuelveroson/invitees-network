<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;
use RuntimeException;

final class VoucherService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
    }

    public function generate(int $tenantId, int $packageId, int $qty, ?int $soldBy = null): array
    {
        if ($qty < 1 || $qty > 500) {
            throw new RuntimeException('Quantity must be between 1 and 500.');
        }

        $pkg = $this->db->prepare('SELECT * FROM packages WHERE id = ? AND tenant_id = ? AND is_active = 1');
        $pkg->execute([$packageId, $tenantId]);
        if (!$pkg->fetch()) {
            throw new RuntimeException('Package not found for this tenant.');
        }

        $codes = [];
        $ins = $this->db->prepare(
            'INSERT INTO vouchers (tenant_id, package_id, code, status, sold_by) VALUES (?, ?, ?, ?, ?)'
        );
        $this->db->beginTransaction();
        try {
            for ($i = 0; $i < $qty; $i++) {
                $code = $this->uniqueCode();
                $ins->execute([$tenantId, $packageId, $code, 'available', $soldBy]);
                $codes[] = $code;
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $codes;
    }

    public function list(int $tenantId, int $limit = 100): array
    {
        $stmt = $this->db->prepare(
            'SELECT v.*, p.name AS package_name, p.price_tzs
             FROM vouchers v
             JOIN packages p ON p.id = v.package_id
             WHERE v.tenant_id = ?
             ORDER BY v.id DESC
             LIMIT ?'
        );
        $stmt->bindValue(1, $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(2, $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function redeem(string $code, ?string $device = null, ?int $tenantId = null): array
    {
        $code = strtoupper(trim($code));
        $sql = 'SELECT v.*, p.duration_minutes, p.name AS package_name, p.tenant_id AS pkg_tenant
                FROM vouchers v
                JOIN packages p ON p.id = v.package_id
                WHERE v.code = ?';
        $params = [$code];
        if ($tenantId) {
            $sql .= ' AND v.tenant_id = ?';
            $params[] = $tenantId;
        }
        $sql .= ' LIMIT 1';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $voucher = $stmt->fetch();
        if (!$voucher) {
            throw new RuntimeException('Voucher not found.');
        }
        if ($voucher['status'] !== 'available' && $voucher['status'] !== 'sold') {
            throw new RuntimeException('Voucher already used or cancelled.');
        }

        $ends = date('Y-m-d H:i:s', time() + ((int) $voucher['duration_minutes'] * 60));
        $this->db->beginTransaction();
        try {
            $this->db->prepare(
                'UPDATE vouchers SET status = ?, redeemed_by_device = ?, redeemed_at = CURRENT_TIMESTAMP WHERE id = ?'
            )->execute(['redeemed', $device, (int) $voucher['id']]);

            $this->db->prepare(
                'INSERT INTO customers (tenant_id, device_mac, package_id, status, session_started_at, session_ends_at)
                 VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP, ?)'
            )->execute([
                (int) $voucher['tenant_id'],
                $device,
                (int) $voucher['package_id'],
                'active',
                $ends,
            ]);
            $customerId = (int) $this->db->lastInsertId();
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        $mac = null;
        if (is_string($device) && preg_match('/([0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}/', $device, $m)) {
            $mac = strtoupper(str_replace('-', ':', $m[0]));
        }

        $grant = (new RouterService($this->db))->grantSession(
            (int) $voucher['tenant_id'],
            $code,
            $code,
            (int) $voucher['duration_minutes'],
            $mac,
            'voucher:' . $code
        );

        return [
            'code' => $code,
            'package' => $voucher['package_name'],
            'session_ends_at' => $ends,
            'tenant_id' => (int) $voucher['tenant_id'],
            'customer_id' => $customerId ?? null,
            'mikrotik' => $grant,
            // For captive portal login forms: username=password=voucher code
            'hotspot_username' => $code,
            'hotspot_password' => $code,
        ];
    }

    private function uniqueCode(): string
    {
        do {
            $code = sprintf(
                'INV-%s-%s',
                strtoupper(substr(bin2hex(random_bytes(2)), 0, 4)),
                strtoupper(substr(bin2hex(random_bytes(2)), 0, 4))
            );
            $stmt = $this->db->prepare('SELECT id FROM vouchers WHERE code = ?');
            $stmt->execute([$code]);
        } while ($stmt->fetch());
        return $code;
    }
}
