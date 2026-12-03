<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;

/** Idempotent billing schema upgrades for INVITEES NETWORK. */
final class SchemaMigrator
{
    public static function run(?PDO $pdo = null): void
    {
        $db = $pdo ?: Database::pdo();
        $driver = Database::driver();

        self::exec($db, "CREATE TABLE IF NOT EXISTS portal_settings (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL UNIQUE,
            brand_name TEXT NOT NULL DEFAULT 'INVITEES NETWORK',
            announce TEXT NULL,
            care_phone TEXT NULL,
            sms_auto INTEGER NOT NULL DEFAULT 1,
            sms_template TEXT NULL,
            portal_banner TEXT NULL,
            map_public INTEGER NOT NULL DEFAULT 0,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        self::exec($db, "CREATE TABLE IF NOT EXISTS wifi_sessions (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            customer_id INTEGER NULL,
            voucher_id INTEGER NULL,
            router_id INTEGER NULL,
            username TEXT NULL,
            mac TEXT NULL,
            status TEXT NOT NULL DEFAULT 'active',
            started_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            ends_at TEXT NULL,
            disconnected_at TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        self::exec($db, "CREATE TABLE IF NOT EXISTS session_adjustments (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            voucher_id INTEGER NULL,
            customer_id INTEGER NULL,
            minutes INTEGER NOT NULL,
            reason TEXT NULL,
            created_by INTEGER NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        self::exec($db, "CREATE TABLE IF NOT EXISTS blocked_devices (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            mac TEXT NOT NULL,
            reason TEXT NULL,
            created_by INTEGER NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        self::exec($db, "CREATE TABLE IF NOT EXISTS commission_invoices (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            seller_id INTEGER NOT NULL,
            tenant_id INTEGER NOT NULL,
            amount_tzs REAL NOT NULL DEFAULT 0,
            percent REAL NOT NULL DEFAULT 0,
            status TEXT NOT NULL DEFAULT 'unpaid',
            period_label TEXT NULL,
            note TEXT NULL,
            paid_at TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        self::exec($db, "CREATE TABLE IF NOT EXISTS voucher_batches (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            batch_code TEXT NOT NULL,
            package_id INTEGER NOT NULL,
            quantity INTEGER NOT NULL DEFAULT 0,
            created_by INTEGER NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        self::exec($db, "CREATE TABLE IF NOT EXISTS api_tokens (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            token_hash TEXT NOT NULL UNIQUE,
            device_name TEXT NULL,
            platform TEXT NULL,
            last_used_at TEXT NULL,
            expires_at TEXT NULL,
            revoked_at TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        self::exec($db, "CREATE TABLE IF NOT EXISTS notifications (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id INTEGER NOT NULL,
            title TEXT NOT NULL,
            body TEXT NULL,
            is_read INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        self::exec($db, "CREATE TABLE IF NOT EXISTS seller_tenant_links (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            seller_id INTEGER NOT NULL,
            tenant_id INTEGER NOT NULL,
            commission_percent REAL NOT NULL DEFAULT 10,
            status TEXT NOT NULL DEFAULT 'active',
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE (seller_id, tenant_id)
        )");

        // VARCHAR key required for MySQL/MariaDB primary keys (TEXT PK needs key length).
        self::exec($db, "CREATE TABLE IF NOT EXISTS platform_settings (
            setting_key VARCHAR(64) NOT NULL PRIMARY KEY,
            setting_value VARCHAR(255) NOT NULL,
            updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP
        )");

        // Soft column adds (ignore failures if already present)
        $alters = [
            'ALTER TABLE users ADD COLUMN seller_balance REAL NOT NULL DEFAULT 0',
            'ALTER TABLE users ADD COLUMN is_locked INTEGER NOT NULL DEFAULT 0',
            'ALTER TABLE users ADD COLUMN lock_reason TEXT NULL',
            'ALTER TABLE vouchers ADD COLUMN batch_code TEXT NULL',
            'ALTER TABLE vouchers ADD COLUMN minutes_bonus INTEGER NOT NULL DEFAULT 0',
            'ALTER TABLE payments ADD COLUMN sold_by INTEGER NULL',
            'ALTER TABLE payments ADD COLUMN note TEXT NULL',
            'ALTER TABLE tenants ADD COLUMN platform_commission_percent REAL NOT NULL DEFAULT 2',
            'ALTER TABLE routers ADD COLUMN ap_mac TEXT NULL',
            'ALTER TABLE routers ADD COLUMN ssid TEXT NULL',
            'ALTER TABLE routers ADD COLUMN radius_secret TEXT NULL',
            'ALTER TABLE packages ADD COLUMN max_devices INTEGER NOT NULL DEFAULT 1',
            'ALTER TABLE packages ADD COLUMN show_on_portal INTEGER NOT NULL DEFAULT 1',
            'ALTER TABLE packages ADD COLUMN sort_order INTEGER NOT NULL DEFAULT 0',
        ];
        foreach ($alters as $sql) {
            try {
                $db->exec($sql);
            } catch (\Throwable $e) {
                // column exists
            }
        }

        if ($driver === 'sqlite') {
            // no-op
        }
    }

    private static function exec(PDO $db, string $sql): void
    {
        try {
            $db->exec($sql);
        } catch (\Throwable $e) {
            // ignore race / exists
        }
    }
}
