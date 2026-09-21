<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Contracts;

/**
 * De status zoals de provider hem op dit moment kent. Dit is altijd opgehaald
 * bij de provider zelf, nooit overgenomen uit een webhook-body: dat is precies
 * wat een vervalste webhook onschadelijk maakt.
 */
final class PaymentSnapshot
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        public readonly bool $ok,
        public readonly string $state,
        public readonly int $amountCents = 0,
        public readonly int $refundedCents = 0,
        public readonly ?string $method = null,
        public readonly array $raw = [],
        public readonly string $errorMessage = '',
    ) {
    }

    public static function error(string $message): self
    {
        return new self(false, PaymentState::PENDING, 0, 0, null, [], $message);
    }

    public function isFullyRefunded(): bool
    {
        return $this->refundedCents > 0 && $this->refundedCents >= $this->amountCents;
    }

    public function isPartiallyRefunded(): bool
    {
        return $this->refundedCents > 0 && $this->refundedCents < $this->amountCents;
    }
}
