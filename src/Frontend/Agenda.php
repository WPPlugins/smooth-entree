<?php

declare(strict_types=1);

namespace SmoothEntree\Frontend;

use SmoothEntree\Events\EventQuery;
use SmoothEntree\Events\PostType;
use SmoothEntree\Support\Assets;
use SmoothEntree\Support\Clock;
use SmoothEntree\Tickets\Inventory;
use SmoothEntree\Tickets\TicketTypeRepository;

/**
 * De agenda: [smoothentree_agenda] en een blok met dezelfde uitvoer.
 *
 * Deze uitvoer mag wel gecachet worden. Er staat niets persoonlijks in;
 * prijzen en datums veranderen zelden, en als ze veranderen wordt de cache
 * van die pagina geleegd. "Nog 3 kaartjes" staat er bewust niet in: dat is
 * precies het soort gegeven dat verkeerd gecachet tot boze gasten leidt.
 */
final class Agenda
{
    public function register(): void
    {
        add_shortcode('smoothentree_agenda', [$this, 'shortcode']);
        add_action('init', [$this, 'registerBlock']);
    }

    /** @param array<string, mixed>|string $atts */
    public function shortcode($atts = []): string
    {
        $atts = shortcode_atts(
            [
                'limit' => 20,
                'category' => '',
                'show_past' => 'no',
                'layout' => 'list',
            ],
            is_array($atts) ? $atts : [],
            'smoothentree_agenda'
        );

        $events = EventQuery::upcoming(
            [
                'limit' => (int) $atts['limit'],
                'category' => (string) $atts['category'],
                'include_past' => 'yes' === $atts['show_past'],
            ]
        );

        $items = array_map([$this, 'presentEvent'], $events);

        // De agenda staat in een pagina en niet op een evenementpagina, dus
        // hier komt de stijl niet vanzelf mee. Zonder deze regel is de agenda
        // een rij onderstreepte links, en dat is precies de pagina waar de
        // meeste bezoekers binnenkomen. Laat inhaken mag: WordPress zet een
        // stijl die na wp_head wordt aangemeld in de voettekst.
        wp_enqueue_style('smoothentree-front', Assets::url('assets/front.css'), [], Assets::version('assets/front.css'));

        return TemplateLoader::capture(
            'agenda/list.php',
            [
                'events' => $items,
                'layout' => (string) $atts['layout'],
                'empty_text' => __('Nothing on the calendar yet.', 'smooth-entree'),
            ]
        );
    }

    public function registerBlock(): void
    {
        if (! function_exists('register_block_type')) {
            return;
        }

        register_block_type(
            'smoothentree/agenda',
            [
                'api_version' => 3,
                'title' => __('Calendar', 'smooth-entree'),
                'category' => 'widgets',
                'icon' => 'calendar-alt',
                'attributes' => [
                    'limit' => ['type' => 'number', 'default' => 20],
                    'category' => ['type' => 'string', 'default' => ''],
                ],
                'render_callback' => function (array $attributes): string {
                    return $this->shortcode(
                        [
                            'limit' => (int) ($attributes['limit'] ?? 20),
                            'category' => (string) ($attributes['category'] ?? ''),
                        ]
                    );
                },
            ]
        );
    }

    /**
     * Zet een rij uit de spiegeltabel om in wat de template nodig heeft.
     *
     * @param array<string, mixed> $event
     * @return array<string, mixed>
     */
    private function presentEvent(array $event): array
    {
        $postId = (int) $event['post_id'];
        $start = Clock::utcToLocal((string) $event['start_utc']);
        $types = (new TicketTypeRepository())->forEvent($postId, true);

        $cheapest = null;
        $anyOnSale = false;

        foreach ($types as $type) {
            if (! TicketTypeRepository::isOnSale($type, $event)) {
                continue;
            }
            $anyOnSale = true;
            $price = (int) $type['price_cents'];
            if (null === $cheapest || $price < $cheapest) {
                $cheapest = $price;
            }
        }

        // Uitverkocht mag wel in de HTML: dat verandert hooguit een keer per
        // evenement, en de pagina wordt dan gepurged.
        $soldOut = $anyOnSale && 0 === Inventory::availableForEvent($postId);

        return [
            'id' => $postId,
            'title' => (string) get_the_title($postId),
            'permalink' => (string) get_permalink($postId),
            'excerpt' => (string) get_the_excerpt($postId),
            'thumbnail' => get_the_post_thumbnail_url($postId, 'medium_large'),
            'start' => $start,
            'day' => null !== $start ? wp_date('j', $start->getTimestamp()) : '',
            'month' => null !== $start ? wp_date('M', $start->getTimestamp()) : '',
            'weekday' => null !== $start ? wp_date('l', $start->getTimestamp()) : '',
            'time' => null !== $start ? wp_date('H:i', $start->getTimestamp()) : '',
            'cancelled' => 'cancelled' === $event['status'],
            'postponed' => 'postponed' === $event['status'],
            'sold_out' => $soldOut,
            'has_tickets' => $anyOnSale,
            'from_price_cents' => $cheapest,
            'lineup' => (string) get_post_meta($postId, '_smoothentree_lineup', true),
            'terms' => wp_get_object_terms($postId, PostType::TAXONOMY, ['fields' => 'names']),
        ];
    }
}
