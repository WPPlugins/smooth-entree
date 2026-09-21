<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Contracts;

final class PaymentResult
{
    /** @param array<string, mixed> $raw */
    private function __construct(
        public readonly bool $ok,
        public readonly string $gatewayPaymentId = '',
        public readonly string $checkoutUrl = '',
        public readonly string $state = PaymentState::CREATED,
        public readonly ?string $method = null,
        public readonly array $raw = [],
        public readonly string $errorMessage = '',
    ) {
    }

    /** @param array<string, mixed> $raw */
    public static function success(
        string $gatewayPaymentId,
        string $checkoutUrl,
        string $state = PaymentState::OPEN,
        array $raw = [],
        ?string $method = null
    ): self {
        return new self(true, $gatewayPaymentId, $checkoutUrl, $state, $method, $raw);
    }

    public static function failure(string $message): self
    {
        return new self(false, '', '', PaymentState::FAILED, null, [], $message);
    }
}
