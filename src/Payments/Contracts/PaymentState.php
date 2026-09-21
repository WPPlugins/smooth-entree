<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Contracts;

use SmoothEntree\Orders\OrderStatus;

/**
 * De genormaliseerde betaalstatus. Elke provider heeft zijn eigen woordenlijst
 * (Pay. gebruikt getallen, Mollie Engelse woorden, Stripe weer andere), en
 * elke adapter vertaalt daarnaartoe.
 *
 * Regel: wat een adapter niet herkent wordt PENDING met een logregel, nooit
 * PAID. Een onbekende status als betaald opvatten is de enige fout hier die
 * echt geld kost.
 */
final class PaymentState
{
    public const CREATED = 'created';
    public const OPEN = 'open';
    public const PENDING = 'pending';
    public const PAID = 'paid';
    public const FAILED = 'failed';
    public const EXPIRED = 'expired';
    public const CANCELLED = 'cancelled';
    public const REFUNDED = 'refunded';
    public const PARTIALLY_REFUNDED = 'partially_refunded';
    public const CHARGEBACK = 'chargeback';

    /** @return array<int, string> */
    public static function all(): array
    {
        return [
            self::CREATED, self::OPEN, self::PENDING, self::PAID, self::FAILED,
            self::EXPIRED, self::CANCELLED, self::REFUNDED, self::PARTIALLY_REFUNDED,
            self::CHARGEBACK,
        ];
    }

    public static function isFinal(string $state): bool
    {
        return in_array(
            $state,
            [self::PAID, self::FAILED, self::EXPIRED, self::CANCELLED, self::REFUNDED, self::CHARGEBACK],
            true
        );
    }

    /** Nog te verwachten dat dit betaald wordt? */
    public static function isOpen(string $state): bool
    {
        return in_array($state, [self::CREATED, self::OPEN, self::PENDING], true);
    }

    /**
     * Naar welke orderstatus deze betaalstatus leidt. null betekent: de order
     * met rust laten (een mislukte poging betekent niet dat de reservering
     * vervalt; de gast mag het opnieuw proberen tot de reservering verloopt).
     */
    public static function toOrderStatus(string $state): ?string
    {
        return match ($state) {
            self::PAID => OrderStatus::PAID,
            self::REFUNDED => OrderStatus::REFUNDED,
            self::PARTIALLY_REFUNDED => OrderStatus::PARTIALLY_REFUNDED,
            self::CHARGEBACK => OrderStatus::CANCELLED,
            self::EXPIRED, self::CANCELLED, self::FAILED => null,
            default => null,
        };
    }
}
