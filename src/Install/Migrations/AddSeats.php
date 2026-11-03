<?php

declare(strict_types=1);

namespace SmoothEntree\Install\Migrations;

use SmoothEntree\Install\Migration;
use SmoothEntree\Install\MigrationFailed;
use SmoothEntree\Install\Migrator;
use SmoothEntree\Support\Db;

/**
 * Genummerde plaatsen.
 *
 * Een eigen tabel met een stoel per rij, en de sleutel (evenement, stoel) als
 * primaire sleutel. Daardoor kan een stoel maar een keer bezet zijn, wat er ook
 * tegelijk binnenkomt: de database weigert de tweede, net zoals de voorwaardelijke
 * UPDATE op de voorraad de 41e gast weigert. Een stoel komt weer vrij door zijn
 * rij te verwijderen.
 *
 * Op het kaartje zelf staan de sleutel en, los daarvan, vak, rij en nummer.
 * Die blijven staan als de stoel vrijkomt (een terugbetaald kaartje laat nog
 * zien waar het zat) en zijn los opgeslagen zodat de mail en de pdf "rij" en
 * "stoel" in de taal van de gast kunnen zetten.
 */
final class AddSeats implements Migration
{
    private const COLUMNS = [
        'seat' => 'VARCHAR(60) NULL AFTER attendee_name',
        'seat_section' => 'VARCHAR(40) NULL AFTER seat',
        'seat_row' => 'VARCHAR(10) NULL AFTER seat_section',
        'seat_number' => 'VARCHAR(10) NULL AFTER seat_row',
    ];

    public function up(): void
    {
        global $wpdb;

        $charset = $wpdb->get_charset_collate();
        $tabel = Db::table('seats');

        // phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- vaste CREATE TABLE-tekst; het enige dat varieert is de tabelprefix en tekenset van WordPress zelf.
        $ok = $wpdb->query(
            "CREATE TABLE IF NOT EXISTS {$tabel} (
                event_id    BIGINT UNSIGNED NOT NULL,
                seat        VARCHAR(60) NOT NULL,
                ticket_id   BIGINT UNSIGNED NOT NULL,
                order_id    BIGINT UNSIGNED NOT NULL,
                created_at  DATETIME NOT NULL,
                PRIMARY KEY (event_id, seat),
                KEY ticket_id (ticket_id),
                KEY order_id (order_id)
            ) ENGINE=InnoDB {$charset}"
        );
        // phpcs:enable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared

        if (false === $ok || ! Migrator::hasTable($tabel)) {
            throw new MigrationFailed(esc_html((string) $wpdb->last_error ?: $tabel));
        }

        $tickets = Db::table('tickets');

        foreach (self::COLUMNS as $kolom => $definitie) {
            if (Migrator::hasColumn($tickets, $kolom)) {
                continue;
            }

            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabel- en kolomnaam en definitie zijn vaste tekst uit deze klasse.
            if (false === $wpdb->query("ALTER TABLE {$tickets} ADD COLUMN {$kolom} {$definitie}")) {
                throw new MigrationFailed(esc_html((string) $wpdb->last_error));
            }
        }
    }
}
