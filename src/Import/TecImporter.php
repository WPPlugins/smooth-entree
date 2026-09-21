<?php

declare(strict_types=1);

namespace SmoothEntree\Import;

use SmoothEntree\Events\EventTable;
use SmoothEntree\Events\PostType;
use SmoothEntree\Orders\OrderNumber;
use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Orders\OrderStatus;
use SmoothEntree\Orders\TicketRepository;
use SmoothEntree\Orders\TicketStatus;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Money;
use SmoothEntree\Support\Settings;
use SmoothEntree\Support\Uuid;
use SmoothEntree\Tax\VatRates;
use SmoothEntree\Tickets\Codes;
use SmoothEntree\Tickets\Inventory;
use SmoothEntree\Tickets\TicketTypeRepository;

/**
 * Overstappen vanaf The Events Calendar en Event Tickets.
 *
 * Dit is het verschil tussen "leuk plan" en "een cafe stapt echt over". Wie al
 * twee jaar evenementen op zijn site heeft staan, met Google-posities en
 * gedeelde links, gooit dat niet weg voor een goedkopere plugin.
 *
 * Daarom werkt de import van evenementen standaard in place: dezelfde post
 * houdt hetzelfde ID, dezelfde slug, dezelfde uitgelichte afbeelding en
 * dezelfde Yoast-velden, alleen het post type verandert. Geen redirects, geen
 * verloren SEO, geen dubbele agenda.
 *
 * Orders en bezoekers worden wel gekopieerd, want die hebben een heel andere
 * vorm. Ze komen binnen als historie: betaald, zonder gateway, zodat de
 * omzetcijfers doorlopen en oude kaartjes nog aan de deur te vinden zijn.
 *
 * Alles kan eerst als droogloop: dan verandert er niets en zie je precies wat
 * er zou gebeuren.
 */
final class TecImporter
{
    private const EVENT_POST_TYPE = 'tribe_events';

    /** Volgorde is belangrijk: nieuwste sleutels eerst. */
    private const KEYS = [
        'start_local' => ['_EventStartDate'],
        'start_utc' => ['_EventStartDateUTC'],
        'end_local' => ['_EventEndDate'],
        'end_utc' => ['_EventEndDateUTC'],
        'timezone' => ['_EventTimezone'],
        'cost' => ['_EventCost'],
        'ticket_capacity' => ['_tribe_ticket_capacity', '_tribe_tickets_capacity', '_stock', '_tribe_ticket_stock'],
        'ticket_price' => ['_price', '_regular_price', '_tribe_ticket_price'],
        'ticket_event' => ['_tec_tickets_commerce_event', '_tribe_tpp_for_event', '_tribe_rsvp_for_event', '_tribe_wooticket_for_event'],
        'ticket_start' => ['_ticket_start_date'],
        'ticket_end' => ['_ticket_end_date'],
        'order_status' => ['_tec_tc_order_status', '_tribe_tpp_status'],
        'order_total' => ['_tec_tc_order_total_value', '_tribe_tpp_order_total', '_order_total'],
        'order_items' => ['_tec_tc_order_items', '_tribe_tpp_order_items'],
        'order_purchaser' => ['_tec_tc_order_purchaser', '_tribe_tpp_purchaser'],
        'order_email' => ['_tec_tc_order_purchaser_email', '_tribe_tpp_purchaser_email', '_billing_email'],
        'order_name' => ['_tec_tc_order_purchaser_name', '_tribe_tpp_purchaser_name'],
        'billing_first' => ['_billing_first_name'],
        'billing_last' => ['_billing_last_name'],
        'order_gateway' => ['_tec_tc_order_gateway'],
        'order_gateway_id' => ['_tec_tc_order_gateway_order_id'],
        'attendee_event' => ['_tec_tc_attendee_event_id', '_tribe_tpp_event', '_tribe_rsvp_event', '_tribe_wooticket_event'],
        'attendee_ticket' => ['_tec_tc_attendee_ticket_id', '_tribe_tpp_product', '_tribe_rsvp_product', '_tribe_wooticket_product'],
        'attendee_order' => ['_tec_tc_attendee_order_id', '_tribe_tpp_order', '_tribe_rsvp_order', '_tribe_wooticket_order'],
        'attendee_name' => ['_tec_tc_attendee_full_name', '_tribe_tickets_full_name', '_tribe_tpp_full_name'],
        'attendee_email' => ['_tec_tc_attendee_email', '_tribe_tickets_email', '_tribe_tpp_email'],
        'attendee_security' => ['_tribe_tickets_security_code', '_tec_tc_attendee_security_code'],
        'attendee_checkin' => ['_tribe_tc_attendee_checkedin', '_tribe_tpp_checkedin', '_tribe_rsvp_checkedin', '_tribe_wooticket_checkedin', '_tribe_qr_status'],
    ];

