<?php

declare(strict_types=1);

namespace SmoothEntree\Frontend\Rest;

use SmoothEntree\Cache\NoCache;
use SmoothEntree\Events\EventTable;
use SmoothEntree\Jobs\Scheduler;
use SmoothEntree\Orders\Checkout;
use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Orders\OrderService;
use SmoothEntree\Orders\OrderStatus;
use SmoothEntree\Orders\TicketRepository;
use SmoothEntree\Payments\PaymentRepository;
use SmoothEntree\Payments\PaymentSync;
use SmoothEntree\Payments\PayLater;
use SmoothEntree\Payments\PlatformFee;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Money;
use SmoothEntree\Support\Settings;
use SmoothEntree\Tickets\Codes;
use SmoothEntree\Tickets\Inventory;
use SmoothEntree\Tickets\SeatPlan;
use SmoothEntree\Tickets\Seats;
use SmoothEntree\Tickets\TicketTypeRepository;
use WP_REST_Request;
use WP_REST_Response;

/**
 * De publieke API van de winkel.
 *
 * Alle antwoorden hier zijn bezoekersafhankelijk en krijgen no-store mee. Dat
 * is niet overdreven voorzichtig: op de pilotsite zag op 3 september iedere
 * bezoeker de winkelwagen van een ander omdat een cachelaag de afrekenpagina
 * had opgeslagen. Sindsdien is de regel: geen persoonlijke gegevens in HTML
 * die gecachet kan worden, alles wat persoonlijk is via deze routes.
 */
final class RestRoutes
{
    public const NAMESPACE = 'smoothentree/v1';

