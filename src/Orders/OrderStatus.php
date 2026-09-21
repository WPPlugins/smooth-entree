<?php

declare(strict_types=1);

namespace SmoothEntree\Orders;

final class OrderStatus
{
    public const PENDING = 'pending';
    public const PAID = 'paid';
    public const EXPIRED = 'expired';
    public const CANCELLED = 'cancelled';
    public const PARTIALLY_REFUNDED = 'partially_refunded';
    public const REFUNDED = 'refunded';

    /** @return array<int, string> */
    public static function all(): array
    {
        return [
            self::PENDING,
            self::PAID,
            self::EXPIRED,
            self::CANCELLED,
            self::PARTIALLY_REFUNDED,
            self::REFUNDED,
        ];
    }

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [
            self::PENDING => __('Pending', 'smooth-entree'),
            self::PAID => __('Paid', 'smooth-entree'),
            self::EXPIRED => __('Expired', 'smooth-entree'),
            self::CANCELLED => __('Cancelled', 'smooth-entree'),
            self::PARTIALLY_REFUNDED => __('Partially refunded', 'smooth-entree'),
            self::REFUNDED => __('Refunded', 'smooth-entree'),
        ];
    }

    public static function label(string $status): string
    {
        return self::labels()[$status] ?? $status;
    }

    /** Statussen waarbij de gast een geldig kaartje heeft. */
    public static function grantsAccess(string $status): bool
    {
        return in_array($status, [self::PAID, self::PARTIALLY_REFUNDED], true);
    }
}