    private MetaReader $meta;

    /** @var array<string, bool> Onthouden welke tabellen bestaan; SHOW TABLES is niet gratis. */
    private array $tables = [];

    public function __construct(
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly TicketRepository $tickets = new TicketRepository(),
        private readonly TicketTypeRepository $ticketTypes = new TicketTypeRepository(),
    ) {
        $this->meta = new MetaReader();
    }

    /**
     * Evenementen overnemen.
     *
     * @param array{dry_run?:bool, limit?:int, in_place?:bool, offset?:int} $options
     */
    public function importEvents(array $options = []): ImportReport
    {
        $dryRun = (bool) ($options['dry_run'] ?? true);
        $inPlace = (bool) ($options['in_place'] ?? true);
        $limit = (int) ($options['limit'] ?? 200);
        $offset = (int) ($options['offset'] ?? 0);

        $report = new ImportReport('The Events Calendar', $dryRun);
        $eventTable = new EventTable();

        $this->adoptUrlStructure($report, $dryRun);

        $posts = $this->fetchPosts(self::EVENT_POST_TYPE, $limit, $offset);

        if (! $posts) {
            $report->warn(__('No events from The Events Calendar found.', 'smooth-entree'));

            return $report;
        }

        foreach ($posts as $post) {
            $postId = (int) $post['ID'];

            $startUtc = $this->meta->first($postId, self::KEYS['start_utc'], 'start_utc');
            $startLocal = $this->meta->first($postId, self::KEYS['start_local'], 'start_local');

            if (null === $startUtc && null === $startLocal) {
                $report->warn(
                    sprintf(
                        /* translators: %s: event title */
                        __('"%s" has no start date and was skipped.', 'smooth-entree'),
                        (string) $post['post_title']
                    )
                );
                $report->count('events_skipped');
                continue;
            }

            $report->count('events');
            $report->sample(
                [
                    'id' => $postId,
                    'titel' => (string) $post['post_title'],
                    'start' => $startLocal ?? $startUtc,
                ]
            );

            if ($dryRun) {
                continue;
            }

            $this->convertEvent($postId, $inPlace, $eventTable, $report);
        }

        $this->addResolvedKeysNote($report);

        return $report;
    }

