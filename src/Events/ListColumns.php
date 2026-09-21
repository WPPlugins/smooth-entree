<?php

declare(strict_types=1);

namespace SmoothEntree\Events;

use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;
use SmoothEntree\Tickets\TicketTypeRepository;
use WP_Query;

/**
 * De kolommen in de lijst met evenementen.
 *
 * Zonder dit staat er alleen een titel en de datum waarop de pagina gemaakt is.
 * Bij een cafe met elke zondag dezelfde band staan er dan twintig regels
 * "The Sunday Shuffle" onder elkaar en moet je elk stuk voor stuk openklikken
 * om te zien welke welke is.
 *
 * Wat er nu staat: wanneer de avond is, hoeveel er verkocht is, en of hij
 * afgelast is. Standaard staat de eerstvolgende bovenaan.
 */
final class ListColumns
{
    private const COLUMN_WHEN = 'smoothentree_when';
    private const COLUMN_SOLD = 'smoothentree_sold';

    public function register(): void
    {
        add_filter('manage_' . PostType::POST_TYPE . '_posts_columns', [$this, 'columns']);
        add_action('manage_' . PostType::POST_TYPE . '_posts_custom_column', [$this, 'cell'], 10, 2);
        add_filter('manage_edit-' . PostType::POST_TYPE . '_sortable_columns', [$this, 'sortable']);
        add_action('pre_get_posts', [$this, 'defaultOrder']);
        add_filter('posts_clauses', [$this, 'orderClauses'], 10, 2);
    }

    /**
     * @param array<string, string> $columns
     * @return array<string, string>
     */
    public function columns(array $columns): array
    {
        $out = [];

        foreach ($columns as $key => $label) {
            // De eigen kolommen komen na de titel en voor de publicatiedatum,
            // want dat is de volgorde waarin je ze leest.
            if ('date' === $key) {
                $out[self::COLUMN_WHEN] = __('When', 'smooth-entree');
                $out[self::COLUMN_SOLD] = __('Sold', 'smooth-entree');
            }

            $out[$key] = $label;
        }

        if (! isset($out[self::COLUMN_WHEN])) {
            $out[self::COLUMN_WHEN] = __('When', 'smooth-entree');
            $out[self::COLUMN_SOLD] = __('Sold', 'smooth-entree');
        }

        return $out;
    }

    public function cell(string $column, int $postId): void
    {
        if (self::COLUMN_WHEN === $column) {
            $this->when($postId);

            return;
        }

        if (self::COLUMN_SOLD === $column) {
            $this->sold($postId);
        }
    }

    private function when(int $postId): void
    {
        $event = EventTable::find($postId);
        $start = null !== $event ? Clock::utcToLocal((string) $event['start_utc']) : null;

        if (null === $start) {
            echo '<span aria-hidden="true">&mdash;</span>';

            return;
        }

        printf(
            '<span title="%s">%s</span>',
            esc_attr(wp_date('l j F Y H:i', $start->getTimestamp())),
            esc_html(wp_date('D j M Y H:i', $start->getTimestamp()))
        );

        if ('cancelled' === ($event['status'] ?? '')) {
            printf('<br><strong>%s</strong>', esc_html_x('Cancelled', 'event status', 'smooth-entree'));
        }
    }

    private function sold(int $postId): void
    {
        $types = (new TicketTypeRepository())->forEvent($postId, true);

        if (! $types) {
            echo '<span aria-hidden="true">&mdash;</span>';

            return;
        }

        $sold = 0;
        $capacity = 0;
        $unlimited = false;

        foreach ($types as $type) {
            $sold += (int) $type['sold'];

            if (null === $type['capacity']) {
                $unlimited = true;
                continue;
            }

            $capacity += (int) $type['capacity'];
        }

        echo esc_html($unlimited || 0 === $capacity ? (string) $sold : $sold . ' / ' . $capacity);
    }

    /**
     * @param array<string, string> $columns
     * @return array<string, string>
     */
    public function sortable(array $columns): array
    {
        $columns[self::COLUMN_WHEN] = self::COLUMN_WHEN;

        return $columns;
    }

    /**
     * Zonder gekozen sortering: eerst wat er nog komt, dan wat geweest is.
     */
    public function defaultOrder(WP_Query $query): void
    {
        if (! is_admin() || ! $query->is_main_query() || PostType::POST_TYPE !== $query->get('post_type')) {
            return;
        }

        if ('' === (string) $query->get('orderby')) {
            $query->set('orderby', self::COLUMN_WHEN);
            $query->set('smoothentree_smart_order', 1);
        }
    }

    /**
     * Sorteren op de begintijd uit de spiegeltabel.
     *
     * Dat kan niet met een gewone orderby, want de tijd staat niet in postmeta
     * maar in een eigen tabel. Een LEFT JOIN houdt evenementen zonder rij in de
     * lijst in plaats van ze te laten verdwijnen.
     *
     * @param array<string, string> $clauses
     * @return array<string, string>
     */
    public function orderClauses(array $clauses, WP_Query $query): array
    {
        if (! is_admin() || ! $query->is_main_query() || PostType::POST_TYPE !== $query->get('post_type')) {
            return $clauses;
        }

        if (self::COLUMN_WHEN !== $query->get('orderby')) {
            return $clauses;
        }

        global $wpdb;

        $events = Db::table('events');
        $order = 'ASC' === strtoupper((string) $query->get('order')) ? 'ASC' : 'DESC';

        $clauses['join'] .= " LEFT JOIN {$events} AS smoothentree_e ON smoothentree_e.post_id = {$wpdb->posts}.ID";

        if ($query->get('smoothentree_smart_order')) {
            /*
             * De volgorde die een uitbater wil zonder erom te vragen: eerst wat
             * er nog komt met de eerstvolgende avond bovenaan, en daarna wat
             * geweest is met de laatste vooraan. Puur oplopend zou betekenen
             * dat pagina 1 vol staat met vorig jaar; puur aflopend dat de avond
             * van volgend kwartaal bovenaan staat en komende zondag ergens in
             * het midden.
             */
            $clauses['orderby'] = 'CASE WHEN smoothentree_e.start_utc >= UTC_TIMESTAMP() THEN 0 ELSE 1 END ASC,'
                . ' CASE WHEN smoothentree_e.start_utc >= UTC_TIMESTAMP() THEN smoothentree_e.start_utc END ASC,'
                . ' smoothentree_e.start_utc DESC';

            return $clauses;
        }

        $clauses['orderby'] = "smoothentree_e.start_utc {$order}, {$wpdb->posts}.ID DESC";

        return $clauses;
    }
}
