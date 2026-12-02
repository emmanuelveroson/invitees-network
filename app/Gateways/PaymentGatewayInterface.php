<?php
declare(strict_types=1);

namespace DiMaria\Gateways;

interface PaymentGatewayInterface
{
    public function code(): string;

    /** @return array{ok:bool, reference?:string, message?:string, raw?:mixed} */
    public function charge(array $payload): array;

    /** @return array{ok:bool, status:string, message?:string, raw?:mixed} */
    public function verify(string $reference): array;
}