    /**
     * Tickettypes overnemen. In Tickets Commerce is elk tickettype een aparte
     * post die naar een evenement verwijst.
     *
     * @param array{dry_run?:bool, limit?:int} $options
     */
    public function importTicketTypes(array $options = []): ImportReport
    {
        $dryRun = (bool) ($options['dry_run'] ?? true);
        $limit = (int) ($options['limit'] ?? 500);

        $report = new ImportReport('Event Tickets', $dryRun);
        $country = Settings::string('venue_country');

        $types = ['tec_tc_ticket', 'tribe_tpp_tickets', 'tribe_rsvp_tickets'];
        $posts = [];
        foreach ($types as $type) {
            $posts = array_merge($posts, $this->fetchPosts($type, $limit, 0));
        }

        /*
         * En de kaartjes die als WooCommerce-product bestaan. Event Tickets
         * Plus verkoopt zo, en dat is bij een cafe eerder regel dan
         * uitzondering. Alleen de producten die naar een evenement wijzen, want
         * in dezelfde tabel staan ook de bierpakketten van de webshop.
         */
        $posts = array_merge($posts, $this->fetchTicketProducts($limit));

        if (! $posts) {
            $report->warn(__('No ticket types found.', 'smooth-entree'));

            return $report;
        }

        foreach ($posts as $post) {
            $postId = (int) $post['ID'];
            $eventId = $this->meta->firstInt($postId, self::KEYS['ticket_event'], 'ticket_event');

            if ($eventId <= 0) {
                $report->count('ticket_types_without_event');
                continue;
            }

            $priceCents = Money::parse((string) ($this->meta->first($postId, self::KEYS['ticket_price'], 'ticket_price') ?? '0'));
            $capacity = $this->meta->firstInt($postId, self::KEYS['ticket_capacity'], 'ticket_capacity');

            $report->count('ticket_types');
            $report->sample(
                [
                    'id' => $postId,
                    'naam' => (string) $post['post_title'],
                    'prijs' => Money::format($priceCents),
                    'capaciteit' => $capacity > 0 ? $capacity : 'onbeperkt',
                ]
            );

            if ($dryRun) {
                continue;
            }

            if (null !== $this->findTicketTypeByRef((string) $postId)) {
                $report->count('ticket_types_skipped_existing');
                continue;
            }

            $this->ticketTypes->create(
                [
                    'event_id' => $eventId,
                    'name' => (string) $post['post_title'],
                    'description' => (string) $post['post_excerpt'],
                    'price_cents' => $priceCents,
                    'currency' => Settings::string('currency'),
                    'vat_rate' => VatRates::cultureRate($country),
                    'capacity' => $capacity > 0 ? $capacity : null,
                    'sales_start' => $this->toUtc($this->meta->first($postId, self::KEYS['ticket_start'])),
                    'sales_end' => $this->toUtc($this->meta->first($postId, self::KEYS['ticket_end'])),
                    'external_ref' => 'tec:' . $postId,
                ]
            );
        }

        $this->addResolvedKeysNote($report);

        return $report;
    }

