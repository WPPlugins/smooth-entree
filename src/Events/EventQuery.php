<?php

declare(strict_types=1);

namespace SmoothEntree\Events;

use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;

/**
 * Agenda-queries draaien op de spiegeltabel en halen daarna de posts in een
 * keer op. Dat is een query voor de datums plus een voor de posts, in plaats
 * van een meta_query met twee joins per veld.
 */
final class EventQuery
{
    /**
     * @param array{
     *   from?: string|null, to?: string|null, limit?: int, offset?: int,
     *   status?: array<int,string>, category?: string, series?: string,
     *   order?: string, include_past?: bool
     * } $args
     * @return array<int, array<string, mixed>>
     */
    public static function upcoming(array $args = []): array
    {
        global $wpdb;

        $events = Db::table('events');
        $limit = max(1, min(200, (int) ($args['limit'] ?? 20)));
        $offset = max(0, (int) ($args['offset'] ?? 0));
        $order = 'DESC' === strtoupper((string) ($args['order'] ?? 'ASC')) ? 'DESC' : 'ASC';

        $where = ['1=1'];
        $params = [];

        if (empty($args['include_past'])) {
            $from = $args['from'] ?? Clock::sql();
            $where[] = 'e.start_utc >= %s';
            $params[] = $from;
        } elseif (! empty($args['from'])) {
            $where[] = 'e.start_utc >= %s';
            $params[] = (string) $args['from'];
        }

        if (! empty($args['to'])) {
            $where[] = 'e.start_utc <= %s';
            $params[] = (string) $args['to'];
        }

        $statuses = $args['status'] ?? ['scheduled', 'postponed', 'cancelled'];
        $placeholders = implode(',', array_fill(0, count($statuses), '%s'));
        $where[] = "e.status IN ({$placeholders})";
        $params = array_merge($params, $statuses);

        if (! empty($args['series'])) {
            $where[] = 'e.series_id = %s';
            $params[] = (string) $args['series'];
        }

        /*
         * De categorie hoort in de query en niet erna.
         *
         * Hij stond eerst achteraf: eerst de eerstvolgende twintig avonden
         * ophalen, dan pas wegstrepen wat niet in de categorie zit. Bij een
         * cafe met elke zondag een band en een keer per maand een pubquiz
         * levert [smoothentree_agenda category="pubquiz"] dan een lege lijst op,
         * want die twintig zijn allemaal bands. De limiet hoort te gelden voor
         * wat je overhoudt.
         */
        if (! empty($args['category'])) {
            $categorie = (string) $args['category'];

            $where[] = "e.post_id IN (
                SELECT tr.object_id FROM {$wpdb->term_relationships} tr
                 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
                 INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
                 WHERE tt.taxonomy = %s AND (t.slug = %s OR t.name = %s OR t.term_id = %d)
            )";
            $params[] = PostType::TAXONOMY;
            $params[] = $categorie;
            $params[] = $categorie;
            // has_term() nam ook een nummer aan, dus dat blijft werken.
            $params[] = ctype_digit($categorie) ? (int) $categorie : 0;
        }

        $sql = "SELECT e.* FROM %i e
                 INNER JOIN %i p ON p.ID = e.post_id
                 WHERE " . implode(' AND ', $where) . "
                   AND p.post_status = 'publish'
                 ORDER BY e.start_utc {$order}
                 LIMIT %d OFFSET %d";

        // De tabellen horen bij de eerste twee plaatshouders, dus die gaan
        // vooraan; $where en zijn waarden staan al in dezelfde volgorde.
        array_unshift($params, $events, $wpdb->posts);
        $params[] = $limit;
        $params[] = $offset;

        /** @var array<int, array<string, mixed>>|null $rows */
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is hierboven uit vaste tekst gezet; alles wat varieert gaat als plaatshouder mee.
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...$params), ARRAY_A);
        $rows = is_array($rows) ? $rows : [];

        if (! $rows) {
            return [];
        }

        // Posts in een keer voorladen zodat get_the_title() in de lus geen
        // losse query doet.
        $ids = array_map(static fn (array $r): int => (int) $r['post_id'], $rows);
        _prime_post_caches($ids, true, true);

        return $rows;
    }

    /** Losse telling voor paginering. */
    public static function countUpcoming(): int
    {
        global $wpdb;

        $events = Db::table('events');

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$events} e
                  INNER JOIN {$wpdb->posts} p ON p.ID = e.post_id
                  WHERE e.start_utc >= %s AND p.post_status = 'publish'",
                Clock::sql()
            )
        );
    }

    /**
     * Evenementen waarvoor vandaag gescand kan worden: begonnen of beginnend
     * binnen een dag, en nog niet een dag voorbij.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function scannable(): array
    {
        global $wpdb;

        $events = Db::table('events');

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                /*
                 * Alleen afgelast valt af, verplaatst niet.
                 *
                 * Dat lijkt inconsequent, want een verplaatste avond staat wel
                 * uit de verkoop. Aan de deur weegt het andersom: zet de
                 * uitbater de nieuwe datum erin maar vergeet hij de status
                 * terug te zetten, dan zou de scanner die avond niet laten
                 * zien en staat de bardienst met een telefoon zonder lijst.
                 * Een avond te veel in de lijst kost een tik; een avond te
                 * weinig kost de hele deur.
                 */
                "SELECT e.* FROM {$events} e
                  INNER JOIN {$wpdb->posts} p ON p.ID = e.post_id
                  WHERE p.post_status = 'publish'
                    AND e.status <> 'cancelled'
                    AND e.start_utc BETWEEN %s AND %s
                  ORDER BY e.start_utc ASC",
                Clock::sql(Clock::now()->modify('-18 hours')),
                Clock::sql(Clock::now()->modify('+36 hours'))
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }
}
