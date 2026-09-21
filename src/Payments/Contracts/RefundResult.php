<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Contracts;

final class RefundResult
{
    public const PENDING = 'pending';
    public const PROCESSING = 'processing';
    public const REFUNDED = 'refunded';
    public const FAILED = 'failed';

    /** @param array<string, mixed> $raw */
    public function __construct(
        public readonly bool $ok,
        public readonly string $status = self::PENDING,
        public readonly string $gatewayRefundId = '',
        public readonly int $amountCents = 0,
        public readonly array $raw = [],
        public readonly string $errorMessage = '',
    ) {
    }

    public static function failure(string $message): self
    {
        return new self(false, self::FAILED, '', 0, [], $message);
    }
}
