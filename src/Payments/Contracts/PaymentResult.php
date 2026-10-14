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
        public readonly bool $unavailable = false,
    ) {
    }

    /**
     * Zegt deze HTTP-status dat de betaaldienst even niet bereikbaar is, in
     * plaats van dat hij de betaling weigert? Geen verbinding (0), te veel
     * verzoeken (429), een storing aan hun kant (5xx), of een token dat niet
     * meer geldt omdat het verversen via smoothentree.com niet lukte (401).
     * Dan kan het later wel, en houden we de plek van de gast vast.
     */
    public static function isUnavailableStatus(int $status): bool
    {
        return 0 === $status || 401 === $status || 429 === $status || $status >= 500;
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

    /**
     * @param bool $unavailable de dienst was niet bereikbaar; later opnieuw
     *                          proberen heeft zin (zie isUnavailableStatus)
     */
    public static function failure(string $message, bool $unavailable = false): self
    {
        return new self(false, '', '', PaymentState::FAILED, null, [], $message, $unavailable);
    }
}
