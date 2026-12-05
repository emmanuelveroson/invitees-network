<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;

final class PortalSettingsService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
        SchemaMigrator::run($this->db);
    }

    /** @return array<string, string> */
    public static function defaultCopy(): array
    {
        return [
            'hero_title' => 'Karibu {brand}',
            'hero_subtitle' => 'Ungana, nunua kifurushi na ufurahie intaneti ya haraka',
            'trust_1' => 'Salama',
            'trust_2' => 'Haraka',
            'trust_3' => 'Rahisi',
            'tab_buy' => 'Nunua Kifurushi',
            'tab_redeem' => 'Tumia Voucher',
            'section_packages' => 'Chagua Kifurushi',
            'featured_badge' => 'MAARUFU',
            'buy_button' => 'Nunua',
            'pay_heading' => 'MALIPO SALAMA KUPITIA',
            'redeem_title' => 'Una Code ya Voucher?',
            'redeem_help' => 'Weka code ili uunganishwe papo hapo.',
            'redeem_label' => 'Voucher code',
            'redeem_button' => 'Tumia Voucher & Unganisha',
            'sheet_title' => 'Nunua kifurushi',
            'sheet_sub' => 'Lipia kwa USSD kwenye simu yako',
            'pay_phone_label' => 'Namba ya simu (malipo)',
            'pay_button' => 'Lipia sasa',
            'cancel_button' => 'Ghairi',
            'footer' => '© {year} {brand}. Haki zote zimehifadhiwa.',
            'empty_packages' => 'Hakuna kifurushi kilichopatikana.',
            'care_prefix' => 'Msaada',
            'loading_packages' => 'Inapakia vifurushi…',
        ];
    }

    /** @return array<string, string> */
    public function platformCopy(): array
    {
        $row = $this->platformDefaultsRow();
        $decoded = [];
        if (!empty($row['copy_json'])) {
            $tmp = json_decode((string) $row['copy_json'], true);
            if (is_array($tmp)) {
                $decoded = $tmp;
            }
        }
        return array_merge(self::defaultCopy(), array_filter($decoded, static fn ($v) => is_string($v) && trim($v) !== ''));
    }

    public function getPlatformDefaults(): array
    {
        $row = $this->platformDefaultsRow();
        return [
            'copy' => $this->platformCopy(),
            'announce' => $row['announce'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    public function savePlatformDefaults(array $data): array
    {
        $cur = $this->getPlatformDefaults();
        $copy = $cur['copy'];
        if (isset($data['copy']) && is_array($data['copy'])) {
            foreach ($data['copy'] as $k => $v) {
                if (!is_string($k)) {
                    continue;
                }
                $copy[$k] = trim((string) $v);
            }
        }
        $announce = array_key_exists('announce', $data)
            ? trim((string) $data['announce'])
            : ($cur['announce'] ?? null);
        $payload = [json_encode($copy, JSON_UNESCAPED_UNICODE), $announce !== '' ? $announce : null];
        $chk = $this->db->query('SELECT id FROM platform_portal_defaults WHERE id = 1')->fetch();
        if (!$chk) {
            $this->db->prepare(
                'INSERT INTO platform_portal_defaults (id, copy_json, announce, updated_at) VALUES (1, ?, ?, CURRENT_TIMESTAMP)'
            )->execute($payload);
        } else {
            $this->db->prepare(
                'UPDATE platform_portal_defaults SET copy_json = ?, announce = ?, updated_at = CURRENT_TIMESTAMP WHERE id = 1'
            )->execute($payload);
        }

        return $this->getPlatformDefaults();
    }

    public function get(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM portal_settings WHERE tenant_id = ?');
        $stmt->execute([$tenantId]);
        $row = $stmt->fetch();
        if (!$row) {
            $this->db->prepare(
                'INSERT INTO portal_settings (tenant_id, brand_name, sms_auto, sms_template, promo_mode) VALUES (?, ?, 1, ?, ?)'
            )->execute([
                $tenantId,
                'INVITEES NETWORK',
                'INVITEES NETWORK: malipo yamethibitishwa. Voucher yako: {code}',
                'manual',
            ]);
            $stmt->execute([$tenantId]);
            $row = $stmt->fetch() ?: [
                'tenant_id' => $tenantId,
                'brand_name' => 'INVITEES NETWORK',
                'announce' => null,
                'care_phone' => null,
                'sms_auto' => 1,
                'sms_template' => 'INVITEES NETWORK: malipo yamethibitishwa. Voucher yako: {code}',
                'promo_mode' => 'manual',
                'copy_json' => null,
            ];
        }

        $tenantCopy = [];
        if (!empty($row['copy_json'])) {
            $decoded = json_decode((string) $row['copy_json'], true);
            if (is_array($decoded)) {
                $tenantCopy = $decoded;
            }
        }

        $platform = $this->getPlatformDefaults();
        $merged = array_merge(
            self::defaultCopy(),
            array_filter($platform['copy'] ?? [], static fn ($v) => is_string($v) && trim($v) !== ''),
            array_filter($tenantCopy, static fn ($v) => is_string($v) && trim($v) !== '')
        );

        $row['copy'] = $merged;
        $row['copy_overrides'] = $tenantCopy;
        $row['promo_mode'] = in_array(($row['promo_mode'] ?? 'manual'), ['auto', 'manual', 'off'], true)
            ? $row['promo_mode']
            : 'manual';

        if (($row['announce'] ?? null) === null || $row['announce'] === '') {
            if (!empty($platform['announce'])) {
                $row['announce_fallback'] = $platform['announce'];
            }
        }

        return $row;
    }

    public function save(int $tenantId, array $data): array
    {
        $cur = $this->get($tenantId);
        $copy = is_array($cur['copy_overrides'] ?? null) ? $cur['copy_overrides'] : [];
        if (isset($data['copy']) && is_array($data['copy'])) {
            foreach ($data['copy'] as $k => $v) {
                if (!is_string($k)) {
                    continue;
                }
                $val = trim((string) $v);
                if ($val === '') {
                    unset($copy[$k]);
                } else {
                    $copy[$k] = $val;
                }
            }
        }

        $promoMode = (string) ($data['promo_mode'] ?? $cur['promo_mode'] ?? 'manual');
        if (!in_array($promoMode, ['auto', 'manual', 'off'], true)) {
            $promoMode = 'manual';
        }

        $this->db->prepare(
            'UPDATE portal_settings SET brand_name = ?, announce = ?, care_phone = ?, sms_auto = ?, sms_template = ?, portal_banner = ?, copy_json = ?, promo_mode = ?, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = ?'
        )->execute([
            trim((string) ($data['brand_name'] ?? $cur['brand_name'] ?? 'INVITEES NETWORK')) ?: 'INVITEES NETWORK',
            isset($data['announce']) ? trim((string) $data['announce']) : ($cur['announce'] ?? null),
            isset($data['care_phone']) ? trim((string) $data['care_phone']) : ($cur['care_phone'] ?? null),
            array_key_exists('sms_auto', $data) ? (!empty($data['sms_auto']) ? 1 : 0) : (int) ($cur['sms_auto'] ?? 1),
            isset($data['sms_template']) ? (string) $data['sms_template'] : ($cur['sms_template'] ?? null),
            isset($data['portal_banner']) ? trim((string) $data['portal_banner']) : ($cur['portal_banner'] ?? null),
            $copy ? json_encode($copy, JSON_UNESCAPED_UNICODE) : null,
            $promoMode,
            $tenantId,
        ]);
        return $this->get($tenantId);
    }

    /** @return array<string, mixed> */
    private function platformDefaultsRow(): array
    {
        try {
            $row = $this->db->query('SELECT * FROM platform_portal_defaults WHERE id = 1')->fetch();
            return is_array($row) ? $row : [];
        } catch (\Throwable $e) {
            return [];
        }
    }
}
