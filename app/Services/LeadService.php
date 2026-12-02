<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;

final class LeadService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
        $this->ensureTable();
    }

    public function create(string $type, array $data): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO leads (type, name, email, phone, subject, message, meta_json) VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $type,
            trim((string) ($data['name'] ?? '')),
            trim((string) ($data['email'] ?? '')),
            trim((string) ($data['phone'] ?? '')),
            trim((string) ($data['subject'] ?? '')),
            trim((string) ($data['message'] ?? '')),
            json_encode($data['meta'] ?? []),
        ]);
        return (int) $this->db->lastInsertId();
    }

    private function ensureTable(): void
    {
        if (Database::driver() === 'sqlite') {
            $this->db->exec(
                'CREATE TABLE IF NOT EXISTS leads (
                  id INTEGER PRIMARY KEY AUTOINCREMENT,
                  type TEXT NOT NULL,
                  name TEXT,
                  email TEXT,
                  phone TEXT,
                  subject TEXT,
                  message TEXT,
                  meta_json TEXT,
                  created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
                )'
            );
            return;
        }
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS leads (
              id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
              type VARCHAR(40) NOT NULL,
              name VARCHAR(160) NULL,
              email VARCHAR(190) NULL,
              phone VARCHAR(40) NULL,
              subject VARCHAR(190) NULL,
              message TEXT NULL,
              meta_json JSON NULL,
              created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }
}
