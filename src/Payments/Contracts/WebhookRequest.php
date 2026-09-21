<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Contracts;

/**
 * Het genormaliseerde resultaat van parseWebhook.
 *
 * eventKey is wat de melding uniek maakt en dient als dedupe-sleutel. Voor
 * Stripe is dat het event-id; voor Pay. en Mollie plakken we het betaal-id aan
 * de gemelde status, want die providers hebben geen event-id en herhalen
 * dezelfde melding bij elke statuswijziging.
 */
final class WebhookRequest
{
    public function __construct(
        public readonly bool $valid,
        public readonly string $gatewayPaymentId = '',
        public readonly string $eventKey = '',
        public readonly ?string $refundId = null,
        public readonly string $reason = '',
    ) {
    }

    public static function invalid(string $reason): self
    {
        return new self(false, '', '', null, $reason);
    }
}
