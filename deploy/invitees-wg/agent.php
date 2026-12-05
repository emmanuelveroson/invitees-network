<?php
declare(strict_types=1);

/** Tiny WireGuard peer API for INVITEES NETWORK (invitees-wg). */

$iface = getenv('WG_IFACE') ?: 'wg0';
$token = getenv('WG_AGENT_TOKEN') ?: '';
$peersDir = '/var/lib/invitees-wg/peers';
if (!is_dir($peersDir)) {
    mkdir($peersDir, 0750, true);
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

header('Content-Type: application/json');

function json_out(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

function auth_ok(string $token): bool
{
    if ($token === '') {
        return true;
    }
    $hdr = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    return hash_equals('Bearer ' . $token, $hdr);
}

if (!auth_ok($token)) {
    json_out(['ok' => false, 'message' => 'Unauthorized'], 401);
}

if ($path === '/health' && $method === 'GET') {
    $pub = @file_get_contents('/etc/wireguard/' . $iface . '.pub') ?: '';
    json_out(['ok' => true, 'iface' => $iface, 'server_public_key' => trim($pub)]);
}

$body = file_get_contents('php://input') ?: '';
$json = $body !== '' ? (json_decode($body, true) ?: []) : [];

if ($path === '/peers' && $method === 'POST') {
    $id = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($json['id'] ?? '')) ?: '';
    $pub = trim((string) ($json['public_key'] ?? ''));
    $psk = trim((string) ($json['preshared_key'] ?? ''));
    $allowed = trim((string) ($json['allowed_ips'] ?? ''));
    if ($id === '' || $pub === '' || $allowed === '') {
        json_out(['ok' => false, 'message' => 'id, public_key, allowed_ips required'], 422);
    }
    $peerConf = "\n[Peer]\nPublicKey = {$pub}\nAllowedIPs = {$allowed}\n";
    if ($psk !== '') {
        $peerConf .= "PresharedKey = {$psk}\n";
    }
    file_put_contents($peersDir . '/' . $id . '.conf', $peerConf);
    // Live apply
    $cmd = sprintf(
        'wg set %s peer %s allowed-ips %s%s 2>&1',
        escapeshellarg($iface),
        escapeshellarg($pub),
        escapeshellarg($allowed),
        $psk !== '' ? ' preshared-key /dev/stdin' : ''
    );
    if ($psk !== '') {
        $descriptors = [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']];
        $proc = proc_open(
            sprintf('wg set %s peer %s allowed-ips %s preshared-key /dev/stdin', escapeshellarg($iface), escapeshellarg($pub), escapeshellarg($allowed)),
            $descriptors,
            $pipes
        );
        if (is_resource($proc)) {
            fwrite($pipes[0], $psk . "\n");
            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            proc_close($proc);
        }
    } else {
        shell_exec($cmd);
    }
    json_out(['ok' => true, 'id' => $id, 'public_key' => $pub]);
}

if (preg_match('#^/peers/([a-zA-Z0-9_-]+)/status$#', $path, $m) && $method === 'GET') {
    $id = $m[1];
    $file = $peersDir . '/' . $id . '.conf';
    if (!is_file($file)) {
        json_out(['ok' => false, 'message' => 'Peer not found'], 404);
    }
    $conf = file_get_contents($file) ?: '';
    if (!preg_match('/PublicKey = (.+)/', $conf, $pm)) {
        json_out(['ok' => false, 'message' => 'Bad peer file'], 500);
    }
    $pub = trim($pm[1]);
    $dump = shell_exec('wg show ' . escapeshellarg($iface) . ' dump') ?: '';
    $up = false;
    $handshake = null;
    foreach (explode("\n", trim($dump)) as $i => $line) {
        if ($i === 0) {
            continue; // interface line
        }
        $parts = explode("\t", $line);
        if (($parts[0] ?? '') === $pub) {
            $ts = (int) ($parts[4] ?? 0);
            if ($ts > 0) {
                $handshake = gmdate('c', $ts);
                $up = (time() - $ts) < 180;
            }
            break;
        }
    }
    json_out(['ok' => true, 'id' => $id, 'up' => $up, 'last_handshake_at' => $handshake]);
}

if (preg_match('#^/peers/([a-zA-Z0-9_-]+)$#', $path, $m) && $method === 'DELETE') {
    $id = $m[1];
    $file = $peersDir . '/' . $id . '.conf';
    $pub = null;
    if (is_file($file)) {
        $conf = file_get_contents($file) ?: '';
        if (preg_match('/PublicKey = (.+)/', $conf, $pm)) {
            $pub = trim($pm[1]);
        }
        unlink($file);
    }
    if ($pub) {
        shell_exec('wg set ' . escapeshellarg($iface) . ' peer ' . escapeshellarg($pub) . ' remove 2>&1');
    }
    json_out(['ok' => true, 'id' => $id]);
}

json_out(['ok' => false, 'message' => 'Not found'], 404);
