<?php

declare(strict_types=1);

namespace SmoothEntree\Tickets;

use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;

/**
 * Voorraad. Dit is het stuk waar twee gasten die tegelijk op "kopen" drukken
 * uit elkaar gehouden worden.
 *
 * Het principe: nooit eerst SELECT en dan in PHP beslissen. De voorwaarde
 * staat in de UPDATE zelf, zodat InnoDB de rij vergrendelt en de tweede
 * gebruiker pas verder mag als de eerste klaar is. Levert de UPDATE nul
 * gewijzigde rijen op, dan was er geen plek meer. Dat is geen fout maar een
 * antwoord.
 *
 * Alle methodes horen binnen Db::transaction() aangeroepen te worden.
 */
final class Inventory
{
    /**
     * Reserveert kaartjes voor de duur van de betaling.
     *
     * @param array<int, int> $quantities ticket_type_id => aantal
     * @return true|array{ticket_type_id:int, available:int} true, of welke regel klem zat
     */
    public static function reserve(int $eventId, array $quantities)
    {
        // Altijd in dezelfde volgorde bijwerken. Twee orders met dezelfde twee
        // tickettypes in omgekeerde volgorde geven anders een deadlock.
        ksort($quantities);

        $total = array_sum($quantities);
        if ($total <= 0) {
            return true;
        }

        foreach ($quantities as $ticketTypeId => $qty) {
            if ($qty <= 0) {
                continue;
            }

            if (! self::bumpTicketType((int) $ticketTypeId, 'reserved', $qty)) {
                return [
                    'ticket_type_id' => (int) $ticketTypeId,
                    'available' => self::availableForType((int) $ticketTypeId),
                ];
            }
        }

        if (! self::bumpEvent($eventId, 'reserved', $total)) {
            return [
                'ticket_type_id' => 0,
                'available' => self::availableForEvent($eventId),
            ];
        }

        return true;
    }

    /**
     * Reservering wordt verkoop. Verplaatst het aantal van reserved naar sold.
     *
     * @param array<int, int> $quantities
     */
    public static function commit(int $eventId, array $quantities): void
    {
        ksort($quantities);
        $types = Db::table('ticket_types');
        $events = Db::table('events');
        $total = 0;

        foreach ($quantities as $ticketTypeId => $qty) {
            if ($qty <= 0) {
                continue;
            }
            $total += $qty;

            global $wpdb;
            Db::updateRows(
                $wpdb->prepare(
                    "UPDATE {$types}
                        SET sold = sold + %d,
                            reserved = GREATEST(CAST(reserved AS SIGNED) - %d, 0),
                            updated_at = %s
                      WHERE id = %d",
                    $qty,
                    $qty,
                    Clock::sql(),
                    (int) $ticketTypeId
                )
            );
        }

        if ($total > 0) {
            global $wpdb;
            Db::updateRows(
                $wpdb->prepare(
                    "UPDATE {$events}
                        SET sold = sold + %d,
                            reserved = GREATEST(CAST(reserved AS SIGNED) - %d, 0),
                            updated_at = %s
                      WHERE post_id = %d",
                    $total,
                    $total,
                    Clock::sql(),
                    $eventId
                )
            );
        }
    }

    /**
     * Reservering vervalt (verlopen of geannuleerd voor betaling).
     *
     * @param array<int, int> $quantities
     */
    public static function release(int $eventId, array $quantities): void
    {
        ksort($quantities);
        $total = 0;

        foreach ($quantities as $ticketTypeId => $qty) {
            if ($qty <= 0) {
                continue;
            }
            $total += $qty;
            self::bumpTicketType((int) $ticketTypeId, 'reserved', -$qty, false);
        }

        if ($total > 0) {
            self::bumpEvent($eventId, 'reserved', -$total, false);
        }
    }

    /**
     * Betaalde kaartjes terug in de verkoop na een refund of annulering.
     *
     * @param array<int, int> $quantities
     */
    public static function restock(int $eventId, array $quantities): void
    {
        ksort($quantities);
        $total = 0;

        foreach ($quantities as $ticketTypeId => $qty) {
            if ($qty <= 0) {
                continue;
            }
            $total += $qty;
            self::bumpTicketType((int) $ticketTypeId, 'sold', -$qty, false);
        }

        if ($total > 0) {
            self::bumpEvent($eventId, 'sold', -$total, false);
        }
    }

