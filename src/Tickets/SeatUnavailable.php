<?php

declare(strict_types=1);

namespace SmoothEntree\Tickets;

/**
 * Een stoel lukte niet. Gooit de transactie van het afrekenen om, zodat er
 * geen halve bestelling achterblijft.
 *
 *   TAKEN     de gast koos een stoel die iemand anders net heeft
 *   RACE      een automatisch gekozen stoel ging net naar een ander; opnieuw
 *             zoeken heeft zin
 *   NO_SEATS  er zijn niet genoeg stoelen die automatisch toegewezen kunnen
 *             worden (bijvoorbeeld alleen nog rolstoelplekken)
 */
final class SeatUnavailable extends \RuntimeException
{
    public const TAKEN = 'seat_taken';
    public const RACE = 'seat_race';
    public const NO_SEATS = 'no_seats';

    /** @param array<int, string> $seats */
    public function __construct(
        public readonly string $reason,
        public readonly array $seats = [],
        public readonly int $ticketTypeId = 0
    ) {
        parent::__construct($reason);
    }
}
