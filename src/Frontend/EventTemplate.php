<?php

declare(strict_types=1);

namespace SmoothEntree\Frontend;

use SmoothEntree\Events\EventTable;
use SmoothEntree\Events\PostType;
use SmoothEntree\Payments\PlatformFee;
use SmoothEntree\Support\Assets;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Money;
use SmoothEntree\Support\Settings;
use SmoothEntree\Tickets\TicketTypeRepository;

/**
 * De koopknop op de evenementpagina.
 *
 * Bewust in een stap: kaartjes kiezen, naam en e-mail, betalen. Een aparte
 * winkelwagenpagina levert voor een cafe-avond van zes euro alleen maar
 * afhakers op.
 *
 * De HTML bevat prijzen en omschrijvingen (die mogen gecachet worden) maar
 * geen voorraad. Die haalt de app op via REST, met no-store.
 */
final class EventTemplate
{
    /**
     * Blokken die in een regel "Geschreven door ... in ..." thuishoren.
     */
    private const BYLINE_BLOCKS = [
        'core/paragraph',
        'core/post-author',
        'core/post-author-name',
        'core/post-date',
        'core/post-terms',
    ];

    public function register(): void
    {
        add_filter('the_content', [$this, 'appendTickets'], 20);
        add_action('wp_enqueue_scripts', [$this, 'maybeEnqueue']);
        add_filter('render_block_core/group', [$this, 'hideEmptyPostByline'], 10, 2);
        add_filter('wp_list_pages_excludes', [$this, 'excludeSystemPages']);
        add_filter('get_pages', [$this, 'excludeSystemPagesFromMenu']);
    }

    /**
     * Blokthema's zoals Twenty Twenty-Five zetten onder elke titel een regel
     * "Geschreven door ... in ..." met het blok post-terms voor berichtcategorieen.
     * Een evenement heeft geen auteur en geen berichtcategorieen, waardoor er
     * letterlijk "Written by in" boven de kaartverkoop staat.
     *
     * Alleen een groep die uit niets anders bestaat dan zo'n regel verdwijnt.
     * Zet een thema de categorie in dezelfde groep als de titel of de inhoud,
     * dan blijft de groep staan: anders verdwijnt de kaartverkoop mee.
     *
     * @param array<string, mixed> $block
     */
    public function hideEmptyPostByline(string $content, array $block): string
    {
        if (! is_singular(PostType::POST_TYPE)) {
            return $content;
        }

        $category = false;

        foreach ($block['innerBlocks'] ?? [] as $inner) {
            $name = is_array($inner) ? (string) ($inner['blockName'] ?? '') : '';

            if (! in_array($name, self::BYLINE_BLOCKS, true)) {
                return $content;
            }

            if ('core/post-terms' === $name && 'category' === ($inner['attrs']['term'] ?? '')) {
                $category = true;
            }
        }

        return $category ? '' : $content;
    }

    /**
     * De drie systeempagina's (afrekenen, bedankt, mijn kaartjes) werken alleen
     * met een bestelling en horen niet thuis in een automatisch opgebouwd
     * paginamenu boven aan de site.
     *
     * @param array<int, int> $exclude
     * @return array<int, int>
     */
    public function excludeSystemPages(array $exclude): array
    {
        return array_values(array_unique(array_merge($exclude, array_values(Settings::pages()))));
    }

    /**
     * Het paginalijstblok van blokthema's roept get_pages() rechtstreeks aan
     * zonder wp_list_pages_excludes. Aan de voorkant houden we de drie
     * systeempagina's daar ook buiten; in het beheer en de REST-API blijven ze
     * gewoon zichtbaar.
     *
     * Geen typehint op $pages: een andere plugin kan in dit filter iets anders
     * dan een array teruggeven, en dan mag de site niet omvallen.
     *
     * @param mixed $pages
     * @return mixed
     */
    public function excludeSystemPagesFromMenu($pages)
    {
        if (! is_array($pages) || is_admin() || (defined('REST_REQUEST') && REST_REQUEST)) {
            return $pages;
        }

        $systemIds = array_values(Settings::pages());
        if (! $systemIds) {
            return $pages;
        }

        return array_values(
            array_filter(
                $pages,
                static fn (\WP_Post $page): bool => ! in_array((int) $page->ID, $systemIds, true)
            )
        );
    }

    public function appendTickets(string $content): string
    {
        if (! is_singular(PostType::POST_TYPE) || ! in_the_loop() || ! is_main_query()) {
            return $content;
        }

        $eventId = get_the_ID();

        if (! is_int($eventId)) {
            return $content;
        }

        $event = EventTable::find($eventId);

        if (null === $event) {
            return $content;
        }

        return $content . $this->renderWidget($eventId, $event);
    }

    public function maybeEnqueue(): void
    {
        if (is_singular(PostType::POST_TYPE)) {
            $this->enqueue();
        }
    }

