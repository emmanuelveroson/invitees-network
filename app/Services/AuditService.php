<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;

/** Append-only audit trail for sensitive platform actions. */
final class AuditService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
        SchemaMigrator::run($this->db);
    }

    /**
     * @param array<string,mixed> $meta
     */
    public function log(
        string $action,
        ?int $actorUserId = null,
        ?int $tenantId = null,
        ?string $entityType = null,
        ?string $entityId = null,
        array $meta = []
    ): void {
        try {
            $ip = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '');
            if (str_contains($ip, ',')) {
                $ip = trim(explode(',', $ip)[0]);
            }
            $this->db->prepare(
                'INSERT INTO audit_logs (actor_user_id, tenant_id, action, entity_type, entity_id, meta_json, ip, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)'
            )->execute([
                $actorUserId,
                $tenantId,
                substr($action, 0, 120),
                $entityType !== null ? substr($entityType, 0, 64) : null,
                $entityId !== null ? substr((string) $entityId, 0, 64) : null,
                $meta !== [] ? json_encode($meta, JSON_UNESCAPED_UNICODE) : null,
                $ip !== '' ? substr($ip, 0, 64) : null,
            ]);
        } catch (\Throwable $e) {
            // Never break primary flows for audit failures.
        }
    }

    /**
     * @return list<array<string,mixed>>
     */
    public function list(int $limit = 100, int $offset = 0, ?string $action = null): array
    {
        $limit = max(1, min(500, $limit));
        $offset = max(0, $offset);
        if ($action) {
            $stmt = $this->db->prepare(
                'SELECT a.*, u.full_name AS actor_name, u.email AS actor_email
                 FROM audit_logs a
                 LEFT JOIN users u ON u.id = a.actor_user_id
                 WHERE a.action = ?
                 ORDER BY a.id DESC
                 LIMIT ? OFFSET ?'
            );
            $stmt->bindValue(1, $action);
            $stmt->bindValue(2, $limit, PDO::PARAM_INT);
            $stmt->bindValue(3, $offset, PDO::PARAM_INT);
            $stmt->execute();
            return $stmt->fetchAll() ?: [];
        }

        $stmt = $this->db->prepare(
            'SELECT a.*, u.full_name AS actor_name, u.email AS actor_email
             FROM audit_logs a
             LEFT JOIN users u ON u.id = a.actor_user_id
             ORDER BY a.id DESC
             LIMIT ? OFFSET ?'
        );
        $stmt->bindValue(1, $limit, PDO::PARAM_INT);
        $stmt->bindValue(2, $offset, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }
}
