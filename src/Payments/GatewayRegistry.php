<?php

declare(strict_types=1);

namespace SmoothEntree\Payments;

use SmoothEntree\Payments\Contracts\Gateway;
use SmoothEntree\Payments\Free\FreeGateway;
use SmoothEntree\Payments\Manual\ManualGateway;
use SmoothEntree\Payments\Mollie\MollieGateway;
use SmoothEntree\Payments\PayNl\PayNlGateway;
use SmoothEntree\Payments\Stripe\StripeGateway;
use SmoothEntree\Support\Settings;

/**
 * Alle beschikbare betaalproviders. Het filter smoothentree_gateways laat een
 * add-on er later een toevoegen (MultiSafepay, Buckaroo) zonder dat deze
 * plugin daarvoor open hoeft.
 *
 * De volgorde is niet willekeurig: de eerste geconfigureerde provider is de
 * standaard, en het beheerscherm toont ze in deze volgorde. Die volgorde hangt
 * af van het land van de zaak, want een cafehouder in Zuidlaren kent Mollie en
 * een pub in Cork kent Stripe. Zie preferredOrder().
 */
final class GatewayRegistry
{
    /** @var array<string, Gateway>|null */
    private static ?array $gateways = null;

    /** @return array<string, Gateway> */
    public static function all(): array
    {
        if (null === self::$gateways) {
            $gateways = [];

            foreach (self::instances() as $gateway) {
                $gateways[$gateway->id()] = $gateway;
            }

            /** @var array<string, Gateway> $filtered */
            $filtered = apply_filters('smoothentree_gateways', $gateways);
            self::$gateways = self::ordered($filtered);
        }

        return self::$gateways;
    }

    /**
     * Wat er standaard meegeleverd wordt.
     *
     * Pay. zit wel in de code maar niet in de levering: die adapter is tegen
     * de documentatie geschreven en nooit tegen een echte transactie getest,
     * en ongeteste betaalcode meeleveren levert niets op behalve risico. Wie
     * hem wil, zet hem aan met het filter; zodra hij getest is, komt hij
     * gewoon in deze lijst.
     *
     * @return array<int, Gateway>
     */
    private static function instances(): array
    {
        $gateways = [new MollieGateway(), new StripeGateway(), new FreeGateway(), new ManualGateway()];

        /** @var array<int, string> $experimental */
        $experimental = (array) apply_filters('smoothentree_experimental_gateways', []);

        if (in_array('paynl', $experimental, true)) {
            $gateways[] = new PayNlGateway();
        }

        return $gateways;
    }

    /**
     * De aanbevolen volgorde voor een land, als lijst van ids.
     *
     * Mollie is in Nederland en Belgie wat iedereen kent en wat elk webbureau
     * al eens heeft ingesteld; in de rest van de EU is het ook de meest
     * gebruikte voor kleine zaken. In het Verenigd Koninkrijk en Ierland is
     * Stripe de gewone keus. Pay. staat, als hij aanstaat, in Nederland en
     * Belgie op de derde plek en elders achteraan: buiten de Benelux kent
     * niemand hem.
     *
     * @return array<int, string>
     */
    public static function preferredOrder(?string $country = null): array
    {
        $country = strtoupper($country ?? Settings::string('venue_country'));

        $order = match ($country) {
            'GB', 'IE' => ['stripe', 'mollie', 'paynl'],
            default => ['mollie', 'stripe', 'paynl'],
        };

        /** @var array<int, string> $filtered */
        $filtered = (array) apply_filters('smoothentree_gateway_order', $order, $country);

        return array_values(array_filter($filtered, 'is_string'));
    }

    /**
     * De provider die bovenaan hoort te staan voor deze zaak, of null als er
     * geen externe provider is.
     */
    public static function recommended(?string $country = null): ?Gateway
    {
        foreach (self::preferredOrder($country) as $id) {
            $gateway = self::all()[$id] ?? null;

            if (null !== $gateway) {
                return $gateway;
            }
        }

        return null;
    }

    /** Is er een provider ingesteld die echt geld kan aannemen? */
    public static function hasExternalConfigured(): bool
    {
        foreach (self::all() as $id => $gateway) {
            if (! in_array($id, self::INTERNAL, true) && $gateway->isConfigured()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sorteert op de aanbevolen volgorde; wat daar niet in staat komt erachter
     * in de volgorde waarin het is aangemeld, en de interne gateways sluiten
     * de rij.
     *
     * @param array<string, Gateway> $gateways
     * @return array<string, Gateway>
     */
    private static function ordered(array $gateways): array
    {
        $rank = array_flip(self::preferredOrder());
        $ids = array_keys($gateways);
        $position = array_flip($ids);

        usort(
            $ids,
            static function (string $a, string $b) use ($rank, $position): int {
                $internalA = in_array($a, self::INTERNAL, true);
                $internalB = in_array($b, self::INTERNAL, true);

                if ($internalA !== $internalB) {
                    return $internalA ? 1 : -1;
                }

                $rankA = $rank[$a] ?? PHP_INT_MAX;
                $rankB = $rank[$b] ?? PHP_INT_MAX;

                if ($rankA !== $rankB) {
                    return $rankA <=> $rankB;
                }

                return $position[$a] <=> $position[$b];
            }
        );

        $out = [];

        foreach ($ids as $id) {
            $out[$id] = $gateways[$id];
        }

        return $out;
    }

    public static function get(string $id): ?Gateway
    {
        return self::all()[$id] ?? null;
    }

    /**
     * Providers die de bezoeker kan kiezen: geconfigureerd, en niet de interne
     * gateways voor gratis en deurverkoop.
     *
     * @return array<string, Gateway>
     */
    public static function availableForCheckout(): array
    {
        $out = [];

        foreach (self::all() as $id => $gateway) {
            if (in_array($id, self::INTERNAL, true)) {
                continue;
            }
            if ($gateway->isConfigured()) {
                $out[$id] = $gateway;
            }
        }

        return $out;
    }

    /** Gateways die alleen van binnenuit gekozen mogen worden. */
    public const INTERNAL = ['free', 'manual'];

    /**
     * Welke gateway een order krijgt. Gratis gaat altijd naar free; verder de
     * ingestelde voorkeur, en anders de eerste die werkt.
     *
     * $allowInternal staat alleen aan bij een aanroep vanuit het beheerscherm,
     * WP-CLI of de deurscanner. Zou een bezoeker "manual" kunnen kiezen, dan
     * kon hij zichzelf een betaald kaartje geven zonder te betalen; daarom
     * staat deze schakelaar standaard uit en filtert availableForCheckout()
     * die gateways sowieso weg.
     */
    public static function forOrder(int $totalCents, ?string $preferred = null, bool $allowInternal = false): ?Gateway
    {
        if ($totalCents <= 0) {
            return self::get('free');
        }

        if ($allowInternal && null !== $preferred) {
            $gateway = self::get($preferred);

            if (null !== $gateway && $gateway->isConfigured()) {
                return $gateway;
            }
        }

        $available = self::availableForCheckout();

        if (null !== $preferred && isset($available[$preferred])) {
            return $available[$preferred];
        }

        $configured = (string) Settings::get('default_gateway', '');
        if ('' !== $configured && isset($available[$configured])) {
            return $available[$configured];
        }

        return $available ? reset($available) : null;
    }

    /** Voor tests: het geheugen leegmaken. */
    public static function flush(): void
    {
        self::$gateways = null;
    }
}
