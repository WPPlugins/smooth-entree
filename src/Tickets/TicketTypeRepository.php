<?php

declare(strict_types=1);

namespace SmoothEntree\Tickets;

use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;

final class TicketTypeRepository
{
    /** @return array<int, array<string, mixed>> */
    public function forEvent(int $eventId, bool $publicOnly = false): array
    {
        global $wpdb;

        $sql = 'SELECT * FROM %i WHERE event_id = %d';
        if ($publicOnly) {
            $sql .= " AND visibility = 'public'";
        }
        $sql .= ' ORDER BY sort_order ASC, id ASC';

        /** @var array<int, array<string, mixed>>|null $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is hierboven uit vaste tekst gezet; alles wat varieert gaat als plaatshouder mee.
        $rows = $wpdb->get_results($wpdb->prepare($sql, Db::table('ticket_types'), $eventId), ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE id = %d', Db::table('ticket_types'), $id),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<int, int> $ids
     * @return array<int, array<string, mixed>> geindexeerd op id
     */
    public function findMany(array $ids): array
    {
        global $wpdb;

        $ids = array_values(array_unique(array_map('intval', $ids)));
        if (! $ids) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i' . " WHERE id IN ({$placeholders})",
                Db::table('ticket_types'),
                ...$ids
            ),
            ARRAY_A
        );

        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[(int) $row['id']] = $row;
        }

        return $out;
    }

    /** @param array<string, mixed> $data */
    public function create(array $data): int
    {
        global $wpdb;

        $now = Clock::sql();
        $wpdb->insert(
            Db::table('ticket_types'),
            array_merge(
                [
                    'currency' => 'EUR',
                    'vat_rate' => 9.00,
                    'min_per_order' => 1,
                    'max_per_order' => 10,
                    'visibility' => 'public',
                    'sort_order' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
                $data
            )
        );

        return (int) $wpdb->insert_id;
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): void
    {
        global $wpdb;

        $data['updated_at'] = Clock::sql();
        $wpdb->update(Db::table('ticket_types'), $data, ['id' => $id]);
    }

    /**
     * Verwijderen mag alleen als er nog nooit een kaartje van verkocht is.
     * Anders zou een orderregel naar een tickettype wijzen dat niet meer
     * bestaat, en de snapshot op de regel is dan het enige wat overblijft.
     */
    public function delete(int $id): bool
    {
        global $wpdb;

        $used = (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE ticket_type_id = %d',
                Db::table('tickets'),
                $id
            )
        );

        if ($used > 0) {
            return false;
        }

        $wpdb->delete(Db::table('ticket_types'), ['id' => $id]);

        return true;
    }

    /**
     * Is er nu te koop? Kijkt naar verkoopvenster en naar de status van het
     * evenement, niet naar voorraad; dat doet Inventory.
     */
    public static function isOnSale(array $ticketType, ?array $event = null): bool
    {
        if ('public' !== ($ticketType['visibility'] ?? 'public')) {
            return false;
        }

        /*
         * Afgelast spreekt voor zich. Verplaatst ook: als de avond niet op deze
         * datum doorgaat, moet je er geen kaartjes meer voor verkopen. De
         * uitbater zet de status terug op gepland zodra de nieuwe datum
         * ingevuld is, en dan loopt de verkoop weer.
         */
        if (null !== $event && in_array((string) ($event['status'] ?? ''), ['cancelled', 'postponed'], true)) {
            return false;
        }

        $now = Clock::sql();

        $start = $ticketType['sales_start'] ?? null;
        if (is_string($start) && '' !== $start && $start > $now) {
            return false;
        }

        $end = $ticketType['sales_end'] ?? null;
        if (is_string($end) && '' !== $end) {
            return $end >= $now;
        }

        // Zonder einddatum loopt de verkoop tot de aanvang van het evenement.
        if (null !== $event && isset($event['start_utc'])) {
            return (string) $event['start_utc'] >= $now;
        }

        return true;
    }

    /** Zo lang na aanvang kan er nog aan de deur verkocht worden, zonder eindtijd. */
    public const DOOR_HOURS_AFTER_START = 12;

    /**
     * Kan dit kaartje aan de deur verkocht worden, door de bardienst?
     *
     * Ruimer dan isOnSale(), en met opzet. Online stopt de verkoop bij de
     * aanvang, maar aan de deur lopen juist dan de mensen zonder kaartje
     * binnen. En een verborgen soort (gastenlijst, crew) is er voor de deur,
     * niet voor de site. Het verkoopvenster van de site geldt hier dus niet,
     * de voorraad wel: die bewaakt Inventory, net als online.
     *
     * Wel dicht: een afgelaste of uitgestelde avond, en een avond die voorbij
     * is (de eindtijd, of twaalf uur na aanvang als er geen eindtijd is).
     */
    public static function isOnSaleAtDoor(array $ticketType, ?array $event = null): bool
    {
        if (null === $event) {
            return true;
        }

        if (in_array((string) ($event['status'] ?? ''), ['cancelled', 'postponed'], true)) {
            return false;
        }

        $closes = self::doorClosesAt($event);

        return null === $closes || $closes >= Clock::sql();
    }

    /**
     * Tot wanneer er aan de deur verkocht kan worden, in UTC, of null als
     * het evenement geen tijd heeft.
     *
     * @param array<string, mixed> $event
     */
    public static function doorClosesAt(array $event): ?string
    {
        $end = (string) ($event['end_utc'] ?? '');
        if ('' !== $end) {
            return $end;
        }

        $start = (string) ($event['start_utc'] ?? '');
        if ('' === $start) {
            return null;
        }

        return Clock::sql(
            (new \DateTimeImmutable($start, new \DateTimeZone('UTC')))
                ->modify(sprintf('+%d hours', self::DOOR_HOURS_AFTER_START))
        );
    }

    /**
     * Extra vragen per bezoeker, zoals de pilotsite die 110 keer gebruikt heeft.
     *
     * @return array<int, array{key:string, label:string, type:string, required:bool, options?:array<int,string>}>
     */
    public static function fields(array $ticketType): array
    {
        $json = $ticketType['fields_json'] ?? null;
        if (! is_string($json) || '' === $json) {
            return [];
        }

        $decoded = json_decode($json, true);
        if (! is_array($decoded)) {
            return [];
        }

        $fields = [];
        foreach ($decoded as $field) {
            if (! is_array($field) || empty($field['key']) || empty($field['label'])) {
                continue;
            }
            $fields[] = [
                'key' => (string) $field['key'],
                'label' => (string) $field['label'],
                'type' => (string) ($field['type'] ?? 'text'),
                'required' => (bool) ($field['required'] ?? false),
                'options' => array_map('strval', (array) ($field['options'] ?? [])),
            ];
        }

        return $fields;
    }
}
