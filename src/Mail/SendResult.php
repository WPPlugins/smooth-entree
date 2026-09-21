<?php

declare(strict_types=1);

namespace SmoothEntree\Mail;

final class SendResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly string $messageId = '',
        public readonly string $error = '',
        /** True als opnieuw proberen zinvol is (netwerkfout, tijdelijke storing). */
        public readonly bool $retryable = true,
    ) {
    }

    public static function success(string $messageId = ''): self
    {
        return new self(true, $messageId);
    }

    public static function failure(string $error, bool $retryable = true): self
    {
        return new self(false, '', $error, $retryable);
    }
}