    public function __construct(
        private readonly Checkout $checkout = new Checkout(),
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly TicketRepository $tickets = new TicketRepository(),
        private readonly TicketTypeRepository $ticketTypes = new TicketTypeRepository(),
        private readonly PaymentSync $payments = new PaymentSync(),
    ) {
    }

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    public function registerRoutes(): void
    {
        register_rest_route(
            self::NAMESPACE,
            '/events/(?P<id>\d+)/availability',
            [
                'methods' => 'GET',
                'callback' => [$this, 'availability'],
                'permission_callback' => '__return_true',
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/checkout',
            [
                'methods' => 'POST',
                'callback' => [$this, 'createOrder'],
                'permission_callback' => '__return_true',
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/orders/(?P<uuid>[a-f0-9-]{36})/status',
            [
                'methods' => 'GET',
                'callback' => [$this, 'orderStatus'],
                'permission_callback' => '__return_true',
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/orders/(?P<uuid>[a-f0-9-]{36})/retry',
            [
                'methods' => 'POST',
                'callback' => [$this, 'retryPayment'],
                'permission_callback' => '__return_true',
            ]
        );
    }

    /**
     * Wat is er nog te koop? Dit is het enige dat de evenementpagina dynamisch
     * ophaalt; prijzen en omschrijvingen staan gewoon in de HTML.
     */
    public function availability(WP_REST_Request $request): WP_REST_Response
    {
        $eventId = (int) $request->get_param('id');
        $event = EventTable::find($eventId);

        if (null === $event) {
            return $this->respond(['error' => 'unknown_event'], 404);
        }

        $types = [];

        foreach ($this->ticketTypes->forEvent($eventId, true) as $type) {
            $available = Inventory::available($eventId, (int) $type['id']);
            $onSale = TicketTypeRepository::isOnSale($type, $event);

            $types[] = [
                'id' => (int) $type['id'],
                'name' => (string) $type['name'],
                'price_cents' => (int) $type['price_cents'],
                'price' => Money::format((int) $type['price_cents'], (string) $type['currency']),
                'available' => $available,
                'unlimited' => -1 === $available,
                'on_sale' => $onSale,
                'sold_out' => 0 === $available,
                'min' => (int) $type['min_per_order'],
                'max' => $this->maxSelectable($type, $available),
                'fields' => TicketTypeRepository::fields($type),
                'platform_fee_cents' => PlatformFee::forGuest((int) $type['price_cents']),
            ];
        }

        return $this->respond(
            [
                'event' => [
                    'id' => $eventId,
                    'status' => (string) $event['status'],
                    'cancelled' => 'cancelled' === $event['status'],
                ],
                'ticket_types' => $types,
                'service_fee_cents' => Settings::int('service_fee_cents'),
                'service_fee_label' => Settings::serviceFeeLabel(),
                'reservation_minutes' => Settings::int('reservation_minutes'),
                'seating' => $this->seating($eventId),
            ]
        );
    }

    /**
     * De plattegrond voor de bestelwidget: de rijen, en welke stoelen bezet
     * zijn. Wie er zit staat er niet in, alleen dat de stoel niet vrij is.
     * Null als het evenement geen genummerde plaatsen heeft.
     *
     * @return array{rows: array<int, array<string, mixed>>, taken: array<int, string>}|null
     */
    private function seating(int $eventId): ?array
    {
        $plan = SeatPlan::forEvent($eventId);

        if (null === $plan) {
            return null;
        }

        return [
            'rows' => SeatPlan::forDisplay($plan),
            'taken' => array_keys(Seats::taken($eventId)),
        ];
    }

    public function createOrder(WP_REST_Request $request): WP_REST_Response
    {
        NoCache::disable();

        if (! $this->withinRateLimit()) {
            return $this->respond(
                ['error' => 'rate_limited', 'message' => __('Wait a moment and try again.', 'smooth-entree')],
                429
            );
        }

        // Simpele honeypot. Een echte bezoeker vult dit veld nooit in, want het
        // staat verstopt; een bot vult alles in wat hij tegenkomt.
        if ('' !== (string) $request->get_param('website')) {
            return $this->respond(['error' => 'spam'], 400);
        }

        $input = [
            'event_id' => (int) $request->get_param('event_id'),
            'items' => (array) $request->get_param('items'),
            'buyer' => (array) $request->get_param('buyer'),
            'locale' => (string) ($request->get_param('locale') ?? ''),
            'seats' => (array) ($request->get_param('seats') ?? []),
        ];

        /*
         * Een add-on mag hier iets aan toevoegen, bijvoorbeeld een
         * kortingscode uit een eigen veld in het formulier. Wat de checkout
         * zelf nodig heeft wordt daarna teruggezet, want de inhoud van het
         * mandje hoort onderweg niet te veranderen.
         */
        $extra = apply_filters('smoothentree_checkout_input', $input, $request);
        $input = is_array($extra) ? array_merge($extra, $input) : $input;

        $result = $this->checkout->create($input);

        if (! $result->ok) {
            return $this->respond(
                [
                    'error' => $result->errorCode,
                    'message' => $result->message,
                    'data' => $result->data,
                ],
                $result->httpStatus()
            );
        }

        // Alleen een gateway die de bezoeker ook echt mag kiezen. Dat de
        // interne gateways ("gratis", "aan de deur") elders al weggefilterd
        // worden is geen reden om ze hier door te laten: dit is de plek waar
        // een vreemde invoer binnenkomt, dus hier hoort de controle.
        $requested = sanitize_key((string) ($request->get_param('gateway') ?? ''));
        $selectable = array_keys(\SmoothEntree\Payments\GatewayRegistry::availableForCheckout());

        $payment = $this->payments->start(
            (int) $result->orderId,
            in_array($requested, $selectable, true) ? $requested : null
        );

        if (! $payment['ok']) {
            // Een storing bij de betaaldienst (of bij smoothentree.com): de
            // plek vasthouden en de gast later een betaallink mailen. Zie
            // Payments\PayLater.
            if (! empty($payment['unavailable']) && (new PayLater($this->orders))->defer((int) $result->orderId)) {
                $order = $this->orders->find((int) $result->orderId);

                return $this->respond(
                    [
                        'order' => $result->uuid,
                        'token' => (string) ($order['access_token'] ?? ''),
                        'deferred' => true,
                        'thankyou_url' => null !== $order ? PaymentSync::thankYouUrl($order) : '',
                        'status' => OrderStatus::PENDING,
                    ],
                    202
                );
            }

            // De reservering meteen teruggeven. Blijft de order hangen, dan
            // houdt een verkeerd ingestelde betaalprovider bij elke poging
            // twintig minuten lang kaartjes vast, en is een avond binnen een
            // paar minuten "uitverkocht" zonder dat er iets verkocht is.
            (new OrderService())->cancel(
                (int) $result->orderId,
                __('The payment could not be created.', 'smooth-entree')
            );

            return $this->respond(
                ['error' => 'payment_failed', 'message' => $payment['error'], 'order' => $result->uuid],
                502
            );
        }

        $order = $this->orders->find((int) $result->orderId);

        return $this->respond(
            [
                'order' => $result->uuid,
                'token' => (string) ($order['access_token'] ?? ''),
                'checkout_url' => $payment['checkout_url'],
                'status' => (string) ($order['status'] ?? OrderStatus::PENDING),
            ],
            201
        );
    }

    /**
     * De bedankt-pagina pollt hierop. Na tien seconden zonder resultaat vragen
     * we de status zelf op bij de provider: dan is de webhook kennelijk niet
     * aangekomen, en dat gebeurt vaker dan je zou willen (beveiligingsplugins,
     * firewalls, DNS).
     */
    public function orderStatus(WP_REST_Request $request): WP_REST_Response
    {
        NoCache::disable();

        $order = $this->orders->findByUuid((string) $request->get_param('uuid'));
        $token = (string) $request->get_param('t');

        if (null === $order || ! hash_equals((string) $order['access_token'], $token)) {
            return $this->respond(['error' => 'not_found'], 404);
        }

        $orderId = (int) $order['id'];

        if (OrderStatus::PENDING === $order['status'] && $this->shouldPull($order)) {
            $payment = (new PaymentRepository())->latestForOrder($orderId);

            if (null !== $payment && '' !== (string) $payment['gateway_payment_id']) {
                $this->payments->sync((string) $payment['gateway'], (string) $payment['gateway_payment_id']);
                $order = $this->orders->find($orderId) ?? $order;
            }
        }

        // De gast staat hier met een geopende browser, dus dit is een prima
        // moment om de mail alsnog te versturen als wp-cron stilstaat.
        if (OrderStatus::PAID === $order['status'] && null === $order['tickets_sent_at']) {
            Scheduler::runDueFor($orderId);
            $order = $this->orders->find($orderId) ?? $order;
        }

        return $this->respond($this->orderPayload($order));
    }

    public function retryPayment(WP_REST_Request $request): WP_REST_Response
    {
        NoCache::disable();

        $order = $this->orders->findByUuid((string) $request->get_param('uuid'));
        $token = (string) $request->get_param('t');

        if (null === $order || ! hash_equals((string) $order['access_token'], $token)) {
            return $this->respond(['error' => 'not_found'], 404);
        }

        if (OrderStatus::PENDING !== $order['status']) {
            return $this->respond(['error' => 'not_payable'], 409);
        }

        $payment = $this->payments->start((int) $order['id']);

        if (! $payment['ok']) {
            // Nog steeds een storing, en de plek staat al vast: dat zeggen, in
            // plaats van een kale foutmelding.
            if (! empty($payment['unavailable']) && PayLater::isDeferred($order)) {
                return $this->respond(
                    [
                        'error' => 'payment_unavailable',
                        'deferred' => true,
                        'message' => __('Paying is still not possible. Your place stays reserved, and you will get an email as soon as it works again.', 'smooth-entree'),
                    ],
                    503
                );
            }

            return $this->respond(['error' => 'payment_failed', 'message' => $payment['error']], 502);
        }

        return $this->respond(['checkout_url' => $payment['checkout_url']]);
    }

    /**
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    private function orderPayload(array $order): array
    {
        $status = (string) $order['status'];
        $payload = [
            'status' => $status,
            'number' => (string) $order['number'],
            // Zodat de bedankt-pagina bij een verlopen reservering een weg
            // terug kan bieden in plaats van een doodlopende melding.
            'event_url' => (string) get_permalink((int) $order['event_id']),
            'event_title' => (string) get_the_title((int) $order['event_id']),
            // Waar en wanneer. Zonder dit is de bedankt-pagina twee QR-codes
            // zonder avond erbij, en een schermafbeelding daarvan zegt de gast
            // een week later niets meer.
            'event_when' => $this->when((int) $order['event_id']),
            'ics_url' => \SmoothEntree\Events\IcsRoute::url((int) $order['event_id']),
            'venue' => (string) Settings::get('venue_name'),
            'total' => Money::format((int) $order['total_cents'], (string) $order['currency']),
            'mail_status' => (string) $order['mail_status'],
            'buyer_email' => $this->maskEmail((string) $order['buyer_email']),
            // Loopt de betaling nog? Zo niet, dan heeft wachten geen zin en
            // biedt de bedankt-pagina meteen aan het opnieuw te proberen in
            // plaats van anderhalve minuut te blijven pollen.
            'payment_open' => $this->paymentStillOpen((int) $order['id']),
            // Betalen lukte niet door een storing en de plek staat vast. De
            // bedankt-pagina zegt dan tot wanneer, en of het aan de deur kan.
            'deferred' => PayLater::isDeferred($order),
            'pay_at_door' => ! empty($order['pay_at_door']),
            'paylink_sent' => ! empty($order['paylink_sent_at']),
            'held_until' => PayLater::isDeferred($order) && null !== ($until = Clock::utcToLocal((string) $order['reserved_until']))
                ? wp_date('l j F, H:i', $until->getTimestamp())
                : '',
            'tickets' => [],
        ];

        if (! OrderStatus::grantsAccess($status)) {
            return $payload;
        }

        foreach ($this->tickets->forOrder((int) $order['id']) as $ticket) {
            if (! in_array((string) $ticket['status'], ['valid', 'used'], true)) {
                continue;
            }

            $payload['tickets'][] = [
                'code' => (string) $ticket['code'],
                'display_code' => Codes::forDisplay((string) $ticket['code']),
                'qr' => \SmoothEntree\Tickets\QrCode::dataUri((string) $ticket['code'], 10),
                'attendee' => (string) ($ticket['attendee_name'] ?? ''),
                'seat' => Seats::label($ticket),
                'used' => 'used' === $ticket['status'],
            ];
        }

        return $payload;
    }

    /**
     * De avond in woorden, in de taal van de bezoeker: "zondag 6 september
     * 2026 om 16:00, deur open om 15:30".
     */
    private function when(int $eventId): string
    {
        $event = EventTable::find($eventId);

        if (null === $event) {
            return '';
        }

        $start = Clock::utcToLocal((string) ($event['start_utc'] ?? ''));

        if (null === $start) {
            return '';
        }

        $label = sprintf(
            /* translators: 1: date, 2: time */
            __('%1$s at %2$s', 'smooth-entree'),
            wp_date('l j F Y', $start->getTimestamp()),
            wp_date('H:i', $start->getTimestamp())
        );

        $doors = null !== ($event['doors_utc'] ?? null)
            ? Clock::utcToLocal((string) $event['doors_utc'])
            : null;

        if (null === $doors) {
            return $label;
        }

        return $label . ', ' . sprintf(
            /* translators: %s: time the doors open */
            __('doors open at %s', 'smooth-entree'),
            wp_date('H:i', $doors->getTimestamp())
        );
    }

    private function paymentStillOpen(int $orderId): bool
    {
        $payment = (new PaymentRepository())->latestForOrder($orderId);

        if (null === $payment) {
            return true;
        }

        return \SmoothEntree\Payments\Contracts\PaymentState::isOpen((string) $payment['status']);
    }

    /** @param array<string, mixed> $order */
    private function shouldPull(array $order): bool
    {
        $created = strtotime((string) $order['created_at'] . ' UTC');

        return false !== $created && (time() - $created) > 10;
    }

    /** @param array<string, mixed> $type */
    private function maxSelectable(array $type, int $available): int
    {
        $max = (int) $type['max_per_order'];

        if (-1 === $available) {
            return $max;
        }

        return max(0, min($max, $available));
    }

    /**
     * Simpele snelheidsbegrenzer op basis van een gehasht IP. De hash is er
     * omdat een ruw IP-adres een persoonsgegeven is en hier niets te zoeken
     * heeft.
     */
    private function withinRateLimit(int $max = 20, int $window = 60): bool
    {
        /**
         * Het maximum is instelbaar, want een vast getal klopt hier nooit
         * helemaal. Een cafe waar de halve zaal op dezelfde wifi zit deelt
         * een IP-adres, net als bezoekers achter het netwerk van een
         * werkgever. Te streng afknijpen weigert dan echte klanten, en dat is
         * erger dan de handvol bots die dit tegenhoudt.
         *
         * Op nul zetten schakelt de begrenzer uit, wat handig is bij een
         * belastingtest.
         */
        $max = (int) apply_filters('smoothentree_checkout_rate_limit', $max, $window);

        if ($max <= 0) {
            return true;
        }

        // Het adres gaat door een hash en komt nergens op het scherm, maar
        // het is invoer van buiten en hoort dus schoongemaakt te worden.
        $ip = isset($_SERVER['REMOTE_ADDR'])
            ? sanitize_text_field((string) wp_unslash($_SERVER['REMOTE_ADDR']))
            : '';

        if ('' === $ip) {
            return true;
        }

        $key = 'smoothentree_rl_' . substr(hash('sha256', $ip . wp_salt()), 0, 24);
        $hits = (int) get_transient($key);

        if ($hits >= $max) {
            return false;
        }

        set_transient($key, $hits + 1, $window);

        return true;
    }

    private function maskEmail(string $email): string
    {
        $at = strpos($email, '@');

        if (false === $at || $at < 2) {
            return $email;
        }

        return substr($email, 0, 2) . str_repeat('*', max(1, $at - 2)) . substr($email, $at);
    }

    /** @param array<string, mixed> $data */
    private function respond(array $data, int $status = 200): WP_REST_Response
    {
        $response = new WP_REST_Response($data, $status);
        $response->header('Cache-Control', 'no-store, no-cache, must-revalidate, private');
        $response->header('X-SmoothEntree-Time', Clock::sql());

        return $response;
    }
}
