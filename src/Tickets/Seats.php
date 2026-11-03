<?php

declare(strict_types=1);

namespace SmoothEntree\Tickets;

use SmoothEntree\Orders\TicketRepository;
use SmoothEntree\Orders\TicketStatus;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;

/**
 * Wie op welke stoel zit.
 *
 * Een bezette stoel is een rij in de tabel seats, met (evenement, stoel) als
 * primaire sleutel. Vastzetten is een INSERT IGNORE: lukt die niet, dan heeft
 * iemand anders de stoel, ook als dat iemand is die op precies hetzelfde moment
 * bestelt. Er wordt dus nooit eerst gekeken en dan gedaan.
 *
 * Een stoel blijft vast zolang het kaartje meetelt: tijdens het betalen (met
 * dezelfde houdtijd als de voorraad), en daarna zolang het kaartje geldig is.
 * Verloopt de bestelling of komt het kaartje terug in de verkoop, dan gaat de
 * rij weg en is de stoel weer vrij. De plek waar het kaartje zat blijft op het
 * kaartje staan, voor de geschiedenis.
 */
final class Seats
{
    /**
     * De stoelen die nu bezet of vastgezet zijn.
     *
     * @return array<string, int> stoel => kaartje
     */
    public static function taken(int $eventId): array
    {
        global $wpdb;

        /** @var array<int, array{seat:string, ticket_id:string}>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare('SELECT seat, ticket_id FROM %i WHERE event_id = %d', Db::table('seats'), $eventId),
            ARRAY_A
        );

        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[(string) $row['seat']] = (int) $row['ticket_id'];
        }

        return $out;
    }

    /**
     * Zet een stoel vast voor een kaartje. False als hij al bezet is.
     *
     * Moet binnen een transactie draaien als er meer gebeurt dat samen moet
     * lukken; de stoel komt dan pas echt vrij voor anderen bij een rollback.
     */
    public static function claim(int $eventId, string $seat, int $ticketId, int $orderId): bool
    {
        global $wpdb;

        $result = $wpdb->query(
            $wpdb->prepare(
                'INSERT IGNORE INTO %i (event_id, seat, ticket_id, order_id, created_at) VALUES (%d, %s, %d, %d, %s)',
                Db::table('seats'),
                $eventId,
                $seat,
                $ticketId,
                $orderId,
                Clock::sql()
            )
        );

        if (false === $result) {
            throw new \RuntimeException(esc_html('Databasefout: ' . (string) $wpdb->last_error));
        }

        return 1 === (int) $result;
    }

    /** Alle stoelen van een bestelling weer vrij. */
    public static function releaseOrder(int $orderId): int
    {
        global $wpdb;

        return (int) $wpdb->query(
            $wpdb->prepare('DELETE FROM %i WHERE order_id = %d', Db::table('seats'), $orderId)
        );
    }

    /**
     * De stoelen van deze kaartjes weer vrij.
     *
     * @param array<int, int> $ticketIds
     */
    public static function releaseTickets(array $ticketIds): int
    {
        global $wpdb;

        $ticketIds = array_values(array_filter(array_map('intval', $ticketIds)));

        if (! $ticketIds) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($ticketIds), '%d'));

        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- $placeholders is alleen een rij %d, een per kaartje.
        return (int) $wpdb->query(
            $wpdb->prepare(
                'DELETE FROM %i' . " WHERE ticket_id IN ({$placeholders})",
                Db::table('seats'),
                ...$ticketIds
            )
        );
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare,WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
    }

    /** Alles van een evenement weg, voor als het evenement zelf weggaat. */
    public static function forgetEvent(int $eventId): void
    {
        global $wpdb;

        $wpdb->delete(Db::table('seats'), ['event_id' => $eventId]);
    }

    /**
     * De beste vrije stoelen voor een groep.
     *
     * Eerst de rij het dichtst bij het podium waar de hele groep naast elkaar
     * past, zonder een gangpad ertussen, zo dicht mogelijk bij het midden van
     * de rij. Past de groep nergens naast elkaar, dan zo dicht mogelijk bij
     * elkaar: rij voor rij, vanuit het midden.
     *
     * Rolstoelplekken worden nooit zomaar toegewezen; die kiest de gast zelf
     * op de plattegrond, of de zaal wijst ze toe.
     *
     * @param array<string, array{key:string, type:int, blocked:bool, wheelchair:bool, row_index:int, pos:int, block:int}> $seats uit SeatPlan::seats()
     * @param array<string, mixed> $taken stoel => wat dan ook
     * @return array<int, string> precies $count stoelen, of leeg als het niet past
     */
    public static function bestAvailable(array $seats, array $taken, int $typeId, int $count): array
    {
        if ($count <= 0) {
            return [];
        }

        $rowLength = [];
        $free = [];

        foreach ($seats as $seat) {
            $rowLength[$seat['row_index']] = max($rowLength[$seat['row_index']] ?? 0, $seat['pos'] + 1);

            if ($seat['type'] !== $typeId || $seat['blocked'] || $seat['wheelchair'] || isset($taken[$seat['key']])) {
                continue;
            }

            $free[$seat['row_index']][] = $seat;
        }

        if (array_sum(array_map('count', $free)) < $count) {
            return [];
        }

        ksort($free);

        // Naast elkaar.
        foreach ($free as $rowIndex => $rowSeats) {
            usort($rowSeats, static fn (array $a, array $b): int => $a['pos'] <=> $b['pos']);
            $middle = ($rowLength[$rowIndex] - 1) / 2;
            $best = null;
            $bestDistance = PHP_FLOAT_MAX;

            foreach (self::runs($rowSeats) as $run) {
                for ($i = 0; $i + $count <= count($run); $i++) {
                    $centre = ($run[$i]['pos'] + $run[$i + $count - 1]['pos']) / 2;
                    $distance = abs($centre - $middle);

                    if ($distance < $bestDistance) {
                        $bestDistance = $distance;
                        $best = array_slice($run, $i, $count);
                    }
                }
            }

            if (null !== $best) {
                return array_map(static fn (array $seat): string => $seat['key'], $best);
            }
        }

        // Verspreid, maar zo dicht mogelijk bij elkaar en bij het midden.
        $all = [];
        foreach ($free as $rowIndex => $rowSeats) {
            $middle = ($rowLength[$rowIndex] - 1) / 2;
            foreach ($rowSeats as $seat) {
                $all[] = [$rowIndex, abs($seat['pos'] - $middle), $seat['key']];
            }
        }

        usort($all, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(static fn (array $entry): string => $entry[2], array_slice($all, 0, $count));
    }

    /**
     * Stoelen die direct naast elkaar liggen, zonder gangpad ertussen.
     *
     * @param array<int, array{pos:int, block:int}> $rowSeats op volgorde
     * @return array<int, array<int, array<string, mixed>>>
     */
    private static function runs(array $rowSeats): array
    {
        $runs = [];
        $current = [];

        foreach ($rowSeats as $seat) {
            $last = end($current);

            if ($current && is_array($last) && ($seat['pos'] !== $last['pos'] + 1 || $seat['block'] !== $last['block'])) {
                $runs[] = $current;
                $current = [];
            }

            $current[] = $seat;
        }

        if ($current) {
            $runs[] = $current;
        }

        return $runs;
    }

    /**
     * Geeft de kaartjes van een nieuwe bestelling een stoel. Draait in de
     * transactie van het afrekenen.
     *
     * Eerst de stoelen die de gast zelf koos, daarna voor de rest de beste
     * vrije. Lukt een stoel niet, dan gaat er een SeatUnavailable de lucht in
     * en draait de hele bestelling terug.
     *
     * @param array<int, array{id:int, ticket_type_id:int}> $tickets
     * @param array<int, string> $chosen stoelen die de gast aanklikte
     */
    public static function assignNew(int $eventId, int $orderId, array $tickets, array $chosen): void
    {
        $plan = SeatPlan::forEvent($eventId);

        if (null === $plan) {
            return;
        }

        $seats = SeatPlan::seats($plan);
        $seated = SeatPlan::seatedTypes($plan);
        $taken = self::taken($eventId);

        // Gekozen stoelen per kaartsoort, en de kaartjes per kaartsoort.
        $chosenByType = [];
        foreach ($chosen as $key) {
            $chosenByType[(int) $seats[$key]['type']][] = $key;
            // Wat de gast zelf koos, mag de automatische keuze niet ook nemen.
            $taken[$key] = $taken[$key] ?? 0;
        }

        $ticketsByType = [];
        foreach ($tickets as $ticket) {
            if (in_array((int) $ticket['ticket_type_id'], $seated, true)) {
                $ticketsByType[(int) $ticket['ticket_type_id']][] = $ticket;
            }
        }

        foreach ($ticketsByType as $typeId => $list) {
            $own = $chosenByType[$typeId] ?? [];
            $need = count($list) - count($own);

            // De rest in een keer, zodat een groep naast elkaar komt te zitten.
            $auto = $need > 0 ? self::bestAvailable($seats, $taken, $typeId, $need) : [];

            if ($need > 0 && count($auto) < $need) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- geen uitvoer: Checkout vangt hem en zet er een eigen tekst bij.
                throw new SeatUnavailable(SeatUnavailable::NO_SEATS, [], $typeId);
            }

            $keys = array_merge($own, $auto);

            foreach ($list as $i => $ticket) {
                $key = $keys[$i];

                if (! self::claim($eventId, $key, (int) $ticket['id'], $orderId)) {
                    // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- zie hierboven.
                    throw new SeatUnavailable($i < count($own) ? SeatUnavailable::TAKEN : SeatUnavailable::RACE, [$key], $typeId);
                }

                $taken[$key] = (int) $ticket['id'];
                self::writeToTicket((int) $ticket['id'], $seats[$key]);
            }
        }
    }

    /**
     * Na een betaling die binnenkwam toen de bestelling al verlopen was. De
     * stoelen waren toen vrijgegeven; nu proberen we dezelfde terug te
     * krijgen, en anders een andere in hetzelfde vak. Lukt ook dat niet, dan
     * staat het kaartje zonder stoel en ziet de zaal dat in het beheer.
     *
     * @return int het aantal kaartjes dat geen stoel meer kreeg
     */
    public static function reclaimOrder(int $orderId, int $eventId): int
    {
        $plan = SeatPlan::forEvent($eventId);
        $tickets = (new TicketRepository())->forOrder($orderId);
        $missing = 0;

        $seats = null !== $plan ? SeatPlan::seats($plan) : [];
        $taken = self::taken($eventId);

        foreach ($tickets as $ticket) {
            $key = (string) ($ticket['seat'] ?? '');

            if ('' === $key || ! in_array((string) $ticket['status'], [TicketStatus::VALID, TicketStatus::USED, TicketStatus::PENDING], true)) {
                continue;
            }

            if (($taken[$key] ?? 0) === (int) $ticket['id']) {
                continue;
            }

            if (isset($seats[$key]) && ! isset($taken[$key]) && self::claim($eventId, $key, (int) $ticket['id'], $orderId)) {
                $taken[$key] = (int) $ticket['id'];
                continue;
            }

            $other = self::bestAvailable($seats, $taken, (int) $ticket['ticket_type_id'], 1);

            if ($other && self::claim($eventId, $other[0], (int) $ticket['id'], $orderId)) {
                $taken[$other[0]] = (int) $ticket['id'];
                self::writeToTicket((int) $ticket['id'], $seats[$other[0]]);
                continue;
            }

            self::clearTicket((int) $ticket['id']);
            ++$missing;
        }

        return $missing;
    }

    /**
     * De beheerder zet een gast op een andere stoel. Geeft een foutcode terug,
     * of een lege tekst als het gelukt is.
     */
    public static function move(int $ticketId, string $seat): string
    {
        $tickets = new TicketRepository();
        $ticket = $tickets->find($ticketId);

        if (null === $ticket) {
            return 'unknown_ticket';
        }

        $eventId = (int) $ticket['event_id'];
        $plan = SeatPlan::forEvent($eventId);
        $seats = null !== $plan ? SeatPlan::seats($plan) : [];

        if (! isset($seats[$seat]) || $seats[$seat]['blocked']) {
            return 'unknown_seat';
        }

        if (! in_array((string) $ticket['status'], [TicketStatus::VALID, TicketStatus::USED, TicketStatus::PENDING], true)) {
            return 'inactive_ticket';
        }

        return Db::transaction(
            static function () use ($ticketId, $ticket, $eventId, $seat, $seats): string {
                if (! self::claim($eventId, $seat, $ticketId, (int) $ticket['order_id'])) {
                    return 'seat_taken';
                }

                global $wpdb;

                // De oude stoel vrij, maar niet de nieuwe die net is vastgezet.
                $wpdb->query(
                    $wpdb->prepare(
                        'DELETE FROM %i WHERE ticket_id = %d AND seat <> %s',
                        Db::table('seats'),
                        $ticketId,
                        $seat
                    )
                );

                self::writeToTicket($ticketId, $seats[$seat]);

                return '';
            }
        );
    }

    /**
     * Vrije stoelen voor een kaartsoort, voor de keuzelijst in het beheer.
     *
     * @return array<string, string> stoel => leesbare naam
     */
    public static function freeFor(int $eventId, int $typeId): array
    {
        $plan = SeatPlan::forEvent($eventId);

        if (null === $plan) {
            return [];
        }

        $taken = self::taken($eventId);
        $out = [];

        foreach (SeatPlan::seats($plan) as $seat) {
            if ($seat['type'] === $typeId && ! $seat['blocked'] && ! isset($taken[$seat['key']])) {
                $out[$seat['key']] = self::label(
                    ['seat_section' => $seat['section'], 'seat_row' => $seat['row'], 'seat_number' => (string) $seat['number']]
                ) . ($seat['wheelchair'] ? ' (' . __('wheelchair space', 'smooth-entree') . ')' : '');
            }
        }

        return $out;
    }

    /** @param array{key:string, section:string, row:string, number:int} $seat */
    private static function writeToTicket(int $ticketId, array $seat): void
    {
        (new TicketRepository())->update(
            $ticketId,
            [
                'seat' => $seat['key'],
                'seat_section' => '' !== $seat['section'] ? $seat['section'] : null,
                'seat_row' => $seat['row'],
                'seat_number' => (string) $seat['number'],
            ]
        );
    }

    private static function clearTicket(int $ticketId): void
    {
        (new TicketRepository())->update(
            $ticketId,
            ['seat' => null, 'seat_section' => null, 'seat_row' => null, 'seat_number' => null]
        );
    }

    /**
     * De stoel van een kaartje in woorden, in de taal die op dat moment
     * geldt: "Rij B, stoel 7", of "Balkon, rij B, stoel 7". Leeg als het
     * kaartje geen stoel heeft.
     *
     * @param array<string, mixed> $ticket
     */
    public static function label(array $ticket): string
    {
        $row = (string) ($ticket['seat_row'] ?? '');
        $number = (string) ($ticket['seat_number'] ?? '');

        if ('' === $row || '' === $number) {
            return '';
        }

        $section = (string) ($ticket['seat_section'] ?? '');

        if ('' === $section) {
            /* translators: 1: row name, such as B, 2: seat number */
            return sprintf(__('Row %1$s, seat %2$s', 'smooth-entree'), $row, $number);
        }

        /* translators: 1: section of the hall, such as Balcony, 2: row name, such as B, 3: seat number */
        return sprintf(__('%1$s, row %2$s, seat %3$s', 'smooth-entree'), $section, $row, $number);
    }
}