    /**
     * Bij een late betaling is de reservering al vrijgegeven. Dan moet de
     * verkoop rechtstreeks worden vastgelegd, mits er nog plek is.
     *
     * @param array<int, int> $quantities
     * @return bool false als het niet meer past (overboeking)
     */
    public static function claimSold(int $eventId, array $quantities): bool
    {
        ksort($quantities);
        $total = array_sum($quantities);

        foreach ($quantities as $ticketTypeId => $qty) {
            if ($qty <= 0) {
                continue;
            }
            if (! self::bumpTicketType((int) $ticketTypeId, 'sold', $qty)) {
                return false;
            }
        }

        return $total <= 0 || self::bumpEvent($eventId, 'sold', $total);
    }

    /**
     * De kern. Bij ophogen zit de capaciteitscontrole in de WHERE; bij
     * verlagen niet, want vrijgeven mag altijd.
     */
    private static function bumpTicketType(int $ticketTypeId, string $column, int $delta, bool $guard = true): bool
    {
        global $wpdb;

        // De kolomnaam gaat als tekst de query in, want prepare() kan geen
        // kolomnamen. Hij komt uit onze eigen code, maar een lijst met twee
        // toegestane waarden kost niets en sluit die route voorgoed af.
        self::assertCounterColumn($column);

        $table = Db::table('ticket_types');
        $now = Clock::sql();

        if ($delta >= 0 && $guard) {
            $sql = $wpdb->prepare(
                "UPDATE {$table}
                    SET {$column} = {$column} + %d, updated_at = %s
                  WHERE id = %d
                    AND (capacity IS NULL OR sold + reserved + %d <= capacity)",
                $delta,
                $now,
                $ticketTypeId,
                $delta
            );
        } else {
            // GREATEST voorkomt dat een dubbele release de teller negatief
            // maakt; de kolom is UNSIGNED en zou dan onderlopen naar een
            // gigantisch getal.
            $sql = $wpdb->prepare(
                "UPDATE {$table}
                    SET {$column} = GREATEST(CAST({$column} AS SIGNED) + %d, 0), updated_at = %s
                  WHERE id = %d",
                $delta,
                $now,
                $ticketTypeId
            );
        }

        return Db::updateRows($sql) > 0;
    }

    private static function bumpEvent(int $eventId, string $column, int $delta, bool $guard = true): bool
    {
        global $wpdb;

        self::assertCounterColumn($column);

        $table = Db::table('events');
        $now = Clock::sql();

        if ($delta >= 0 && $guard) {
            $sql = $wpdb->prepare(
                "UPDATE {$table}
                    SET {$column} = {$column} + %d, updated_at = %s
                  WHERE post_id = %d
                    AND (capacity IS NULL OR sold + reserved + %d <= capacity)",
                $delta,
                $now,
                $eventId,
                $delta
            );
        } else {
            $sql = $wpdb->prepare(
                "UPDATE {$table}
                    SET {$column} = GREATEST(CAST({$column} AS SIGNED) + %d, 0), updated_at = %s
                  WHERE post_id = %d",
                $delta,
                $now,
                $eventId
            );
        }

        return Db::updateRows($sql) > 0;
    }

    private static function assertCounterColumn(string $column): void
    {
        if (! in_array($column, ['sold', 'reserved'], true)) {
            throw new \InvalidArgumentException(esc_html('Unknown stock counter: ' . $column));
        }
    }

