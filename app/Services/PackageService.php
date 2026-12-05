<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;
use RuntimeException;

final class PackageService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
        SchemaMigrator::run($this->db);
    }

    public function list(int $tenantId, bool $portalOnly = false): array
    {
        $sql = 'SELECT * FROM packages WHERE tenant_id = ?';
        if ($portalOnly) {
            $sql .= ' AND is_active = 1 AND COALESCE(show_on_portal,1) = 1';
        }
        $sql .= ' ORDER BY COALESCE(sort_order,0), price_tzs';
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$tenantId]);
        return $stmt->fetchAll();
    }

    public function save(int $tenantId, array $data): array
    {
        $id = (int) ($data['id'] ?? 0);
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new RuntimeException('Package name required.');
        }
        $siteId = isset($data['site_id']) && (int) $data['site_id'] > 0 ? (int) $data['site_id'] : null;
        $fields = [
            'name' => $name,
            'price_tzs' => (int) ($data['price_tzs'] ?? 0),
            'duration_minutes' => (int) ($data['duration_minutes'] ?? 60),
            'data_mb' => isset($data['data_mb']) ? (int) $data['data_mb'] : null,
            'speed_kbps' => isset($data['speed_kbps']) ? (int) $data['speed_kbps'] : null,
            'is_active' => !empty($data['is_active']) || !isset($data['is_active']) ? 1 : 0,
            'is_featured' => !empty($data['is_featured']) ? 1 : 0,
            'max_devices' => max(1, (int) ($data['max_devices'] ?? 1)),
            'show_on_portal' => array_key_exists('show_on_portal', $data) ? (!empty($data['show_on_portal']) ? 1 : 0) : 1,
            'sort_order' => (int) ($data['sort_order'] ?? 0),
            'site_id' => $siteId,
        ];
        if ($id > 0) {
            $chk = $this->db->prepare('SELECT id FROM packages WHERE id = ? AND tenant_id = ?');
            $chk->execute([$id, $tenantId]);
            if (!$chk->fetch()) {
                throw new RuntimeException('Package not found.');
            }
            $this->db->prepare(
                'UPDATE packages SET name=?, price_tzs=?, duration_minutes=?, data_mb=?, speed_kbps=?, is_active=?, is_featured=?, max_devices=?, show_on_portal=?, sort_order=?, site_id=? WHERE id=?'
            )->execute([
                $fields['name'], $fields['price_tzs'], $fields['duration_minutes'], $fields['data_mb'], $fields['speed_kbps'],
                $fields['is_active'], $fields['is_featured'], $fields['max_devices'], $fields['show_on_portal'], $fields['sort_order'], $fields['site_id'], $id,
            ]);
        } else {
            $this->db->prepare(
                'INSERT INTO packages (tenant_id, name, price_tzs, duration_minutes, data_mb, speed_kbps, is_active, is_featured, max_devices, show_on_portal, sort_order, site_id)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $tenantId, $fields['name'], $fields['price_tzs'], $fields['duration_minutes'], $fields['data_mb'], $fields['speed_kbps'],
                $fields['is_active'], $fields['is_featured'], $fields['max_devices'], $fields['show_on_portal'], $fields['sort_order'], $fields['site_id'],
            ]);
            $id = (int) $this->db->lastInsertId();
        }
        $stmt = $this->db->prepare('SELECT * FROM packages WHERE id = ?');
        $stmt->execute([$id]);
        return $stmt->fetch() ?: [];
    }

    public function delete(int $tenantId, int $id): void
    {
        $this->db->prepare('UPDATE packages SET is_active = 0 WHERE id = ? AND tenant_id = ?')->execute([$id, $tenantId]);
    }
}