    /**
     * Bestellingen en bezoekers overnemen als historie.
     *
     * Ze komen binnen met status betaald en zonder gateway: er valt niets meer
     * te innen of terug te betalen via deze plugin, maar de omzet telt mee en
     * een oude gast is aan de deur nog te vinden.
     *
     * @param array{dry_run?:bool, limit?:int, offset?:int} $options
     */
    public function importOrders(array $options = []): ImportReport
    {
        $dryRun = (bool) ($options['dry_run'] ?? true);
        $limit = (int) ($options['limit'] ?? 100);
        $offset = (int) ($options['offset'] ?? 0);

        $report = new ImportReport('Event Tickets orders', $dryRun);

        $orderPosts = [];
        foreach (['tec_tc_order', 'tribe_tpp_orders'] as $type) {
            $orderPosts = array_merge($orderPosts, $this->fetchPosts($type, $limit, $offset));
        }

        /*
         * De bezoekers eerst ophalen, want zij kunnen bestellingen opleveren
         * die niet als post bestaan.
         *
         * Hier stond de "niets gevonden"-uitgang boven deze regel, en dat was
         * precies verkeerd om: een cafe dat alleen via Event Tickets Plus met
         * WooCommerce verkocht heeft, heeft nul bestelposts en duizend
         * kaartjes. Die kreeg dan "geen bestellingen gevonden" te zien terwijl
         * zijn hele geschiedenis klaarstond.
         */
        $attendeesByOrder = $this->groupAttendeesByOrder();

        if (! $orderPosts && ! $attendeesByOrder) {
            $report->warn(__('No orders found.', 'smooth-entree'));

            return $report;
        }

        $verwerkt = [];

        foreach ($orderPosts as $post) {
            $postId = (int) $post['ID'];
            $verwerkt[$postId] = true;
            $status = strtolower((string) ($this->meta->first($postId, self::KEYS['order_status'], 'order_status') ?? ''));

            if (! $this->isCompletedStatus($status)) {
                $report->count('orders_skipped_incomplete');
                continue;
            }

            $attendees = $attendeesByOrder[$postId] ?? [];

            if (! $attendees) {
                $report->count('orders_without_attendees');
                continue;
            }

            $report->count('orders');
            $report->count('tickets', count($attendees));

            if ($dryRun) {
                $report->sample(
                    [
                        'id' => $postId,
                        'status' => $status,
                        'kaartjes' => count($attendees),
                        'koper' => $this->purchaserName($postId),
                    ]
                );
                continue;
            }

            if (null !== $this->orders->findByExternalRef('tec:' . $postId)) {
                $report->count('orders_skipped_existing');
                continue;
            }

            $this->createHistoricOrder($postId, $attendees, $report);
        }

        /*
         * En dan de bestellingen die niet als eigen post bestaan.
         *
         * Event Tickets Plus verkoopt via WooCommerce, en dan is de bestelling
         * een WooCommerce-order. Sinds WooCommerce 8 staat die niet eens meer
         * in de postentabel maar in een eigen tabel. Wat er wel altijd is, zijn
         * de kaartjes zelf: elk kaartje weet bij welke bestelling het hoort,
         * bij welke avond, en of die gast binnen is geweest. Daar is een
         * bestelling uit op te maken, en dat is precies wat er in de
         * geschiedenis hoort te staan.
         */
        foreach ($attendeesByOrder as $bronOrderId => $attendees) {
            $bronOrderId = (int) $bronOrderId;

            if (isset($verwerkt[$bronOrderId]) || ! $attendees) {
                continue;
            }

            $woo = $this->wooOrder($bronOrderId);
            $status = strtolower((string) ($woo['status'] ?? (get_post_status($bronOrderId) ?: '')));

            if ('' !== $status && ! $this->isCompletedStatus($status)) {
                $report->count('orders_skipped_incomplete');
                continue;
            }

            if ('' === $status) {
                $report->warn(
                    __('The status of one or more orders could not be found (WooCommerce stores it separately). They were imported because they have tickets; check them if any refunds were among them.', 'smooth-entree')
                );
            }

            $report->count('orders');
            $report->count('tickets', count($attendees));

            if ($dryRun) {
                $report->sample(
                    [
                        'id' => $bronOrderId,
                        'status' => '' !== $status ? $status : 'onbekend',
                        'kaartjes' => count($attendees),
                        'koper' => (string) ($attendees[0]['name'] ?? ''),
                    ]
                );
                continue;
            }

            if (null !== $this->orders->findByExternalRef('tec:' . $bronOrderId)) {
                $report->count('orders_skipped_existing');
                continue;
            }

            $this->createHistoricOrder($bronOrderId, $attendees, $report, $woo ?? []);
        }

        // De kaartjes zijn rechtstreeks weggeschreven, dus de tellers staan nog
        // op nul. Zonder dit zou een avond die vol was na het overzetten
        // opnieuw te koop staan.
        if (! $dryRun) {
            $eventIds = [];
            foreach ($attendeesByOrder as $attendees) {
                foreach ($attendees as $attendee) {
                    $eventIds[(int) $attendee['event_id']] = true;
                }
            }

            if ($eventIds) {
                Inventory::recount(array_keys($eventIds));
                $report->count('events_stock_repaired', count($eventIds));
            }
        }

        $this->addResolvedKeysNote($report);

        return $report;
    }

    /**
     * Het basispad van de oude plugin overnemen.
     *
     * Zonder dit klopt het halve verkoopverhaal niet. De post-ID en de slug
     * blijven bij een omzetting bestaan, maar het stuk ervoor niet: The Events
     * Calendar zet een evenement standaard op /event/naam/ en wij op
     * /agenda/naam/. Dan is elke gedeelde link en elk zoekresultaat alsnog
     * stuk, terwijl het bericht was dat er niets zou veranderen.
     *
     * Dus nemen we hun instelling over. Staat die leeg, dan gelden hun
     * standaardwaarden: 'event' voor een los evenement en 'events' voor het
     * overzicht.
     */
    private function adoptUrlStructure(ImportReport $report, bool $dryRun): void
    {
        $single = $this->tecOption('singleEventSlug', 'event');
        $archive = $this->tecOption('eventsSlug', 'events');

        if ('' === $single) {
            return;
        }

        $report->warn(
            sprintf(
                /* translators: 1: path for a single event, 2: path for the overview */
                __('URL structure taken over from the old plugin: /%1$s/ for an event, /%2$s/ for the overview.', 'smooth-entree'),
                $single,
                $archive
            )
        );

        // Zolang de oude plugin actief is, claimen twee plugins hetzelfde pad
        // en wint die van hen. De pagina geeft dan 404 omdat het evenement daar
        // niet meer staat. Dat lost zich op zodra de oude plugin uit gaat, maar
        // je wilt het weten voordat je het zelf ontdekt.
        if (post_type_exists(self::EVENT_POST_TYPE)) {
            $report->warn(
                __('Note: deactivate The Events Calendar once you are done importing. As long as it is active it claims the same web address and the pages return a 404.', 'smooth-entree')
            );
        }

        if ($dryRun) {
            return;
        }

        Settings::update(['event_slug' => $single, 'archive_slug' => $archive]);

        // Het post type is dit request al geregistreerd met het oude pad, dus
        // opnieuw registreren en de regels wegschrijven.
        (new PostType())->register();
        flush_rewrite_rules(false);
    }

