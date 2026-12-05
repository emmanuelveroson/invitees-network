<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;
use RuntimeException;

/** Create and list database backups under storage/backups. */
final class BackupService
{
    private string $dir;

    public function __construct(?string $dir = null)
    {
        $this->dir = $dir ?: (dirname(__DIR__, 2) . '/storage/backups');
        if (!is_dir($this->dir)) {
            mkdir($this->dir, 0775, true);
        }
    }

    /**
     * @return array{file:string,path:string,size:int,driver:string,created_at:string}
     */
    public function create(?int $actorUserId = null): array
    {
        $driver = Database::driver();
        $stamp = date('Ymd-His');
        $safeName = 'invitees-' . $driver . '-' . $stamp;

        if ($driver === 'sqlite') {
            $src = (string) env('DB_DATABASE', 'storage/dimaria.sqlite');
            $normalized = str_replace('\\', '/', $src);
            if ($src !== '' && $normalized[0] !== '/' && !preg_match('/^[A-Za-z]:\//', $normalized)) {
                $src = dirname(__DIR__, 2) . '/' . ltrim($normalized, '/');
            }
            if (!is_file($src)) {
                throw new RuntimeException('SQLite database file not found.');
            }
            $dest = $this->dir . '/' . $safeName . '.sqlite';
            if (!copy($src, $dest)) {
                throw new RuntimeException('Could not copy SQLite database.');
            }
        } else {
            $dest = $this->dir . '/' . $safeName . '.sql';
            $host = (string) env('DB_HOST', '127.0.0.1');
            $port = (string) env('DB_PORT', '3306');
            $name = (string) env('DB_NAME', 'dimaria');
            $user = (string) env('DB_USER', 'root');
            $pass = (string) env('DB_PASS', '');
            $mysqldump = trim((string) env('MYSQLDUMP_PATH', 'mysqldump'));
            $cmd = sprintf(
                '%s --host=%s --port=%s --user=%s %s %s > %s',
                escapeshellcmd($mysqldump),
                escapeshellarg($host),
                escapeshellarg($port),
                escapeshellarg($user),
                $pass !== '' ? ('--password=' . escapeshellarg($pass)) : '',
                escapeshellarg($name),
                escapeshellarg($dest)
            );
            $out = [];
            $code = 0;
            exec($cmd . ' 2>&1', $out, $code);
            if ($code !== 0 || !is_file($dest) || filesize($dest) < 32) {
                // Fallback: export core tables via PDO if mysqldump unavailable
                $dest = $this->dir . '/' . $safeName . '-pdo.sql';
                $this->exportViaPdo($dest);
            }
        }

        $meta = [
            'file' => basename($dest),
            'path' => $dest,
            'size' => (int) filesize($dest),
            'driver' => $driver,
            'created_at' => date('c'),
            'offsite' => null,
        ];

        try {
            $offsite = (new OffsiteBackupService())->sync($dest);
            $meta['offsite'] = $offsite;
        } catch (\Throwable $e) {
            $meta['offsite'] = ['ok' => false, 'message' => $e->getMessage()];
        }

        (new AuditService())->log('backup.create', $actorUserId, null, 'backup', $meta['file'], [
            'size' => $meta['size'],
            'driver' => $driver,
            'offsite' => $meta['offsite'],
        ]);

        return $meta;
    }

    /**
     * @return list<array{file:string,size:int,created_at:string}>
     */
    public function list(): array
    {
        $files = glob($this->dir . '/invitees-*') ?: [];
        rsort($files);
        $out = [];
        foreach (array_slice($files, 0, 50) as $path) {
            $out[] = [
                'file' => basename($path),
                'size' => (int) filesize($path),
                'created_at' => date('c', (int) filemtime($path)),
            ];
        }
        return $out;
    }

    public function absolutePath(string $file): string
    {
        $file = basename($file);
        if (!preg_match('/^invitees-[A-Za-z0-9._-]+$/', $file)) {
            throw new RuntimeException('Invalid backup file.');
        }
        $path = $this->dir . '/' . $file;
        if (!is_file($path)) {
            throw new RuntimeException('Backup not found.');
        }
        return $path;
    }

    private function exportViaPdo(string $dest): void
    {
        $pdo = Database::pdo();
        $tables = [];
        try {
            if (Database::driver() === 'mysql') {
                $rows = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_NUM);
                foreach ($rows as $r) {
                    $tables[] = (string) $r[0];
                }
            } else {
                $rows = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($rows as $r) {
                    $tables[] = (string) $r['name'];
                }
            }
        } catch (\Throwable $e) {
            throw new RuntimeException('Could not list tables for backup.');
        }

        $fh = fopen($dest, 'wb');
        if (!$fh) {
            throw new RuntimeException('Could not write backup file.');
        }
        fwrite($fh, "-- INVITEES NETWORK PDO backup\n-- " . date('c') . "\n\n");
        foreach ($tables as $table) {
            try {
                $rows = $pdo->query('SELECT * FROM `' . str_replace('`', '``', $table) . '`')->fetchAll(PDO::FETCH_ASSOC);
            } catch (\Throwable $e) {
                continue;
            }
            fwrite($fh, "-- table: {$table}\n");
            foreach ($rows as $row) {
                $cols = array_map(static fn ($c) => '`' . str_replace('`', '``', (string) $c) . '`', array_keys($row));
                $vals = [];
                foreach ($row as $v) {
                    if ($v === null) {
                        $vals[] = 'NULL';
                    } else {
                        $vals[] = $pdo->quote((string) $v);
                    }
                }
                fwrite($fh, 'INSERT INTO `' . str_replace('`', '``', $table) . '` (' . implode(',', $cols) . ') VALUES (' . implode(',', $vals) . ");\n");
            }
            fwrite($fh, "\n");
        }
        fclose($fh);
        if (!is_file($dest) || filesize($dest) < 32) {
            throw new RuntimeException('Backup export failed.');
        }
    }
}
