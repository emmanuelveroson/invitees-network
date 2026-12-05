<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;

/** Expire due customer/wifi sessions. */
final class SessionExpiryService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
    }

    /**
     * @return array{customers:int,sessions:int}
     */
    public function run(): array
    {
        $customers = 0;
        $sessions = 0;
        $driver = Database::driver();

        try {
            if ($driver === 'mysql') {
                $stmt = $this->db->prepare(
                    "UPDATE customers SET status = 'expired'
                     WHERE status = 'active'
                       AND session_ends_at IS NOT NULL
                       AND session_ends_at < NOW()"
                );
                $stmt->execute();
                $customers = $stmt->rowCount();
            } else {
                $stmt = $this->db->prepare(
                    "UPDATE customers SET status = 'expired'
                     WHERE status = 'active'
                       AND session_ends_at IS NOT NULL
                       AND datetime(session_ends_at) < datetime('now')"
                );
                $stmt->execute();
                $customers = $stmt->rowCount();
            }
        } catch (\Throwable $e) {
        }

        try {
            if ($driver === 'mysql') {
                $stmt = $this->db->prepare(
                    "UPDATE wifi_sessions SET status = 'expired', disconnected_at = CURRENT_TIMESTAMP
                     WHERE status = 'active'
                       AND ends_at IS NOT NULL
                       AND ends_at < NOW()"
                );
                $stmt->execute();
                $sessions = $stmt->rowCount();
            } else {
                $stmt = $this->db->prepare(
                    "UPDATE wifi_sessions SET status = 'expired', disconnected_at = CURRENT_TIMESTAMP
                     WHERE status = 'active'
                       AND ends_at IS NOT NULL
                       AND datetime(ends_at) < datetime('now')"
                );
                $stmt->execute();
                $sessions = $stmt->rowCount();
            }
        } catch (\Throwable $e) {
        }

        return ['customers' => $customers, 'sessions' => $sessions];
    }
}
