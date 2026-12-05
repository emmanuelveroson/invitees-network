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

        // Core schema (users/tenants/…) is required; billing migrator alone is not enough.
        self::ensureCoreSchema($db, $driver);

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
            copy_json TEXT NULL,
            promo_mode TEXT NOT NULL DEFAULT 'manual',
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        self::exec($db, "CREATE TABLE IF NOT EXISTS platform_portal_defaults (
            id INTEGER PRIMARY KEY,
            copy_json TEXT NULL,
            announce TEXT NULL,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        self::exec($db, "CREATE TABLE IF NOT EXISTS portal_promos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            tenant_id INTEGER NOT NULL,
            site_id INTEGER NULL,
            title TEXT NOT NULL,
            body TEXT NOT NULL,
            angle TEXT NOT NULL DEFAULT 'price',
            mode TEXT NOT NULL DEFAULT 'manual',
            package_id INTEGER NULL,
            starts_at TEXT NOT NULL,
            ends_at TEXT NOT NULL,
            status TEXT NOT NULL DEFAULT 'draft',
            priority INTEGER NOT NULL DEFAULT 0,
            created_by INTEGER NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        self::exec($db, "CREATE TABLE IF NOT EXISTS portal_promo_events (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            promo_id INTEGER NOT NULL,
            tenant_id INTEGER NOT NULL,
            site_id INTEGER NULL,
            event TEXT NOT NULL,
            session_key TEXT NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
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

        self::exec($db, "CREATE TABLE IF NOT EXISTS audit_logs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            actor_user_id INTEGER NULL,
            tenant_id INTEGER NULL,
            action VARCHAR(120) NOT NULL,
            entity_type VARCHAR(64) NULL,
            entity_id VARCHAR(64) NULL,
            meta_json TEXT NULL,
            ip VARCHAR(64) NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )");

        // Soft column adds (ignore failures if already present)
        $alters = [
            'ALTER TABLE users ADD COLUMN seller_balance REAL NOT NULL DEFAULT 0',
            'ALTER TABLE users ADD COLUMN is_locked INTEGER NOT NULL DEFAULT 0',
            'ALTER TABLE users ADD COLUMN lock_reason TEXT NULL',
            'ALTER TABLE users ADD COLUMN otp_login_enabled INTEGER NOT NULL DEFAULT 0',
            'ALTER TABLE vouchers ADD COLUMN batch_code TEXT NULL',
            'ALTER TABLE vouchers ADD COLUMN minutes_bonus INTEGER NOT NULL DEFAULT 0',
            'ALTER TABLE payments ADD COLUMN sold_by INTEGER NULL',
            'ALTER TABLE payments ADD COLUMN note TEXT NULL',
            'ALTER TABLE tenants ADD COLUMN platform_commission_percent REAL NOT NULL DEFAULT 2',
            'ALTER TABLE routers ADD COLUMN ap_mac TEXT NULL',
            'ALTER TABLE routers ADD COLUMN ssid TEXT NULL',
            'ALTER TABLE routers ADD COLUMN radius_secret TEXT NULL',
            'ALTER TABLE routers ADD COLUMN serial_number TEXT NULL',
            'ALTER TABLE routers ADD COLUMN eth_mac TEXT NULL',
            'ALTER TABLE routers ADD COLUMN wlan_mac TEXT NULL',
            'ALTER TABLE routers ADD COLUMN model_id TEXT NULL',
            'ALTER TABLE routers ADD COLUMN mgmt_ip TEXT NULL',
            'ALTER TABLE packages ADD COLUMN max_devices INTEGER NOT NULL DEFAULT 1',
            'ALTER TABLE packages ADD COLUMN show_on_portal INTEGER NOT NULL DEFAULT 1',
            'ALTER TABLE packages ADD COLUMN sort_order INTEGER NOT NULL DEFAULT 0',
            'ALTER TABLE packages ADD COLUMN site_id INTEGER NULL',
            'ALTER TABLE wallet_transactions ADD COLUMN payout_phone TEXT NULL',
            'ALTER TABLE wallet_transactions ADD COLUMN external_ref TEXT NULL',
            'ALTER TABLE wallet_transactions ADD COLUMN payout_meta TEXT NULL',
            'ALTER TABLE payments ADD COLUMN refunded_at TEXT NULL',
            'ALTER TABLE payments ADD COLUMN refund_amount REAL NULL',
            'ALTER TABLE portal_settings ADD COLUMN copy_json TEXT NULL',
            "ALTER TABLE portal_settings ADD COLUMN promo_mode TEXT NOT NULL DEFAULT 'manual'",
        ];
        foreach ($alters as $sql) {
            try {
                $db->exec($sql);
            } catch (\Throwable $e) {
                // column exists
            }
        }

        self::exec($db, "CREATE TABLE IF NOT EXISTS seller_payouts (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            seller_id INTEGER NOT NULL,
            amount REAL NOT NULL,
            fee REAL NOT NULL DEFAULT 0,
            net_amount REAL NOT NULL DEFAULT 0,
            phone TEXT NULL,
            reference TEXT NULL,
            external_ref TEXT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            note TEXT NULL,
            created_by INTEGER NULL,
            approved_by INTEGER NULL,
            created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            completed_at TEXT NULL
        )");

        if ($driver === 'mysql') {
            try {
                $db->exec(
                    "ALTER TABLE wallet_transactions
                     MODIFY status ENUM('pending','pending_approval','completed','failed','cancelled')
                     NOT NULL DEFAULT 'completed'"
                );
            } catch (\Throwable $e) {
            }
            try {
                $db->exec(
                    "ALTER TABLE payments
                     MODIFY status ENUM('pending','paid','failed','refunded','cancelled','success','completed')
                     NOT NULL DEFAULT 'pending'"
                );
            } catch (\Throwable $e) {
            }
        }

        if ($driver === 'mysql') {
            self::exec($db, "CREATE TABLE IF NOT EXISTS router_wg_peers (
                id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                router_id BIGINT UNSIGNED NOT NULL,
                public_key VARCHAR(64) NOT NULL,
                preshared_key_enc TEXT NULL,
                client_private_key_enc TEXT NOT NULL,
                address_cidr VARCHAR(64) NOT NULL,
                endpoint VARCHAR(190) NULL,
                server_public_key VARCHAR(64) NULL,
                last_handshake_at DATETIME NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'pending',
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_wg_router (router_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        } else {
            self::exec($db, "CREATE TABLE IF NOT EXISTS router_wg_peers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                router_id INTEGER NOT NULL UNIQUE,
                public_key TEXT NOT NULL,
                preshared_key_enc TEXT NULL,
                client_private_key_enc TEXT NOT NULL,
                address_cidr TEXT NOT NULL,
                endpoint TEXT NULL,
                server_public_key TEXT NULL,
                last_handshake_at TEXT NULL,
                status TEXT NOT NULL DEFAULT 'pending',
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )");
        }
    }

    private static function ensureCoreSchema(PDO $db, string $driver): void
    {
        $hasUsers = false;
        try {
            if ($driver === 'sqlite') {
                $row = $db->query("SELECT name FROM sqlite_master WHERE type='table' AND name='users' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                $hasUsers = !empty($row);
            } else {
                $row = $db->query("SHOW TABLES LIKE 'users'")->fetch(PDO::FETCH_NUM);
                $hasUsers = !empty($row);
            }
        } catch (\Throwable $e) {
            $hasUsers = false;
        }

        if ($hasUsers) {
            return;
        }

        $root = dirname(__DIR__, 2);
        $schemaFile = $driver === 'sqlite'
            ? $root . '/sql/schema.sqlite.sql'
            : $root . '/sql/schema.sql';
        if (!is_file($schemaFile)) {
            return;
        }

        $sql = file_get_contents($schemaFile);
        if ($sql === false || trim($sql) === '') {
            return;
        }

        if ($driver === 'sqlite') {
            $db->exec($sql);
        } else {
            foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
                if ($statement === '' || str_starts_with($statement, '--')) {
                    continue;
                }
                if (str_starts_with(strtoupper($statement), 'SET ')) {
                    try {
                        $db->exec($statement);
                    } catch (\Throwable $e) {
                        // ignore
                    }
                    continue;
                }
                try {
                    $db->exec($statement);
                } catch (\Throwable $e) {
                    // ignore exists / race
                }
            }
        }

        self::ensureDefaultSuperAdmin($db);
    }

    private static function ensureDefaultSuperAdmin(PDO $db): void
    {
        try {
            $exists = $db->query("SELECT id FROM users WHERE role = 'superadmin' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if ($exists) {
                return;
            }
        } catch (\Throwable $e) {
            return;
        }

        $email = 'emmanuelveroson@gmail.com';
        $phone = '255655065009';
        $name = 'Emmanuel Veroson';
        $hash = password_hash('Password1!@.666', PASSWORD_DEFAULT);
        try {
            $db->prepare(
                'INSERT INTO users (tenant_id, role, full_name, email, phone, password_hash, phone_verified_at, is_active)
                 VALUES (NULL, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, 1)'
            )->execute(['superadmin', $name, $email, $phone, $hash]);
        } catch (\Throwable $e) {
            // ignore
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
