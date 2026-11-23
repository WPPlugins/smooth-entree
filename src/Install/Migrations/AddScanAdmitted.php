<?php

declare(strict_types=1);

namespace SmoothEntree\Install\Migrations;

use SmoothEntree\Install\Migration;
use SmoothEntree\Install\MigrationFailed;
use SmoothEntree\Support\Db;

/**
 * Of de deur iemand werkelijk binnenliet.
 *
 * Twee telefoons die allebei offline staan kunnen dezelfde gast binnenlaten;
 * dat merkt de server pas als ze weer verbinding hebben. Een dubbele scan op
 * zich zegt niets: meestal heeft de telefoon zelf al rood gegeven. Pas als de
 * telefoon groen gaf en de server zegt dat het kaartje al gebruikt was, is er
 * iets gebeurd wat de deur moet weten. Daarvoor deze kolom.
 *
 *   admitted  1: de telefoon liet de gast binnen, 0: de telefoon weigerde,
 *             NULL: een scan van voor deze kolom, of van het beheerscherm
 */
final class AddScanAdmitted implements Migration
{
    public function up(): void
    {
        global $wpdb;

        $tabel = Db::table('scans');
        $bestaat = $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $tabel, 'admitted'));

        if (null !== $bestaat) {
            return;
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabelnaam en definitie zijn vaste tekst uit deze klasse.
        if (false === $wpdb->query("ALTER TABLE {$tabel} ADD COLUMN admitted TINYINT(1) NULL DEFAULT NULL")) {
            throw new MigrationFailed(esc_html((string) $wpdb->last_error));
        }
    }
}
