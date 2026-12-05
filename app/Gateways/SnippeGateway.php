<?php
declare(strict_types=1);

namespace DiMaria\Gateways;

use DiMaria\Http\HttpClient;

/**
 * https://docs.snippe.sh/docs/2026-01-25
 * Base URL: https://api.snippe.sh
 * Header: Authorization: Bearer <key>
 * Header: Snippe-Version: 2026-01-25
 */
final class SnippeGateway implements PaymentGatewayInterface
{
    private string $base;
    private string $apiKey;
    private string $version;

    public function __construct()
    {
        $this->base = rtrim((string) env('SNIPPE_BASE_URL', 'https://api.snippe.sh'), '/');
        // Prefer SNIPPE_SECRET_KEY (dashboard naming); fall back to SNIPPE_API_KEY
        $this->apiKey = (string) (env('SNIPPE_SECRET_KEY') ?: env('SNIPPE_API_KEY', ''));
        $this->version = (string) env('SNIPPE_API_VERSION', '2026-01-25');
    }

    public function code(): string
    {
        return 'snippe';
    }

    public function configured(): bool
    {
        return trim($this->apiKey) !== '';
    }

    public function charge(array $payload): array
    {
        if (!$this->configured()) {
            return ['ok' => false, 'message' => 'Payment gateway not configured'];
        }

        $amount = (int) ($payload['amount_tzs'] ?? 0);
        if ($amount < 500) {
            return ['ok' => false, 'message' => 'Minimum amount is TZS 500'];
        }

        $phone = $this->normalizePhone((string) ($payload['phone'] ?? ''));
        if ($phone === '') {
            return ['ok' => false, 'message' => 'Phone required for mobile money'];
        }
        // Snippe examples / past live traffic use E.164 with leading +
        $phoneE164 = str_starts_with($phone, '+') ? $phone : ('+' . $phone);

        $name = trim((string) ($payload['customer_name'] ?? 'Customer Portal'));
        $parts = preg_split('/\s+/', $name) ?: ['Customer'];
        $first = $parts[0] ?: 'Customer';
        $last = $parts[1] ?? 'User';
        $email = (string) ($payload['email'] ?? 'customer@inviteesnetwork.com');

        $body = [
            'payment_type' => 'mobile',
            'details' => [
                'amount' => $amount,
                'currency' => 'TZS', // Snippe collections are TZS-only (not USD)
            ],
            'phone_number' => $phoneE164,
            'customer' => [
                'firstname' => $first,
                'lastname' => $last,
                'email' => $email,
                'phone' => $phoneE164,
            ],
            'metadata' => [
                'tenant_id' => (string) ($payload['tenant_id'] ?? ''),
                'package_id' => (string) ($payload['package_id'] ?? ''),
                'order_id' => (string) ($payload['order_id'] ?? ('INV-' . time())),
            ],
            'description' => (string) ($payload['description'] ?? 'INVITEES NETWORK WiFi package'),
        ];

        // Snippe requires webhook_url on create (VAL_001). Localhost is fine for create/USSD;
        // use a public HTTPS URL in SNIPPE_WEBHOOK_URL for production delivery callbacks.
        $webhook = trim((string) env('SNIPPE_WEBHOOK_URL', ''));
        if ($webhook === '') {
            $webhook = app_url('/api/webhooks/snippe');
        }
        $body['webhook_url'] = $webhook;

        $idem = substr((string) ($payload['idempotency_key'] ?? ('inv' . bin2hex(random_bytes(6)))), 0, 30);

        $res = HttpClient::request('POST', $this->base . '/v1/payments', $body, [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'Idempotency-Key' => $idem,
            'Snippe-Version' => $this->version,
        ]);

        $json = $res['json'] ?? [];
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $ok = $res['ok'] && (($json['status'] ?? '') === 'success' || isset($data['reference']));

        if (!$ok) {
            return [
                'ok' => false,
                'message' => ($json['message'] ?? null) ?: ($res['error'] ?: 'Payment request failed'),
                'raw' => $json ?: $res['body'],
            ];
        }

        $reference = (string) ($data['reference'] ?? '');
        $status = (string) ($data['status'] ?? 'pending');
        // Creating a payment already triggers the MNO USSD prompt.
        // /push is optional and unsupported on some rails (e.g. Tunzaa / Mixx by Yas).
        $push = null;
        if ($reference !== '' && $status === 'pending' && !empty($payload['force_push'])) {
            $push = $this->push($reference);
            if (
                empty($push['ok'])
                && is_string($push['message'] ?? null)
                && str_contains(strtolower((string) $push['message']), 'does not support push')
            ) {
                $push['ok'] = true;
                $push['message'] = 'USSD already sent on create (retrigger not supported on this MNO)';
            }
        }

        return [
            'ok' => true,
            'reference' => $reference,
            'message' => 'USSD prompt sent — confirm TZS ' . $amount . ' on your phone',
            'status' => $status,
            'push' => $push,
            'raw' => $json,
        ];
    }

    public function verify(string $reference): array
    {
        if (!$this->configured()) {
            return ['ok' => false, 'status' => 'unknown', 'message' => 'Payment gateway not configured'];
        }

        $res = HttpClient::request('GET', $this->base . '/v1/payments/' . rawurlencode($reference), null, [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'Snippe-Version' => $this->version,
        ]);

        $json = $res['json'] ?? [];
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $status = (string) ($data['status'] ?? 'unknown');
        $ok = $res['ok'] && $status === 'completed';

        return [
            'ok' => $ok,
            'status' => $status,
            'message' => $ok ? 'Paid' : ('Payment status: ' . $status),
            'raw' => $json,
            'data' => $data,
        ];
    }

