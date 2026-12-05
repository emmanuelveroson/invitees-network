<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;
use RuntimeException;

final class PortalPromoService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
        SchemaMigrator::run($this->db);
    }

    /** @return list<array<string, mixed>> */
    public function list(int $tenantId, ?int $siteId = null, int $limit = 50): array
    {
        $sql = 'SELECT * FROM portal_promos WHERE tenant_id = ?';
        $args = [$tenantId];
        if ($siteId) {
            $sql .= ' AND (site_id IS NULL OR site_id = ?)';
            $args[] = $siteId;
        }
        $sql .= ' ORDER BY CASE status WHEN \'active\' THEN 0 WHEN \'draft\' THEN 1 WHEN \'paused\' THEN 2 ELSE 3 END, priority DESC, id DESC LIMIT ' . max(1, min(200, $limit));
        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);
        return $stmt->fetchAll() ?: [];
    }

    public function get(int $tenantId, int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM portal_promos WHERE id = ? AND tenant_id = ?');
        $stmt->execute([$id, $tenantId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function save(int $tenantId, array $data, ?int $userId = null): array
    {
        $id = (int) ($data['id'] ?? 0);
        $title = trim((string) ($data['title'] ?? ''));
        $body = trim((string) ($data['body'] ?? ''));
        if ($title === '' || $body === '') {
            throw new RuntimeException('title and body required');
        }
        $angle = (string) ($data['angle'] ?? 'price');
        $allowedAngles = ['price', 'duration', 'featured', 'urgency', 'loyalty', 'bundle'];
        if (!in_array($angle, $allowedAngles, true)) {
            $angle = 'price';
        }
        $mode = (string) ($data['mode'] ?? 'manual');
        if (!in_array($mode, ['manual', 'auto'], true)) {
            $mode = 'manual';
        }
        $status = (string) ($data['status'] ?? 'draft');
        if (!in_array($status, ['draft', 'active', 'paused', 'expired'], true)) {
            $status = 'draft';
        }
        $siteId = isset($data['site_id']) && $data['site_id'] !== '' && $data['site_id'] !== null
            ? (int) $data['site_id']
            : null;
        $packageId = isset($data['package_id']) && $data['package_id'] !== '' && $data['package_id'] !== null
            ? (int) $data['package_id']
            : null;
        $priority = (int) ($data['priority'] ?? 0);
        $starts = (string) ($data['starts_at'] ?? date('Y-m-d 00:00:00'));
        $ends = (string) ($data['ends_at'] ?? date('Y-m-d 23:59:59'));

        if ($status === 'active') {
            $this->pauseOverlapping($tenantId, $siteId, $id ?: null);
        }

        if ($id > 0) {
            $cur = $this->get($tenantId, $id);
            if (!$cur) {
                throw new RuntimeException('Promo not found');
            }
            $this->db->prepare(
                'UPDATE portal_promos SET site_id=?, title=?, body=?, angle=?, mode=?, package_id=?, starts_at=?, ends_at=?, status=?, priority=? WHERE id=? AND tenant_id=?'
            )->execute([$siteId, $title, $body, $angle, $mode, $packageId, $starts, $ends, $status, $priority, $id, $tenantId]);
            return $this->get($tenantId, $id) ?: [];
        }

        $this->db->prepare(
            'INSERT INTO portal_promos (tenant_id, site_id, title, body, angle, mode, package_id, starts_at, ends_at, status, priority, created_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$tenantId, $siteId, $title, $body, $angle, $mode, $packageId, $starts, $ends, $status, $priority, $userId]);
        $newId = (int) $this->db->lastInsertId();
        return $this->get($tenantId, $newId) ?: [];
    }

    public function setStatus(int $tenantId, int $id, string $status): array
    {
        if (!in_array($status, ['draft', 'active', 'paused', 'expired'], true)) {
            throw new RuntimeException('Invalid status');
        }
        $cur = $this->get($tenantId, $id);
        if (!$cur) {
            throw new RuntimeException('Promo not found');
        }
        if ($status === 'active') {
            $siteId = isset($cur['site_id']) ? (int) $cur['site_id'] : null;
            $this->pauseOverlapping($tenantId, $siteId ?: null, $id);
        }
        $this->db->prepare('UPDATE portal_promos SET status = ? WHERE id = ? AND tenant_id = ?')
            ->execute([$status, $id, $tenantId]);
        return $this->get($tenantId, $id) ?: [];
    }

    public function activeFor(int $tenantId, ?int $siteId = null, ?string $now = null): ?array
    {
        $now = $now ?: date('Y-m-d H:i:s');
        $sql = "SELECT * FROM portal_promos
                WHERE tenant_id = ? AND status = 'active'
                  AND starts_at <= ? AND ends_at >= ?";
        $args = [$tenantId, $now, $now];
        if ($siteId) {
            $sql .= ' AND (site_id IS NULL OR site_id = ?)';
            $args[] = $siteId;
        } else {
            $sql .= ' AND site_id IS NULL';
        }
        $sql .= ' ORDER BY CASE WHEN site_id IS NOT NULL THEN 0 ELSE 1 END, priority DESC, id DESC LIMIT 1';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * If tenant promo_mode=auto and no active promo today, create one from suggestions.
     */
    public function ensureAutoDaily(int $tenantId, ?int $siteId = null): ?array
    {
        $settings = (new PortalSettingsService($this->db))->get($tenantId);
        $mode = (string) ($settings['promo_mode'] ?? 'manual');
        if ($mode === 'off') {
            return null;
        }
        if ($mode !== 'auto') {
            return $this->activeFor($tenantId, $siteId);
        }

        $active = $this->activeFor($tenantId, $siteId);
        if ($active) {
            return $active;
        }

        $suggestions = $this->suggestions($tenantId, $siteId);
        if (!$suggestions) {
            return null;
        }

        // Rotate by day-of-year among suggestions
        $pick = $suggestions[date('z') % count($suggestions)];
        $start = date('Y-m-d 00:00:00');
        $end = date('Y-m-d 23:59:59');

        return $this->save($tenantId, [
            'title' => $pick['title'],
            'body' => $pick['body'],
            'angle' => $pick['angle'],
            'mode' => 'auto',
            'package_id' => $pick['package_id'] ?? null,
            'site_id' => $siteId,
            'starts_at' => $start,
            'ends_at' => $end,
            'status' => 'active',
            'priority' => 10,
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function suggestions(int $tenantId, ?int $siteId = null): array
    {
        $pkgs = (new PackageService($this->db))->list($tenantId, true);
        if ($siteId) {
            $pkgs = array_values(array_filter($pkgs, static function ($p) use ($siteId) {
                $sid = $p['site_id'] ?? null;
                return $sid === null || $sid === '' || (int) $sid === $siteId;
            }));
        }
        if (!$pkgs) {
            return [[
                'angle' => 'loyalty',
                'title' => 'Tumia voucher',
                'body' => 'Una voucher? **Tumia papo hapo** na unganisha sasa.',
                'package_id' => null,
            ]];
        }

        usort($pkgs, static fn ($a, $b) => (float) $a['price_tzs'] <=> (float) $b['price_tzs']);
        $cheapest = $pkgs[0];
        $longest = $pkgs[0];
        foreach ($pkgs as $p) {
            if ((int) $p['duration_minutes'] >= (int) $longest['duration_minutes']) {
                $longest = $p;
            }
        }
        $featured = null;
        foreach ($pkgs as $p) {
            if ((int) ($p['is_featured'] ?? 0) === 1) {
                $featured = $p;
                break;
            }
        }
        $mid = $pkgs[(int) floor((count($pkgs) - 1) / 2)];

        $out = [];
        $out[] = [
            'angle' => 'price',
            'title' => 'Bei nzuri leo',
            'body' => 'Leo **' . $this->pkgLabel($cheapest) . '** kwa TZS ' . number_format((float) $cheapest['price_tzs'], 0) . ' tu',
            'package_id' => (int) $cheapest['id'],
        ];
        $out[] = [
            'angle' => 'duration',
            'title' => 'Muda mrefu',
            'body' => '**' . $this->pkgLabel($longest) . '** — intaneti kwa muda wa kutosha',
            'package_id' => (int) $longest['id'],
        ];
        if ($featured) {
            $out[] = [
                'angle' => 'featured',
                'title' => 'MAARUFU',
                'body' => 'MAARUFU: **' . ($featured['name'] ?: $this->pkgLabel($featured)) . '** — nunua sasa',
                'package_id' => (int) $featured['id'],
            ];
        }
        $hour = (int) date('G');
        $urgencyBody = ($hour >= 17)
            ? 'Leo jioni — **unganisha haraka** kabla ya usiku'
            : ((int) date('N') >= 6
                ? 'Wikiendi — **chagua kifurushi** na furahia Wi‑Fi'
                : 'Leo — **nunua sasa** uunganishwe papo hapo');
        $out[] = [
            'angle' => 'urgency',
            'title' => 'Leo tu',
            'body' => $urgencyBody,
            'package_id' => (int) ($featured['id'] ?? $cheapest['id']),
        ];
        $out[] = [
            'angle' => 'loyalty',
            'title' => 'Una voucher?',
            'body' => 'Una voucher? **Tumia papo hapo** na unganisha sasa.',
            'package_id' => null,
        ];
        $out[] = [
            'angle' => 'bundle',
            'title' => 'Bei na muda',
            'body' => 'Bei na muda — **' . ($mid['name'] ?: $this->pkgLabel($mid)) . '** kwa TZS ' . number_format((float) $mid['price_tzs'], 0),
            'package_id' => (int) $mid['id'],
        ];

        return $out;
    }

    public function trackEvent(int $tenantId, int $promoId, string $event, ?int $siteId = null, ?string $sessionKey = null): void
    {
        $allowed = ['impression', 'click', 'pay_start', 'pay_paid', 'redeem'];
        if (!in_array($event, $allowed, true) || $promoId <= 0) {
            return;
        }
        $promo = $this->get($tenantId, $promoId);
        if (!$promo) {
            return;
        }
        // Light dedupe for impressions: same session_key within 30 minutes
        if ($event === 'impression' && $sessionKey) {
            $stmt = $this->db->prepare(
                "SELECT id FROM portal_promo_events
                 WHERE promo_id = ? AND event = 'impression' AND session_key = ?
                   AND created_at >= datetime('now', '-30 minutes')
                 LIMIT 1"
            );
            try {
                $stmt->execute([$promoId, $sessionKey]);
                if ($stmt->fetch()) {
                    return;
                }
            } catch (\Throwable $e) {
                // MySQL datetime syntax differs — skip dedupe on failure
                try {
                    $stmt = $this->db->prepare(
                        "SELECT id FROM portal_promo_events
                         WHERE promo_id = ? AND event = 'impression' AND session_key = ?
                           AND created_at >= (NOW() - INTERVAL 30 MINUTE)
                         LIMIT 1"
                    );
                    $stmt->execute([$promoId, $sessionKey]);
                    if ($stmt->fetch()) {
                        return;
                    }
                } catch (\Throwable $e2) {
                }
            }
        }

        $this->db->prepare(
            'INSERT INTO portal_promo_events (promo_id, tenant_id, site_id, event, session_key) VALUES (?, ?, ?, ?, ?)'
        )->execute([$promoId, $tenantId, $siteId, $event, $sessionKey ? substr($sessionKey, 0, 64) : null]);
    }

    /** @return array<string, mixed> */
    public function stats(int $tenantId, ?string $from = null, ?string $to = null): array
    {
        $from = $from ?: date('Y-m-d 00:00:00', strtotime('-7 days'));
        $to = $to ?: date('Y-m-d 23:59:59');
        $stmt = $this->db->prepare(
            'SELECT event, COUNT(*) AS c FROM portal_promo_events
             WHERE tenant_id = ? AND created_at >= ? AND created_at <= ?
             GROUP BY event'
        );
        $stmt->execute([$tenantId, $from, $to]);
        $counts = [
            'impression' => 0,
            'click' => 0,
            'pay_start' => 0,
            'pay_paid' => 0,
            'redeem' => 0,
        ];
        foreach ($stmt->fetchAll() ?: [] as $row) {
            $ev = (string) ($row['event'] ?? '');
            if (isset($counts[$ev])) {
                $counts[$ev] = (int) $row['c'];
            }
        }
        $impressions = max(1, $counts['impression']);
        $counts['conversion_rate'] = round(($counts['pay_paid'] / $impressions) * 100, 1);
        $counts['from'] = $from;
        $counts['to'] = $to;

        $byPromo = $this->db->prepare(
            'SELECT e.promo_id, p.title, p.angle, e.event, COUNT(*) AS c
             FROM portal_promo_events e
             LEFT JOIN portal_promos p ON p.id = e.promo_id
             WHERE e.tenant_id = ? AND e.created_at >= ? AND e.created_at <= ?
             GROUP BY e.promo_id, e.event, p.title, p.angle
             ORDER BY e.promo_id DESC'
        );
        $byPromo->execute([$tenantId, $from, $to]);
        $counts['by_promo'] = $byPromo->fetchAll() ?: [];

        return $counts;
    }

    private function pauseOverlapping(int $tenantId, ?int $siteId, ?int $exceptId): void
    {
        if ($siteId) {
            $sql = "UPDATE portal_promos SET status = 'paused'
                    WHERE tenant_id = ? AND status = 'active' AND (site_id IS NULL OR site_id = ?)";
            $args = [$tenantId, $siteId];
        } else {
            $sql = "UPDATE portal_promos SET status = 'paused'
                    WHERE tenant_id = ? AND status = 'active' AND site_id IS NULL";
            $args = [$tenantId];
        }
        if ($exceptId) {
            $sql .= ' AND id != ?';
            $args[] = $exceptId;
        }
        $this->db->prepare($sql)->execute($args);
    }

    /** @param array<string, mixed> $pkg */
    private function pkgLabel(array $pkg): string
    {
        $m = (int) ($pkg['duration_minutes'] ?? 0);
        if ($m === 60) {
            return 'Saa 1';
        }
        if ($m === 180) {
            return 'Saa 3';
        }
        if ($m === 1440) {
            return 'Siku 1';
        }
        if ($m === 10080) {
            return 'Siku 7';
        }
        if ($m === 43200) {
            return 'Siku 30';
        }
        if (!empty($pkg['name'])) {
            return (string) $pkg['name'];
        }
        return $m . ' dak';
    }
}
