<?php

declare(strict_types=1);

namespace SmoothEntree\Orders;

/**
 * Wat er uit een checkoutpoging komt. Een mislukking is hier geen exception:
 * "net uitverkocht" is een normale uitkomst van een verkoopproces, geen fout
 * in het programma.
 */
final class CheckoutResult
{
    private function __construct(
        public readonly bool $ok,
        public readonly ?int $orderId = null,
        public readonly ?string $uuid = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $message = null,
        /** @var array<string, mixed> */
        public readonly array $data = [],
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function success(int $orderId, string $uuid, array $data = []): self
    {
        return new self(true, $orderId, $uuid, null, null, $data);
    }

    /** @param array<string, mixed> $data */
    public static function failure(string $code, string $message, array $data = []): self
    {
        return new self(false, null, null, $code, $message, $data);
    }

    /** HTTP-status die bij deze uitkomst hoort. */
    public function httpStatus(): int
    {
        if ($this->ok) {
            return 201;
        }

        return match ($this->errorCode) {
            'sold_out', 'not_enough_left', 'seat_taken', 'no_seats' => 409,
            'rate_limited' => 429,
            'event_cancelled', 'sales_closed' => 410,
            default => 400,
        };
    }
}
