<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Contracts;

final class RefundRequest
{
    public function __construct(
        public readonly string $gatewayPaymentId,
        public readonly int $amountCents,
        public readonly string $currency,
        public readonly string $description,
        /** De uuid van onze refundrij; dient als idempotency key. */
        public readonly string $idempotencyKey,
    ) {
    }
}
