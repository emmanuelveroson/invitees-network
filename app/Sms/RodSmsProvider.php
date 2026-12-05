<?php
declare(strict_types=1);

namespace DiMaria\Sms;

use DiMaria\Http\HttpClient;

/** https://rodsms.com/docs — Base URL https://rodsms.com/api/v1 */
final class RodSmsProvider implements SmsProviderInterface
{
    public function name(): string
    {
        return 'rodsms';
    }

    public function configured(): bool
    {
        return trim((string) env('RODSMS_API_KEY', '')) !== '';
    }

    public function send(string $phone, string $message, array $options = []): array
    {
        $key = (string) env('RODSMS_API_KEY', '');
        $sender = (string) env('RODSMS_SENDER_ID', env('SMS_SENDER_ID', 'INVITEES'));
        $smsType = (string) ($options['sms_type'] ?? 'transactional');

        $headers = [
            'Authorization' => 'Bearer ' . $key,
            'Accept' => 'application/json',
        ];
        if (!empty($options['idempotency_key'])) {
            $headers['Idempotency-Key'] = (string) $options['idempotency_key'];
        }

        $payload = [
            'sender_id' => $sender,
            'recipient' => $phone,
            'message' => $message,
            'sms_type' => $smsType,
        ];
        $urls = [
            'https://www.rodsms.com/api/v1/messages',
            'https://rodsms.com/api/v1/messages',
        ];
        $res = null;
        foreach ($urls as $url) {
            $res = HttpClient::request('POST', $url, $payload, $headers, (int) ($options['timeout'] ?? 25));
            $ok = $res['ok'] && (($res['json']['success'] ?? false) === true);
            if ($ok) {
                return [
                    'ok' => true,
                    'provider' => $this->name(),
                    'message' => 'SMS queued',
                    'raw' => $res['json'] ?? $res['body'],
                ];
            }
            // Retry alternate host only on transport / DNS style failures
            if ($res['error'] === null && ($res['status'] ?? 0) > 0) {
                break;
            }
        }

        return [
            'ok' => false,
            'provider' => $this->name(),
            'message' => (($res['json']['error']['message'] ?? null) ?: ($res['error'] ?: 'SMS send failed')),
            'raw' => $res['json'] ?? ($res['body'] ?? null),
        ];
    }
}
