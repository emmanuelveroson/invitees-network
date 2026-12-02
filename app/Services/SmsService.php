<?php
declare(strict_types=1);

namespace DiMaria\Services;

use DiMaria\Sms\BeemProvider;
use DiMaria\Sms\RodSmsProvider;
use DiMaria\Sms\SmsProviderInterface;

/**
 * SMS with provider failover.
 * Order via SMS_PROVIDERS env, e.g. rodsms,beem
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
            return [
                'ok' => true,
                'provider' => null,
                'dry_run' => true,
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
        ]);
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
            'beem' => new BeemProvider(),
        ];
        $order = array_filter(array_map('trim', explode(',', (string) env('SMS_PROVIDERS', 'rodsms,beem'))));
        $list = [];
        foreach ($order as $name) {
            if (isset($map[$name])) {
                $list[] = $map[$name];
            }
        }
        return $list ?: array_values($map);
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
