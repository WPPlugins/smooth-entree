<?php

declare(strict_types=1);

namespace SmoothEntree\Events;

/**
 * Evenementen zijn een custom post type, want dan krijg je de editor, media,
 * permalinks, Yoast en het thema gratis. De harde gegevens (datums in UTC,
 * capaciteit, tellers) staan in de eigen tabel; zie EventTable.
 */
final class PostType
{
    public const POST_TYPE = 'smoothentree_event';
    public const TAXONOMY = 'smoothentree_category';
    public const SLUG_BASE = 'events';

    /**
     * Het basispad van een evenement-URL.
     *
     * Instelbaar, en dat is precies het verschil tussen "je links blijven
     * werken" en "je links blijven werken behalve het stukje ervoor". The
     * Events Calendar gebruikt standaard /event/, wij /agenda/. Bij het
     * overzetten nemen we het pad van de oude plugin over, zodat een gedeelde
     * link uit 2024 nog steeds op de goede pagina uitkomt.
     */
    public static function singleSlug(): string
    {
        $slug = trim(\SmoothEntree\Support\Settings::string('event_slug'), '/');

        return '' !== $slug ? $slug : self::SLUG_BASE;
    }

    public static function archiveSlug(): string
    {
        $slug = trim(\SmoothEntree\Support\Settings::string('archive_slug'), '/');

        return '' !== $slug ? $slug : self::singleSlug();
    }

    public function register(): void
    {
        register_post_type(
            self::POST_TYPE,
            [
                'labels' => [
                    'name' => __('Events', 'smooth-entree'),
                    'singular_name' => __('Event', 'smooth-entree'),
                    'add_new' => __('New event', 'smooth-entree'),
                    'add_new_item' => __('Add new event', 'smooth-entree'),
                    'edit_item' => __('Edit event', 'smooth-entree'),
                    'search_items' => __('Search events', 'smooth-entree'),
                    'not_found' => __('No events found', 'smooth-entree'),
                    'all_items' => __('All events', 'smooth-entree'),
                ],
                'public' => true,
                'show_ui' => true,
                'show_in_menu' => 'smoothentree',
                'show_in_rest' => true,
                'menu_icon' => 'dashicons-tickets-alt',
                'supports' => ['title', 'editor', 'thumbnail', 'excerpt', 'revisions', 'custom-fields'],
                'has_archive' => self::archiveSlug(),
                'rewrite' => [
                    'slug' => self::singleSlug(),
                    'with_front' => false,
                ],
                'capability_type' => 'post',
                'map_meta_cap' => true,
                'hierarchical' => false,
                'menu_position' => 26,
            ]
        );

        register_taxonomy(
            self::TAXONOMY,
            [self::POST_TYPE],
            [
                'labels' => [
                    'name' => __('Categories', 'smooth-entree'),
                    'singular_name' => __('Category', 'smooth-entree'),
                ],
                'public' => true,
                'show_in_rest' => true,
                'hierarchical' => true,
                'rewrite' => ['slug' => self::archiveSlug() . '/' . sanitize_title(_x('category', 'URL slug for event categories', 'smooth-entree')), 'with_front' => false],
            ]
        );

        $this->registerMeta();
    }

    /**
     * Meta expliciet registreren zodat de REST-API en de blok-editor ermee
     * overweg kunnen, en zodat er sanitering op zit.
     */
    private function registerMeta(): void
    {
        $meta = [
            '_smoothentree_start' => 'string',
            '_smoothentree_end' => 'string',
            '_smoothentree_doors' => 'string',
            '_smoothentree_status' => 'string',
            '_smoothentree_lineup' => 'string',
            '_smoothentree_series_id' => 'string',
            '_smoothentree_note' => 'string',
            '_smoothentree_mail_note' => 'string',
            '_smoothentree_capacity' => 'integer',
        ];

        // Velden van meer regels: daar moeten de regelafbrekingen blijven.
        $multiline = ['_smoothentree_mail_note'];

        foreach ($meta as $key => $type) {
            register_post_meta(
                self::POST_TYPE,
                $key,
                [
                    'type' => $type,
                    'single' => true,
                    'show_in_rest' => true,
                    'sanitize_callback' => match (true) {
                        'integer' === $type => 'absint',
                        in_array($key, $multiline, true) => static fn ($value): string => sanitize_textarea_field((string) $value),
                        default => static fn ($value): string => sanitize_text_field((string) $value),
                    },
                    'auth_callback' => static fn (): bool => current_user_can('edit_posts'),
                ]
            );
        }
    }

    /**
     * Statussen die een evenement kan hebben. Afgelast blijft zichtbaar in de
     * agenda: gasten die een kaartje hebben moeten kunnen zien wat er is.
     *
     * @return array<string, string>
     */
    public static function statuses(): array
    {
        return [
            'scheduled' => __('Scheduled', 'smooth-entree'),
            'cancelled' => _x('Cancelled', 'event status', 'smooth-entree'),
            'postponed' => __('Postponed', 'smooth-entree'),
        ];
    }
}
