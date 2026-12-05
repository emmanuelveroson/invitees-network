<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;
use RuntimeException;

final class SiteService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
        SchemaMigrator::run($this->db);
        $this->ensureTable();
    }

    public function list(?int $tenantId, bool $platformWide = false): array
    {
        if ($platformWide) {
            $sql = 'SELECT s.*, t.name AS tenant_name,
                    (SELECT COUNT(*) FROM routers r WHERE r.site_id = s.id) AS router_count
                    FROM sites s
                    LEFT JOIN tenants t ON t.id = s.tenant_id
                    ORDER BY s.id DESC';
            return $this->db->query($sql)->fetchAll();
        }
        if (!$tenantId) {
            return [];
        }
        $stmt = $this->db->prepare(
            'SELECT s.*,
                    (SELECT COUNT(*) FROM routers r WHERE r.site_id = s.id) AS router_count
             FROM sites s
             WHERE s.tenant_id = ?
             ORDER BY s.name ASC'
        );
        $stmt->execute([$tenantId]);
        return $stmt->fetchAll();
    }

    public function get(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM sites WHERE id = ? LIMIT 1');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function create(int $tenantId, array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        $location = trim((string) ($data['location'] ?? ''));
        if ($name === '') {
            throw new RuntimeException('Site name is required.');
        }
        $stmt = $this->db->prepare('INSERT INTO sites (tenant_id, name, location) VALUES (?, ?, ?)');
        $stmt->execute([$tenantId, $name, $location !== '' ? $location : null]);
        $id = (int) $this->db->lastInsertId();
        $row = $this->get($id);
        if (!$row) {
            throw new RuntimeException('Could not create site.');
        }
        $row['router_count'] = 0;
        return $row;
    }

    public function update(int $id, int $tenantId, array $data, bool $platform = false): array
    {
        $site = $this->get($id);
        if (!$site) {
            throw new RuntimeException('Site not found.');
        }
        if (!$platform && (int) $site['tenant_id'] !== $tenantId) {
            throw new RuntimeException('Forbidden: cross-tenant site.');
        }
        $name = array_key_exists('name', $data) ? trim((string) $data['name']) : (string) $site['name'];
        $location = array_key_exists('location', $data) ? trim((string) $data['location']) : (string) ($site['location'] ?? '');
        if ($name === '') {
            throw new RuntimeException('Site name is required.');
        }
        $this->db->prepare('UPDATE sites SET name = ?, location = ? WHERE id = ?')
            ->execute([$name, $location !== '' ? $location : null, $id]);
        $row = $this->get($id);
        $cnt = $this->db->prepare('SELECT COUNT(*) FROM routers WHERE site_id = ?');
        $cnt->execute([$id]);
        $row['router_count'] = (int) $cnt->fetchColumn();
        return $row;
    }

    public function delete(int $id, int $tenantId, bool $platform = false): void
    {
        $site = $this->get($id);
        if (!$site) {
            throw new RuntimeException('Site not found.');
        }
        if (!$platform && (int) $site['tenant_id'] !== $tenantId) {
            throw new RuntimeException('Forbidden: cross-tenant site.');
        }
        $this->db->prepare('UPDATE routers SET site_id = NULL WHERE site_id = ?')->execute([$id]);
        $this->db->prepare('DELETE FROM sites WHERE id = ?')->execute([$id]);
    }

    private function ensureTable(): void
    {
        try {
            $this->db->query('SELECT 1 FROM sites LIMIT 1');
        } catch (\Throwable $e) {
            try {
                if (Database::driver() === 'mysql') {
                    $this->db->exec(
                        "CREATE TABLE IF NOT EXISTS sites (
                            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                            tenant_id BIGINT UNSIGNED NOT NULL,
                            name VARCHAR(120) NOT NULL,
                            location VARCHAR(190) NULL,
                            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                            KEY idx_sites_tenant (tenant_id)
                        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
                    );
                } else {
                    $this->db->exec(
                        "CREATE TABLE IF NOT EXISTS sites (
                            id INTEGER PRIMARY KEY AUTOINCREMENT,
                            tenant_id INTEGER NOT NULL,
                            name TEXT NOT NULL,
                            location TEXT NULL,
                            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                        )"
                    );
                }
            } catch (\Throwable $e2) {
                // ignore
            }
        }
    }
}