    private function tecOption(string $key, string $fallback): string
    {
        if (function_exists('tribe_get_option')) {
            $value = trim((string) tribe_get_option($key, ''));

            if ('' !== $value) {
                return $value;
            }
        }

        $options = get_option('tribe_events_calendar_options', []);
        $value = is_array($options) ? trim((string) ($options[$key] ?? '')) : '';

        return '' !== $value ? $value : $fallback;
    }

    /**
     * Een evenement omzetten. In place betekent: alleen het post type
     * veranderen. De post-ID blijft, dus permalinks, media, Yoast-velden en
     * externe links blijven werken.
     */
    private function convertEvent(int $postId, bool $inPlace, EventTable $eventTable, ImportReport $report): void
    {
        $startUtc = $this->meta->first($postId, self::KEYS['start_utc']);
        $startLocal = $this->meta->first($postId, self::KEYS['start_local']);
        $endUtc = $this->meta->first($postId, self::KEYS['end_utc']);
        $endLocal = $this->meta->first($postId, self::KEYS['end_local']);

        // De lokale tijd is wat de beheerder ooit heeft ingetikt, en die
        // bewaren we ook zo. De UTC-variant is alleen een controle.
        $start = $startLocal ?? $this->utcToLocalString($startUtc);
        $end = $endLocal ?? $this->utcToLocalString($endUtc);

        update_post_meta($postId, '_smoothentree_start', $start);
        if (null !== $end) {
            update_post_meta($postId, '_smoothentree_end', $end);
        }
        update_post_meta($postId, '_smoothentree_status', 'scheduled');

        if ($inPlace) {
            set_post_type($postId, PostType::POST_TYPE);
            $this->copyTerms($postId);
        } else {
            $report->warn(__('Copying instead of converting has not been built yet; the events were converted.', 'smooth-entree'));
            set_post_type($postId, PostType::POST_TYPE);
            $this->copyTerms($postId);
        }

        $eventTable->syncFromPost($postId);
        $report->count('events_converted');
    }

    /** Categorieen van tribe_events_cat naar onze taxonomie. */
    private function copyTerms(int $postId): void
    {
        $terms = wp_get_object_terms($postId, 'tribe_events_cat', ['fields' => 'names']);

        if (is_wp_error($terms) || ! $terms) {
            return;
        }

        wp_set_object_terms($postId, $terms, PostType::TAXONOMY, false);
    }

