<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Contracts;

final class PaymentRequest
{
    /**
     * @param array<int, array{description:string, qty:int, unit_price_cents:int, vat_rate:float, total_cents:int}> $lines
     */
    public function __construct(
        public readonly int $orderId,
        public readonly string $orderUuid,
        public readonly string $orderNumber,
        public readonly int $amountCents,
        public readonly string $currency,
        public readonly string $description,
        public readonly string $returnUrl,
        public readonly string $webhookUrl,
        public readonly string $idempotencyKey,
        public readonly string $locale = 'nl_NL',
        public readonly array $lines = [],
        public readonly string $buyerEmail = '',
        public readonly string $buyerName = '',
        /**
         * Vergoeding die naar het platform gaat. Alleen bruikbaar met een
         * Connect-koppeling; zonder OAuth negeren adapters dit veld.
         */
        public readonly int $platformFeeCents = 0,
        /** Herkenningsteken van de integratie, bijvoorbeeld Pay. stats.object. */
        public readonly string $partnerCode = '',
    ) {
    }

    /** Twee letters die de meeste providers als taal willen. */
    public function languageCode(): string
    {
        return strtolower(substr($this->locale, 0, 2));
    }

    /** nl_NL naar nl_NL, nl naar nl_NL: het formaat dat Mollie verwacht. */
    public function localeTag(): string
    {
        if (preg_match('/^[a-z]{2}_[A-Z]{2}$/', $this->locale)) {
            return $this->locale;
        }

        $map = ['nl' => 'nl_NL', 'en' => 'en_GB', 'de' => 'de_DE', 'fr' => 'fr_FR', 'es' => 'es_ES'];

        return $map[$this->languageCode()] ?? 'en_GB';
    }
}
