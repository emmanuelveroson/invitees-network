<?php
declare(strict_types=1);

namespace DiMaria\Sms;

interface SmsProviderInterface
{
    public function name(): string;

    public function configured(): bool;

    /**
     * @return array{ok:bool,provider:string,message:string,raw?:mixed}
     */
    public function send(string $phone, string $message, array $options = []): array;
}