    /**
     * @param array<int, array<string, mixed>> $attendees
     * @param array<string, string> $woo velden uit de WooCommerce-tabel, als die er is
     */
    private function createHistoricOrder(int $tecOrderId, array $attendees, ImportReport $report, array $woo = []): void
    {
        $totalCents = Money::parse(
            (string) ($woo['total'] ?? $this->meta->first($tecOrderId, self::KEYS['order_total'], 'order_total') ?? '0')
        );

        // Staat er nergens een bedrag, dan optellen wat de kaartjes kostten.
        // Beter een bedrag uit de kaartsoorten dan een order van nul euro in de
        // omzetcijfers.
        if (0 === $totalCents) {
            $totalCents = $this->priceFromTickets($attendees);
        }

        $eventId = (int) ($attendees[0]['event_id'] ?? 0);
        $country = Settings::string('venue_country');
        $vatRate = VatRates::cultureRate($country);

        $orderId = $this->orders->insert(
            [
                'uuid' => Uuid::v4(),
                'number' => OrderNumber::nextAvailable(),
                'event_id' => $eventId,
                'status' => OrderStatus::PAID,
                'locale' => 'nl_NL',
                'currency' => Settings::string('currency'),
                'subtotal_cents' => $totalCents,
                'total_cents' => $totalCents,
                'vat_cents' => Money::vatFromGross($totalCents, $vatRate),
                'buyer_name' => $this->purchaserName($tecOrderId, $attendees),
                'buyer_email' => $this->purchaserEmail($tecOrderId, $attendees, $woo),
                'access_token' => Uuid::token(16),
                // Bewust geen gateway: er valt via deze plugin niets meer te
                // innen of terug te betalen op een oude bestelling.
                'gateway' => null,
                'paid_at' => $this->orderDate($tecOrderId, $attendees, $woo),
                'tickets_sent_at' => $this->orderDate($tecOrderId, $attendees, $woo),
                'mail_status' => 'sent',
                'source' => 'import',
                'external_ref' => 'tec:' . $tecOrderId,
                'admin_note' => sprintf(
                    /* translators: %d: old order number */
                    __('Imported from Event Tickets (order %d).', 'smooth-entree'),
                    $tecOrderId
                ),
            ]
        );

        $byTicketType = [];
        foreach ($attendees as $attendee) {
            $key = (int) $attendee['ticket_type_id'];
            $byTicketType[$key][] = $attendee;
        }

        foreach ($byTicketType as $ticketTypeId => $group) {
            $localType = $this->findTicketTypeByRef((string) $ticketTypeId);
            $qty = count($group);
            $unit = $qty > 0 ? (int) round($totalCents / max(1, count($attendees))) : 0;

            $lineId = $this->orders->insertLine(
                [
                    'order_id' => $orderId,
                    'type' => 'ticket',
                    'ticket_type_id' => null !== $localType ? (int) $localType['id'] : null,
                    'description' => null !== $localType
                        ? (string) $localType['name']
                        : __('Ticket', 'smooth-entree'),
                    'qty' => $qty,
                    'unit_price_cents' => $unit,
                    'vat_rate' => $vatRate,
                    'vat_cents' => Money::vatFromGross($unit * $qty, $vatRate),
                    'total_cents' => $unit * $qty,
                ]
            );

            foreach ($group as $attendee) {
                $this->tickets->insert(
                    [
                        'order_id' => $orderId,
                        'order_line_id' => $lineId,
                        'event_id' => $eventId,
                        'ticket_type_id' => null !== $localType ? (int) $localType['id'] : 0,
                        'code' => Codes::generateUnique(),
                        // Kaartjes van een evenement dat al geweest is krijgen
                        // meteen de status "gescand" als dat destijds zo was;
                        // anders blijven ze geldig, zodat een oude gast met een
                        // uitgestelde avond nog naar binnen kan.
                        'status' => ! empty($attendee['checked_in'])
                            ? TicketStatus::USED
                            : TicketStatus::VALID,
                        'attendee_name' => $attendee['name'] ?: null,
                        'checked_in_at' => ! empty($attendee['checked_in'])
                            ? $this->orderDate($tecOrderId, $attendees, $woo)
                            : null,
                    ]
                );
            }
        }

        $report->count('orders_imported');
    }

    /**
     * Bezoekers gegroepeerd op bestelling. In een keer ophalen, want per
     * bestelling een query levert bij duizend bestellingen duizend queries op.
     *
     * @return array<int, array<int, array{event_id:int, ticket_type_id:int, name:string, checked_in:bool}>>
     */
    private function groupAttendeesByOrder(): array
    {
        $grouped = [];

        foreach (['tec_tc_attendee', 'tribe_tpp_attendees', 'tribe_rsvp_attendees', 'tribe_wooticket'] as $type) {
            foreach ($this->fetchPosts($type, 100000, 0) as $post) {
                $postId = (int) $post['ID'];
                $orderId = $this->meta->firstInt($postId, self::KEYS['attendee_order'], 'attendee_order');

                if ($orderId <= 0) {
                    continue;
                }

                $grouped[$orderId][] = [
                    'event_id' => $this->meta->firstInt($postId, self::KEYS['attendee_event'], 'attendee_event'),
                    'ticket_type_id' => $this->meta->firstInt($postId, self::KEYS['attendee_ticket'], 'attendee_ticket'),
                    'name' => (string) ($this->meta->first($postId, self::KEYS['attendee_name'], 'attendee_name') ?? ''),
                    'email' => (string) ($this->meta->first($postId, self::KEYS['attendee_email'], 'attendee_email') ?? ''),
                    'checked_in' => $this->meta->truthy($postId, self::KEYS['attendee_checkin'], 'attendee_checkin'),
                    'date' => (string) $post['post_date'],
                ];
            }
        }

        return $grouped;
    }

