<?php

declare(strict_types=1);

namespace SmoothEntree\Orders;

use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;

final class OrderRepository
{
    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE id = %d', Db::table('orders'), $id),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findByUuid(string $uuid): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE uuid = %s', Db::table('orders'), $uuid),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findByExternalRef(string $ref): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE external_ref = %s', Db::table('orders'), $ref),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $data */
    public function insert(array $data): int
    {
        global $wpdb;

        $now = Clock::sql();
        $result = $wpdb->insert(
            Db::table('orders'),
            array_merge(['created_at' => $now, 'updated_at' => $now], $data)
        );

        if (false === $result) {
            throw new \RuntimeException(esc_html('Saving the order failed: ' . (string) $wpdb->last_error));
        }

        return (int) $wpdb->insert_id;
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): void
    {
        global $wpdb;

        $data['updated_at'] = Clock::sql();
        $wpdb->update(Db::table('orders'), $data, ['id' => $id]);
    }

    /**
     * Het terugbetaalde bedrag ophogen en teruggeven wat het daarna is.
     *
     * Waarom niet via de statusovergang: een tweede deelrefund brengt de order
     * van "deels terugbetaald" naar "deels terugbetaald", en dat is voor de
     * toestandsmachine een noop. Terecht, want de status verandert niet. Maar
     * het bedrag wel, en dat mag niet blijven staan op wat de eerste keer
     * terugging: dan klopt de btw-export niet meer met wat er werkelijk is
     * teruggestort. Optellen in SQL zelf, zodat twee terugbetalingen die elkaar
     * raken niet allebei van hetzelfde beginbedrag uitgaan.
     */
    public function addRefunded(int $id, int $cents): int
    {
        global $wpdb;

        $table = Db::table('orders');

        $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table}
                    SET refunded_cents = LEAST(total_cents, refunded_cents + %d), updated_at = %s
                  WHERE id = %d",
                max(0, $cents),
                Clock::sql(),
                $id
            )
        );

        return (int) $wpdb->get_var(
            $wpdb->prepare("SELECT refunded_cents FROM {$table} WHERE id = %d", $id)
        );
    }

    /**
     * Betaalde bestellingen waarvan de kaartjes nog niet de deur uit zijn.
     *
     * Nodig voor het vangnet: op een site zonder bezoek loopt wp-cron niet, en
     * dan blijft de ticketmail liggen van een gast die na het betalen zijn
     * tabblad meteen sloot. Alleen de laatste dagen, want wat ouder is dan dat
     * heeft een mens nodig en geen taak.
     *
     * @return array<int, array<string, mixed>>
     */
    public function awaitingTickets(int $limit = 5, int $days = 7): array
    {
        global $wpdb;

        $table = Db::table('orders');

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM {$table}
                  WHERE status = %s
                    AND tickets_sent_at IS NULL
                    AND buyer_email <> ''
                    AND paid_at IS NOT NULL
                    AND paid_at > %s
                  ORDER BY paid_at ASC
                  LIMIT %d",
                OrderStatus::PAID,
                Clock::sql(Clock::now()->modify('-' . max(1, $days) . ' days')),
                max(1, $limit)
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * Vastgehouden bestellingen (betalen lukte niet door een storing) die nog
     * geen betaallink hebben gekregen en nog niet verlopen zijn. De oudste
     * eerst: die wacht het langst.
     *
     * @return array<int, array<string, mixed>>
     */
    public function deferredAwaitingLink(int $limit = 25): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i
                  WHERE status = %s
                    AND payment_deferred_at IS NOT NULL
                    AND paylink_sent_at IS NULL
                    AND pay_at_door = 0
                    AND reserved_until > %s
                  ORDER BY payment_deferred_at ASC
                  LIMIT %d',
                Db::table('orders'),
                OrderStatus::PENDING,
                Clock::sql(),
                max(1, $limit)
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * Alle vastgehouden bestellingen die nog open staan, nieuwste eerst: voor
     * de melding op het dashboard.
     *
     * @return array<int, array<string, mixed>>
     */
    public function deferredOpen(int $limit = 20): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE status = %s AND payment_deferred_at IS NOT NULL ORDER BY payment_deferred_at DESC LIMIT %d',
                Db::table('orders'),
                OrderStatus::PENDING,
                max(1, $limit)
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * Wie er aan de deur nog moet betalen, voor een avond: vastgehouden na
     * een storing, en de avond is begonnen.
     *
     * @return array<int, array<string, mixed>>
     */
    public function payAtDoor(int $eventId): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE event_id = %d AND status = %s AND pay_at_door = 1 ORDER BY buyer_name ASC',
                Db::table('orders'),
                $eventId,
                OrderStatus::PENDING
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * Bestellingen die nu een herinnering moeten krijgen: de avond begint
     * binnen $hours uur, er is nog een geldig kaartje, en er ging nog geen
     * herinnering heen.
     *
     * Wie pas binnen die laatste uren bestelde, krijgt er geen: die heeft de
     * ticketmail net binnen. Een avond die afgelast of uitgesteld is, en een
     * avond in concept, slaan we over.
     *
     * @return array<int, int>
     */
    public function dueForReminder(int $hours, int $limit = 20): array
    {
        global $wpdb;

        $now = Clock::now();

        /** @var array<int, string>|null $ids */
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT o.id
                   FROM %i o
                   INNER JOIN %i e ON e.post_id = o.event_id
                   INNER JOIN %i p ON p.ID = o.event_id
                  WHERE p.post_status = 'publish'
                    AND e.status = 'scheduled'
                    AND e.start_utc > %s
                    AND e.start_utc <= %s
                    AND o.status IN (%s, %s)
                    AND o.created_at < DATE_SUB(e.start_utc, INTERVAL %d HOUR)
                    AND o.buyer_email <> ''
                    AND o.buyer_email NOT LIKE %s
                    AND EXISTS (SELECT 1 FROM %i t WHERE t.order_id = o.id AND t.status = 'valid')
                    AND NOT EXISTS (SELECT 1 FROM %i m WHERE m.order_id = o.id AND m.type = 'reminder')
                  ORDER BY e.start_utc ASC, o.id ASC
                  LIMIT %d",
                Db::table('orders'),
                Db::table('events'),
                $wpdb->posts,
                Clock::sql($now),
                Clock::sql($now->modify(sprintf('+%d hours', max(1, $hours)))),
                OrderStatus::PAID,
                OrderStatus::PARTIALLY_REFUNDED,
                max(1, $hours),
                '%@anon.invalid',
                Db::table('tickets'),
                Db::table('mail_log'),
                max(1, $limit)
            )
        );

        return array_map('intval', is_array($ids) ? $ids : []);
    }

    /** @return array<int, array<string, mixed>> */
    public function lines(int $orderId): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE order_id = %d ORDER BY id ASC',
                Db::table('order_lines'),
                $orderId
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /** @param array<string, mixed> $data */
    public function insertLine(array $data): int
    {
        global $wpdb;

        $wpdb->insert(Db::table('order_lines'), $data);

        return (int) $wpdb->insert_id;
    }

    /**
     * Aantallen per tickettype voor deze order. Dit is wat Inventory nodig
     * heeft bij elke statusovergang.
     *
     * @return array<int, int>
     */
    public function quantities(int $orderId): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT ticket_type_id, SUM(qty) AS qty FROM %i' . "
                  WHERE order_id = %d AND type = 'ticket' AND ticket_type_id IS NOT NULL
                  GROUP BY ticket_type_id",
                Db::table('order_lines'),
                $orderId
            ),
            ARRAY_A
        );

        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[(int) $row['ticket_type_id']] = (int) $row['qty'];
        }

        return $out;
    }

    /**
     * Aantallen op basis van de kaartjes die nu nog meetellen. Bij een refund
     * van een deel van de kaartjes wijkt dit af van quantities().
     *
     * @param array<int, string> $statuses
     * @return array<int, int>
     */
    public function quantitiesByTicketStatus(int $orderId, array $statuses): array
    {
        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($statuses), '%s'));

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT ticket_type_id, COUNT(*) AS qty FROM %i' . "
                  WHERE order_id = %d AND status IN ({$placeholders})
                  GROUP BY ticket_type_id",
                Db::table('tickets'),
                $orderId,
                ...$statuses
            ),
            ARRAY_A
        );

        $out = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $out[(int) $row['ticket_type_id']] = (int) $row['qty'];
        }

        return $out;
    }

    /**
     * Openstaande reserveringen die verlopen zijn.
     *
     * @return array<int, array<string, mixed>>
     */
    public function expiredPending(int $limit = 50): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i' . "
                  WHERE status = 'pending' AND reserved_until IS NOT NULL AND reserved_until < %s
                  ORDER BY reserved_until ASC
                  LIMIT %d",
                Db::table('orders'),
                Clock::sql(),
                $limit
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * Zoeken en filteren voor het beheerscherm.
     *
     * @param array{event_id?:int, status?:string, search?:string, per_page?:int, page?:int} $args
     * @return array{rows: array<int, array<string, mixed>>, total: int}
     */
    public function search(array $args = []): array
    {
        global $wpdb;

        $table = Db::table('orders');
        $where = ['1=1'];
        $params = [];

        if (! empty($args['event_id'])) {
            $where[] = 'event_id = %d';
            $params[] = (int) $args['event_id'];
        }

        if (! empty($args['status'])) {
            $where[] = 'status = %s';
            $params[] = (string) $args['status'];
        }

        if (! empty($args['search'])) {
            $like = '%' . $wpdb->esc_like((string) $args['search']) . '%';
            $where[] = '(buyer_name LIKE %s OR buyer_email LIKE %s OR number LIKE %s)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
        }

        $clause = implode(' AND ', $where);
        $perPage = max(1, min(200, (int) ($args['per_page'] ?? 25)));
        $page = max(1, (int) ($args['page'] ?? 1));
        $offset = ($page - 1) * $perPage;

        $total = (int) $wpdb->get_var(
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $clause is hierboven uit vaste tekst gezet; alle waarden gaan als plaatshouder mee.
            $wpdb->prepare("SELECT COUNT(*) FROM %i WHERE {$clause}", $table, ...$params)
        );

        $listParams = array_merge($params, [$perPage, $offset]);
        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $clause is hierboven uit vaste tekst gezet; alle waarden gaan als plaatshouder mee.
            $wpdb->prepare(
                "SELECT * FROM %i WHERE {$clause} ORDER BY created_at DESC LIMIT %d OFFSET %d",
                $table,
                ...$listParams
            ),
            ARRAY_A
        );

        return ['rows' => is_array($rows) ? $rows : [], 'total' => $total];
    }

    /**
     * Orders waarvan de mail niet is aangekomen. Dit is het lijstje dat op het
     * dashboard hoort te staan, want een gast zonder mail staat straks aan de
     * deur.
     *
     * @return array<int, array<string, mixed>>
     */
    public function withMailProblems(int $limit = 20): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i' . "
                  WHERE status IN ('paid','partially_refunded')
                    AND mail_status IN ('failed','bounced')
                  ORDER BY updated_at DESC LIMIT %d",
                Db::table('orders'),
                $limit
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }
}
