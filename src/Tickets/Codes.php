<?php

declare(strict_types=1);

namespace SmoothEntree\Tickets;

use SmoothEntree\Support\Db;
use RuntimeException;

/**
 * Ticketcodes: tien tekens Crockford base32.
 *
 * Crockford laat I, L, O en U weg. Daardoor is er geen verwarring tussen 1 en
 * I of tussen 0 en O wanneer iemand aan de deur een code van een telefoon
 * overtikt, en levert het geen ongelukkige woorden op.
 *
 * 32^10 is ongeveer 1,1 x 10^15 mogelijkheden. Bij duizend kaartjes per jaar
 * is een botsing theorie, maar de UNIQUE-index vangt hem af.
 */
final class Codes
{
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
    private const LENGTH = 10;

    public static function generate(): string
    {
        $code = '';
        $max = strlen(self::ALPHABET) - 1;

        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, $max)];
        }

        return $code;
    }

    /**
     * Genereert een code die nog niet bestaat. De UNIQUE-index blijft de echte
     * bewaker; dit voorkomt alleen de mislukte insert.
     */
    public static function generateUnique(int $attempts = 5): string
    {
        global $wpdb;

        $table = Db::table('tickets');

        for ($i = 0; $i < $attempts; $i++) {
            $code = self::generate();

            $exists = $wpdb->get_var(
                $wpdb->prepare("SELECT id FROM {$table} WHERE code = %s", $code)
            );

            if (null === $exists) {
                return $code;
            }
        }

        throw new RuntimeException('Could not create a free ticket code');
    }

    /**
     * Normaliseert wat iemand intikt: kleine letters omhoog, en de tekens die
     * Crockford niet kent naar hun bedoelde cijfer. Iemand die "l0op" typt
     * bedoelt "1O0P" niet, maar "1" en "0".
     */
    public static function normalize(string $input): string
    {
        $value = strtoupper(trim($input));
        $value = str_replace(['-', ' ', '.'], '', $value);
        $value = strtr($value, ['O' => '0', 'I' => '1', 'L' => '1', 'U' => 'V']);

        return preg_replace('/[^0-9A-Z]/', '', $value) ?? '';
    }

    public static function isWellFormed(string $code): bool
    {
        return strlen($code) === self::LENGTH
            && strspn($code, self::ALPHABET) === self::LENGTH;
    }

    /** Voor op het scherm: "K3PQ-8M2X-7A" leest prettiger dan een blok. */
    public static function forDisplay(string $code): string
    {
        return implode('-', str_split($code, 4));
    }
}
