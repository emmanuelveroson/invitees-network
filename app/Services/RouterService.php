<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use DiMaria\Router\MikroTikClient;
use PDO;

final class RouterService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
    }

    public function listForTenant(?int $tenantId, bool $super = false): array
    {
        if ($super || $tenantId === null) {
            $rows = $this->db->query('SELECT * FROM routers ORDER BY id DESC')->fetchAll();
        } else {
            $stmt = $this->db->prepare('SELECT * FROM routers WHERE tenant_id = ? ORDER BY id DESC');
            $stmt->execute([$tenantId]);
            $rows = $stmt->fetchAll();
        }
        return array_map([$this, 'publicRouter'], $rows ?: []);
    }

    public function create(int $tenantId, array $data): array
    {
        $name = trim((string) ($data['name'] ?? 'Router'));
        $model = trim((string) ($data['model'] ?? $data['model_id'] ?? ''));
        $serial = trim((string) ($data['serial'] ?? $data['serial_number'] ?? ''));
        $ethMac = strtoupper(trim((string) ($data['eth_mac'] ?? $data['ethernet_mac'] ?? '')));
        $wlanMac = strtoupper(trim((string) ($data['wlan_mac'] ?? $data['wireless_mac'] ?? '')));
        if ($model !== '' && !str_contains(strtolower($name), strtolower($model))) {
            $name .= ' · ' . $model;
        }

        $host = trim((string) ($data['host'] ?? '')) ?: null;
        $mgmtIp = trim((string) ($data['mgmt_ip'] ?? '')) ?: null;

        $stmt = $this->db->prepare(
            'INSERT INTO routers (tenant_id, site_id, name, vendor, host, api_user, api_pass_enc,
              serial_number, eth_mac, wlan_mac, model_id, mgmt_ip, status, tunnel_status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $tenantId,
            $data['site_id'] ?? null,
            $name,
            (string) ($data['vendor'] ?? 'mikrotik'),
            $host,
            trim((string) ($data['api_user'] ?? 'admin')),
            CryptoService::encrypt((string) ($data['api_pass'] ?? $data['api_pass_enc'] ?? '')),
            $serial !== '' ? $serial : null,
            $ethMac !== '' ? $ethMac : null,
            $wlanMac !== '' ? $wlanMac : null,
            $model !== '' ? $model : null,
            $mgmtIp,
            'unknown',
            'unknown',
        ]);
        $id = (int) $this->db->lastInsertId();
        return $this->get($id);
    }

    public function updateCredentials(int $routerId, array $data): ?array
    {
        $fields = [];
        $vals = [];
        foreach (['host', 'api_user', 'mgmt_ip', 'site_id', 'name', 'serial_number', 'eth_mac', 'wlan_mac', 'model_id'] as $col) {
            if (array_key_exists($col, $data)) {
                $fields[] = $col . ' = ?';
                $vals[] = $data[$col] === '' ? null : $data[$col];
            }
        }
        if (isset($data['api_pass']) && (string) $data['api_pass'] !== '') {
            $fields[] = 'api_pass_enc = ?';
            $vals[] = CryptoService::encrypt((string) $data['api_pass']);
        }
        if (isset($data['model']) && !isset($data['model_id'])) {
            $fields[] = 'model_id = ?';
            $vals[] = $data['model'] === '' ? null : $data['model'];
        }
        if (isset($data['serial']) && !isset($data['serial_number'])) {
            $fields[] = 'serial_number = ?';
            $vals[] = $data['serial'] === '' ? null : $data['serial'];
        }
        if (!$fields) {
            return $this->get($routerId);
        }
        $fields[] = 'updated_at = CURRENT_TIMESTAMP';
        $vals[] = $routerId;
        $this->db->prepare('UPDATE routers SET ' . implode(', ', $fields) . ' WHERE id = ?')->execute($vals);
        return $this->get($routerId);
    }

    public function get(int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM routers WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function clientFor(array $router): MikroTikClient
    {
        // Prefer WireGuard management IP when tunnel is up
        $host = '';
        if (($router['tunnel_status'] ?? '') === 'up' && trim((string) ($router['mgmt_ip'] ?? '')) !== '') {
            $host = trim((string) $router['mgmt_ip']);
        }
        if ($host === '') {
            $host = (string) ($router['host'] ?? '');
        }
        $port = 8728;
        if (str_contains($host, ':')) {
            [$host, $p] = explode(':', $host, 2);
            $port = (int) $p ?: 8728;
        }
        return new MikroTikClient(
            $host,
            (string) ($router['api_user'] ?: 'admin'),
            CryptoService::decrypt((string) ($router['api_pass_enc'] ?? '')),
            $port
        );
    }

    /** @param array<string,mixed> $router */
    public function publicRouter(array $router): array
    {
        unset($router['api_pass_enc'], $router['radius_secret']);
        $router['has_api_pass'] = !empty($router['api_user']);
        return $router;
    }

    public function pollOne(array $router): array
    {
        $client = $this->clientFor($router);
        $health = $client->health();
        $status = $health['ok'] ? 'online' : 'offline';
        $this->db->prepare(
            'UPDATE routers SET status = ?, live_sessions = ?, bandwidth_mbps = ?, last_seen_at = CURRENT_TIMESTAMP, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
        )->execute([
            $status,
            (int) $health['sessions'],
            (float) $health['bandwidth_mbps'],
            (int) $router['id'],
        ]);
        return $health + ['status' => $status, 'router_id' => (int) $router['id']];
    }

    public function pollTenant(int $tenantId): array
    {
        $rows = $this->listForTenant($tenantId);
        $out = [];
        foreach ($rows as $r) {
            $out[] = $this->pollOne($r);
        }
        return $out;
    }

    /** Ensure env-based MikroTik is present for the tenant (no-op if MIKROTIK_HOST empty). */
    public function ensureEnvRouter(int $tenantId): ?array
    {
        $hostRaw = trim((string) env('MIKROTIK_HOST', ''));
        if ($hostRaw === '') {
            return null;
        }
        $port = (int) env('MIKROTIK_PORT', 8728);
        $hostKey = $hostRaw;
        if (!str_contains($hostRaw, ':') && $port !== 8728) {
            $hostKey = $hostRaw . ':' . $port;
        }
        $user = (string) env('MIKROTIK_USER', 'admin');
        $pass = (string) env('MIKROTIK_PASS', '');
        $name = (string) env('MIKROTIK_NAME', 'Core-Auto');

        $stmt = $this->db->prepare('SELECT * FROM routers WHERE tenant_id = ? AND (host = ? OR host = ?) LIMIT 1');
        $stmt->execute([$tenantId, $hostRaw, $hostKey]);
        $row = $stmt->fetch();
        if ($row) {
            $this->db->prepare(
                'UPDATE routers SET name = ?, api_user = ?, api_pass_enc = ?, vendor = ?, host = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
            )->execute([$name, $user, CryptoService::encrypt($pass), 'mikrotik', $hostKey, (int) $row['id']]);
            return $this->get((int) $row['id']);
        }
        return $this->create($tenantId, [
            'name' => $name,
            'host' => $hostKey,
            'api_user' => $user,
            'api_pass' => $pass,
            'vendor' => 'mikrotik',
        ]);
    }

    /**
     * Grant access on the first online (or first) MikroTik for the tenant.
     * @return array{ok:bool,message:string,router_id?:int,username?:string}
     */
    public function grantSession(
        int $tenantId,
        string $username,
        string $password,
        int $durationMinutes,
        ?string $mac = null,
        ?string $comment = null
    ): array {
        $this->ensureEnvRouter($tenantId);
        $routers = $this->listForTenant($tenantId);
        if (!$routers) {
            // Direct env fallback (even without DB row write success)
            $hostRaw = trim((string) env('MIKROTIK_HOST', ''));
            if ($hostRaw === '') {
                return ['ok' => false, 'message' => 'No routers configured for this tenant'];
            }
            $host = $hostRaw;
            $port = (int) env('MIKROTIK_PORT', 8728);
            if (str_contains($hostRaw, ':')) {
                [$host, $p] = explode(':', $hostRaw, 2);
                $port = (int) $p ?: $port;
            }
            $client = new MikroTikClient(
                $host,
                (string) env('MIKROTIK_USER', 'admin'),
                (string) env('MIKROTIK_PASS', ''),
                $port
            );
            $limit = $this->formatUptime($durationMinutes);
            $profile = 'invitees';
            $ensured = $client->ensureInviteesUserProfile();
            if (empty($ensured['ok'])) {
                $profile = 'default';
            }
            return $client->grantHotspotUser($username, $password, $limit, $mac, $profile, $comment);
        }

        // Prefer online routers with credentials
        usort($routers, static function ($a, $b) {
            $ao = ($a['status'] ?? '') === 'online' ? 0 : 1;
            $bo = ($b['status'] ?? '') === 'online' ? 0 : 1;
            return $ao <=> $bo;
        });

        $limit = $this->formatUptime($durationMinutes);
        $errors = [];
        foreach ($routers as $router) {
            if (trim((string) ($router['host'] ?? '')) === '') {
                continue;
            }
            $client = $this->clientFor($router);
            $portal = app_url('/pages/portal.html?tenant_id=' . $tenantId);
            // Best-effort walled garden + invitees user profile/policy
            $client->pushHotspotDefaults($portal);
            $profile = 'invitees';
            $ensured = $client->ensureInviteesUserProfile();
            if (empty($ensured['ok'])) {
                $profile = 'default';
            }
            $res = $client->grantHotspotUser($username, $password, $limit, $mac, $profile, $comment);
            if (!empty($res['ok'])) {
                return $res + ['router_id' => (int) $router['id']];
            }
            $errors[] = ($router['name'] ?? 'router') . ': ' . ($res['message'] ?? 'failed');
        }

        return [
            'ok' => false,
            'message' => $errors
                ? ('Router grant failed: ' . implode('; ', $errors))
                : 'No reachable router with host/credentials',
        ];
    }

    private function formatUptime(int $minutes): string
    {
        $minutes = max(1, $minutes);
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;
        if ($h > 0 && $m > 0) {
            return "{$h}h{$m}m";
        }
        if ($h > 0) {
            return "{$h}h";
        }
        return "{$m}m";
    }
}
