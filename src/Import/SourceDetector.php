<?php

declare(strict_types=1);

namespace SmoothEntree\Import;

/**
 * Wat staat er op deze site aan evenementen- en ticketplugins, en hoeveel
 * gegevens zitten erin?
 *
 * Het beheerscherm laat dit als eerste zien. Een caféhouder die overstapt wil
 * niet lezen dat er "een import beschikbaar is", maar dat er 199 evenementen
 * en 1073 bestellingen klaarstaan.
 */
final class SourceDetector
{
    /**
     * @return array<int, array{
     *   id:string, label:string, active:bool, post_type:string,
     *   events:int, orders:int, attendees:int, importer:?class-string
     * }>
     */
    public static function scan(): array
    {
        return [
            self::describe(
                'tec',
                'The Events Calendar',
                'tribe_events',
                ['tec_tc_order', 'tribe_tpp_orders'],
                // tribe_wooticket hoort erbij: Event Tickets Plus verkoopt via
                // WooCommerce, en dan staan de kaartjes daar. Zonder deze regel
                // meldt het scherm nul bezoekers aan een cafe dat er duizend
                // heeft.
                ['tec_tc_attendee', 'tribe_tpp_attendees', 'tribe_rsvp_attendees', 'tribe_wooticket'],
                TecImporter::class
            ),
            self::describe(
                'fooevents',
                'FooEvents',
                'product',
                ['shop_order'],
                ['event_magic_tickets'],
                null
            ),
            self::describe(
                'tickera',
                'Tickera',
                'tc_events',
                ['tc_orders'],
                ['tc_tickets_instances'],
                null
            ),
            self::describe(
                'eventin',
                'Eventin',
                'etn',
                ['etn_order'],
                ['etn_attendee'],
                null
            ),
            self::describe(
                'em',
                'Events Manager',
                'event',
                [],
                [],
                null
            ),
        ];
    }

    /** Alleen de bronnen waar daadwerkelijk iets in zit. */
    public static function withData(): array
    {
        return array_values(
            array_filter(
                self::scan(),
                static fn (array $source): bool => $source['events'] > 0
                    || $source['orders'] > 0
                    || $source['attendees'] > 0
            )
        );
    }

    /**
     * @param array<int, string> $orderTypes
     * @param array<int, string> $attendeeTypes
     * @param class-string|null $importer
     * @return array{id:string, label:string, active:bool, post_type:string, events:int, orders:int, attendees:int, importer:?class-string}
     */
    private static function describe(
        string $id,
        string $label,
        string $postType,
        array $orderTypes,
        array $attendeeTypes,
        ?string $importer
    ): array {
        return [
            'id' => $id,
            'label' => $label,
            'active' => post_type_exists($postType),
            'post_type' => $postType,
            'events' => self::countPosts([$postType]),
            'orders' => self::countPosts($orderTypes),
            'attendees' => self::countPosts($attendeeTypes),
            'importer' => $importer,
        ];
    }

    /**
     * Telt rechtstreeks in wp_posts, want de post types zijn niet
     * geregistreerd zodra de bronplugin uitgeschakeld is. En juist dan wil je
     * nog kunnen importeren.
     *
     * @param array<int, string> $postTypes
     */
    public static function countPosts(array $postTypes): int
    {
        global $wpdb;

        if (! $postTypes) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($postTypes), '%s'));

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->posts}
                  WHERE post_type IN ({$placeholders})
                    AND post_status NOT IN ('auto-draft','trash')",
                ...$postTypes
            )
        );
    }

    /**
     * Welke metasleutels bestaan er echt op dit post type? De sleutels van
     * Event Tickets zijn over de versies heen veranderd, dus in plaats van
     * gokken kijken we wat er staat.
     *
     * @return array<int, string>
     */
    public static function metaKeysFor(string $postType, int $limit = 60): array
    {
        global $wpdb;

        /** @var array<int, string>|null $keys */
        $keys = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT pm.meta_key
                   FROM {$wpdb->postmeta} pm
                   INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                  WHERE p.post_type = %s
                  ORDER BY pm.meta_key ASC
                  LIMIT %d",
                $postType,
                $limit
            )
        );

        return is_array($keys) ? $keys : [];
    }
}
