<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use DiMaria\Http\HttpClient;
use PDO;

/** WireGuard peer enroll via remote invitees-wg agent (cPanel cannot host WG). */
final class WireGuardService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
    }

    public function configured(): bool
    {
        return trim((string) env('WG_AGENT_URL', '')) !== ''
            && trim((string) env('WG_SERVER_PUBLIC_KEY', '')) !== '';
    }

    public function peerForRouter(int $routerId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM router_wg_peers WHERE router_id = ?');
        $stmt->execute([$routerId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * @return array{ok:bool,message:string,peer?:array,conf?:string,rsc?:string,agent?:array}
     */
    public function enroll(array $router): array
    {
        $routerId = (int) ($router['id'] ?? 0);
        if ($routerId < 1) {
            return ['ok' => false, 'message' => 'Invalid router'];
        }

        $existing = $this->peerForRouter($routerId);
        if ($existing) {
            return [
                'ok' => true,
                'message' => 'Already enrolled',
                'peer' => $this->publicPeer($existing),
                'conf' => $this->buildConf($existing),
                'rsc' => $this->buildRosScript($existing, $router),
            ];
        }

        $priv = $this->generatePrivateKey();
        $pub = $this->derivePublicKey($priv);
        $psk = $this->generatePrivateKey();
        $cidr = $this->allocateAddress($routerId);
        $endpoint = trim((string) env('WG_ENDPOINT', ''));
        $serverPub = trim((string) env('WG_SERVER_PUBLIC_KEY', ''));

        $agent = null;
        $status = 'pending';
        if ($this->configured()) {
            $agent = $this->agentRequest('POST', '/peers', [
                'id' => 'router-' . $routerId,
                'public_key' => $pub,
                'preshared_key' => $psk,
                'allowed_ips' => explode('/', $cidr)[0] . '/32',
            ]);
            $status = !empty($agent['ok']) ? 'active' : 'pending';
        }

        $this->db->prepare(
            'INSERT INTO router_wg_peers
             (router_id, public_key, preshared_key_enc, client_private_key_enc, address_cidr, endpoint, server_public_key, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $routerId,
            $pub,
            $psk,
            $priv,
            $cidr,
            $endpoint !== '' ? $endpoint : null,
            $serverPub !== '' ? $serverPub : null,
            $status,
        ]);

        $mgmtIp = explode('/', $cidr)[0];
        $this->db->prepare(
            'UPDATE routers SET mgmt_ip = ?, tunnel_status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
        )->execute([$mgmtIp, $status === 'active' ? 'down' : 'unknown', $routerId]);

        $peer = $this->peerForRouter($routerId);
        return [
            'ok' => true,
            'message' => $this->configured()
                ? ($status === 'active' ? 'WireGuard peer enrolled' : 'Peer saved; agent sync failed — check WG_AGENT_URL')
                : 'Peer saved locally (set WG_AGENT_URL + WG_SERVER_PUBLIC_KEY to sync)',
            'peer' => $peer ? $this->publicPeer($peer) : null,
            'conf' => $peer ? $this->buildConf($peer) : null,
            'rsc' => $peer ? $this->buildRosScript($peer, $router) : null,
            'agent' => $agent,
        ];
    }

    /**
     * @return array{ok:bool,message:string,tunnel_status?:string,last_handshake_at?:?string,peer?:array}
     */
    public function status(array $router): array
    {
        $routerId = (int) $router['id'];
        $peer = $this->peerForRouter($routerId);
        if (!$peer) {
            return ['ok' => false, 'message' => 'Not enrolled', 'tunnel_status' => 'unknown'];
        }

        $handshake = null;
        $up = false;
        if ($this->configured()) {
            $res = $this->agentRequest('GET', '/peers/router-' . $routerId . '/status');
            if (!empty($res['ok']) && is_array($res['json'] ?? null)) {
                $handshake = $res['json']['last_handshake_at'] ?? null;
                $up = !empty($res['json']['up']);
            }
        }

        $tunnel = $up ? 'up' : 'down';
        $this->db->prepare(
            'UPDATE router_wg_peers SET last_handshake_at = ?, status = ?, updated_at = CURRENT_TIMESTAMP WHERE router_id = ?'
        )->execute([$handshake, $up ? 'active' : 'pending', $routerId]);
        $this->db->prepare(
            'UPDATE routers SET tunnel_status = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
        )->execute([$tunnel, $routerId]);

        $peer = $this->peerForRouter($routerId);
        return [
            'ok' => true,
            'message' => 'OK',
            'tunnel_status' => $tunnel,
            'last_handshake_at' => $handshake,
            'peer' => $peer ? $this->publicPeer($peer) : null,
        ];
    }

    /** @return array{ok:bool,message:string} */
    public function revoke(array $router): array
    {
        $routerId = (int) $router['id'];
        $peer = $this->peerForRouter($routerId);
        if (!$peer) {
            return ['ok' => true, 'message' => 'No peer'];
        }
        if ($this->configured()) {
            $this->agentRequest('DELETE', '/peers/router-' . $routerId);
        }
        $this->db->prepare('DELETE FROM router_wg_peers WHERE router_id = ?')->execute([$routerId]);
        $this->db->prepare(
            'UPDATE routers SET tunnel_status = ?, mgmt_ip = NULL, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
        )->execute(['unknown', $routerId]);
        return ['ok' => true, 'message' => 'WireGuard peer revoked'];
    }

    public function buildConf(array $peer): string
    {
        $endpoint = (string) ($peer['endpoint'] ?? env('WG_ENDPOINT', ''));
        $serverPub = (string) ($peer['server_public_key'] ?? env('WG_SERVER_PUBLIC_KEY', ''));
        $dns = trim((string) env('WG_DNS', '1.1.1.1'));
        $lines = [
            '[Interface]',
            'PrivateKey = ' . $peer['client_private_key_enc'],
            'Address = ' . $peer['address_cidr'],
        ];
        if ($dns !== '') {
            $lines[] = 'DNS = ' . $dns;
        }
        $lines[] = '';
        $lines[] = '[Peer]';
        $lines[] = 'PublicKey = ' . $serverPub;
        if (!empty($peer['preshared_key_enc'])) {
            $lines[] = 'PresharedKey = ' . $peer['preshared_key_enc'];
        }
        if ($endpoint !== '') {
            $lines[] = 'Endpoint = ' . $endpoint;
        }
        $lines[] = 'AllowedIPs = ' . trim((string) env('WG_ALLOWED_IPS', '10.66.0.1/32'));
        $lines[] = 'PersistentKeepalive = 25';
        return implode("\n", $lines) . "\n";
    }

    public function buildRosScript(array $peer, array $router): string
    {
        $endpoint = (string) ($peer['endpoint'] ?? env('WG_ENDPOINT', ''));
        $serverPub = (string) ($peer['server_public_key'] ?? env('WG_SERVER_PUBLIC_KEY', ''));
        $addr = (string) $peer['address_cidr'];
        $name = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($router['name'] ?? 'invitees')) ?: 'invitees';
        $iface = 'wg-invitees';
        $psk = (string) ($peer['preshared_key_enc'] ?? '');
        $priv = (string) $peer['client_private_key_enc'];
        $listen = (int) env('WG_LISTEN_PORT', 13231);

        $out = [];
        $out[] = '# INVITEES NETWORK WireGuard enroll - ' . $name;
        $out[] = '/interface wireguard';
        $out[] = 'remove [find name="' . $iface . '"]';
        $out[] = 'add name="' . $iface . '" listen-port=' . $listen . ' private-key="' . $priv . '"';
        $out[] = '/ip address';
        $out[] = 'remove [find interface="' . $iface . '"]';
        $out[] = 'add address=' . $addr . ' interface="' . $iface . '"';
        $out[] = '/interface wireguard peers';
        $out[] = 'remove [find interface="' . $iface . '"]';
        $peerLine = 'add interface="' . $iface . '" public-key="' . $serverPub . '" allowed-address='
            . trim((string) env('WG_ALLOWED_IPS', '10.66.0.1/32'))
            . ' persistent-keepalive=25s';
        if ($endpoint !== '') {
            // endpoint host:port
            if (str_contains($endpoint, ':')) {
                [$eh, $ep] = explode(':', $endpoint, 2);
                $peerLine .= ' endpoint-address=' . $eh . ' endpoint-port=' . (int) $ep;
            } else {
                $peerLine .= ' endpoint-address=' . $endpoint . ' endpoint-port=51820';
            }
        }
        if ($psk !== '') {
            $peerLine .= ' preshared-key="' . $psk . '"';
        }
        $out[] = $peerLine;
        $out[] = '# Point INVITEES API host to this tunnel IP after handshake';
        return implode("\n", $out) . "\n";
    }

    /** @return array{ok:bool,status:int,body:string,json:?array,error:?string} */
    private function agentRequest(string $method, string $path, ?array $json = null): array
    {
        $base = rtrim((string) env('WG_AGENT_URL', ''), '/');
        $token = (string) env('WG_AGENT_TOKEN', '');
        if ($base === '') {
            return ['ok' => false, 'status' => 0, 'body' => '', 'json' => null, 'error' => 'WG_AGENT_URL empty'];
        }
        $res = HttpClient::request($method, $base . $path, $json, [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ], 20);
        $res['ok'] = $res['ok'] && $res['status'] >= 200 && $res['status'] < 300;
        return $res;
    }

    private function allocateAddress(int $routerId): string
    {
        $subnet = trim((string) env('WG_SUBNET', '10.66.0.0/24'));
        // Use .2 + (routerId % 250) inside /24; collision check
        if (!preg_match('#^(\d+\.\d+\.\d+)\.(\d+)/(\d+)$#', $subnet, $m)) {
            $prefix = '10.66.0';
        } else {
            $prefix = $m[1];
        }
        $used = [];
        foreach ($this->db->query('SELECT address_cidr FROM router_wg_peers')->fetchAll() as $row) {
            $used[(string) $row['address_cidr']] = true;
        }
        for ($i = 2; $i < 254; $i++) {
            $cand = $prefix . '.' . $i . '/32';
            // Prefer deterministic slot then next free
            $slot = 2 + ($routerId % 250);
            if ($i === 2) {
                $try = $prefix . '.' . $slot . '/32';
                if (!isset($used[$try])) {
                    return $try;
                }
            }
            if (!isset($used[$cand])) {
                return $cand;
            }
        }
        return $prefix . '.2/32';
    }

    private function generatePrivateKey(): string
    {
        $key = random_bytes(32);
        $key[0] = chr(ord($key[0]) & 248);
        $key[31] = chr(ord($key[31]) & 127);
        $key[31] = chr(ord($key[31]) | 64);
        return base64_encode($key);
    }

    private function derivePublicKey(string $privateB64): string
    {
        $priv = base64_decode($privateB64, true);
        if ($priv === false || strlen($priv) !== 32) {
            throw new \RuntimeException('Invalid WireGuard private key');
        }
        if (!function_exists('sodium_crypto_scalarmult_base')) {
            throw new \RuntimeException('sodium extension required for WireGuard keys');
        }
        return base64_encode(sodium_crypto_scalarmult_base($priv));
    }

    private function publicPeer(array $peer): array
    {
        unset($peer['client_private_key_enc'], $peer['preshared_key_enc']);
        $peer['has_keys'] = true;
        return $peer;
    }
}