    /**
     * Kaartjes die als WooCommerce-product zijn opgeslagen.
     *
     * Niet alle producten: alleen die met een verwijzing naar een evenement.
     * Een cafe dat ook koffiebonen verkoopt hoort daar geen kaartsoorten van
     * te krijgen.
     *
     * @return array<int, array<string, mixed>>
     */
    private function fetchTicketProducts(int $limit): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT p.ID, p.post_title, p.post_excerpt, p.post_date, p.post_status
                   FROM {$wpdb->posts} p
                   INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID
                  WHERE p.post_type = 'product'
                    AND p.post_status NOT IN ('auto-draft','trash')
                    AND m.meta_key = '_tribe_wooticket_for_event'
                    AND m.meta_value <> ''
                  GROUP BY p.ID
                  ORDER BY p.ID ASC
                  LIMIT %d",
                $limit
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /** @return array<int, array<string, mixed>> */
    private function fetchPosts(string $postType, int $limit, int $offset): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT ID, post_title, post_excerpt, post_date, post_status
                   FROM {$wpdb->posts}
                  WHERE post_type = %s
                    AND post_status NOT IN ('auto-draft','trash')
                  ORDER BY ID ASC
                  LIMIT %d OFFSET %d",
                $postType,
                $limit,
                $offset
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /** @return array<string, mixed>|null */
    private function findTicketTypeByRef(string $externalId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE external_ref = %s',
                \SmoothEntree\Support\Db::table('ticket_types'),
                'tec:' . $externalId
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    private function isCompletedStatus(string $status): bool
    {
        // Tickets Commerce gebruikt onder meer tec-tc-completed; PayPal
        // Tickets gebruikte "completed". Alles wat daarop lijkt telt mee.
        return str_contains($status, 'complete')
            || str_contains($status, 'paid')
            || 'wc-completed' === $status;
    }

    /** @param array<int, array<string, mixed>> $attendees */
    private function purchaserName(int $orderId, array $attendees = []): string
    {
        $direct = $this->meta->first($orderId, self::KEYS['order_name'], 'order_name');
        if (null !== $direct) {
            return $direct;
        }

        // WooCommerce bewaart voor- en achternaam apart.
        $first = (string) ($this->meta->first($orderId, self::KEYS['billing_first'], 'billing_first') ?? '');
        $last = (string) ($this->meta->first($orderId, self::KEYS['billing_last'], 'billing_last') ?? '');
        $billing = trim($first . ' ' . $last);

        if ('' !== $billing) {
            return $billing;
        }

        $purchaser = $this->meta->firstArray($orderId, self::KEYS['order_purchaser'], 'order_purchaser');
        $fromPurchaser = (string) ($purchaser['name'] ?? $purchaser['first_name'] ?? '');

        if ('' !== $fromPurchaser) {
            return $fromPurchaser;
        }

        // En anders de naam op het eerste kaartje. Bij Event Tickets Plus staat
        // die er altijd, ook als de bestelling zelf niet meer te vinden is.
        $fromTicket = (string) ($attendees[0]['name'] ?? '');

        return '' !== $fromTicket ? $fromTicket : __('Unknown', 'smooth-entree');
    }

    /**
     * @param array<int, array<string, mixed>> $attendees
     * @param array<string, string> $woo
     */
    private function purchaserEmail(int $orderId, array $attendees = [], array $woo = []): string
    {
        $direct = $this->meta->first($orderId, self::KEYS['order_email'], 'order_email');
        if (null !== $direct && is_email($direct)) {
            return $direct;
        }

        $fromWoo = (string) ($woo['email'] ?? '');
        if (is_email($fromWoo)) {
            return $fromWoo;
        }

        $purchaser = $this->meta->firstArray($orderId, self::KEYS['order_purchaser'], 'order_purchaser');
        $email = (string) ($purchaser['email'] ?? '');

        if (is_email($email)) {
            return $email;
        }

        $fromTicket = (string) ($attendees[0]['email'] ?? '');

        return is_email($fromTicket) ? $fromTicket : 'onbekend@import.invalid';
    }

    /**
     * @param array<int, array<string, mixed>> $attendees
     * @param array<string, string> $woo
     */
    private function orderDate(int $orderId, array $attendees = [], array $woo = []): string
    {
        $post = get_post($orderId);

        if ($post instanceof \WP_Post) {
            return get_gmt_from_date($post->post_date, 'Y-m-d H:i:s');
        }

        if ('' !== (string) ($woo['date'] ?? '')) {
            return (string) $woo['date'];
        }

        // Geen bestelling meer te vinden: dan is het kaartje zelf het bewijs
        // dat er die dag iets verkocht is. Beter die datum dan vandaag.
        $fromTicket = (string) ($attendees[0]['date'] ?? '');

        return '' !== $fromTicket ? get_gmt_from_date($fromTicket, 'Y-m-d H:i:s') : Clock::sql();
    }

    /**
     * Wat de kaartjes van deze bestelling kostten volgens de overgenomen
     * kaartsoorten.
     *
     * @param array<int, array<string, mixed>> $attendees
     */
    private function priceFromTickets(array $attendees): int
    {
        $total = 0;

        foreach ($attendees as $attendee) {
            $type = $this->findTicketTypeByRef((string) (int) ($attendee['ticket_type_id'] ?? 0));

            if (null !== $type) {
                $total += (int) $type['price_cents'];
            }
        }

        return $total;
    }

    /**
     * De bestelling zoals WooCommerce hem sinds versie 8 bewaart: in een eigen
     * tabel, niet meer bij de posts.
     *
     * @return array<string, string>|null
     */
    private function wooOrder(int $orderId): ?array
    {
        global $wpdb;

        $table = $wpdb->prefix . 'wc_orders';

        if (! $this->tableExists($table)) {
            return null;
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT status, total_amount, billing_email, date_created_gmt FROM {$table} WHERE id = %d",
                $orderId
            ),
            ARRAY_A
        );

        if (! is_array($row)) {
            return null;
        }

        return [
            'status' => (string) $row['status'],
            'total' => (string) $row['total_amount'],
            'email' => (string) $row['billing_email'],
            'date' => (string) $row['date_created_gmt'],
        ];
    }

