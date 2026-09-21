<?php

declare(strict_types=1);

namespace SmoothEntree\Tax;

use SmoothEntree\Support\Money;

/**
 * Prijzen zijn inclusief btw, want dit is een consumentenmarkt: een kaartje
 * kost 6 euro en niet "6 euro plus btw".
 *
 * Afronden gebeurt per regel en half-up. Over het ordertotaal afronden zou
 * betekenen dat de som van de regels niet gelijk is aan het totaal, en dat is
 * precies waar een boekhouder over belt.
 */
final class VatCalculator
{
    /**
     * @param array<int, array{qty:int, unit_price_cents:int, vat_rate:float}> $lines
     * @return array{
     *   total_cents:int, vat_cents:int,
     *   per_rate: array<string, array{rate:float, gross:int, vat:int, net:int}>,
     *   lines: array<int, array{total_cents:int, vat_cents:int}>
     * }
     */
    public static function calculate(array $lines): array
    {
        $total = 0;
        $vatTotal = 0;
        $perRate = [];
        $lineTotals = [];

        foreach ($lines as $index => $line) {
            $qty = (int) $line['qty'];
            $unit = (int) $line['unit_price_cents'];
            $rate = (float) $line['vat_rate'];

            $lineGross = $qty * $unit;
            $lineVat = Money::vatFromGross($lineGross, $rate);

            $total += $lineGross;
            $vatTotal += $lineVat;
            $lineTotals[$index] = ['total_cents' => $lineGross, 'vat_cents' => $lineVat];

            $key = number_format($rate, 2, '.', '');
            if (! isset($perRate[$key])) {
                $perRate[$key] = ['rate' => $rate, 'gross' => 0, 'vat' => 0, 'net' => 0];
            }
            $perRate[$key]['gross'] += $lineGross;
            $perRate[$key]['vat'] += $lineVat;
            $perRate[$key]['net'] += $lineGross - $lineVat;
        }

        ksort($perRate);

        return [
            'total_cents' => $total,
            'vat_cents' => $vatTotal,
            'per_rate' => $perRate,
            'lines' => $lineTotals,
        ];
    }

    /**
     * Btw-specificatie voor op de bevestiging en in de mail.
     *
     * @param array<string, array{rate:float, gross:int, vat:int, net:int}> $perRate
     * @return array<int, array{label:string, net:string, vat:string}>
     */
    public static function summaryRows(array $perRate, string $currency = 'EUR'): array
    {
        $rows = [];

        foreach ($perRate as $entry) {
            if ($entry['vat'] <= 0 && $entry['rate'] <= 0.0) {
                continue;
            }

            $rows[] = [
                'label' => sprintf(
                    /* translators: %s: VAT percentage */
                    __('VAT %s%%', 'smooth-entree'),
                    Money::trimmedNumber((float) $entry['rate'], 2)
                ),
                'net' => Money::format($entry['net'], $currency),
                'vat' => Money::format($entry['vat'], $currency),
            ];
        }

        return $rows;
    }
}
