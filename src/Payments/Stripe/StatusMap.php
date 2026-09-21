<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Stripe;

use SmoothEntree\Payments\Contracts\PaymentState;

final class StatusMap
{
    /**
     * Een Checkout Session heeft twee statussen: de sessie zelf (open,
     * complete, expired) en de betaling erbinnen (paid, unpaid,
     * no_payment_required). Alleen samen zeggen ze iets.
     */
    public static function fromSession(string $sessionStatus, string $paymentStatus): string
    {
        if ('paid' === $paymentStatus || 'no_payment_required' === $paymentStatus) {
            return PaymentState::PAID;
        }

        return match ($sessionStatus) {
            'open' => PaymentState::OPEN,
            'expired' => PaymentState::EXPIRED,
            // Sessie afgerond maar niet betaald: een uitgestelde methode die
            // nog loopt.
            'complete' => PaymentState::PENDING,
            default => PaymentState::PENDING,
        };
    }

    public static function refundStatus(string $status): string
    {
        return match (strtolower($status)) {
            'succeeded' => 'refunded',
            'pending' => 'processing',
            'failed', 'canceled' => 'failed',
            default => 'pending',
        };
    }
}
