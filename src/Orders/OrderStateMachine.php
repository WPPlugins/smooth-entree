<?php

declare(strict_types=1);

namespace SmoothEntree\Orders;

/**
 * Welke overgangen mogen, en wat er dan met de voorraad en de kaartjes moet
 * gebeuren. Deze klasse raakt de database niet en kent WordPress niet, zodat
 * hij zonder wp-env te testen is.
 *
 * Twee regels maken de hele webhookafhandeling idempotent:
 *   1. Een overgang naar de status die er al staat is een no-op, geen fout.
 *   2. Een verboden overgang is een fout die niet opnieuw geprobeerd moet
 *      worden. De provider kan die niet oplossen door de webhook te herhalen,
 *      dus we loggen en antwoorden alsnog met 200.
 */
final class OrderStateMachine
{
    /** @var array<string, array<int, string>> */
    private const ALLOWED = [
        OrderStatus::PENDING => [
            OrderStatus::PAID,
            OrderStatus::EXPIRED,
            OrderStatus::CANCELLED,
        ],
        // Een iDEAL-betaling kan na onze reserveringstermijn alsnog
        // binnenkomen. Die order alsnog betaald verklaren is beter dan het
        // geld houden en de gast wegsturen.
        OrderStatus::EXPIRED => [
            OrderStatus::PAID,
            OrderStatus::CANCELLED,
        ],
        OrderStatus::PAID => [
            OrderStatus::PARTIALLY_REFUNDED,
            OrderStatus::REFUNDED,
            OrderStatus::CANCELLED,
        ],
        OrderStatus::PARTIALLY_REFUNDED => [
            OrderStatus::REFUNDED,
            OrderStatus::CANCELLED,
        ],
        OrderStatus::CANCELLED => [
            OrderStatus::REFUNDED,
        ],
        OrderStatus::REFUNDED => [],
    ];

    public const RESULT_APPLIED = 'applied';
    public const RESULT_NOOP = 'noop';
    public const RESULT_FORBIDDEN = 'forbidden';

    public static function canTransition(string $from, string $to): bool
    {
        if ($from === $to) {
            return true;
        }

        return in_array($to, self::ALLOWED[$from] ?? [], true);
    }

    /**
     * @return self::RESULT_* wat er zou gebeuren
     */
    public static function evaluate(string $from, string $to): string
    {
        if ($from === $to) {
            return self::RESULT_NOOP;
        }

        return self::canTransition($from, $to) ? self::RESULT_APPLIED : self::RESULT_FORBIDDEN;
    }

    /**
     * Wat er met de voorraad moet gebeuren bij deze overgang.
     *
     * @return 'commit'|'release'|'claim'|'restock'|'none'
     */
    public static function inventoryEffect(string $from, string $to): string
    {
        if ($from === $to) {
            return 'none';
        }

        return match (true) {
            OrderStatus::PENDING === $from && OrderStatus::PAID === $to => 'commit',
            OrderStatus::PENDING === $from
                && in_array($to, [OrderStatus::EXPIRED, OrderStatus::CANCELLED], true) => 'release',
            // Reservering is al vrijgegeven, dus de verkoop moet opnieuw
            // worden opgeeist. Lukt dat niet, dan is het een overboeking.
            OrderStatus::EXPIRED === $from && OrderStatus::PAID === $to => 'claim',
            in_array($from, [OrderStatus::PAID, OrderStatus::PARTIALLY_REFUNDED], true)
                && in_array($to, [OrderStatus::REFUNDED, OrderStatus::CANCELLED], true) => 'restock',
            default => 'none',
        };
    }

    /**
     * Welke status de kaartjes van deze order krijgen. null betekent: laat ze
     * met rust (bij een deelrefund bepaalt de refund zelf welke kaartjes).
     */
    public static function ticketStatusFor(string $to): ?string
    {
        return match ($to) {
            OrderStatus::PAID => TicketStatus::VALID,
            OrderStatus::EXPIRED => TicketStatus::VOID,
            OrderStatus::CANCELLED => TicketStatus::CANCELLED,
            OrderStatus::REFUNDED => TicketStatus::REFUNDED,
            default => null,
        };
    }

    /** Moet de gast hier een mail van krijgen? */
    public static function notifiesBuyer(string $from, string $to): bool
    {
        if ($from === $to) {
            return false;
        }

        return in_array($to, [OrderStatus::PAID, OrderStatus::REFUNDED, OrderStatus::CANCELLED], true);
    }
}
