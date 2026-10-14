<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Contracts;

/**
 * Een provider waarbij de servicevergoeding afhangt van de kaartprijs.
 *
 * Los van Gateway gehouden, zodat een gateway uit een add-on die alleen
 * platformFeeCents() kent niet ineens een methode mist en de site laat
 * vastlopen. Zie PlatformFee::perTicket().
 */
interface PricedPlatformFee
{
    /**
     * De servicevergoeding voor een kaartje van deze prijs, in centen. Nul
     * voor een gratis kaartje of zonder koppeling.
     */
    public function platformFeeForPrice(int $priceCents): int;
}
