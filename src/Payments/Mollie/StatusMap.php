<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Mollie;

use SmoothEntree\Payments\Contracts\PaymentState;

final class StatusMap
{
    /** @var array<string, string> */
    private const MAP = [
        'open' => PaymentState::OPEN,
        'pending' => PaymentState::PENDING,
        // Geautoriseerd is nog niet betaald: het geld staat gereserveerd maar
        // is niet afgeschreven. Als betaald opvatten zou kaartjes uitgeven
        // voor geld dat er nog niet is.
        'authorized' => PaymentState::PENDING,
        'paid' => PaymentState::PAID,
        'canceled' => PaymentState::CANCELLED,
        'cancelled' => PaymentState::CANCELLED,
        'expired' => PaymentState::EXPIRED,
        'failed' => PaymentState::FAILED,
    ];

    /** @var array<string, string> */
    private const REFUND_MAP = [
        'queued' => 'pending',
        'pending' => 'pending',
        'processing' => 'processing',
        'refunded' => 'refunded',
        'failed' => 'failed',
        'canceled' => 'failed',
    ];

    public static function toState(?string $status): string
    {
        if (null === $status) {
            return PaymentState::PENDING;
        }

        return self::MAP[strtolower($status)] ?? PaymentState::PENDING;
    }

    public static function isKnown(?string $status): bool
    {
        return null !== $status && isset(self::MAP[strtolower($status)]);
    }

    public static function refundStatus(string $status): string
    {
        return self::REFUND_MAP[strtolower($status)] ?? 'pending';
    }
}
