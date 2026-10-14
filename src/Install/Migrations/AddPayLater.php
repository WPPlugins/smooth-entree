<?php

declare(strict_types=1);

namespace SmoothEntree\Install\Migrations;

use SmoothEntree\Install\Migration;
use SmoothEntree\Install\MigrationFailed;
use SmoothEntree\Support\Db;

/**
 * Drie kolommen voor betalen als de betaaldienst even niet bereikbaar is.
 *
 *   payment_deferred_at  sinds wanneer de plek wordt vastgehouden
 *   paylink_sent_at      wanneer de mail "je kunt nu betalen" wegging
 *   pay_at_door          de avond is begonnen: de gast betaalt aan de deur
 *
 * Elke kolom alleen als hij er nog niet is, zodat een halve mislukking bij de
 * volgende poging gewoon verder gaat.
 */
final class AddPayLater implements Migration
{
    private const COLUMNS = [
        'payment_deferred_at' => 'DATETIME NULL AFTER reserved_until',
        'paylink_sent_at' => 'DATETIME NULL AFTER payment_deferred_at',
        'pay_at_door' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER paylink_sent_at',
    ];

    public function up(): void
    {
        global $wpdb;

        $tabel = Db::table('orders');

        foreach (self::COLUMNS as $kolom => $definitie) {
            $bestaat = $wpdb->get_var($wpdb->prepare('SHOW COLUMNS FROM %i LIKE %s', $tabel, $kolom));

            if (null !== $bestaat) {
                continue;
            }

            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- tabel- en kolomnaam en definitie zijn vaste tekst uit deze klasse.
            if (false === $wpdb->query("ALTER TABLE {$tabel} ADD COLUMN {$kolom} {$definitie}")) {
                throw new MigrationFailed(esc_html((string) $wpdb->last_error));
            }
        }
    }
}