    /** -1 betekent onbeperkt. */
    public static function availableForType(int $ticketTypeId): int
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT capacity, sold, reserved FROM %i WHERE id = %d',
                Db::table('ticket_types'),
                $ticketTypeId
            ),
            ARRAY_A
        );

        if (! is_array($row) || null === $row['capacity']) {
            return -1;
        }

        return max(0, (int) $row['capacity'] - (int) $row['sold'] - (int) $row['reserved']);
    }

    public static function availableForEvent(int $eventId): int
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT capacity, sold, reserved FROM %i WHERE post_id = %d',
                Db::table('events'),
                $eventId
            ),
            ARRAY_A
        );

        if (! is_array($row) || null === $row['capacity']) {
            return -1;
        }

        return max(0, (int) $row['capacity'] - (int) $row['sold'] - (int) $row['reserved']);
    }

    /**
     * Hoeveel er van een tickettype nog te koop is, met de capaciteit van het
     * evenement als plafond. Dit is wat de bezoeker te zien krijgt.
     */
    public static function available(int $eventId, int $ticketTypeId): int
    {
        $type = self::availableForType($ticketTypeId);
        $event = self::availableForEvent($eventId);

        if (-1 === $type) {
            return $event;
        }

        if (-1 === $event) {
            return $type;
        }

        return min($type, $event);
    }

    /**
     * Telt de voorraad opnieuw uit de kaartjes die er werkelijk zijn.
     *
     * Nodig na een import: die zet kaartjes rechtstreeks in de tabel zonder
     * langs reserve() en commit() te gaan, en dan staan de tellers op nul
     * terwijl er honderd kaartjes verkocht zijn. Een avond die vol was zou
     * daarna opnieuw te koop staan.
     *
     * @param array<int, int> $eventIds leeg betekent: alles
     */
    public static function recount(array $eventIds = []): void
    {
        global $wpdb;

        $events = Db::table('events');
        $types = Db::table('ticket_types');
        $tickets = Db::table('tickets');

        $where = '';
        if ($eventIds) {
            $ids = implode(',', array_map('intval', $eventIds));
            $where = " WHERE e.post_id IN ({$ids})";
        }

        $wpdb->query(
            "UPDATE {$events} e SET
                e.sold = (SELECT COUNT(*) FROM {$tickets} t
                           WHERE t.event_id = e.post_id AND t.status IN ('valid','used')),
                e.reserved = (SELECT COUNT(*) FROM {$tickets} t
                           WHERE t.event_id = e.post_id AND t.status = 'pending')
             {$where}"
        );

        $typeWhere = '';
        if ($eventIds) {
            $ids = implode(',', array_map('intval', $eventIds));
            $typeWhere = " WHERE tt.event_id IN ({$ids})";
        }

        $wpdb->query(
            "UPDATE {$types} tt SET
                tt.sold = (SELECT COUNT(*) FROM {$tickets} t
                            WHERE t.ticket_type_id = tt.id AND t.status IN ('valid','used')),
                tt.reserved = (SELECT COUNT(*) FROM {$tickets} t
                            WHERE t.ticket_type_id = tt.id AND t.status = 'pending')
             {$typeWhere}"
        );
    }

    /**
     * Vergelijkt de tellers met de werkelijke kaartjes. Draait nachtelijks en
     * op het healthscherm: tellers die scheef staan zijn stil gevaarlijk.
     *
     * @return array<int, array{event_id:int, field:string, counter:int, actual:int}>
     */
    public static function findDrift(): array
    {
        /*
         * Afgelaste avonden tellen niet mee.
         *
         * Bij een afgelasting gaan de kaartjes er met opzet niet terug in de
         * verkoop: er valt niets meer te verkopen, en een teller die weer op
         * nul verkocht springt maakt het overzicht onleesbaar. De teller staat
         * daarna dus hoger dan het aantal geldige kaartjes, en dat is geen
         * afwijking maar de bedoeling. Zonder deze uitzondering zou het
         * controlescherm rood staan vanaf de eerste avond die niet doorging,
         * en dan kijkt niemand er meer naar.
         */
        global $wpdb;

        $events = Db::table('events');
        $tickets = Db::table('tickets');

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            "SELECT e.post_id, e.sold, e.reserved,
                    (SELECT COUNT(*) FROM {$tickets} t
                      WHERE t.event_id = e.post_id AND t.status IN ('valid','used')) AS actual_sold,
                    (SELECT COUNT(*) FROM {$tickets} t
                      WHERE t.event_id = e.post_id AND t.status = 'pending') AS actual_reserved
               FROM {$events} e
              WHERE e.status <> 'cancelled'",
            ARRAY_A
        );

        $drift = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if ((int) $row['sold'] !== (int) $row['actual_sold']) {
                $drift[] = [
                    'event_id' => (int) $row['post_id'],
                    'field' => 'sold',
                    'counter' => (int) $row['sold'],
                    'actual' => (int) $row['actual_sold'],
                ];
            }
            if ((int) $row['reserved'] !== (int) $row['actual_reserved']) {
                $drift[] = [
                    'event_id' => (int) $row['post_id'],
                    'field' => 'reserved',
                    'counter' => (int) $row['reserved'],
                    'actual' => (int) $row['actual_reserved'],
                ];
            }
        }

        return $drift;
    }
}
