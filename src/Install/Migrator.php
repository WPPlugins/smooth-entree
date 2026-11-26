<?php

declare(strict_types=1);

namespace SmoothEntree\Install;

use SmoothEntree\Support\Db;

/**
 * Genummerde migraties in plaats van dbDelta. dbDelta is grillig met indexen,
 * met kolommen die het niet herkent en met UNIQUE KEY over twee kolommen; bij
 * een tabel met geld erin wil je precies weten wat er draait.
 */
final class Migrator
{
    public const OPTION_VERSION = 'smoothentree_db_version';

    /** De reden waarom de laatste migratie niet lukte; leeg als alles goed ging. */
    public const OPTION_ERROR = 'smoothentree_db_error';

    /** @var array<int, class-string<Migration>> */
    private const MIGRATIONS = [
        1 => Migrations\CreateTables::class,
        2 => Migrations\WidenLineType::class,
        3 => Migrations\AddPayLater::class,
        4 => Migrations\AddSeats::class,
        5 => Migrations\AddScanAdmitted::class,
        6 => Migrations\AddDoorRoles::class,
    ];

    public static function currentVersion(): int
    {
        return (int) get_option(self::OPTION_VERSION, 0);
    }

    public static function targetVersion(): int
    {
        return (int) max(array_keys(self::MIGRATIONS));
    }

    public static function needsUpgrade(): bool
    {
        return self::currentVersion() < self::targetVersion();
    }

    /**
     * Draait alle migraties die nog niet geweest zijn. Elke migratie is zelf
     * idempotent (CREATE TABLE IF NOT EXISTS, kolomcontrole voor ALTER), zodat
     * een halve mislukking geen kapotte database achterlaat.
     *
     * @return array<int, string> logregels, voor het healthscherm
     */
    public static function migrate(): array
    {
        $log = [];
        $from = self::currentVersion();

        foreach (self::MIGRATIONS as $version => $class) {
            if ($version <= $from) {
                continue;
            }

            /** @var Migration $migration */
            $migration = new $class();

            try {
                $migration->up();
            } catch (MigrationFailed $e) {
                // De versie blijft staan waar hij stond: deze migratie is niet
                // gebeurd en de volgende bouwen erop voort. De reden gaat naar
                // het beheerscherm, en bij het volgende bezoek proberen we het
                // opnieuw.
                update_option(self::OPTION_ERROR, $e->getMessage(), false);
                $log[] = sprintf('migratie %d (%s) mislukt: %s', $version, $class, $e->getMessage());

                return $log;
            }

            update_option(self::OPTION_VERSION, $version, true);
            $log[] = sprintf('migratie %d (%s) uitgevoerd', $version, $class);
        }

        delete_option(self::OPTION_ERROR);

        return $log;
    }

    /** Waarom de database niet klaar is, of een lege tekst als hij dat wel is. */
    public static function lastError(): string
    {
        return self::needsUpgrade() ? (string) get_option(self::OPTION_ERROR, '') : '';
    }

    /** Bestaat de kolom al? Voor idempotente ALTER TABLE in latere migraties. */
    public static function hasColumn(string $table, string $column): bool
    {
        global $wpdb;

        // SHOW COLUMNS in plaats van INFORMATION_SCHEMA: dat werkt ook op een
        // database die MySQL nadoet, zoals SQLite in WordPress Playground.
        $found = $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $table, $wpdb->esc_like($column)));

        return null !== $found;
    }

    public static function hasTable(string $table): bool
    {
        global $wpdb;

        $found = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));

        return null !== $found;
    }

    /**
     * De voorraadlogica gebruikt rijvergrendeling, en die bestaat niet in
     * MyISAM. Op oude hosting is dat nog steeds de standaard-engine.
     */
    public static function innodbAvailable(): bool
    {
        global $wpdb;

        // Bewust via information_schema en niet via "SHOW ENGINES WHERE ...":
        // dat laatste is geldig in MySQL maar een syntaxfout in MariaDB, en
        // dan lijkt het alsof er geen InnoDB is terwijl die er gewoon is.
        // Veel WordPress-hosting draait MariaDB.
        //
        // De fout wordt hier onderdrukt: op een database die MySQL nadoet
        // (SQLite in WordPress Playground) bestaat deze tabel niet, en een
        // vraag die alleen bedoeld is om iets te weten te komen hoort geen
        // foutmelding in de log van de site te zetten.
        $suppressed = $wpdb->suppress_errors(true);
        $support = $wpdb->get_var(
            "SELECT SUPPORT FROM information_schema.ENGINES WHERE ENGINE = 'InnoDB'"
        );
        $wpdb->suppress_errors($suppressed);

        if (null !== $support) {
            return in_array(strtoupper((string) $support), ['YES', 'DEFAULT'], true);
        }

        // Kan information_schema niet gelezen worden, dan maar aannemen dat het
        // goed zit: een onterechte waarschuwing bij elke activatie is
        // vervelender dan geen waarschuwing.
        return true;
    }

    /** Alles weg. Alleen vanuit uninstall.php, en alleen als de site dat vraagt. */
    public static function dropAll(): void
    {
        global $wpdb;

        // De plaatsentabel (migratie 4) en de tabellen van de hoofdscanner
        // (migratie 6) kwamen later en staan dus niet in de lijst van het
        // oorspronkelijke schema.
        foreach (array_merge(Migrations\AddDoorRoles::TABLES, ['seats'], array_reverse(Migrations\CreateTables::TABLES)) as $table) {
            $wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', Db::table($table)));
        }

        delete_option(self::OPTION_VERSION);
        delete_option(self::OPTION_ERROR);
    }
}
