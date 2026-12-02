<?php
declare(strict_types=1);

namespace DiMaria\Services;

use PDO;

final class OtpService
{
    public function __construct(private PDO $db)
    {
    }

    public function issue(string $phone, string $purpose, ?int $userId = null): string
    {
        $length = max(4, (int) env('OTP_LENGTH', 6));
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= (string) random_int(0, 9);
        }

        $ttl = max(1, (int) env('OTP_TTL_MINUTES', 10));
        $expires = date('Y-m-d H:i:s', time() + ($ttl * 60));

        $this->db->prepare(
            'INSERT INTO otp_codes (user_id, phone, purpose, code_hash, expires_at) VALUES (?, ?, ?, ?, ?)'
        )->execute([
            $userId,
            $phone,
            $purpose,
            password_hash($code, PASSWORD_DEFAULT),
            $expires,
        ]);

        $logDir = dirname(__DIR__, 2) . '/storage/logs';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0775, true);
        }
        file_put_contents(
            $logDir . '/otp.log',
            sprintf("[%s] phone=%s purpose=%s otp=%s\n", date('c'), $phone, $purpose, $code),
            FILE_APPEND
        );

        return $code;
    }

    public function verify(string $phone, string $code, string $purpose): bool
    {
        if ((bool) env('OTP_DEMO_ACCEPT_ANY', false) && preg_match('/^\d{4,8}$/', $code)) {
            return true;
        }

        $stmt = $this->db->prepare(
            'SELECT * FROM otp_codes
             WHERE phone = ? AND purpose = ? AND consumed_at IS NULL AND expires_at >= CURRENT_TIMESTAMP
             ORDER BY id DESC LIMIT 5'
        );
        $stmt->execute([$phone, $purpose]);
        $rows = $stmt->fetchAll();
        foreach ($rows as $row) {
            if (password_verify($code, $row['code_hash'])) {
                $this->db->prepare('UPDATE otp_codes SET consumed_at = CURRENT_TIMESTAMP WHERE id = ?')
                    ->execute([(int) $row['id']]);
                return true;
            }
        }
        return false;
    }
}
