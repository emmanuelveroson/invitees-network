<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Http\HttpClient;

/** https://resend.com/docs — POST https://api.resend.com/emails */
final class MailService
{
    /**
     * @param string|list<string> $to
     * @return array{ok:bool,id?:string,message:string,dry_run?:bool,raw?:mixed}
     */
    public function send(string|array $to, string $subject, string $html, ?string $text = null): array
    {
        $toList = is_array($to) ? $to : [$to];
        $apiKey = trim((string) env('RESEND_API_KEY', ''));
        $fromEmail = (string) env('MAIL_FROM', 'noreply@inviteescard.com');
        $fromName = (string) env('MAIL_FROM_NAME', 'INVITEES NETWORK');
        $from = $fromName !== '' ? "{$fromName} <{$fromEmail}>" : $fromEmail;

        $logDir = dirname(__DIR__, 2) . '/storage/logs';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0775, true);
        }

        if ($apiKey === '') {
            file_put_contents(
                $logDir . '/email.log',
                sprintf(
                    "[%s] DRY-RUN to=%s subject=%s\n%s\n---\n",
                    date('c'),
                    implode(',', $toList),
                    $subject,
                    $text ?: strip_tags($html)
                ),
                FILE_APPEND
            );
            return [
                'ok' => true,
                'dry_run' => true,
                'message' => 'Email logged (RESEND_API_KEY missing)',
            ];
        }

        $payload = [
            'from' => $from,
            'to' => $toList,
            'subject' => $subject,
            'html' => $html,
        ];
        if ($text !== null) {
            $payload['text'] = $text;
        }

        $res = HttpClient::request('POST', 'https://api.resend.com/emails', $payload, [
            'Authorization' => 'Bearer ' . $apiKey,
            'Accept' => 'application/json',
        ]);

        file_put_contents(
            $logDir . '/email.log',
            sprintf("[%s] to=%s http=%d body=%s\n", date('c'), implode(',', $toList), $res['status'], $res['body']),
            FILE_APPEND
        );

        if (!$res['ok']) {
            return [
                'ok' => false,
                'message' => ($res['json']['message'] ?? null) ?: ($res['error'] ?: 'Resend failed'),
                'raw' => $res['json'] ?? $res['body'],
            ];
        }

        return [
            'ok' => true,
            'id' => (string) (($res['json']['id'] ?? '')),
            'message' => 'Email sent via Resend',
            'raw' => $res['json'],
        ];
    }

    public function configured(): bool
    {
        return trim((string) env('RESEND_API_KEY', '')) !== '';
    }
}
