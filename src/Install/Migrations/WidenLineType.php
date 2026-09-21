<?php

declare(strict_types=1);

namespace SmoothEntree\Install\Migrations;

use SmoothEntree\Install\Migration;
use SmoothEntree\Support\Db;

/**
 * De kolom order_lines.type was VARCHAR(10), en daar past 'platform_fee' niet
 * in: twaalf tekens. De regel met de servicekosten van Smooth Entree werd
 * daardoor geweigerd bij het opslaan. Het bedrag zat wel in het ordertotaal,
 * dus de gast betaalde het, maar op de bon ontbrak de regel en bij de betaling
 * werd er niets afgesplitst.
 *
 * Twintig tekens, zodat er ook plaats is voor wat er nog komt.
 */
final class WidenLineType implements Migration
{
    public function up(): void
    {
        global $wpdb;

        $tabel = Db::table('order_lines');

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- een tabelnaam kan niet als placeholder
        if (false === $wpdb->query("ALTER TABLE {$tabel} MODIFY COLUMN type VARCHAR(20) NOT NULL DEFAULT 'ticket'")) {
            throw new \SmoothEntree\Install\MigrationFailed(esc_html((string) $wpdb->last_error));
        }
    }
}
