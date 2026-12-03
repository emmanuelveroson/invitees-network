<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;
use RuntimeException;

final class ApiTokenService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
    }

    public function issue(int $userId, string $device = '', string $platform = ''): array
    {
        $raw = 'sk_' . bin2hex(random_bytes(24));
        $hash = hash('sha256', $raw);
        $days = (int) env('SKY_API_TOKEN_DAYS', env('INVITEES_API_TOKEN_DAYS', 90));
        $expires = date('Y-m-d H:i:s', time() + ($days * 86400));
        $this->db->prepare(
            'INSERT INTO api_tokens (user_id, token_hash, device_name, platform, expires_at, last_used_at) VALUES (?,?,?,?,?,CURRENT_TIMESTAMP)'
        )->execute([$userId, $hash, $device ?: null, $platform ?: null, $expires]);
        return [
            'token' => $raw,
            'expires_at' => $expires,
            'id' => (int) $this->db->lastInsertId(),
        ];
    }

    public function userFromRequest(): ?array
    {
        $token = $this->extractToken();
        if ($token === '') {
            return null;
        }
        $hash = hash('sha256', $token);
        $stmt = $this->db->prepare(
            'SELECT t.*, u.* FROM api_tokens t JOIN users u ON u.id = t.user_id
             WHERE t.token_hash = ? AND t.revoked_at IS NULL AND (t.expires_at IS NULL OR t.expires_at > CURRENT_TIMESTAMP)
             LIMIT 1'
        );
        $stmt->execute([$hash]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        if (!empty($row['is_locked'])) {
            throw new RuntimeException('account_locked');
        }
        $this->db->prepare('UPDATE api_tokens SET last_used_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([(int) $row['id']]);
        // Normalize user keys (join may collide)
        return [
            'id' => (int) $row['user_id'],
            'tenant_id' => $row['tenant_id'] ?? null,
            'role' => $row['role'],
            'full_name' => $row['full_name'],
            'email' => $row['email'],
            'phone' => $row['phone'],
            'commission_percent' => $row['commission_percent'] ?? 0,
            'seller_balance' => $row['seller_balance'] ?? 0,
            'is_locked' => $row['is_locked'] ?? 0,
            'lock_reason' => $row['lock_reason'] ?? null,
            'is_active' => $row['is_active'] ?? 1,
        ];
    }

    public function revoke(int $userId, ?int $tokenId = null): void
    {
        if ($tokenId) {
            $this->db->prepare('UPDATE api_tokens SET revoked_at = CURRENT_TIMESTAMP WHERE id = ? AND user_id = ?')
                ->execute([$tokenId, $userId]);
            return;
        }
        $this->db->prepare('UPDATE api_tokens SET revoked_at = CURRENT_TIMESTAMP WHERE user_id = ? AND revoked_at IS NULL')
            ->execute([$userId]);
    }

    public function sessions(int $userId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, device_name, platform, last_used_at, expires_at, created_at FROM api_tokens WHERE user_id = ? AND revoked_at IS NULL ORDER BY id DESC'
        );
        $stmt->execute([$userId]);
        return $stmt->fetchAll();
    }

    private function extractToken(): string
    {
        $hdr = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
        if (preg_match('/Bearer\s+(\S+)/i', $hdr, $m)) {
            return trim($m[1]);
        }
        $alt = (string) ($_SERVER['HTTP_X_API_TOKEN'] ?? '');
        if ($alt !== '') {
            return trim($alt);
        }
        return trim((string) ($_GET['token'] ?? ''));
    }
}
