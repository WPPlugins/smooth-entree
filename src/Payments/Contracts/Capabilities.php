<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Contracts;

final class Capabilities
{
    /** @param array<int, string> $methods */
    public function __construct(
        public readonly bool $refunds = true,
        public readonly bool $partialRefunds = true,
        public readonly bool $platformFee = false,
        public readonly bool $redirects = true,
        public readonly bool $webhooks = true,
        public readonly array $methods = [],
        /** Hoe lang de provider een betaling openhoudt; bepaalt onze reserveringsduur. */
        public readonly int $paymentTtlMinutes = 30,
    ) {
    }
}
