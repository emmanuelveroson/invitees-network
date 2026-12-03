<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;

/**
 * Single source of truth for platform usage fees.
 * DB settings override .env defaults so Super Admin changes apply everywhere.
 */
final class PlatformFees
{
    public const KEY_SERVICE = 'service_fee_percent';
    public const KEY_WITHDRAW = 'withdraw_fee_percent';
    public const KEY_WITHDRAW_MIN = 'withdraw_min_tzs';

    private PDO $db;
    private bool $tableReady = false;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
        try {
            SchemaMigrator::run($this->db);
        } catch (\Throwable $e) {
            // continue with env fallback
        }
        $this->tableReady = $this->ensureTable();
        if ($this->tableReady) {
            $this->ensureDefaults();
        }
    }

    public function all(): array
    {
        $service = $this->get(self::KEY_SERVICE, (float) env('PLATFORM_SERVICE_FEE_PERCENT', 2));
        $withdraw = $this->get(self::KEY_WITHDRAW, (float) env('WALLET_WITHDRAW_FEE_PERCENT', 6));
        $min = $this->get(self::KEY_WITHDRAW_MIN, (float) env('WALLET_WITHDRAW_MIN_TZS', 5000));
        return [
            'service_fee_percent' => $service,
            'withdraw_fee_percent' => $withdraw,
            'withdraw_min_tzs' => $min,
            'model' => 'usage',
            'payout_mode' => 'ledger',
            'note' => sprintf(
                'No monthly packages. %s%% on transactions, %s%% on withdrawals (min TZS %s).',
                rtrim(rtrim(number_format($service, 2, '.', ''), '0'), '.'),
                rtrim(rtrim(number_format($withdraw, 2, '.', ''), '0'), '.'),
                number_format($min, 0, '.', ',')
            ),
        ];
    }

    public function servicePercent(): float
    {
        return $this->all()['service_fee_percent'];
    }

    public function withdrawPercent(): float
    {
        return $this->all()['withdraw_fee_percent'];
    }

    public function withdrawMinTzs(): float
    {
        return $this->all()['withdraw_min_tzs'];
    }

    public function set(?float $service = null, ?float $withdraw = null, ?float $withdrawMin = null): array
    {
        if (!$this->tableReady && !$this->ensureTable()) {
            throw new \RuntimeException('platform_settings table is missing. Refresh once, then try again.');
        }
        $this->tableReady = true;

        if ($service !== null) {
            if ($service < 0 || $service > 50) {
                throw new \RuntimeException('service_fee_percent must be between 0 and 50.');
            }
            $this->put(self::KEY_SERVICE, $service);
            try {
                $this->db->prepare('UPDATE tenants SET platform_commission_percent = ?')->execute([$service]);
            } catch (\Throwable $e) {
                // tenants column may be missing mid-migrate
            }
        }
        if ($withdraw !== null) {
            if ($withdraw < 0 || $withdraw > 50) {
                throw new \RuntimeException('withdraw_fee_percent must be between 0 and 50.');
            }
            $this->put(self::KEY_WITHDRAW, $withdraw);
        }
        if ($withdrawMin !== null) {
            if ($withdrawMin < 0 || $withdrawMin > 100000000) {
                throw new \RuntimeException('withdraw_min_tzs is invalid.');
            }
            $this->put(self::KEY_WITHDRAW_MIN, $withdrawMin);
        }
        return $this->all();
    }

    private function ensureTable(): bool
    {
        try {
            $this->db->exec(
                "CREATE TABLE IF NOT EXISTS platform_settings (
                    setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
                    setting_value VARCHAR(255) NOT NULL,
                    updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP
                )"
            );
            $this->db->query('SELECT 1 FROM platform_settings LIMIT 1');
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function ensureDefaults(): void
    {
        if ($this->raw(self::KEY_SERVICE) === null) {
            $this->put(self::KEY_SERVICE, (float) env('PLATFORM_SERVICE_FEE_PERCENT', 2));
        }
        if ($this->raw(self::KEY_WITHDRAW) === null) {
            $this->put(self::KEY_WITHDRAW, (float) env('WALLET_WITHDRAW_FEE_PERCENT', 6));
        }
        if ($this->raw(self::KEY_WITHDRAW_MIN) === null) {
            $this->put(self::KEY_WITHDRAW_MIN, (float) env('WALLET_WITHDRAW_MIN_TZS', 5000));
        }
    }

    private function get(string $key, float $fallback): float
    {
        if (!$this->tableReady) {
            return $fallback;
        }
        $raw = $this->raw($key);
        return $raw === null ? $fallback : (float) $raw;
    }

    private function raw(string $key): ?string
    {
        try {
            $stmt = $this->db->prepare('SELECT setting_value FROM platform_settings WHERE setting_key = ? LIMIT 1');
            $stmt->execute([$key]);
            $val = $stmt->fetchColumn();
            return $val === false ? null : (string) $val;
        } catch (\Throwable $e) {
            return null;
        }
    }

    private function put(string $key, float $value): void
    {
        $str = (string) $value;
        try {
            if (Database::driver() === 'mysql') {
                $this->db->prepare(
                    'INSERT INTO platform_settings (setting_key, setting_value, updated_at)
                     VALUES (?, ?, CURRENT_TIMESTAMP)
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = CURRENT_TIMESTAMP'
                )->execute([$key, $str]);
                return;
            }
            $this->db->prepare(
                'INSERT INTO platform_settings (setting_key, setting_value, updated_at)
                 VALUES (?, ?, CURRENT_TIMESTAMP)
                 ON CONFLICT(setting_key) DO UPDATE SET setting_value = excluded.setting_value, updated_at = CURRENT_TIMESTAMP'
            )->execute([$key, $str]);
        } catch (\Throwable $e) {
            $ex = $this->db->prepare('SELECT setting_key FROM platform_settings WHERE setting_key = ?');
            $ex->execute([$key]);
            if ($ex->fetch()) {
                $this->db->prepare('UPDATE platform_settings SET setting_value = ?, updated_at = CURRENT_TIMESTAMP WHERE setting_key = ?')
                    ->execute([$str, $key]);
            } else {
                $this->db->prepare('INSERT INTO platform_settings (setting_key, setting_value) VALUES (?, ?)')
                    ->execute([$key, $str]);
            }
        }
    }
}
