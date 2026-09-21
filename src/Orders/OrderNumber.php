<?php

declare(strict_types=1);

namespace SmoothEntree\Orders;

use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;

/**
 * Leesbaar ordernummer: 2026-000123. Dit is wat de gast noemt aan de telefoon
 * en wat op de bevestiging staat; de uuid is voor URL's.
 *
 * Het nummer is niet gegarandeerd aaneengesloten. Dat hoeft ook niet: de
 * administratieve nummering die de Belastingdienst wil zien is de
 * factuurnummering, en die maakt de boekhouding, niet deze plugin.
 */
final class OrderNumber
{
    public static function next(): string
    {
        global $wpdb;

        $year = Clock::now()->setTimezone(Clock::siteTimezone())->format('Y');
        $table = Db::table('orders');

        $last = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT number FROM {$table} WHERE number LIKE %s ORDER BY id DESC LIMIT 1",
                $wpdb->esc_like($year . '-') . '%'
            )
        );

        $sequence = 1;
        if (is_string($last) && preg_match('/^\d{4}-(\d+)$/', $last, $matches)) {
            $sequence = (int) $matches[1] + 1;
        }

        return sprintf('%s-%06d', $year, $sequence);
    }

    /**
     * Twee gelijktijdige checkouts kunnen hetzelfde nummer uitrekenen. De
     * UNIQUE-index vangt dat af; hier wordt het volgende geprobeerd. Bij
     * aanhoudende botsingen valt het terug op een nummer met een willekeurig
     * staartje, want een order niet kunnen opslaan is erger dan een gaatje in
     * de nummering.
     */
    public static function nextAvailable(int $attempts = 5): string
    {
        global $wpdb;

        $table = Db::table('orders');

        for ($i = 0; $i < $attempts; $i++) {
            $candidate = self::next();

            $exists = $wpdb->get_var(
                $wpdb->prepare("SELECT id FROM {$table} WHERE number = %s", $candidate)
            );

            if (null === $exists) {
                return $candidate;
            }
        }

        return sprintf(
            '%s-%06d-%s',
            Clock::now()->format('Y'),
            random_int(1, 999999),
            strtoupper(bin2hex(random_bytes(2)))
        );
    }
}