    public function enqueue(): void
    {
        // Ook aangeroepen vanaf de losse afrekenpagina, waar we niet op een
        // evenementpagina staan; daarom hier geen harde controle meer.
        wp_enqueue_style(
            'smoothentree-front',
            Assets::url('assets/front.css'),
            [],
            Assets::version('assets/front.css')
        );

        wp_enqueue_script(
            'smoothentree-checkout',
            Assets::url('assets/checkout.js'),
            [],
            Assets::version('assets/checkout.js'),
            true
        );

        wp_localize_script(
            'smoothentree-checkout',
            'smoothentreeConfig',
            [
                'api' => rest_url(Rest\RestRoutes::NAMESPACE),
                'i18n' => [
                    'soldOut' => __('Sold out', 'smooth-entree'),
                    /* translators: %d: number of tickets left */
                    'left' => __('%d left', 'smooth-entree'),
                    'total' => __('Total', 'smooth-entree'),
                    'free' => __('Free', 'smooth-entree'),
                    'busy' => __('One moment...', 'smooth-entree'),
                    'error' => __('Something went wrong. Please try again.', 'smooth-entree'),
                    'pickOne' => __('Choose a ticket first.', 'smooth-entree'),
                    'salesClosed' => __('Sales are closed.', 'smooth-entree'),
                    'pay' => __('Continue to payment', 'smooth-entree'),
                    'reserve' => __('Reserve', 'smooth-entree'),
                    'fillIn' => __('Enter your name and email address.', 'smooth-entree'),
                    /* translators: %s: service fee per ticket, such as €0.10 */
                    'platformFee' => __('+ %s service fee', 'smooth-entree'),
                    'seatsTitle' => __('Choose your seats', 'smooth-entree'),
                    'seatsHelp' => __('Tap the seats you want. Or only choose the number of tickets: then you get the best seats next to each other.', 'smooth-entree'),
                    'stage' => __('Stage', 'smooth-entree'),
                    /* translators: 1: row name, such as B, 2: seat number */
                    'seat' => __('Row %1$s, seat %2$s', 'smooth-entree'),
                    /* translators: 1: section of the hall, such as Balcony, 2: row name, such as B, 3: seat number */
                    'sectionSeat' => __('%1$s, row %2$s, seat %3$s', 'smooth-entree'),
                    'taken' => __('taken', 'smooth-entree'),
                    'wheelchair' => __('wheelchair space', 'smooth-entree'),
                    'yourChoice' => __('your choice', 'smooth-entree'),
                    /* translators: %s: list of seats */
                    'picked' => __('Your seats: %s', 'smooth-entree'),
                    'clear' => __('Clear choice', 'smooth-entree'),
                    /* translators: %d: maximum number of tickets */
                    'maxSeats' => __('You can choose at most %d seats of this kind.', 'smooth-entree'),
                ],
            ]
        );
    }

    /** Het koopblok voor een evenement, ook bruikbaar buiten de evenementpagina. */
    public function renderFor(int $eventId): string
    {
        $event = EventTable::find($eventId);

        return null === $event ? '' : $this->renderWidget($eventId, $event);
    }

    /** @param array<string, mixed> $event */
    private function renderWidget(int $eventId, array $event): string
    {
        $types = (new TicketTypeRepository())->forEvent($eventId, true);

        // Een gast ziet hier dan niets. De beheerder krijgt te horen waarom,
        // anders gaat hij zelf iets op de pagina zetten.
        if (! $types) {
            return EditorHint::noTicketTypes($eventId);
        }

        $onSale = array_values(
            array_filter(
                $types,
                static fn (array $type): bool => TicketTypeRepository::isOnSale($type, $event)
            )
        );

        if (! $onSale) {
            $cancelled = 'cancelled' === $event['status'];
            $postponed = 'postponed' === $event['status'];

            $message = match (true) {
                $cancelled => __('This event has been cancelled.', 'smooth-entree'),
                // Niet "de verkoop is gesloten": dan denkt een gast dat het
                // uitverkocht is en gaat hij iets anders doen.
                $postponed => __('This event has been postponed. The new date will follow.', 'smooth-entree'),
                default => __('Ticket sales are closed.', 'smooth-entree'),
            };

            return TemplateLoader::capture(
                'event/closed.php',
                [
                    'event' => $event,
                    'start' => Clock::utcToLocal((string) $event['start_utc']),
                    'cancelled' => $cancelled,
                    'message' => $message,
                ]
            );
        }

        return TemplateLoader::capture(
            'event/ticket-types.php',
            [
                'event_id' => $eventId,
                'event' => $event,
                'start' => Clock::utcToLocal((string) $event['start_utc']),
                'ticket_types' => array_map(
                    static fn (array $type): array => [
                        'id' => (int) $type['id'],
                        'name' => (string) $type['name'],
                        'description' => (string) ($type['description'] ?? ''),
                        'price_cents' => (int) $type['price_cents'],
                        'price' => 0 === (int) $type['price_cents']
                            ? __('Free', 'smooth-entree')
                            : Money::format((int) $type['price_cents'], (string) $type['currency']),
                        'min' => (int) $type['min_per_order'],
                        'max' => (int) $type['max_per_order'],
                        'platform_fee_cents' => PlatformFee::forGuest((int) $type['price_cents']),
                    ],
                    $onSale
                ),
                'service_fee_cents' => Settings::int('service_fee_cents'),
                'service_fee_label' => Settings::serviceFeeLabel(),
                'terms_url' => Settings::string('terms_url'),
            ]
        );
    }
}