    public function balance(): array
    {
        if (!$this->configured()) {
            return ['ok' => false, 'message' => 'Payment gateway not configured', 'available' => 0, 'balance' => 0];
        }

        $res = HttpClient::request('GET', $this->base . '/v1/payments/balance', null, [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'Snippe-Version' => $this->version,
        ]);

        $json = $res['json'] ?? [];
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $available = (int) ($data['available']['value'] ?? 0);
        $balance = (int) ($data['balance']['value'] ?? 0);

        return [
            'ok' => (bool) $res['ok'],
            'available' => $available,
            'balance' => $balance,
            'currency' => (string) ($data['balance']['currency'] ?? 'TZS'),
            'display' => (string) ($data['available']['display'] ?? ('TSh ' . number_format($available))),
            'message' => $res['ok']
                ? 'Balance loaded'
                : (($json['message'] ?? null) ?: ($res['error'] ?: 'Balance check failed')),
            'raw' => $json,
            // Collections (customer USSD pay-in) work at TZS 0; balance is for payouts/disbursements.
            'collections_ready' => true,
            'payouts_ready' => $available > 0,
            'topup_url' => '',
        ];
    }

    public function push(string $reference): array
    {
        if (!$this->configured()) {
            return ['ok' => false, 'message' => 'Payment gateway not configured'];
        }

        $res = HttpClient::request('POST', $this->base . '/v1/payments/' . rawurlencode($reference) . '/push', [], [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'Snippe-Version' => $this->version,
        ]);

        $json = $res['json'] ?? [];
        $ok = $res['ok'] && (($json['status'] ?? '') === 'success');
        return [
            'ok' => $ok,
            'message' => $ok ? 'USSD push resent' : (($json['message'] ?? null) ?: ($res['error'] ?: 'Push failed')),
            'raw' => $json,
        ];
    }

    /**
     * Send mobile-money disbursement (payout).
     * Docs: POST /v1/payouts/send channel=mobile
     *
     * @param array{amount_tzs:int|float,phone:string,recipient_name?:string,narration?:string,idempotency_key?:string,metadata?:array} $payload
     * @return array{ok:bool,reference?:string,status?:string,message:string,raw?:mixed}
     */
    public function disburse(array $payload): array
    {
        if (!$this->configured()) {
            return ['ok' => false, 'message' => 'Payout gateway not configured'];
        }

        $amount = (int) round((float) ($payload['amount_tzs'] ?? 0));
        if ($amount < 5000) {
            return ['ok' => false, 'message' => 'Minimum payout is TZS 5,000'];
        }

        $phone = $this->normalizePhone((string) ($payload['phone'] ?? ''));
        if ($phone === '' || strlen($phone) < 12) {
            return ['ok' => false, 'message' => 'Valid recipient phone required for payout'];
        }

        $name = trim((string) ($payload['recipient_name'] ?? 'INVITEES Partner'));
        if ($name === '') {
            $name = 'INVITEES Partner';
        }

        $webhook = trim((string) env('SNIPPE_WEBHOOK_URL', ''));
        if ($webhook === '') {
            $webhook = app_url('/api/webhooks/snippe');
        }

        $body = [
            'amount' => $amount,
            'channel' => 'mobile',
            'recipient_phone' => $phone,
            'recipient_name' => $name,
            'narration' => (string) ($payload['narration'] ?? 'INVITEES NETWORK wallet withdrawal'),
            'webhook_url' => $webhook,
            'metadata' => is_array($payload['metadata'] ?? null) ? $payload['metadata'] : [],
        ];

        $idem = substr((string) ($payload['idempotency_key'] ?? ('wd' . bin2hex(random_bytes(8)))), 0, 48);

        $res = HttpClient::request('POST', $this->base . '/v1/payouts/send', $body, [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'Idempotency-Key' => $idem,
            'Snippe-Version' => $this->version,
        ]);

        $json = $res['json'] ?? [];
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $ok = $res['ok'] && (($json['status'] ?? '') === 'success' || isset($data['reference']));
        if (!$ok) {
            return [
                'ok' => false,
                'message' => ($json['message'] ?? null) ?: ($res['error'] ?: 'Payout request failed'),
                'raw' => $json ?: $res['body'],
            ];
        }

        return [
            'ok' => true,
            'reference' => (string) ($data['reference'] ?? ''),
            'status' => (string) ($data['status'] ?? 'pending'),
            'message' => 'Payout submitted',
            'raw' => $json,
            'data' => $data,
        ];
    }

    public function verifyPayout(string $reference): array
    {
        if (!$this->configured()) {
            return ['ok' => false, 'status' => 'unknown', 'message' => 'Payout gateway not configured'];
        }

        $res = HttpClient::request('GET', $this->base . '/v1/payouts/' . rawurlencode($reference), null, [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'Snippe-Version' => $this->version,
        ]);

        $json = $res['json'] ?? [];
        $data = is_array($json['data'] ?? null) ? $json['data'] : [];
        $status = (string) ($data['status'] ?? 'unknown');

        return [
            'ok' => $res['ok'] && $status === 'completed',
            'status' => $status,
            'message' => 'Payout status: ' . $status,
            'raw' => $json,
            'data' => $data,
        ];
    }

    private function normalizePhone(string $phone): string
    {
        $phone = preg_replace('/\s+/', '', $phone) ?? '';
        $phone = ltrim($phone, '+');
        if (str_starts_with($phone, '0') && strlen($phone) === 10) {
            return '255' . substr($phone, 1);
        }
        return $phone;
    }
}
