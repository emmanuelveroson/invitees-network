<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Database;
use PDO;

/** In-app + SMS + email + WhatsApp + browser-facing notification fan-out. */
final class NotificationService
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?: Database::pdo();
        SchemaMigrator::run($this->db);
    }

    public function pushInApp(int $userId, string $title, string $body = ''): void
    {
        try {
            $this->db->prepare(
                'INSERT INTO notifications (user_id, title, body, is_read, created_at) VALUES (?, ?, ?, 0, CURRENT_TIMESTAMP)'
            )->execute([$userId, substr($title, 0, 190), $body !== '' ? substr($body, 0, 2000) : null]);
        } catch (\Throwable $e) {
        }
    }

    /**
     * @param array{phone?:?string,email?:?string,user_id?:?int,whatsapp?:?string} $to
     */
    public function alert(array $to, string $title, string $body): void
    {
        $userId = isset($to['user_id']) ? (int) $to['user_id'] : 0;
        if ($userId > 0) {
            $this->pushInApp($userId, $title, $body);
        }
        $phone = trim((string) ($to['phone'] ?? ''));
        $email = trim((string) ($to['email'] ?? ''));
        $wa = trim((string) ($to['whatsapp'] ?? $phone));
        $smsText = 'INVITEES: ' . $title . ' — ' . $body;

        if ($phone !== '') {
            try {
                (new SmsService())->send($phone, $smsText);
            } catch (\Throwable $e) {
            }
        }
        if ($email !== '') {
            try {
                $tpl = EmailTemplate::alert($title, $body);
                (new MailService())->send(
                    $email,
                    $tpl['subject'],
                    $tpl['html'],
                    $tpl['text']
                );
            } catch (\Throwable $e) {
            }
        }
        if ($wa !== '') {
            try {
                (new WhatsAppService())->send($wa, $smsText);
            } catch (\Throwable $e) {
            }
        }
    }

    /** @return list<array<string,mixed>> */
    public function listForUser(int $userId, int $limit = 50): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM notifications WHERE user_id = ? ORDER BY id DESC LIMIT ?'
        );
        $stmt->bindValue(1, $userId, PDO::PARAM_INT);
        $stmt->bindValue(2, max(1, min(200, $limit)), PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    public function markRead(int $userId, ?int $id = null): void
    {
        if ($id) {
            $this->db->prepare('UPDATE notifications SET is_read = 1 WHERE id = ? AND user_id = ?')
                ->execute([$id, $userId]);
            return;
        }
        $this->db->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ?')->execute([$userId]);
    }
}
