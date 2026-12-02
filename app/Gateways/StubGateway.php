<?php
declare(strict_types=1);

namespace DiMaria\Gateways;

/**
 * Local/dev gateway that always succeeds when credentials are missing.
 * Replace charge()/verify() bodies with real vendor API calls when keys are set.
 */
final class StubGateway implements PaymentGatewayInterface
{
    public function __construct(private string $gatewayCode)
    {
    }

    public function code(): string
    {
        return $this->gatewayCode;
    }

    public function charge(array $payload): array
    {
        $ref = strtoupper($this->gatewayCode) . '-' . bin2hex(random_bytes(6));
        return [
            'ok' => true,
            'reference' => $ref,
            'message' => $this->gatewayCode . ' charge accepted (stub)',
            'raw' => $payload,
        ];
    }

    public function verify(string $reference): array
    {
        return [
            'ok' => true,
            'status' => 'paid',
            'message' => 'Verified (stub)',
            'raw' => ['reference' => $reference],
        ];
    }
}
