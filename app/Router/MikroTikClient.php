<?php
declare(strict_types=1);

namespace DiMaria\Router;

use RuntimeException;

/**
 * Minimal RouterOS API client (TCP binary protocol, default port 8728).
 * Works with RouterOS v6/v7 API without Composer packages.
 */
final class MikroTikClient
{
    /** @var resource|null */
    private $socket = null;
    private bool $loggedIn = false;

    public function __construct(
        private string $host,
        private string $user,
        private string $pass,
        private int $port = 8728,
        private int $timeout = 8
    ) {
    }

    public function __destruct()
    {
        $this->disconnect();
    }

    /** @return array{ok:bool, sessions:int, bandwidth_mbps:float, message:string, details?:array} */
    public function health(): array
    {
        try {
            $this->connect();
            $active = $this->query('/ip/hotspot/active/print');
            $ppp = $this->query('/ppp/active/print');
            $ifaces = $this->query('/interface/print', ['=stats=']);
            $sessions = count($active) + count($ppp);
            $rx = 0.0;
            $tx = 0.0;
            foreach ($ifaces as $iface) {
                $rx += (float) ($iface['rx-byte'] ?? 0);
                $tx += (float) ($iface['tx-byte'] ?? 0);
            }
            // Approximate Mbps from byte counters is not instantaneous; expose MB transferred instead-ish as mbps placeholder
            $mbps = round(($rx + $tx) / (1024 * 1024) / 60, 2);

            $resource = $this->systemResource();
            return [
                'ok' => true,
                'sessions' => $sessions,
                'bandwidth_mbps' => $mbps,
                'message' => "Online · {$sessions} live sessions",
                'details' => [
                    'hotspot_active' => count($active),
                    'ppp_active' => count($ppp),
                    'identity' => $this->systemIdentity(),
                    'board_name' => (string) ($resource['board-name'] ?? ''),
                    'version' => (string) ($resource['version'] ?? ''),
                    'architecture' => (string) ($resource['architecture-name'] ?? ''),
                    'model' => (string) ($resource['board-name'] ?? 'MikroTik'),
                ],
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'sessions' => 0,
                'bandwidth_mbps' => 0.0,
                'message' => $e->getMessage(),
            ];
        } finally {
            $this->disconnect();
        }
    }

