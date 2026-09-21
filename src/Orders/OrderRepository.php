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
