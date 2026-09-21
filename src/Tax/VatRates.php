<?php

declare(strict_types=1);

namespace SmoothEntree\Tax;

/**
 * Btw-tarieven per land.
 *
 * De regel die dit eenvoudig houdt: toegang tot een evenement wordt belast in
 * het land waar het evenement plaatsvindt (btw-richtlijn art. 53 en 54). Een
 * cafe in Zuidlaren rekent dus altijd Nederlandse btw, ook aan een Duitse
 * gast. Het land van de koper doet niet ter zake, en dat scheelt een compleet
 * OSS-apparaat.
 *
 * Voor Nederland blijft het lage tarief in 2026 op 9% voor toegang tot
 * muziek- en toneeluitvoeringen: de aangekondigde verhoging naar 21% is
 * teruggedraaid met de Wet behoud verlaagd btw-tarief op cultuur, media en
 * sport.
 */
final class VatRates
{
    /**
     * standard = algemeen tarief, culture = tarief voor toegang tot
     * uitvoeringen, zero = vrijgesteld of kleineondernemersregeling.
     *
     * @return array<string, array{standard: float, culture: float}>
     */
    public static function table(): array
    {
        return [
            'NL' => ['standard' => 21.0, 'culture' => 9.0],
            'BE' => ['standard' => 21.0, 'culture' => 6.0],
            'DE' => ['standard' => 19.0, 'culture' => 7.0],
            'AT' => ['standard' => 20.0, 'culture' => 13.0],
            'FR' => ['standard' => 20.0, 'culture' => 5.5],
            'ES' => ['standard' => 21.0, 'culture' => 10.0],
            'IT' => ['standard' => 22.0, 'culture' => 10.0],
            'DK' => ['standard' => 25.0, 'culture' => 25.0],
            'SE' => ['standard' => 25.0, 'culture' => 6.0],
            'IE' => ['standard' => 23.0, 'culture' => 9.0],
            'PL' => ['standard' => 23.0, 'culture' => 8.0],
            'PT' => ['standard' => 23.0, 'culture' => 6.0],
            'GB' => ['standard' => 20.0, 'culture' => 20.0],
        ];
    }

    /**
     * De naam van een land in de taal van de site. Apart van de tabel, want
     * de tarieven worden ook buiten een verzoek gebruikt (cron, WP-CLI) en
     * dan hoort er geen vertaling geladen te worden.
     */
    public static function name(string $country): string
    {
        return match (strtoupper($country)) {
            'NL' => __('Netherlands', 'smooth-entree'),
            'BE' => __('Belgium', 'smooth-entree'),
            'DE' => __('Germany', 'smooth-entree'),
            'AT' => __('Austria', 'smooth-entree'),
            'FR' => __('France', 'smooth-entree'),
            'ES' => __('Spain', 'smooth-entree'),
            'IT' => __('Italy', 'smooth-entree'),
            'DK' => __('Denmark', 'smooth-entree'),
            'SE' => __('Sweden', 'smooth-entree'),
            'IE' => __('Ireland', 'smooth-entree'),
            'PL' => __('Poland', 'smooth-entree'),
            'PT' => __('Portugal', 'smooth-entree'),
            'GB' => __('United Kingdom', 'smooth-entree'),
            default => strtoupper($country),
        };
    }

    /**
     * Keuzes voor de dropdown op een tickettype. Geen vrij invulveld: een
     * typefout in een btw-percentage merk je pas bij de aangifte.
     *
     * @return array<string, string> percentage als sleutel => label
     */
    public static function choices(string $country): array
    {
        $rates = self::table()[strtoupper($country)] ?? self::table()['NL'];

        $choices = [];
        $choices[self::key($rates['culture'])] = sprintf(
            /* translators: %s: percentage */
            __('%s%% (admission to music and theatre performances)', 'smooth-entree'),
            self::format($rates['culture'])
        );

        if (abs($rates['standard'] - $rates['culture']) > 0.001) {
            $choices[self::key($rates['standard'])] = sprintf(
                /* translators: %s: percentage */
                __('%s%% (standard rate)', 'smooth-entree'),
                self::format($rates['standard'])
            );
        }

        $choices['0.00'] = __('0% (exempt or small business scheme)', 'smooth-entree');

        return $choices;
    }

    public static function cultureRate(string $country): float
    {
        return (self::table()[strtoupper($country)] ?? self::table()['NL'])['culture'];
    }

    public static function standardRate(string $country): float
    {
        return (self::table()[strtoupper($country)] ?? self::table()['NL'])['standard'];
    }

    public static function isKnown(string $country): bool
    {
        return isset(self::table()[strtoupper($country)]);
    }

    private static function key(float $rate): string
    {
        return number_format($rate, 2, '.', '');
    }

    private static function format(float $rate): string
    {
        return \SmoothEntree\Support\Money::trimmedNumber($rate, 1);
    }
}
