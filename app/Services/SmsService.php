<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Sms\RodSmsProvider;
use DiMaria\Sms\SmsProviderInterface;

/**
 * SMS with provider failover.
 * Order via SMS_PROVIDERS env (default: rodsms only)
 */
final class SmsService
{
    /** @var list<SmsProviderInterface> */
    private array $providers;

    public function __construct(?array $providers = null)
    {
        $this->providers = $providers ?: $this->buildProviders();
    }

    /**
     * @return array{ok:bool,provider:?string,attempts:list<array>,dry_run?:bool}
     */
    public function send(string $phone, string $message, array $options = []): array
    {
        $phone = $this->normalizePhone($phone);
        $logDir = dirname(__DIR__, 2) . '/storage/logs';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0775, true);
        }

        $configured = array_values(array_filter(
            $this->providers,
            static fn(SmsProviderInterface $p) => $p->configured()
        ));

        if (!$configured) {
            file_put_contents(
                $logDir . '/sms.log',
                sprintf("[%s] DRY-RUN to=%s msg=%s\n", date('c'), $phone, $message),
                FILE_APPEND
            );
            // Never pretend OTP/SMS succeeded when no provider key is configured.
            return [
                'ok' => false,
                'provider' => null,
                'dry_run' => true,
                'message' => 'SMS not sent (RODSMS_API_KEY missing)',
                'attempts' => [],
            ];
        }

        $attempts = [];
        foreach ($configured as $provider) {
            $opts = $options;
            if ($provider->name() === 'rodsms' && empty($opts['sms_type']) && !empty($opts['otp'])) {
                $opts['sms_type'] = 'otp';
            }
            $result = $provider->send($phone, $message, $opts);
            $attempts[] = $result;
            file_put_contents(
                $logDir . '/sms.log',
                sprintf(
                    "[%s] provider=%s to=%s ok=%s msg=%s\n",
                    date('c'),
                    $provider->name(),
                    $phone,
                    $result['ok'] ? '1' : '0',
                    $result['message']
                ),
                FILE_APPEND
            );
            if ($result['ok']) {
                return [
                    'ok' => true,
                    'provider' => $provider->name(),
                    'attempts' => $attempts,
                ];
            }
        }

        return [
            'ok' => false,
            'provider' => null,
            'attempts' => $attempts,
        ];
    }

    public function sendOtp(string $phone, string $code, string $purpose = 'signup'): array
    {
        $mins = (int) env('OTP_TTL_MINUTES', 10);
        $msg = "INVITEES NETWORK OTP: {$code}. Valid for {$mins} minutes. Do not share this code.";
        return $this->send($phone, $msg, [
            'otp' => true,
            'sms_type' => 'otp',
            'idempotency_key' => 'otp-' . $purpose . '-' . $phone . '-' . substr(hash('sha256', $code), 0, 8),
            'timeout' => 12,
        ]);
    }

    /**
     * Send OTP via email and/or SMS.
     *
     * Modes:
     * - parallel: SMS + email together (login/reset)
     * - email_first: email first; SMS only if email fails or is unavailable (signup)
     *
     * @param array{subject:string,html:string,text:string}|null $emailTpl
     * @return array{sms:array,email:?array}
     */
    public function sendOtpWithOptionalEmail(
        string $phone,
        string $code,
        string $purpose = 'signup',
        ?string $email = null,
        ?array $emailTpl = null,
        string $mode = 'parallel'
    ): array {
        $mins = (int) env('OTP_TTL_MINUTES', 10);
        $msg = "INVITEES NETWORK OTP: {$code}. Valid for {$mins} minutes. Do not share this code.";
        $phone = $this->normalizePhone($phone);
        $email = $email !== null ? trim($email) : '';
        $mode = strtolower(trim($mode));
        if ($mode !== 'email_first') {
            $mode = 'parallel';
        }

        if ($mode === 'email_first') {
            return $this->sendOtpEmailFirst($phone, $code, $purpose, $email, $emailTpl, $msg);
        }

        return $this->sendOtpParallel($phone, $code, $purpose, $email, $emailTpl, $msg);
    }

    /**
     * Signup path: prefer email; fall back to SMS only when email fails.
     *
     * @param array{subject:string,html:string,text:string}|null $emailTpl
     * @return array{sms:array,email:?array}
     */
    private function sendOtpEmailFirst(
        string $phone,
        string $code,
        string $purpose,
        string $email,
        ?array $emailTpl,
        string $msg
    ): array {
        $sms = ['ok' => false, 'provider' => null, 'attempts' => [], 'skipped' => true];
        $mail = null;
        $emailOk = false;

        if ($email !== '' && is_array($emailTpl)) {
            $mail = (new MailService())->send(
                $email,
                (string) ($emailTpl['subject'] ?? 'INVITEES NETWORK OTP'),
                (string) ($emailTpl['html'] ?? ''),
                (string) ($emailTpl['text'] ?? null)
            );
            $emailOk = !empty($mail['ok']);
        } else {
            $mail = [
                'ok' => false,
                'message' => $email === '' ? 'No email on account' : 'Email template missing',
            ];
        }

        // SMS only if email did not succeed
        if (!$emailOk) {
            $sms = $this->send($phone, $msg, [
                'otp' => true,
                'sms_type' => 'otp',
                'idempotency_key' => 'otp-' . $purpose . '-' . $phone . '-' . substr(hash('sha256', $code), 0, 8),
                'timeout' => 12,
            ]);
            unset($sms['skipped']);
        }

        return ['sms' => $sms, 'email' => $mail];
    }

    /**
     * @param array{subject:string,html:string,text:string}|null $emailTpl
     * @return array{sms:array,email:?array}
     */
    private function sendOtpParallel(
        string $phone,
        string $code,
        string $purpose,
        string $email,
        ?array $emailTpl,
        string $msg
    ): array {
        $provider = null;
        foreach ($this->buildProviders() as $p) {
            if ($p->configured() && $p->name() === 'rodsms') {
                $provider = $p;
                break;
            }
            if ($p->configured() && $provider === null) {
                $provider = $p;
            }
        }

        $jobs = [];
        $map = [];
        $useParallelSms = $provider instanceof \DiMaria\Sms\RodSmsProvider;
        if ($useParallelSms) {
            $key = (string) env('RODSMS_API_KEY', '');
            $sender = (string) env('RODSMS_SENDER_ID', env('SMS_SENDER_ID', 'INVITEES'));
            $jobs[] = [
                'method' => 'POST',
                'url' => 'https://www.rodsms.com/api/v1/messages',
                'json' => [
                    'sender_id' => $sender,
                    'recipient' => $phone,
                    'message' => $msg,
                    'sms_type' => 'otp',
                ],
                'headers' => [
                    'Authorization' => 'Bearer ' . $key,
                    'Accept' => 'application/json',
                    'Idempotency-Key' => 'otp-' . $purpose . '-' . $phone . '-' . substr(hash('sha256', $code), 0, 8),
                ],
                'timeout' => 12,
            ];
            $map[] = 'sms';
        }

        $apiKey = trim((string) env('RESEND_API_KEY', ''));
        if ($email !== '' && $apiKey !== '' && is_array($emailTpl)) {
            $fromEmail = (string) env('MAIL_FROM', 'noreply@inviteescard.com');
            $fromName = (string) env('MAIL_FROM_NAME', 'INVITEES NETWORK');
            $from = $fromName !== '' ? "{$fromName} <{$fromEmail}>" : $fromEmail;
            $jobs[] = [
                'method' => 'POST',
                'url' => 'https://api.resend.com/emails',
                'json' => [
                    'from' => $from,
                    'to' => [$email],
                    'subject' => (string) ($emailTpl['subject'] ?? 'INVITEES NETWORK OTP'),
                    'html' => (string) ($emailTpl['html'] ?? ''),
                    'text' => (string) ($emailTpl['text'] ?? ''),
                ],
                'headers' => [
                    'Authorization' => 'Bearer ' . $apiKey,
                    'Accept' => 'application/json',
                ],
                'timeout' => 12,
            ];
            $map[] = 'email';
        }

        $sms = ['ok' => false, 'provider' => null, 'attempts' => []];
        $mail = null;

        if ($jobs !== []) {
            $results = \DiMaria\Http\HttpClient::requestMany($jobs);
            foreach ($map as $i => $kind) {
                $res = $results[$i] ?? ['ok' => false, 'json' => null, 'error' => 'no response', 'status' => 0, 'body' => ''];
                if ($kind === 'sms') {
                    $ok = $res['ok'] && (($res['json']['success'] ?? false) === true);
                    if (!$ok) {
                        $fallback = $provider->send($phone, $msg, [
                            'otp' => true,
                            'sms_type' => 'otp',
                            'idempotency_key' => 'otp-' . $purpose . '-' . $phone . '-' . substr(hash('sha256', $code), 0, 8),
                            'timeout' => 12,
                        ]);
                        $ok = !empty($fallback['ok']);
                        $sms = [
                            'ok' => $ok,
                            'provider' => 'rodsms',
                            'attempts' => [[
                                'ok' => $ok,
                                'provider' => 'rodsms',
                                'message' => $ok ? 'SMS queued' : (string) ($fallback['message'] ?? 'SMS send failed'),
                            ]],
                        ];
                        $this->logSms('rodsms', $phone, $ok, $ok ? 'SMS queued' : (string) ($fallback['message'] ?? 'fail'));
                    } else {
                        $sms = [
                            'ok' => true,
                            'provider' => 'rodsms',
                            'attempts' => [[
                                'ok' => true,
                                'provider' => 'rodsms',
                                'message' => 'SMS queued',
                            ]],
                        ];
                        $this->logSms('rodsms', $phone, true, 'SMS queued');
                    }
                } else {
                    $ok = !empty($res['ok']);
                    $mail = [
                        'ok' => $ok,
                        'message' => $ok ? 'Email sent' : (($res['json']['message'] ?? null) ?: ($res['error'] ?: 'Email send failed')),
                        'id' => (string) (($res['json']['id'] ?? '')),
                    ];
                    $this->logEmail($email, (int) ($res['status'] ?? 0), (string) ($res['body'] ?? ''));
                }
            }
        } else {
            $sms = $this->send($phone, $msg, [
                'otp' => true,
                'sms_type' => 'otp',
                'idempotency_key' => 'otp-' . $purpose . '-' . $phone . '-' . substr(hash('sha256', $code), 0, 8),
            ]);
            if ($email !== '' && is_array($emailTpl)) {
                $mail = (new MailService())->send(
                    $email,
                    (string) ($emailTpl['subject'] ?? 'INVITEES NETWORK OTP'),
                    (string) ($emailTpl['html'] ?? ''),
                    (string) ($emailTpl['text'] ?? null)
                );
            }
        }

        if (empty($sms['ok']) && $provider && !($provider instanceof \DiMaria\Sms\RodSmsProvider)) {
            $sms = $this->send($phone, $msg, [
                'otp' => true,
                'sms_type' => 'otp',
                'idempotency_key' => 'otp-' . $purpose . '-' . $phone . '-' . substr(hash('sha256', $code), 0, 8),
            ]);
        }

        return ['sms' => $sms, 'email' => $mail];
    }

    private function logSms(string $provider, string $phone, bool $ok, string $message): void
    {
        $logDir = dirname(__DIR__, 2) . '/storage/logs';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0775, true);
        }
        file_put_contents(
            $logDir . '/sms.log',
            sprintf("[%s] provider=%s to=%s ok=%s msg=%s\n", date('c'), $provider, $phone, $ok ? '1' : '0', $message),
            FILE_APPEND
        );
    }

    private function logEmail(string $to, int $http, string $body): void
    {
        $logDir = dirname(__DIR__, 2) . '/storage/logs';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0775, true);
        }
        file_put_contents(
            $logDir . '/email.log',
            sprintf("[%s] to=%s http=%d body=%s\n", date('c'), $to, $http, $body),
            FILE_APPEND
        );
    }

    /** @return list<array{name:string,configured:bool}> */
    public function status(): array
    {
        return array_map(static fn(SmsProviderInterface $p) => [
            'name' => $p->name(),
            'configured' => $p->configured(),
        ], $this->providers);
    }

    /** @return list<SmsProviderInterface> */
    private function buildProviders(): array
    {
        $map = [
            'rodsms' => new RodSmsProvider(),
        ];
        $order = array_filter(array_map('trim', explode(',', (string) env('SMS_PROVIDERS', 'rodsms'))));
        $list = [];
        foreach ($order as $name) {
            if (isset($map[$name])) {
                $list[] = $map[$name];
            }
        }
        return $list ?: [new RodSmsProvider()];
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
