<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Http\HttpClient;

/**
 * WhatsApp outbound alerts.
 * Supports Meta Cloud API, Ultramsg, or a generic HTTPS webhook.
 */
final class WhatsAppService
{
    public function configured(): bool
    {
        $provider = strtolower(trim((string) env('WHATSAPP_PROVIDER', '')));
        if ($provider === '' || $provider === 'off' || $provider === 'none') {
            return false;
        }
        return match ($provider) {
            'meta' => trim((string) env('WHATSAPP_TOKEN', '')) !== ''
                && trim((string) env('WHATSAPP_PHONE_ID', '')) !== '',
            'ultramsg' => trim((string) env('WHATSAPP_TOKEN', '')) !== ''
                && trim((string) env('WHATSAPP_INSTANCE', '')) !== '',
            'http', 'webhook' => trim((string) env('WHATSAPP_API_URL', '')) !== '',
            default => false,
        };
    }

    /**
     * @return array{ok:bool,provider:?string,message:string,dry_run?:bool,raw?:mixed}
     */
    public function send(string $phone, string $message): array
    {
        $phone = $this->normalizePhone($phone);
        $logDir = dirname(__DIR__, 2) . '/storage/logs';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0775, true);
        }

        if (!$this->configured()) {
            file_put_contents(
                $logDir . '/whatsapp.log',
                sprintf("[%s] DRY-RUN to=%s msg=%s\n", date('c'), $phone, $message),
                FILE_APPEND
            );
            return ['ok' => false, 'provider' => null, 'message' => 'WhatsApp not configured', 'dry_run' => true];
        }

        $provider = strtolower(trim((string) env('WHATSAPP_PROVIDER', 'http')));
        $result = match ($provider) {
            'meta' => $this->sendMeta($phone, $message),
            'ultramsg' => $this->sendUltramsg($phone, $message),
            default => $this->sendHttp($phone, $message),
        };

        file_put_contents(
            $logDir . '/whatsapp.log',
            sprintf(
                "[%s] provider=%s to=%s ok=%s msg=%s\n",
                date('c'),
                $provider,
                $phone,
                !empty($result['ok']) ? '1' : '0',
                (string) ($result['message'] ?? '')
            ),
            FILE_APPEND
        );

        return $result + ['provider' => $provider];
    }

    private function sendMeta(string $phone, string $message): array
    {
        $token = (string) env('WHATSAPP_TOKEN', '');
        $phoneId = (string) env('WHATSAPP_PHONE_ID', '');
        $url = 'https://graph.facebook.com/v19.0/' . rawurlencode($phoneId) . '/messages';
        $body = [
            'messaging_product' => 'whatsapp',
            'to' => $phone,
            'type' => 'text',
            'text' => ['body' => $message],
        ];
        $res = HttpClient::request('POST', $url, $body, [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ]);
        $json = $res['json'] ?? [];
        $ok = $res['ok'] && isset($json['messages'][0]['id']);
        return [
            'ok' => $ok,
            'message' => $ok ? 'WhatsApp sent' : (($json['error']['message'] ?? null) ?: ($res['error'] ?: 'WhatsApp send failed')),
            'raw' => $json,
        ];
    }

    private function sendUltramsg(string $phone, string $message): array
    {
        $token = (string) env('WHATSAPP_TOKEN', '');
        $instance = (string) env('WHATSAPP_INSTANCE', '');
        $url = 'https://api.ultramsg.com/' . rawurlencode($instance) . '/messages/chat';
        $res = HttpClient::request('POST', $url, [
            'token' => $token,
            'to' => '+' . $phone,
            'body' => $message,
        ], ['Accept' => 'application/json']);
        $json = $res['json'] ?? [];
        $ok = $res['ok'] && (($json['sent'] ?? '') === 'true' || ($json['success'] ?? false) === true || isset($json['id']));
        return [
            'ok' => $ok,
            'message' => $ok ? 'WhatsApp sent' : (($json['error'] ?? null) ?: ($res['error'] ?: 'WhatsApp send failed')),
            'raw' => $json,
        ];
    }

    private function sendHttp(string $phone, string $message): array
    {
        $url = (string) env('WHATSAPP_API_URL', '');
        $token = trim((string) env('WHATSAPP_TOKEN', ''));
        $headers = ['Accept' => 'application/json'];
        if ($token !== '') {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        $res = HttpClient::request('POST', $url, [
            'phone' => $phone,
            'to' => $phone,
            'message' => $message,
            'text' => $message,
        ], $headers);
        $json = $res['json'] ?? [];
        $ok = $res['ok'] && (($json['ok'] ?? true) !== false);
        return [
            'ok' => $ok,
            'message' => $ok ? 'WhatsApp sent' : (($json['message'] ?? null) ?: ($res['error'] ?: 'WhatsApp send failed')),
            'raw' => $json ?: $res['body'],
        ];
    }

    private function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/[\s\-()]/', '', $phone) ?? '';
        $phone = ltrim($phone, '+');
        if (str_starts_with($phone, '0') && strlen($phone) === 10) {
            return '255' . substr($phone, 1);
        }
        return $phone;
    }
}
