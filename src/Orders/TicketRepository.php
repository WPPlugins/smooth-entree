<?php

declare(strict_types=1);

namespace SmoothEntree\Orders;

use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;

final class TicketRepository
{
    /** @return array<int, array<string, mixed>> */
    public function forOrder(int $orderId): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE order_id = %d ORDER BY id ASC',
                Db::table('tickets'),
                $orderId
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /** @return array<string, mixed>|null */
    public function findByCode(string $code): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE code = %s', Db::table('tickets'), $code),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE id = %d', Db::table('tickets'), $id),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $data */
    public function insert(array $data): int
    {
        global $wpdb;

        $now = Clock::sql();
        $wpdb->insert(
            Db::table('tickets'),
            array_merge(['created_at' => $now, 'updated_at' => $now], $data)
        );

        return (int) $wpdb->insert_id;
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): void
    {
        global $wpdb;

        $data['updated_at'] = Clock::sql();
        $wpdb->update(Db::table('tickets'), $data, ['id' => $id]);
    }

    /**
     * Alle kaartjes van een order in een keer op een nieuwe status. Alleen de
     * kaartjes die nog in de oude status staan, zodat een tweede aanroep niets
     * meer doet.
     *
     * @param array<int, string> $fromStatuses
     */
    public function bulkStatusForOrder(int $orderId, array $fromStatuses, string $to): int
    {
        global $wpdb;

        $placeholders = implode(',', array_fill(0, count($fromStatuses), '%s'));

        return (int) $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i' . "
                    SET status = %s, updated_at = %s
                  WHERE order_id = %d AND status IN ({$placeholders})",
                Db::table('tickets'),
                $to,
                Clock::sql(),
                $orderId,
                ...$fromStatuses
            )
        );
    }

    /**
     * Manifest voor de deurscanner: alles wat het apparaat nodig heeft om
     * offline te beslissen. Bewust zonder e-mailadres; alleen een naam, zodat
     * een telefoon die kwijtraakt geen adressenbestand is.
     *
     * Bladeren gaat op updated_at en id samen. Alleen op de tijd kan niet:
     * een import of een grote bestelling geeft duizenden kaartjes met precies
     * dezelfde updated_at, en dan zou "vanaf de laatste tijd" steeds dezelfde
     * bladzijde opleveren. Met $afterId komen bij gelijke tijd alleen de rijen
     * met een hogere id mee.
     *
     * @return array<int, array<string, mixed>>
     */
    public function manifest(int $eventId, ?string $updatedSince = null, int $limit = 5000, int $afterId = 0): array
    {
        global $wpdb;

        $sql = 'SELECT t.id, t.code, t.status, t.event_id, t.ticket_type_id, t.updated_at,
                       t.checked_in_at, t.attendee_name,
                       t.seat, t.seat_section, t.seat_row, t.seat_number,
                       o.buyer_name, o.number AS order_number
                  FROM %i t
                  INNER JOIN %i o ON o.id = t.order_id
                 WHERE t.event_id = %d';
        $params = [Db::table('tickets'), Db::table('orders'), $eventId];

        if (null !== $updatedSince && '' !== $updatedSince) {
            if ($afterId > 0) {
                $sql .= ' AND (t.updated_at > %s OR (t.updated_at = %s AND t.id > %d))';
                $params[] = $updatedSince;
                $params[] = $updatedSince;
                $params[] = $afterId;
            } else {
                $sql .= ' AND t.updated_at > %s';
                $params[] = $updatedSince;
            }
        }

        $sql .= ' ORDER BY t.updated_at ASC, t.id ASC LIMIT %d';
        $params[] = $limit;

        /** @var array<int, array<string, mixed>>|null $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is hierboven uit vaste tekst gezet; alles wat varieert gaat als plaatshouder mee.
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);

        return is_array($rows) ? $rows : [];
    }

    /** @return array{total:int, checked_in:int} */
    public function counts(int $eventId): array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT
                    SUM(CASE WHEN status IN ('valid','used') THEN 1 ELSE 0 END) AS total,
                    SUM(CASE WHEN status = 'used' THEN 1 ELSE 0 END) AS checked_in
                   FROM %i" . ' WHERE event_id = %d',
                Db::table('tickets'),
                $eventId
            ),
            ARRAY_A
        );

        return [
            'total' => (int) ($row['total'] ?? 0),
            'checked_in' => (int) ($row['checked_in'] ?? 0),
        ];
    }

    /**
     * Zoeken op naam of ordernummer aan de deur, voor de gast die zijn mail
     * niet kan vinden.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchForEvent(int $eventId, string $term, int $limit = 25): array
    {
        global $wpdb;

        $tickets = Db::table('tickets');
        $orders = Db::table('orders');
        $like = '%' . $wpdb->esc_like($term) . '%';

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT t.*, o.buyer_name, o.buyer_email, o.number AS order_number
                   FROM %i t
                   INNER JOIN %i o ON o.id = t.order_id
                  WHERE t.event_id = %d
                    AND (o.buyer_name LIKE %s OR o.buyer_email LIKE %s
                         OR o.number LIKE %s OR t.attendee_name LIKE %s)
                  ORDER BY o.buyer_name ASC
                  LIMIT %d",
                $tickets,
                $orders,
                $eventId,
                $like,
                $like,
                $like,
                $like,
                $limit
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }
}
