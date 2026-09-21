<?php

declare(strict_types=1);

namespace SmoothEntree\Orders;

use RuntimeException;

/**
 * Wordt binnen de checkout-transactie gegooid om de rollback te forceren
 * wanneer de voorraad net op is. Buiten Checkout heeft niemand hier iets mee
 * te maken.
 */
final class SoldOutException extends RuntimeException
{
    public function __construct(
        public readonly int $ticketTypeId,
        public readonly int $available,
    ) {
        parent::__construct('Uitverkocht');
    }
}
