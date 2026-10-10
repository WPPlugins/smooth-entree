<?php

declare(strict_types=1);

namespace SmoothEntree\Support;

/**
 * Bedragen zijn overal integers in centen. Floats komen in deze plugin niet
 * voor bij geld: 0.1 + 0.2 is geen 0.3 en dat merk je pas als de boekhouder
 * belt.
 */
final class Money
{
    /**
     * "6,50" of "6.50" of "6" naar centen. Accepteert wat een mens in een
     * beheerscherm intikt, inclusief het euroteken en een duizendtalpunt.
     */
    public static function parse(string $input): int
    {
        $clean = trim($input);
        $clean = str_replace(["\u{20AC}", ' ', "\u{00A0}"], '', $clean);

        if ('' === $clean) {
            return 0;
        }

        $negative = str_starts_with($clean, '-');
        $clean = ltrim($clean, '-+');

        // Laatste komma of punt is de decimaalscheiding als er precies 1 of 2
        // cijfers achter staan. Anders is het een duizendtalscheiding.
        $lastComma = strrpos($clean, ',');
        $lastDot = strrpos($clean, '.');
        $sep = max($lastComma === false ? -1 : $lastComma, $lastDot === false ? -1 : $lastDot);

        if ($sep >= 0) {
            $decimals = strlen($clean) - $sep - 1;
            if ($decimals >= 1 && $decimals <= 2) {
                $whole = preg_replace('/\D/', '', substr($clean, 0, $sep)) ?? '';
                $frac = preg_replace('/\D/', '', substr($clean, $sep + 1)) ?? '';
                $frac = str_pad(substr($frac, 0, 2), 2, '0');
                $cents = (int) $whole * 100 + (int) $frac;

                return $negative ? -$cents : $cents;
            }
        }

        $digits = preg_replace('/\D/', '', $clean) ?? '';
        $cents = (int) $digits * 100;

        return $negative ? -$cents : $cents;
    }

    /**
     * Centen naar "6.50": het formaat dat betaal-API's willen. Altijd punt,
     * altijd twee decimalen, nooit locale-afhankelijk.
     */
    /**
     * Het decimaalteken van de taal van de site: een komma in het
     * Nederlands en Duits, een punt in het Engels.
     */
    public static function decimalPoint(): string
    {
        global $wp_locale;

        return isset($wp_locale) ? (string) $wp_locale->number_format['decimal_point'] : '.';
    }

    /**
     * Een getal met het decimaalteken van de site en zonder overbodige nullen
     * erachter: 9 blijft 9 en 5,50 wordt 5,5 (of 5.5 in het Engels).
     */
    public static function trimmedNumber(float $value, int $decimals): string
    {
        $point = self::decimalPoint();
        $formatted = number_format($value, $decimals, $point, '');

        return str_contains($formatted, $point) ? rtrim(rtrim($formatted, '0'), $point) : $formatted;
    }

    public static function toDecimal(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);

        return $sign . intdiv($abs, 100) . '.' . str_pad((string) ($abs % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Centen naar iets voor op het scherm: "€ 6,50" in het Nederlands.
     * Gebruikt de locale van het moment, dus binnen switch_to_locale() voor
     * een mail in een andere taal klopt dit vanzelf.
     */
    public static function format(int $cents, string $currency = 'EUR'): string
    {
        $amount = self::toDecimal($cents);

        if (class_exists(\NumberFormatter::class)) {
            $locale = function_exists('get_locale') ? get_locale() : 'nl_NL';
            $formatter = new \NumberFormatter($locale, \NumberFormatter::CURRENCY);
            $formatted = $formatter->formatCurrency((float) $amount, $currency);
            // Een PHP zonder de ICU-gegevens van deze taal (de WP-CLI-image
            // bijvoorbeeld) valt stil terug op en_US en schrijft dan ook voor
            // nl_NL 25.00 in plaats van 25,00. Dan liever de notatie van
            // WordPress zelf hieronder.
            $used = (string) $formatter->getLocale(\Locale::VALID_LOCALE);
            if (false !== $formatted && strtok($used, '_') === strtok($locale, '_')) {
                return $formatted;
            }
        }

        $symbol = ['EUR' => "\u{20AC}", 'USD' => '$', 'GBP' => "\u{00A3}"][$currency] ?? $currency . ' ';

        return $symbol . ' ' . number_format_i18n($cents / 100, 2);
    }

    /**
     * Btw uit een bedrag inclusief btw. Afronden gebeurt per orderregel en
     * half-up, zoals de Belastingdienst het wil; nooit over het ordertotaal,
     * want dan lopen de regels en het totaal uit elkaar.
     */
    public static function vatFromGross(int $grossCents, float $ratePercent): int
    {
        if ($ratePercent <= 0.0) {
            return 0;
        }

        $net = (int) round($grossCents / (1 + $ratePercent / 100), 0, PHP_ROUND_HALF_UP);

        return $grossCents - $net;
    }
}
