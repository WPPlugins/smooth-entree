<?php

declare(strict_types=1);

namespace SmoothEntree\Install\Migrations;

use SmoothEntree\Install\Migration;
use SmoothEntree\Install\MigrationFailed;
use SmoothEntree\Install\Migrator;
use SmoothEntree\Support\Db;

/**
 * De hoofdscanner en de hulpscanners (0.5.0, docs/17-hoofdtoestel.md).
 *
 * Per avond één toestel dat ook zonder verbinding mag scannen; de andere
 * vragen het bij elke scan aan de site. Daarvoor drie tabellen:
 *
 *   scan_doors         per avond: wie de hoofdscanner is, met een volgnummer
 *                      dat bij elke wissel ophoogt, en de gezamenlijke sleutel
 *                      van de deurtoestellen
 *   scan_door_devices  per avond en toestel: wanneer het van zich liet horen,
 *                      de laatste hartslag met het aantal wachtende scans, of
 *                      de hoofdscanner het erkende (bij welk volgnummer), en
 *                      welke scanner het is (webapp of app)
 *   scan_main_log      de geschiedenis van de wissels, zodat de beheerder
 *                      achteraf ziet wie wanneer overnam en of dat met of
 *                      zonder bevestiging van het oude toestel ging
 */
final class AddDoorRoles implements Migration
{
    public const TABLES = ['scan_doors', 'scan_door_devices', 'scan_main_log'];

    public function up(): void
    {
        global $wpdb;

        $charset = $wpdb->get_charset_collate();
        $p = $wpdb->prefix . 'smoothentree_';

        $statements = [];

        $statements[] = "CREATE TABLE IF NOT EXISTS {$p}scan_doors (
            event_id        BIGINT UNSIGNED NOT NULL,
            main_device_id  BIGINT UNSIGNED NULL,
            main_seq        INT UNSIGNED NOT NULL DEFAULT 0,
            main_since      DATETIME NULL,
            door_key        VARCHAR(64) NOT NULL DEFAULT '',
            door_key_id     INT UNSIGNED NOT NULL DEFAULT 1,
            updated_at      DATETIME NOT NULL,
            PRIMARY KEY (event_id)
        ) ENGINE=InnoDB {$charset}";

        $statements[] = "CREATE TABLE IF NOT EXISTS {$p}scan_door_devices (
            event_id          BIGINT UNSIGNED NOT NULL,
            device_id         BIGINT UNSIGNED NOT NULL,
            client            VARCHAR(60) NOT NULL DEFAULT '',
            api_version       INT UNSIGNED NOT NULL DEFAULT 0,
            acknowledged_seq  INT UNSIGNED NOT NULL DEFAULT 0,
            acknowledged_at   DATETIME NULL,
            heartbeat_at      DATETIME NULL,
            outbox            INT UNSIGNED NOT NULL DEFAULT 0,
            first_seen_at     DATETIME NOT NULL,
            last_seen_at      DATETIME NOT NULL,
            PRIMARY KEY (event_id, device_id),
            KEY device_id (device_id)
        ) ENGINE=InnoDB {$charset}";

        $statements[] = "CREATE TABLE IF NOT EXISTS {$p}scan_main_log (
            id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            event_id            BIGINT UNSIGNED NOT NULL,
            kind                VARCHAR(20) NOT NULL,
            seq                 INT UNSIGNED NOT NULL DEFAULT 0,
            device_id           BIGINT UNSIGNED NOT NULL,
            previous_device_id  BIGINT UNSIGNED NULL,
            confirmed           TINYINT(1) NOT NULL DEFAULT 0,
            taken_at            DATETIME NOT NULL,
            created_at          DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY event_id (event_id)
        ) ENGINE=InnoDB {$charset}";

        foreach ($statements as $sql) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- vaste CREATE TABLE-tekst; het enige dat varieert is de tabelprefix van WordPress zelf.
            if (false === $wpdb->query($sql)) {
                throw new MigrationFailed(esc_html((string) $wpdb->last_error));
            }
        }

        // Nakijken wat er werkelijk staat, zoals in CreateTables: op SQLite
        // (WordPress Playground) kan een tabel stil ontbreken.
        foreach (self::TABLES as $table) {
            if (! Migrator::hasTable(Db::table($table))) {
                throw new MigrationFailed(esc_html(Db::table($table)));
            }
        }
    }
}
