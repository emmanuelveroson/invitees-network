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
    }

    public function get(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM portal_settings WHERE tenant_id = ?');
        $stmt->execute([$tenantId]);
        $row = $stmt->fetch();
        if ($row) {
            return $row;
        }
        $this->db->prepare(
            'INSERT INTO portal_settings (tenant_id, brand_name, sms_auto, sms_template) VALUES (?, ?, 1, ?)'
        )->execute([
            $tenantId,
            'INVITEES NETWORK',
            'INVITEES NETWORK: malipo yamethibitishwa. Voucher yako: {code}',
        ]);
        $stmt->execute([$tenantId]);
        return $stmt->fetch() ?: [
            'tenant_id' => $tenantId,
            'brand_name' => 'INVITEES NETWORK',
            'announce' => null,
            'care_phone' => null,
            'sms_auto' => 1,
            'sms_template' => 'INVITEES NETWORK: malipo yamethibitishwa. Voucher yako: {code}',
        ];
    }

    public function save(int $tenantId, array $data): array
    {
        $cur = $this->get($tenantId);
        $this->db->prepare(
            'UPDATE portal_settings SET brand_name = ?, announce = ?, care_phone = ?, sms_auto = ?, sms_template = ?, portal_banner = ?, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = ?'
        )->execute([
            trim((string) ($data['brand_name'] ?? $cur['brand_name'] ?? 'INVITEES NETWORK')) ?: 'INVITEES NETWORK',
            isset($data['announce']) ? trim((string) $data['announce']) : ($cur['announce'] ?? null),
            isset($data['care_phone']) ? trim((string) $data['care_phone']) : ($cur['care_phone'] ?? null),
            array_key_exists('sms_auto', $data) ? (!empty($data['sms_auto']) ? 1 : 0) : (int) ($cur['sms_auto'] ?? 1),
            isset($data['sms_template']) ? (string) $data['sms_template'] : ($cur['sms_template'] ?? null),
            isset($data['portal_banner']) ? trim((string) $data['portal_banner']) : ($cur['portal_banner'] ?? null),
            $tenantId,
        ]);
        return $this->get($tenantId);
    }
}
