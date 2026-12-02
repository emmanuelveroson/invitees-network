<?php
declare(strict_types=1);

namespace DiMaria\Sms;

use DiMaria\Http\HttpClient;

/** https://docs.beem.africa — POST https://apisms.beem.africa/v1/send */
final class BeemProvider implements SmsProviderInterface
{
    public function name(): string
    {
        return 'beem';
    }

    public function configured(): bool
    {
        $apiKey = (string) (env('BEEM_ACCESS_KEY') ?: env('BEEM_API_KEY', ''));
        $secret = (string) env('BEEM_SECRET_KEY', '');
        return trim($apiKey) !== '' && trim($secret) !== '';
    }

    public function send(string $phone, string $message, array $options = []): array
    {
        $apiKey = (string) (env('BEEM_ACCESS_KEY') ?: env('BEEM_API_KEY', ''));
        $secret = (string) env('BEEM_SECRET_KEY', '');
        $sender = (string) env('BEEM_SENDER_ID', env('SMS_SENDER_ID', 'INVITEES'));

        $res = HttpClient::request('POST', 'https://apisms.beem.africa/v1/send', [
            'source_addr' => $sender,
            'schedule_time' => '',
            'encoding' => 0,
            'message' => $message,
            'recipients' => [
                ['recipient_id' => 1, 'dest_addr' => $phone],
            ],
        ], [
            'Authorization' => 'Basic ' . base64_encode($apiKey . ':' . $secret),
            'Accept' => 'application/json',
        ]);

        $json = $res['json'] ?? [];
        $ok = $res['ok'] && (($json['successful'] ?? false) === true || (int) ($json['code'] ?? 0) === 100);

        return [
            'ok' => $ok,
            'provider' => $this->name(),
            'message' => $ok
                ? 'Beem accepted'
                : (($json['message'] ?? null) ?: ($res['error'] ?: 'Beem send failed')),
            'raw' => $json ?: $res['body'],
        ];
    }
}
