<?php

declare(strict_types=1);

namespace SmoothEntree\Support;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Alle tijden in de database staan in UTC. De site-tijdzone is alleen voor
 * weergave en voor wat de beheerder intikt. Deze klasse is het enige punt waar
 * die twee elkaar raken, en in tests is "nu" te bevriezen.
 */
final class Clock
{
    private static ?DateTimeImmutable $frozen = null;

    public static function now(): DateTimeImmutable
    {
        return self::$frozen ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public static function freeze(?DateTimeImmutable $moment): void
    {
        self::$frozen = $moment;
    }

    /** Formaat waarin MySQL DATETIME-kolommen worden gevuld. */
    public static function sql(?DateTimeImmutable $moment = null): string
    {
        return ($moment ?? self::now())->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public static function sqlPlusMinutes(int $minutes): string
    {
        return self::sql(self::now()->modify(sprintf('+%d minutes', $minutes)));
    }

    public static function siteTimezone(): DateTimeZone
    {
        if (function_exists('wp_timezone')) {
            return wp_timezone();
        }

        return new DateTimeZone('Europe/Amsterdam');
    }

    /** Lokale invoer ("2026-09-06 16:00") naar UTC voor opslag. */
    public static function localToUtc(string $local): ?DateTimeImmutable
    {
        $local = trim($local);
        if ('' === $local) {
            return null;
        }

        try {
            $moment = new DateTimeImmutable($local, self::siteTimezone());
        } catch (\Exception) {
            return null;
        }

        return $moment->setTimezone(new DateTimeZone('UTC'));
    }

    /** Opgeslagen UTC-string naar een moment in de tijdzone van de site. */
    public static function utcToLocal(?string $sql): ?DateTimeImmutable
    {
        if (null === $sql || '' === $sql || str_starts_with($sql, '0000')) {
            return null;
        }

        try {
            $moment = new DateTimeImmutable($sql, new DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }

        return $moment->setTimezone(self::siteTimezone());
    }
}