    /**
     * Create/update a hotspot user and optionally bind MAC.
     * @return array{ok:bool,message:string,username?:string}
     */
    public function grantHotspotUser(
        string $username,
        string $password,
        string $limitUptime,
        ?string $mac = null,
        string $profile = 'default',
        ?string $comment = null
    ): array {
        try {
            $this->connect();
            $existing = $this->query('/ip/hotspot/user/print', ['?name=' . $username]);
            if ($existing) {
                $id = (string) ($existing[0]['.id'] ?? '');
                $set = [
                    '=.id=' . $id,
                    '=password=' . $password,
                    '=profile=' . $profile,
                    '=limit-uptime=' . $limitUptime,
                    '=disabled=no',
                ];
                if ($mac) {
                    $set[] = '=mac-address=' . strtoupper($mac);
                }
                if ($comment) {
                    $set[] = '=comment=' . $comment;
                }
                $this->write('/ip/hotspot/user/set', $set);
            } else {
                $add = [
                    '=name=' . $username,
                    '=password=' . $password,
                    '=profile=' . $profile,
                    '=limit-uptime=' . $limitUptime,
                ];
                if ($mac) {
                    $add[] = '=mac-address=' . strtoupper($mac);
                }
                if ($comment) {
                    $add[] = '=comment=' . $comment;
                }
                $this->write('/ip/hotspot/user/add', $add);
            }

            return [
                'ok' => true,
                'username' => $username,
                'message' => 'Hotspot user granted on MikroTik',
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        } finally {
            $this->disconnect();
        }
    }

    /**
     * Ensure hotspot user profile "invitees" exists (shared-users=1).
     * This is the profile/policy assigned to voucher sessions.
     */
    public function ensureInviteesUserProfile(): array
    {
        try {
            $this->connect();
            $existing = $this->query('/ip/hotspot/user/profile/print', ['?name=invitees']);
            if ($existing) {
                $id = (string) ($existing[0]['.id'] ?? '');
                if ($id !== '') {
                    $this->write('/ip/hotspot/user/profile/set', [
                        '=.id=' . $id,
                        '=shared-users=1',
                        '=transparent-proxy=yes',
                    ]);
                }
                return ['ok' => true, 'message' => 'invitees user profile ready', 'profile' => 'invitees'];
            }
            $this->write('/ip/hotspot/user/profile/add', [
                '=name=invitees',
                '=shared-users=1',
                '=transparent-proxy=yes',
                '=comment=INVITEES NETWORK vouchers',
            ]);
            return ['ok' => true, 'message' => 'invitees user profile created', 'profile' => 'invitees'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage(), 'profile' => 'default'];
        } finally {
            $this->disconnect();
        }
    }

    /** @return array{ok:bool,message:string} */
    public function pushHotspotDefaults(string $portalUrl): array
    {
        try {
            $this->connect();
            // Ensure server profile exists; set login-by http-chap,http-pap if possible
            $profiles = $this->query('/ip/hotspot/profile/print', ['?name=default']);
            if ($profiles) {
                $id = (string) ($profiles[0]['.id'] ?? '');
                if ($id !== '') {
                    $this->write('/ip/hotspot/profile/set', [
                        '=.id=' . $id,
                        '=html-directory=hotspot',
                        // Some ROS versions accept login-by; ignore failure via soft catch below
                    ]);
                }
            }
            // Hotspot *user* profile / policy for vouchers (hAP ac lite + other SOHO boards)
            try {
                $up = $this->query('/ip/hotspot/user/profile/print', ['?name=invitees']);
                if (!$up) {
                    $this->write('/ip/hotspot/user/profile/add', [
                        '=name=invitees',
                        '=shared-users=1',
                        '=transparent-proxy=yes',
                        '=comment=INVITEES NETWORK vouchers',
                    ]);
                } else {
                    $pid = (string) ($up[0]['.id'] ?? '');
                    if ($pid !== '') {
                        $this->write('/ip/hotspot/user/profile/set', [
                            '=.id=' . $pid,
                            '=shared-users=1',
                            '=transparent-proxy=yes',
                        ]);
                    }
                }
            } catch (\Throwable $ignored) {
                // Older RouterOS builds may differ; vouchers can still use "default"
            }
            // Walled garden for portal host
            $host = parse_url($portalUrl, PHP_URL_HOST) ?: '';
            if ($host !== '') {
                $wg = $this->query('/ip/hotspot/walled-garden/print', ['?dst-host=' . $host]);
                if (!$wg) {
                    $this->write('/ip/hotspot/walled-garden/add', [
                        '=dst-host=' . $host,
                        '=action=allow',
                        '=comment=INVITEES portal',
                    ]);
                }
            }
            return ['ok' => true, 'message' => 'Hotspot defaults applied (walled garden + invitees profile)'];
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        } finally {
            $this->disconnect();
        }
    }

    /** @return list<array<string,string>> */
    public function activeHotspotSessions(): array
    {
        $this->connect();
        try {
            return $this->query('/ip/hotspot/active/print');
        } finally {
            $this->disconnect();
        }
    }

    private function systemIdentity(): string
    {
        try {
            $rows = $this->query('/system/identity/print');
            return (string) ($rows[0]['name'] ?? '');
        } catch (\Throwable) {
            return '';
        }
    }

    /** @return array<string,string> */
    private function systemResource(): array
    {
        try {
            $rows = $this->query('/system/resource/print');
            return $rows[0] ?? [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * Best-effort hotspot defaults tuned for dual-band SOHO boards (hAP ac lite etc).
     * @return array{ok:bool,message:string,profile?:string}
     */
    public function ensureHapHotspotProfile(): array
    {
        $base = $this->ensureInviteesUserProfile();
        try {
            $this->connect();
            // Prefer shared-users=1 and keep transparent proxy for captive portal
            $existing = $this->query('/ip/hotspot/user/profile/print', ['?name=invitees']);
            if ($existing) {
                $id = (string) ($existing[0]['.id'] ?? '');
                if ($id !== '') {
                    $this->write('/ip/hotspot/user/profile/set', [
                        '=.id=' . $id,
                        '=shared-users=1',
                        '=transparent-proxy=yes',
                        '=comment=INVITEES NETWORK · hAP / vouchers',
                    ]);
                }
            }
            return [
                'ok' => true,
                'message' => 'hAP hotspot profile ready',
                'profile' => 'invitees',
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => (bool) ($base['ok'] ?? false),
                'message' => $e->getMessage(),
                'profile' => 'invitees',
            ];
        } finally {
            $this->disconnect();
        }
    }

    private function connect(): void
    {
        if ($this->loggedIn && is_resource($this->socket)) {
            return;
        }
        $errno = 0;
        $errstr = '';
        $socket = @fsockopen($this->host, $this->port, $errno, $errstr, $this->timeout);
        if (!$socket) {
            throw new RuntimeException("Cannot reach MikroTik API {$this->host}:{$this->port} ({$errstr})");
        }
        stream_set_timeout($socket, $this->timeout);
        $this->socket = $socket;

        $this->writeRaw(['/login', '=name=' . $this->user, '=password=' . $this->pass]);
        $reply = $this->readSentence();
        if (($reply[0] ?? '') === '!done') {
            $this->loggedIn = true;
            return;
        }
        // Challenge-response login (older ROS)
        $chal = null;
        foreach ($reply as $word) {
            if (str_starts_with($word, '=ret=')) {
                $chal = substr($word, 5);
            }
        }
        if ($chal === null) {
            throw new RuntimeException('MikroTik login failed: ' . implode(' ', $reply));
        }
        $hash = md5(chr(0) . $this->pass . pack('H*', $chal));
        $this->writeRaw(['/login', '=name=' . $this->user, '=response=00' . $hash]);
        $reply2 = $this->readSentence();
        if (($reply2[0] ?? '') !== '!done') {
            throw new RuntimeException('MikroTik login failed (challenge): ' . implode(' ', $reply2));
        }
        $this->loggedIn = true;
    }

    private function disconnect(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        $this->socket = null;
        $this->loggedIn = false;
    }

    /** @param list<string> $words @return list<array<string,string>> */
    private function query(string $cmd, array $extra = []): array
    {
        $this->write($cmd, $extra);
        $rows = [];
        $current = [];
        while (true) {
            $sentence = $this->readSentence();
            if ($sentence === [] || ($sentence[0] ?? '') === '!done') {
                break;
            }
            if (($sentence[0] ?? '') === '!trap' || ($sentence[0] ?? '') === '!fatal') {
                $msg = implode(' ', $sentence);
                throw new RuntimeException('RouterOS error: ' . $msg);
            }
            if (($sentence[0] ?? '') === '!re') {
                if ($current) {
                    $rows[] = $current;
                }
                $current = [];
                foreach (array_slice($sentence, 1) as $word) {
                    if (str_starts_with($word, '=')) {
                        $eq = strpos($word, '=', 1);
                        if ($eq !== false) {
                            $current[substr($word, 1, $eq - 1)] = substr($word, $eq + 1);
                        }
                    }
                }
            }
        }
        if ($current) {
            $rows[] = $current;
        }
        return $rows;
    }

    /** @param list<string> $attrs */
    private function write(string $cmd, array $attrs = []): void
    {
        $this->writeRaw(array_merge([$cmd], $attrs));
    }

    /** @param list<string> $words */
    private function writeRaw(array $words): void
    {
        if (!is_resource($this->socket)) {
            throw new RuntimeException('MikroTik socket not connected');
        }
        foreach ($words as $word) {
            $this->writeWord($word);
        }
        $this->writeWord(''); // end of sentence
    }

    private function writeWord(string $word): void
    {
        $len = strlen($word);
        $this->writeLength($len);
        if ($len > 0) {
            fwrite($this->socket, $word);
        }
    }

    private function writeLength(int $len): void
    {
        if ($len < 0x80) {
            fwrite($this->socket, chr($len));
        } elseif ($len < 0x4000) {
            $len |= 0x8000;
            fwrite($this->socket, chr(($len >> 8) & 0xFF) . chr($len & 0xFF));
        } elseif ($len < 0x200000) {
            $len |= 0xC00000;
            fwrite($this->socket, chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF));
        } elseif ($len < 0x10000000) {
            $len |= 0xE0000000;
            fwrite($this->socket, chr(($len >> 24) & 0xFF) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF));
        } else {
            fwrite($this->socket, chr(0xF0) . chr(($len >> 24) & 0xFF) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF));
        }
    }

    /** @return list<string> */
    private function readSentence(): array
    {
        $words = [];
        while (true) {
            $word = $this->readWord();
            if ($word === null) {
                break;
            }
            if ($word === '') {
                break;
            }
            $words[] = $word;
        }
        return $words;
    }

    private function readWord(): ?string
    {
        $len = $this->readLength();
        if ($len === null) {
            return null;
        }
        if ($len === 0) {
            return '';
        }
        $data = '';
        while (strlen($data) < $len) {
            $chunk = fread($this->socket, $len - strlen($data));
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('MikroTik socket closed while reading');
            }
            $data .= $chunk;
        }
        return $data;
    }

    private function readLength(): ?int
    {
        $c = fread($this->socket, 1);
        if ($c === false || $c === '') {
            return null;
        }
        $b = ord($c);
        if (($b & 0x80) === 0x00) {
            return $b;
        }
        if (($b & 0xC0) === 0x80) {
            $c2 = fread($this->socket, 1);
            return (($b & ~0xC0) << 8) + ord($c2);
        }
        if (($b & 0xE0) === 0xC0) {
            $rest = fread($this->socket, 2);
            return (($b & ~0xE0) << 16) + (ord($rest[0]) << 8) + ord($rest[1]);
        }
        if (($b & 0xF0) === 0xE0) {
            $rest = fread($this->socket, 3);
            return (($b & ~0xF0) << 24) + (ord($rest[0]) << 16) + (ord($rest[1]) << 8) + ord($rest[2]);
        }
        if (($b & 0xF8) === 0xF0) {
            $rest = fread($this->socket, 4);
            return (ord($rest[0]) << 24) + (ord($rest[1]) << 16) + (ord($rest[2]) << 8) + ord($rest[3]);
        }
        throw new RuntimeException('Invalid RouterOS length byte');
    }
}
