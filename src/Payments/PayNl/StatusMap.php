<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\PayNl;

use SmoothEntree\Payments\Contracts\PaymentState;

/**
 * Pay. gebruikt numerieke statuscodes. Deze tabel is overgenomen uit de
 * documentatie (developer.pay.nl, transaction statuses).
 *
 * De belangrijkste regel staat onderaan: een code die hier niet in staat wordt
 * PENDING, nooit PAID. Een onbekende code als betaald opvatten is de enige
 * fout in deze klasse die echt geld kost.
 */
final class StatusMap
{
    /** @var array<int, string> */
    private const MAP = [
        // Onderweg
        20 => PaymentState::OPEN,        // INIT / PENDING, nog geen methode gekozen
        50 => PaymentState::PENDING,     // doorgestuurd naar de betaalmethode
        90 => PaymentState::PENDING,     // wacht op antwoord van de bank
        98 => PaymentState::PENDING,     // provider bevestigt verzending, geld nog niet binnen
        95 => PaymentState::PENDING,     // AUTHORIZE: gereserveerd, nog niet gecaptured
        97 => PaymentState::PENDING,     // PARTLY_CAPTURED
        80 => PaymentState::PENDING,     // deelbetaling (cadeaukaart)
        85 => PaymentState::PENDING,     // VERIFY: verdacht, handmatige beoordeling
        -51 => PaymentState::PENDING,    // PAID_CHECKAMOUNT: bedrag wijkt af
        -72 => PaymentState::PENDING,    // REFUNDING: terugbetaling gestart

        // Klaar
        100 => PaymentState::PAID,
        -90 => PaymentState::CANCELLED,  // door de gast geannuleerd
        -61 => PaymentState::CANCELLED,  // gestorneerd na autorisatie
        -63 => PaymentState::FAILED,     // geweigerd door de verwerker
        -64 => PaymentState::CANCELLED,  // geannuleerd via API of gebruiker
        -60 => PaymentState::FAILED,     // verwerkingsfout
        -80 => PaymentState::EXPIRED,
        -71 => PaymentState::CHARGEBACK,
        -81 => PaymentState::REFUNDED,
        -82 => PaymentState::PARTIALLY_REFUNDED,
    ];

    /** Statuscodes van een losse refund, niet van de transactie. */
    private const REFUND_MAP = [
        301 => 'pending',      // aangemaakt
        310 => 'processing',   // naar de bank gestuurd
        313 => 'pending',      // afgewezen, kan opnieuw
        316 => 'refunded',     // verwerkt
        319 => 'refunded',     // storno/teruggedraaid
    ];

    public static function toState(int|string|null $code): string
    {
        if (null === $code || '' === $code) {
            return PaymentState::PENDING;
        }

        $numeric = (int) $code;

        if (isset(self::MAP[$numeric])) {
            return self::MAP[$numeric];
        }

        // Onbekend: pending, en laat het in de log zien. De sync-taak komt er
        // vanzelf nog een keer langs.
        return PaymentState::PENDING;
    }

    public static function isKnown(int|string|null $code): bool
    {
        return null !== $code && isset(self::MAP[(int) $code]);
    }

    public static function refundStatus(int|string|null $code): string
    {
        return self::REFUND_MAP[(int) $code] ?? 'pending';
    }

    /**
     * Pay. plaatst de statuscode op verschillende plekken, afhankelijk van of
     * het antwoord uit de v2-API of uit een exchange-call komt.
     *
     * @param array<string, mixed> $payload
     */
    public static function extractCode(array $payload): ?int
    {
        $candidates = [
            $payload['status']['code'] ?? null,
            $payload['status']['action'] ?? null,
            $payload['paymentDetails']['state'] ?? null,
            $payload['paymentDetails']['stateName'] ?? null,
            $payload['state'] ?? null,
            $payload['statusCode'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_numeric($candidate)) {
                return (int) $candidate;
            }
        }

        return null;
    }
}
