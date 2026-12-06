<?php

declare(strict_types=1);

namespace SmoothEntree\Payments;

use SmoothEntree\Payments\Contracts\Gateway;
use SmoothEntree\Payments\Contracts\PricedPlatformFee;
use SmoothEntree\Support\Money;
use SmoothEntree\Support\Settings;

/**
 * De servicevergoeding van Smooth Entree, zoals de gast en de zaak haar zien.
 *
 * Het bedrag hangt af van de kaartprijs (zie ProviderConnect::feeSchedule):
 * standaard 10 cent onder de 20 euro en 25 cent vanaf 20 euro. De bestelling,
 * de evenementpagina en de beschikbaarheid vragen het allemaal hier, zodat het
 * totaal dat de gast vooraf ziet hetzelfde is als wat hij bij de bank betaalt.
 */
final class PlatformFee
{
    /** De provider die een nieuwe betaalde bestelling gaat doen. */
    public static function gateway(): ?Gateway
    {
        return GatewayRegistry::forOrder(1);
    }

    /**
     * Wat Smooth Entree krijgt voor een kaartje van deze prijs, via deze
     * provider. Nul als die provider niets kan afsplitsen.
     */
    public static function perTicket(?Gateway $gateway, int $priceCents): int
    {
        if (null === $gateway || $priceCents <= 0 || ! $gateway->capabilities()->platformFee) {
            return 0;
        }

        // Een provider zonder tarief per prijs rekent voor elk kaartje
        // hetzelfde.
        return $gateway instanceof PricedPlatformFee
            ? $gateway->platformFeeForPrice($priceCents)
            : $gateway->platformFeeCents();
    }

    /**
     * Wat de gast voor een kaartje van deze prijs bovenop de prijs betaalt.
     * Nul als de zaak de vergoeding zelf draagt.
     */
    public static function forGuest(int $priceCents, ?Gateway $gateway = null): int
    {
        if (! Settings::bool('platform_fee_to_guest')) {
            return 0;
        }

        return self::perTicket($gateway ?? self::gateway(), $priceCents);
    }

    /**
     * Haalt het tarief van deze provider eerst op als het ouder is dan een
     * dag. Zie ProviderConnect::refreshFeeIfOld().
     */
    public static function refreshIfOld(?Gateway $gateway = null): void
    {
        $connect = self::connectFor($gateway ?? self::gateway());

        if (null !== $connect) {
            $connect::refreshFeeIfOld();
        }
    }

    /**
     * De koppeling via smoothentree.com achter deze provider, als die de
     * vergoeding kan afsplitsen.
     *
     * @return class-string<\SmoothEntree\Payments\Connect\ProviderConnect>|null
     */
    private static function connectFor(?Gateway $gateway): ?string
    {
        if (null === $gateway || ! $gateway->capabilities()->platformFee) {
            return null;
        }

        return [
            'mollie' => \SmoothEntree\Payments\Mollie\MollieConnect::class,
            'stripe' => \SmoothEntree\Payments\Stripe\StripeConnect::class,
        ][$gateway->id()] ?? null;
    }

    /**
     * Het tarief van de provider in een zin, voor het beheerscherm. Leeg als
     * er geen provider gekoppeld is die de vergoeding kan afsplitsen.
     */
    public static function describe(?Gateway $gateway = null): string
    {
        $gateway ??= self::gateway();
        $connect = self::connectFor($gateway);

        if (null === $connect) {
            return '';
        }

        // Wat een kaartje op elke trede echt kost, dus met de filters van een
        // add-on erover: daarvoor vragen we de gateway zelf, per trede.
        $steps = [];
        foreach ($connect::feeSchedule() as [$from]) {
            $steps[] = [$from, self::perTicket($gateway, max(1, $from))];
        }

        if (! $steps) {
            return '';
        }

        if (1 === count($steps)) {
            return sprintf(
                /* translators: %s: amount per ticket, such as €0.25 */
                __('%s per paid ticket.', 'smooth-entree'),
                Money::format($steps[0][1])
            );
        }

        if (2 === count($steps)) {
            return sprintf(
                /* translators: 1: amount for cheaper tickets, 2: ticket price where the rate changes, 3: amount from that price */
                __('%1$s per ticket under %2$s, %3$s per ticket from %2$s.', 'smooth-entree'),
                Money::format($steps[0][1]),
                Money::format($steps[1][0]),
                Money::format($steps[1][1])
            );
        }

        $parts = [];
        foreach ($steps as [$from, $fee]) {
            $parts[] = sprintf(
                /* translators: 1: amount per ticket, 2: ticket price from which this amount applies */
                __('%1$s from %2$s', 'smooth-entree'),
                Money::format($fee),
                Money::format($from)
            );
        }

        return implode(', ', $parts) . '.';
    }
}
