<?php

declare(strict_types=1);

namespace SmoothEntree\Install\Migrations;

use SmoothEntree\Install\Migration;
use SmoothEntree\Install\MigrationFailed;
use SmoothEntree\Install\Migrator;
use SmoothEntree\Support\Db;

/**
 * Het complete schema. Zie docs/02-datamodel.md voor de toelichting per tabel.
 *
 * Bewust InnoDB en niet de standaard-engine: de voorraadlogica draait op
 * rijvergrendeling. Bewust geen foreign keys: WordPress-hosting heeft geregeld
 * een MySQL waar cascades op onverwachte momenten toeslaan, en het opruimen
 * doen we zelf in RetentionJob en de refundflow.
 */
final class CreateTables implements Migration
{
    public function up(): void
    {
        global $wpdb;

        $charset = $wpdb->get_charset_collate();
        $p = Db::prefix();

        $statements = [];

        $statements[] = "CREATE TABLE IF NOT EXISTS {$p}events (
            post_id      BIGINT UNSIGNED NOT NULL,
            start_utc    DATETIME NOT NULL,
            end_utc      DATETIME NULL,
            doors_utc    DATETIME NULL,
            timezone     VARCHAR(64) NOT NULL DEFAULT 'Europe/Amsterdam',
            series_id    CHAR(36) NULL,
            status       VARCHAR(20) NOT NULL DEFAULT 'scheduled',
            capacity     INT UNSIGNED NULL,
            sold         INT UNSIGNED NOT NULL DEFAULT 0,
            reserved     INT UNSIGNED NOT NULL DEFAULT 0,
            updated_at   DATETIME NOT NULL,
            PRIMARY KEY (post_id),
            KEY start_utc (start_utc),
            KEY series_id (series_id),
            KEY status_start (status, start_utc)
        ) ENGINE=InnoDB {$charset}";

