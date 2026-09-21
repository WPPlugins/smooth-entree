<?php

declare(strict_types=1);

namespace SmoothEntree\Orders;

final class TicketStatus
{
    public const PENDING = 'pending';
    public const VALID = 'valid';
    public const USED = 'used';
    public const CANCELLED = 'cancelled';
    public const REFUNDED = 'refunded';
    public const VOID = 'void';

    /** @return array<string, string> */
    public static function labels(): array
    {
        return [
            self::PENDING => __('Not paid yet', 'smooth-entree'),
            self::VALID => __('Valid', 'smooth-entree'),
            self::USED => __('Scanned', 'smooth-entree'),
            self::CANCELLED => __('Cancelled', 'smooth-entree'),
            self::REFUNDED => __('Refunded', 'smooth-entree'),
            self::VOID => __('Void', 'smooth-entree'),
        ];
    }

    public static function label(string $status): string
    {
        return self::labels()[$status] ?? $status;
    }

    /** Mag deze houder naar binnen? */
    public static function admits(string $status): bool
    {
        return self::VALID === $status;
    }

    /** Telt dit kaartje mee als verkocht? */
    public static function counted(string $status): bool
    {
        return in_array($status, [self::VALID, self::USED], true);
    }
}
