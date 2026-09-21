<?php

declare(strict_types=1);

namespace SmoothEntree\Mail;

interface Transport
{
    public function id(): string;

    public function label(): string;

    public function isConfigured(): bool;

    public function send(Message $message): SendResult;

    /**
     * Wat er in het DNS moet staan om deze verzendwijze te laten aankomen.
     *
     * @return array{spf?:string, dkim?:array<int, string>, dmarc?:bool}
     */
    public function dnsRequirements(): array;

    /**
     * @return array<string, array{label:string, type:string, help?:string, required?:bool}>
     */
    public function settingsFields(): array;
}
