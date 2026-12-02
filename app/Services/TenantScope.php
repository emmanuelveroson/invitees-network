<?php
declare(strict_types=1);

namespace DiMaria\Services;

use RuntimeException;

/**
 * Enforces multi-tenant isolation from the authenticated session.
 */
final class TenantScope
{
    public static function id(?array $user = null): ?int
    {
        if ($user && array_key_exists('tenant_id', $user)) {
            return $user['tenant_id'] !== null ? (int) $user['tenant_id'] : null;
        }
        $tid = $_SESSION['tenant_id'] ?? null;
        return $tid !== null ? (int) $tid : null;
    }

    public static function requireId(?array $user = null): int
    {
        $id = self::id($user);
        if (!$id) {
            throw new RuntimeException('Tenant context required.');
        }
        return $id;
    }

    public static function assertOwns(array $user, int $tenantId): void
    {
        if (($user['role'] ?? '') === 'superadmin') {
            return;
        }
        if ((int) ($user['tenant_id'] ?? 0) !== $tenantId) {
            throw new RuntimeException('Forbidden: cross-tenant access.');
        }
    }
}
