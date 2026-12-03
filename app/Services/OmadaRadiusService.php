<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;

/**
 * INVITEES NETWORK — Omada / FreeRADIUS integration helpers.
 * Full controller automation lives on-site FreeRADIUS box (see invitees-radius/).
 */
final class OmadaRadiusService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
    }

    public function setupSheet(array $router): array
    {
        $site = rtrim((string) env('APP_URL', 'https://wifi.inviteescard.com'), '/');
        $secret = (string) ($router['radius_secret'] ?? env('RADIUS_SECRET', 'change-me'));
        return [
            'brand' => 'INVITEES NETWORK',
            'vendor' => $router['vendor'] ?? 'omada',
            'portal_url' => $site . '/pages/portal.html?tenant_id=' . (int) ($router['tenant_id'] ?? 0),
            'radius' => [
                'auth_port' => 1812,
                'acct_port' => 1813,
                'secret' => $secret,
                'note' => 'Point Omada RADIUS Profile to your FreeRADIUS box; box calls INVITEES NETWORK over HTTPS.',
            ],
            'steps' => [
                'Install FreeRADIUS box from deploy/invitees-radius (Docker).',
                'Set SKY_SITE_URL / INVITEES_SITE_URL to your APP_URL and RADIUS_API_KEY.',
                'Omada → RADIUS Profile → FreeRADIUS IP + secret.',
                'Omada → Portal → External RADIUS + External Web Portal = portal_url above.',
                'Allow pre-auth access to your domain.',
            ],
            'health' => $this->healthHints($router),
        ];
    }

    public function healthHints(array $router): array
    {
        $checks = [];
        $checks[] = [
            'name' => 'Router host',
            'ok' => trim((string) ($router['host'] ?? '')) !== '',
            'msg' => trim((string) ($router['host'] ?? '')) !== '' ? 'Host set' : 'Missing host / controller',
        ];
        $checks[] = [
            'name' => 'Vendor path',
            'ok' => in_array(($router['vendor'] ?? ''), ['omada', 'radius', 'ruijie', 'cudy', 'mikrotik'], true),
            'msg' => 'vendor=' . ($router['vendor'] ?? 'unknown'),
        ];
        $checks[] = [
            'name' => 'Portal HTTPS',
            'ok' => str_starts_with((string) env('APP_URL', ''), 'https://'),
            'msg' => 'Captive portal requires HTTPS APP_URL',
        ];
        $checks[] = [
            'name' => 'RADIUS secret',
            'ok' => trim((string) ($router['radius_secret'] ?? env('RADIUS_SECRET', ''))) !== '',
            'msg' => 'Shared secret configured',
        ];
        $checks[] = [
            'name' => 'Last seen',
            'ok' => !empty($router['last_seen_at']),
            'msg' => $router['last_seen_at'] ?? 'Never polled',
        ];
        $ok = !in_array(false, array_column($checks, 'ok'), true);
        return ['ok' => $ok, 'checks' => $checks];
    }

    public function ensureRadiusSecret(int $routerId): string
    {
        $stmt = $this->db->prepare('SELECT radius_secret FROM routers WHERE id = ?');
        $stmt->execute([$routerId]);
        $secret = (string) ($stmt->fetchColumn() ?: '');
        if ($secret === '') {
            $secret = bin2hex(random_bytes(12));
            $this->db->prepare('UPDATE routers SET radius_secret = ? WHERE id = ?')->execute([$secret, $routerId]);
        }
        return $secret;
    }
}