    private function tableExists(string $table): bool
    {
        global $wpdb;

        if (! isset($this->tables[$table])) {
            // esc_like, want een underscore is in LIKE een jokerteken en
            // tabelnamen zitten er vol mee.
            $this->tables[$table] = $table === $wpdb->get_var(
                $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))
            );
        }

        return $this->tables[$table];
    }

    private function toUtc(?string $local): ?string
    {
        if (null === $local || '' === $local) {
            return null;
        }

        $moment = Clock::localToUtc($local);

        return null === $moment ? null : Clock::sql($moment);
    }

    private function utcToLocalString(?string $utc): ?string
    {
        if (null === $utc || '' === $utc) {
            return null;
        }

        $local = Clock::utcToLocal($utc);

        return null === $local ? null : $local->format('Y-m-d H:i');
    }

    /**
     * Zet in het rapport welke metasleutels daadwerkelijk gebruikt zijn. Dat
     * maakt zichtbaar waarop de import gebaseerd is, en verklaart waarom er op
     * de ene site meer binnenkomt dan op de andere.
     */
    private function addResolvedKeysNote(ImportReport $report): void
    {
        $resolved = $this->meta->resolvedKeys();

        if (! $resolved) {
            return;
        }

        $parts = [];
        foreach ($resolved as $label => $key) {
            $parts[] = $label . ' = ' . $key;
        }

        $report->warn(__('Meta fields used: ', 'smooth-entree') . implode(', ', $parts));
    }
}