        $statements[] = "CREATE TABLE IF NOT EXISTS {$p}ticket_types (
            id             BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            event_id       BIGINT UNSIGNED NOT NULL,
            name           VARCHAR(190) NOT NULL,
            description    TEXT NULL,
            price_cents    INT UNSIGNED NOT NULL DEFAULT 0,
            currency       CHAR(3) NOT NULL DEFAULT 'EUR',
            vat_rate       DECIMAL(5,2) NOT NULL DEFAULT 9.00,
            capacity       INT UNSIGNED NULL,
            sold           INT UNSIGNED NOT NULL DEFAULT 0,
            reserved       INT UNSIGNED NOT NULL DEFAULT 0,
            min_per_order  TINYINT UNSIGNED NOT NULL DEFAULT 1,
            max_per_order  TINYINT UNSIGNED NOT NULL DEFAULT 10,
            sales_start    DATETIME NULL,
            sales_end      DATETIME NULL,
            visibility     VARCHAR(20) NOT NULL DEFAULT 'public',
            fields_json    LONGTEXT NULL,
            sort_order     SMALLINT NOT NULL DEFAULT 0,
            external_ref   VARCHAR(100) NULL,
            created_at     DATETIME NOT NULL,
            updated_at     DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY event_id (event_id),
            KEY external_ref (external_ref)
        ) ENGINE=InnoDB {$charset}";

        $statements[] = "CREATE TABLE IF NOT EXISTS {$p}orders (
            id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            uuid             CHAR(36) NOT NULL,
            number           VARCHAR(20) NOT NULL,
            event_id         BIGINT UNSIGNED NOT NULL,
            status           VARCHAR(20) NOT NULL DEFAULT 'pending',
            locale           VARCHAR(10) NOT NULL DEFAULT 'nl_NL',
            currency         CHAR(3) NOT NULL DEFAULT 'EUR',
            subtotal_cents   INT UNSIGNED NOT NULL DEFAULT 0,
            fee_cents        INT UNSIGNED NOT NULL DEFAULT 0,
            discount_cents   INT UNSIGNED NOT NULL DEFAULT 0,
            total_cents      INT UNSIGNED NOT NULL DEFAULT 0,
            vat_cents        INT UNSIGNED NOT NULL DEFAULT 0,
            refunded_cents   INT UNSIGNED NOT NULL DEFAULT 0,
            fee_owed_cents   INT UNSIGNED NOT NULL DEFAULT 0,
            buyer_name       VARCHAR(190) NOT NULL DEFAULT '',
            buyer_email      VARCHAR(190) NOT NULL DEFAULT '',
            buyer_phone      VARCHAR(40) NULL,
            buyer_company    VARCHAR(190) NULL,
            buyer_vat_number VARCHAR(30) NULL,
            buyer_country    CHAR(2) NULL,
            access_token     CHAR(32) NOT NULL,
            gateway          VARCHAR(20) NULL,
            reserved_until   DATETIME NULL,
            paid_at          DATETIME NULL,
            expired_at       DATETIME NULL,
            cancelled_at     DATETIME NULL,
            tickets_sent_at  DATETIME NULL,
            mail_status      VARCHAR(20) NOT NULL DEFAULT 'none',
            overbooked       TINYINT(1) NOT NULL DEFAULT 0,
            marketing_optin  TINYINT(1) NOT NULL DEFAULT 0,
            source           VARCHAR(20) NOT NULL DEFAULT 'web',
            external_ref     VARCHAR(100) NULL,
            admin_note       TEXT NULL,
            created_at       DATETIME NOT NULL,
            updated_at       DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uuid (uuid),
            UNIQUE KEY number (number),
            KEY event_status (event_id, status),
            KEY buyer_email (buyer_email),
            KEY pending_sweep (status, reserved_until),
            KEY mail_status (mail_status),
            KEY external_ref (external_ref)
        ) ENGINE=InnoDB {$charset}";

        $statements[] = "CREATE TABLE IF NOT EXISTS {$p}order_lines (
            id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            order_id         BIGINT UNSIGNED NOT NULL,
            type             VARCHAR(20) NOT NULL DEFAULT 'ticket',
            ticket_type_id   BIGINT UNSIGNED NULL,
            description      VARCHAR(190) NOT NULL,
            qty              SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            unit_price_cents INT NOT NULL DEFAULT 0,
            vat_rate         DECIMAL(5,2) NOT NULL DEFAULT 0.00,
            vat_cents        INT NOT NULL DEFAULT 0,
            total_cents      INT NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY order_id (order_id),
            KEY ticket_type_id (ticket_type_id)
        ) ENGINE=InnoDB {$charset}";

        $statements[] = "CREATE TABLE IF NOT EXISTS {$p}tickets (
            id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            order_id             BIGINT UNSIGNED NOT NULL,
            order_line_id        BIGINT UNSIGNED NOT NULL,
            event_id             BIGINT UNSIGNED NOT NULL,
            ticket_type_id       BIGINT UNSIGNED NOT NULL,
            code                 CHAR(10) NOT NULL,
            status               VARCHAR(20) NOT NULL DEFAULT 'pending',
            attendee_name        VARCHAR(190) NULL,
            answers_json         LONGTEXT NULL,
            checked_in_at        DATETIME NULL,
            checked_in_device_id BIGINT UNSIGNED NULL,
            created_at           DATETIME NOT NULL,
            updated_at           DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY code (code),
            KEY order_id (order_id),
            KEY event_status (event_id, status),
            KEY event_updated (event_id, updated_at)
        ) ENGINE=InnoDB {$charset}";

        $statements[] = "CREATE TABLE IF NOT EXISTS {$p}payments (
            id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            order_id            BIGINT UNSIGNED NOT NULL,
            gateway             VARCHAR(20) NOT NULL,
            gateway_payment_id  VARCHAR(190) NULL,
            status              VARCHAR(20) NOT NULL DEFAULT 'created',
            method              VARCHAR(30) NULL,
            amount_cents        INT UNSIGNED NOT NULL DEFAULT 0,
            currency            CHAR(3) NOT NULL DEFAULT 'EUR',
            platform_fee_cents  INT UNSIGNED NOT NULL DEFAULT 0,
            attempt             SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            checkout_url        TEXT NULL,
            idempotency_key     CHAR(36) NOT NULL,
            raw_json            LONGTEXT NULL,
            created_at          DATETIME NOT NULL,
            updated_at          DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY gateway_payment (gateway, gateway_payment_id),
            UNIQUE KEY idempotency_key (idempotency_key),
            KEY order_id (order_id),
            KEY status (status)
        ) ENGINE=InnoDB {$charset}";

        $statements[] = "CREATE TABLE IF NOT EXISTS {$p}refunds (
            id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            uuid               CHAR(36) NOT NULL,
            payment_id         BIGINT UNSIGNED NOT NULL,
            order_id           BIGINT UNSIGNED NOT NULL,
            gateway_refund_id  VARCHAR(190) NULL,
            amount_cents       INT UNSIGNED NOT NULL DEFAULT 0,
            status             VARCHAR(20) NOT NULL DEFAULT 'pending',
            reason             VARCHAR(190) NULL,
            ticket_ids_json    LONGTEXT NULL,
            restock            TINYINT(1) NOT NULL DEFAULT 1,
            created_by         BIGINT UNSIGNED NULL,
            created_at         DATETIME NOT NULL,
            updated_at         DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uuid (uuid),
            KEY payment_id (payment_id),
            KEY order_id (order_id),
            KEY status (status)
        ) ENGINE=InnoDB {$charset}";

        $statements[] = "CREATE TABLE IF NOT EXISTS {$p}gateway_events (
            id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            gateway       VARCHAR(20) NOT NULL,
            event_key     VARCHAR(190) NOT NULL,
            external_id   VARCHAR(190) NULL,
            received_at   DATETIME NOT NULL,
            processed_at  DATETIME NULL,
            result        VARCHAR(20) NULL,
            payload       LONGTEXT NULL,
            error         TEXT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY event_key (gateway, event_key),
            KEY received_at (received_at)
        ) ENGINE=InnoDB {$charset}";

        $statements[] = "CREATE TABLE IF NOT EXISTS {$p}scan_devices (
            id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name          VARCHAR(100) NOT NULL,
            token_hash    CHAR(64) NOT NULL,
            event_scope   BIGINT UNSIGNED NULL,
            created_by    BIGINT UNSIGNED NULL,
            last_seen_at  DATETIME NULL,
            revoked_at    DATETIME NULL,
            created_at    DATETIME NOT NULL,
            PRIMARY KEY (id),
            UNIQUE KEY token_hash (token_hash)
        ) ENGINE=InnoDB {$charset}";

        $statements[] = "CREATE TABLE IF NOT EXISTS {$p}scans (
            id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            client_scan_id  CHAR(36) NOT NULL,
            ticket_id       BIGINT UNSIGNED NULL,
            code            VARCHAR(20) NOT NULL,
            device_id       BIGINT UNSIGNED NOT NULL,
            event_id        BIGINT UNSIGNED NULL,
            scanned_at      DATETIME NOT NULL,
            received_at     DATETIME NOT NULL,
            result          VARCHAR(20) NOT NULL,
            `offline`       TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY client_scan_id (client_scan_id),
            KEY ticket_id (ticket_id),
            KEY event_id (event_id)
        ) ENGINE=InnoDB {$charset}";

        $statements[] = "CREATE TABLE IF NOT EXISTS {$p}mail_log (
            id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            order_id              BIGINT UNSIGNED NULL,
            type                  VARCHAR(20) NOT NULL,
            recipient             VARCHAR(190) NOT NULL,
            subject               VARCHAR(255) NOT NULL,
            transport             VARCHAR(20) NOT NULL,
            transport_message_id  VARCHAR(190) NULL,
            status                VARCHAR(20) NOT NULL DEFAULT 'queued',
            attempts              TINYINT UNSIGNED NOT NULL DEFAULT 0,
            last_error            TEXT NULL,
            queued_at             DATETIME NOT NULL,
            sent_at               DATETIME NULL,
            updated_at            DATETIME NOT NULL,
            PRIMARY KEY (id),
            KEY order_id (order_id),
            KEY status (status),
            KEY transport_message_id (transport_message_id)
        ) ENGINE=InnoDB {$charset}";

        foreach ($statements as $sql) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- vaste CREATE TABLE-tekst; het enige dat varieert is de tabelprefix van WordPress zelf.
            if (false === $wpdb->query($sql)) {
                throw new MigrationFailed(esc_html((string) $wpdb->last_error));
            }
        }

        // Een query die "gelukt" zegt is nog geen tabel. Op een database die
        // MySQL alleen nadoet (SQLite in WordPress Playground) kwam het voor
        // dat een tabel stil ontbrak. Dus: nakijken wat er werkelijk staat.
        foreach (self::TABLES as $table) {
            if (! Migrator::hasTable(Db::table($table))) {
                throw new MigrationFailed(esc_html(Db::table($table)));
            }
        }
    }

    /** Alle tabellen van het schema, in de volgorde waarin ze ontstaan. */
    public const TABLES = [
        'events', 'ticket_types', 'orders', 'order_lines', 'tickets', 'payments',
        'refunds', 'gateway_events', 'scan_devices', 'scans', 'mail_log',
    ];
}
