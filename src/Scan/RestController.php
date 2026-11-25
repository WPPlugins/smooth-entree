<?php

declare(strict_types=1);

namespace SmoothEntree\Scan;

use SmoothEntree\Cache\NoCache;
use SmoothEntree\Events\EventQuery;
use SmoothEntree\Orders\TicketRepository;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Hmac;
use WP_REST_Request;
use WP_REST_Response;

/**
 * De API voor de deurscanner.
 *
 * Vier endpoints, en dat is genoeg:
 *
 *   GET  /events    welke avonden kan dit apparaat vanavond scannen
 *   GET  /manifest  alle kaartjes van een avond, of alleen de wijzigingen
 *   POST /scans     een stapel scans afleveren
 *   GET  /search    zoeken op naam voor de gast die zijn mail kwijt is
 *
 * Het manifest bevat het sitegeheim. Daarmee kan het apparaat offline
 * vaststellen of een QR uit deze zaal komt. Dat is de reden dat de scanner
 * ook zonder wifi bruikbaar blijft, en niet alleen "de laatste lijst toont".
 */
final class RestController
{
    public const NAMESPACE = 'smoothentree/scan/v1';

    /**
     * De versie van de afspraak met de scanners (docs/18-scanner-api.md).
     * Staat in elk antwoord, als kop en als veld, zodat een app op een
     * telefoon die niet meteen bijwerkt kan zien wat deze site kan. Ophogen
     * bij elke uitbreiding; 1 was alles tot en met 0.4.3 (zonder kop).
     */
    public const API_VERSION = 2;

    /** Wat deze site kan, voor de app die functies aan of uit moet zetten. */
    public const FEATURES = ['search', 'undo', 'sell', 'door_payments', 'manifest_paging'];

    /** Zoveel kaartjes per bladzijde van het manifest. */
    private const MANIFEST_PAGE = 5000;

    public function __construct(
        private readonly Devices $devices = new Devices(),
        private readonly ScanService $scans = new ScanService(),
        private readonly TicketRepository $tickets = new TicketRepository(),
    ) {
    }

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
        add_filter('rest_post_dispatch', [$this, 'stampVersion'], 10, 3);
    }

    /**
     * De API-versie als kop op elk antwoord onder onze namespace, ook op een
     * fout die WordPress zelf geeft (401 bij een ingetrokken token, 404 bij
     * een onbekende route). Juist dan moet een app kunnen zien met welke
     * versie hij praat.
     *
     * @param mixed $response
     * @return mixed
     */
    public function stampVersion($response, $server, $request)
    {
        if (! $response instanceof \WP_HTTP_Response || ! $request instanceof WP_REST_Request) {
            return $response;
        }

        if (! str_starts_with(ltrim((string) $request->get_route(), '/'), self::NAMESPACE)) {
            return $response;
        }

        $response->header('X-Smoothentree-Api', (string) self::API_VERSION);

        // Ook in het antwoord zelf, voor wie de koppen niet kan lezen. Alleen
        // bij een object; een lijst laten we zoals hij is.
        // Geen array_is_list(): Plugin Check rekent die tot WordPress 6.5.
        $data = $response->get_data();
        $isObject = is_array($data) && [] !== $data && array_keys($data) !== range(0, count($data) - 1);
        if ($isObject && ! isset($data['api_version'])) {
            $data['api_version'] = self::API_VERSION;
            $response->set_data($data);
        }

        return $response;
    }

    public function registerRoutes(): void
    {
        $auth = [$this, 'authorize'];

        register_rest_route(
            self::NAMESPACE,
            '/events',
            ['methods' => 'GET', 'callback' => [$this, 'events'], 'permission_callback' => $auth]
        );

        register_rest_route(
            self::NAMESPACE,
            '/manifest',
            [
                'methods' => 'GET',
                'callback' => [$this, 'manifest'],
                'permission_callback' => $auth,
                'args' => [
                    'event_id' => ['required' => true, 'type' => 'integer'],
                    'updated_since' => ['required' => false, 'type' => 'string'],
                    'after_id' => ['required' => false, 'type' => 'integer'],
                ],
            ]
        );

        register_rest_route(
            self::NAMESPACE,
            '/scans',
            ['methods' => 'POST', 'callback' => [$this, 'submitScans'], 'permission_callback' => $auth]
        );

        register_rest_route(
            self::NAMESPACE,
            '/search',
            ['methods' => 'GET', 'callback' => [$this, 'search'], 'permission_callback' => $auth]
        );

        register_rest_route(
            self::NAMESPACE,
            '/sell',
            ['methods' => 'POST', 'callback' => [$this, 'sell'], 'permission_callback' => $auth]
        );

        register_rest_route(
            self::NAMESPACE,
            '/undo',
            ['methods' => 'POST', 'callback' => [$this, 'undo'], 'permission_callback' => $auth]
        );

        register_rest_route(
            self::NAMESPACE,
            '/door-payments',
            ['methods' => 'GET', 'callback' => [$this, 'doorPayments'], 'permission_callback' => $auth]
        );

        register_rest_route(
            self::NAMESPACE,
            '/door-payments/pay',
            ['methods' => 'POST', 'callback' => [$this, 'payAtDoor'], 'permission_callback' => $auth]
        );
    }

    /**
     * Wie er vanavond aan de deur nog moet betalen: gasten die online niet
     * konden betalen door een storing (Payments\PayLater). Alleen online,
     * net als verkopen.
     */
    public function doorPayments(WP_REST_Request $request): WP_REST_Response
    {
        NoCache::disable();

        $device = (array) $request->get_param('_smoothentree_device');
        $eventId = (int) $request->get_param('event_id');

        if (! $this->devices->mayScan($device, $eventId)) {
            return $this->respond(['error' => 'forbidden'], 403);
        }

        $orders = new \SmoothEntree\Orders\OrderRepository();
        $list = [];

        foreach ($orders->payAtDoor($eventId) as $order) {
            $list[] = [
                'order_id' => (int) $order['id'],
                'name' => (string) $order['buyer_name'],
                'number' => (string) $order['number'],
                'tickets' => (int) array_sum($orders->quantities((int) $order['id'])),
                'total' => \SmoothEntree\Support\Money::format((int) $order['total_cents'], (string) $order['currency']),
            ];
        }

        return $this->respond(['orders' => $list]);
    }

    /** Het bedrag is aan de deur betaald: op betaald zetten en meteen binnenlaten. */
    public function payAtDoor(WP_REST_Request $request): WP_REST_Response
    {
        NoCache::disable();

        $device = (array) $request->get_param('_smoothentree_device');
        $orderId = (int) $request->get_param('order_id');
        $method = 'card' === $request->get_param('method') ? 'card' : 'cash';
        $orders = new \SmoothEntree\Orders\OrderRepository();
        $order = $orders->find($orderId);

        if (null === $order || ! $this->devices->mayScan($device, (int) $order['event_id'])) {
            return $this->respond(['error' => 'forbidden'], 403);
        }

        $eventId = (int) $order['event_id'];

        if (\SmoothEntree\Orders\OrderStatus::PENDING !== $order['status'] || empty($order['pay_at_door'])) {
            return $this->respond(['error' => 'not_payable', 'message' => __('This order cannot be paid at the door (any more).', 'smooth-entree')], 409);
        }

        $orders->update(
            $orderId,
            [
                'admin_note' => 'cash' === $method
                    ? __('Paid at the door, cash, after a payment service fault', 'smooth-entree')
                    : __('Paid at the door, card, after a payment service fault', 'smooth-entree'),
            ]
        );

        (new \SmoothEntree\Orders\OrderService())->markPaid($orderId, 'manual');

        $fresh = $orders->find($orderId);

        if (null === $fresh || \SmoothEntree\Orders\OrderStatus::PAID !== $fresh['status']) {
            return $this->respond(['error' => 'payment_failed', 'message' => __('The sale could not be recorded.', 'smooth-entree')], 500);
        }

        $admitted = 0;

        foreach ($this->tickets->forOrder($orderId) as $ticket) {
            $outcome = $this->scans->processOne(
                [
                    'client_scan_id' => \SmoothEntree\Support\Uuid::v4(),
                    'code' => (string) $ticket['code'],
                    'scanned_at' => Clock::sql(),
                    'offline' => false,
                ],
                $device,
                $eventId
            );

            if ('ok' === ($outcome['result'] ?? '')) {
                $admitted++;
            }
        }

        return $this->respond(
            [
                'ok' => true,
                'admitted' => $admitted,
                'counts' => $this->tickets->counts($eventId),
                'total' => \SmoothEntree\Support\Money::format((int) $order['total_cents'], (string) $order['currency']),
            ]
        );
    }

    /** Het apparaat-token in de Authorization-header, of als parameter. */
    public function authorize(WP_REST_Request $request): bool
    {
        $token = $this->tokenFrom($request);
        $device = $this->devices->authenticate($token);

        if (null === $device) {
            return false;
        }

        $request->set_param('_smoothentree_device', $device);

        return true;
    }

    public function events(WP_REST_Request $request): WP_REST_Response
    {
        NoCache::disable();

        $device = (array) $request->get_param('_smoothentree_device');
        $events = [];

        foreach (EventQuery::scannable() as $event) {
            $eventId = (int) $event['post_id'];

            if (! $this->devices->mayScan($device, $eventId)) {
                continue;
            }

            $counts = $this->tickets->counts($eventId);
            $start = Clock::utcToLocal((string) $event['start_utc']);

            $events[] = [
                'id' => $eventId,
                'title' => self::title($eventId),
                'start' => null !== $start ? $start->format('c') : null,
                'start_label' => null !== $start ? wp_date('l j F, H:i', $start->getTimestamp()) : '',
                'total' => $counts['total'],
                'checked_in' => $counts['checked_in'],
            ];
        }

        return $this->respond(['events' => $events, 'features' => self::FEATURES, 'server_time' => Clock::sql()]);
    }

    public function manifest(WP_REST_Request $request): WP_REST_Response
    {
        NoCache::disable();

        $device = (array) $request->get_param('_smoothentree_device');
        $eventId = (int) $request->get_param('event_id');

        if (! $this->devices->mayScan($device, $eventId)) {
            return $this->respond(['error' => 'forbidden'], 403);
        }

        $since = (string) ($request->get_param('updated_since') ?? '');
        $afterId = max(0, (int) ($request->get_param('after_id') ?? 0));
        $rows = $this->tickets->manifest($eventId, '' !== $since ? $since : null, self::MANIFEST_PAGE, $afterId);

        /*
         * Een volle bladzijde: er is waarschijnlijk meer. Dan begint het
         * volgende stuk precies na de laatste rij, en niet een minuut voor nu,
         * want dan zouden de kaartjes na de eerste bladzijde nooit komen.
         */
        $more = count($rows) >= self::MANIFEST_PAGE;
        $last = $more ? $rows[count($rows) - 1] : null;

        $tickets = array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'code' => (string) $row['code'],
                'status' => (string) $row['status'],
                // Voor welke avond dit kaartje is. Het toestel bewaart de
                // lijsten van meerdere avonden naast elkaar, en moet aan de
                // deur kunnen zeggen "dit is voor volgende week" in plaats van
                // iemand binnenlaten met het kaartje van vorige zondag.
                'event_id' => (int) $row['event_id'],
                'ticket_type_id' => (int) $row['ticket_type_id'],
                // Alleen een naam, geen e-mailadres. Een telefoon die
                // achterblijft op de bar is dan geen adressenbestand.
                'name' => (string) ($row['attendee_name'] ?: $row['buyer_name']),
                // De stoel, zodat de deur de gast meteen de weg kan wijzen.
                'seat' => \SmoothEntree\Tickets\Seats::label($row),
                'order_number' => (string) $row['order_number'],
                'checked_in_at' => $row['checked_in_at'],
                'updated_at' => (string) $row['updated_at'],
            ],
            $rows
        );

        $counts = $this->tickets->counts($eventId);

        return $this->respond(
            [
                'event' => [
                    'id' => $eventId,
                    'title' => self::title($eventId),
                    'total' => $counts['total'],
                    'checked_in' => $counts['checked_in'],
                ],
                // Het geheim waarmee het apparaat offline handtekeningen kan
                // controleren. Alleen bereikbaar met een geldig apparaat-token.
                'secret' => Hmac::secret(),
                // Wat je vanavond aan de deur kunt verkopen. Klein lijstje, en
                // het reist mee met het manifest zodat de scanner er geen
                // apart verzoek voor hoeft te doen.
                'types' => $this->sellableTypes($eventId),
                /*
                 * Hoeveel andere deurtelefoons er vanavond bij dit evenement
                 * scannen. Valt de verbinding weg, dan waarschuwt de scanner
                 * dat die zijn scans nu niet zien; met maar een telefoon aan
                 * de deur is die waarschuwing alleen verwarrend.
                 */
                'other_devices' => $this->devices->othersActive((int) $device['id'], $eventId),
                'tickets' => $tickets,
                'server_time' => Clock::sql(),
                /*
                 * Waar de volgende synchronisatie moet beginnen, met een marge
                 * van een minuut terug.
                 *
                 * Zonder die marge kan een kaartje tussen wal en schip vallen:
                 * wordt het gewijzigd terwijl deze query loopt, dan valt het
                 * net buiten de resultaten en net binnen de tijd die het
                 * apparaat daarna als startpunt onthoudt. Het gaat om een
                 * handvol rijen die opnieuw meekomen; dat is goedkoper dan een
                 * gast die aan de deur niet in de lijst staat.
                 */
                'next_since' => null !== $last ? (string) $last['updated_at'] : Clock::sql(Clock::now()->modify('-60 seconds')),
                // Bij gelijke updated_at verder na deze id (zie TicketRepository::manifest()).
                'next_after_id' => null !== $last ? (int) $last['id'] : 0,
                // Vraag meteen het volgende stuk, met updated_since en after_id.
                'more' => $more,
                'full' => '' === $since,
            ]
        );
    }

    /**
     * De titel van een avond als platte tekst. get_the_title() zet tekens om
     * in HTML-entiteiten ("Rock &#038; Roll"); een app of een textContent
     * toont die letterlijk.
     */
    private static function title(int $eventId): string
    {
        return html_entity_decode(wp_strip_all_tags((string) get_the_title($eventId)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * @return array<int, array{id:int, name:string, price:string, price_cents:int}>
     */
    private function sellableTypes(int $eventId): array
    {
        $types = [];

        foreach ((new \SmoothEntree\Tickets\TicketTypeRepository())->forEvent($eventId) as $type) {
            $types[] = [
                'id' => (int) $type['id'],
                'name' => (string) $type['name'],
                'price' => \SmoothEntree\Support\Money::format(
                    (int) $type['price_cents'],
                    (string) ($type['currency'] ?: 'EUR')
                ),
                'price_cents' => (int) $type['price_cents'],
            ];
        }

        return $types;
    }

    /**
     * Aan de deur verkopen vanaf de telefoon van de bardienst.
     *
     * Waarom hier en niet alleen in het beheerscherm: degene met de telefoon
     * staat bij de deur, en de laptop staat achter de bar. Een gast die zonder
     * kaartje binnenloopt moet in drie tikken geholpen zijn.
     *
     * Alleen online, en dat is met opzet: geld aannemen dat pas later ergens
     * terechtkomt is een andere belofte dan een scan die later meekomt.
     */
    public function sell(WP_REST_Request $request): WP_REST_Response
    {
        NoCache::disable();

        $device = (array) $request->get_param('_smoothentree_device');
        $eventId = (int) $request->get_param('event_id');

        if (! $this->devices->mayScan($device, $eventId)) {
            return $this->respond(['error' => 'forbidden'], 403);
        }

        $typeId = (int) $request->get_param('ticket_type_id');
        $qty = max(1, min(20, (int) $request->get_param('qty')));
        $method = 'card' === $request->get_param('method') ? 'card' : 'cash';

        $type = (new \SmoothEntree\Tickets\TicketTypeRepository())->find($typeId);

        if (null === $type || (int) $type['event_id'] !== $eventId) {
            return $this->respond(['error' => 'unknown_type'], 400);
        }

        $result = (new \SmoothEntree\Orders\Checkout())->create(
            [
                'event_id' => $eventId,
                'items' => [['ticket_type_id' => $typeId, 'qty' => $qty]],
                'buyer' => ['name' => __('At the door', 'smooth-entree'), 'email' => ''],
                'source' => 'admin',
            ]
        );

        if (! $result->ok) {
            return $this->respond(
                ['error' => $result->errorCode, 'message' => $result->message],
                $result->httpStatus()
            );
        }

        $orderId = $result->orderId;

        $payment = (new \SmoothEntree\Payments\PaymentSync())->start($orderId, 'manual', true);

        if (empty($payment['ok'])) {
            return $this->respond(
                [
                    'error' => 'payment_failed',
                    'message' => (string) ($payment['error'] ?: __('The sale could not be recorded.', 'smooth-entree')),
                ],
                500
            );
        }

        (new \SmoothEntree\Orders\OrderRepository())->update(
            $orderId,
            [
                'admin_note' => 'cash' === $method
                    ? __('At the door, cash', 'smooth-entree')
                    : __('At the door, card', 'smooth-entree'),
            ]
        );

        (new \SmoothEntree\Orders\OrderService())->transition($orderId, \SmoothEntree\Orders\OrderStatus::PAID);

        // Meteen binnenlaten: de gast staat voor de deur.
        $admitted = 0;

        foreach ($this->tickets->forOrder($orderId) as $ticket) {
            $outcome = $this->scans->processOne(
                [
                    'client_scan_id' => \SmoothEntree\Support\Uuid::v4(),
                    'code' => (string) $ticket['code'],
                    'scanned_at' => Clock::sql(),
                    'offline' => false,
                ],
                $device,
                $eventId
            );

            if ('ok' === ($outcome['result'] ?? '')) {
                $admitted++;
            }
        }

        return $this->respond(
            [
                'ok' => true,
                'admitted' => $admitted,
                'counts' => $this->tickets->counts($eventId),
                'total' => \SmoothEntree\Support\Money::format(
                    $qty * (int) $type['price_cents'],
                    (string) ($type['currency'] ?: 'EUR')
                ),
            ]
        );
    }

    public function submitScans(WP_REST_Request $request): WP_REST_Response
    {
        NoCache::disable();

        $device = (array) $request->get_param('_smoothentree_device');
        $eventId = (int) $request->get_param('event_id');

        if (! $this->devices->mayScan($device, $eventId)) {
            return $this->respond(['error' => 'forbidden'], 403);
        }

        $raw = $request->get_param('scans');
        $scans = [];

        foreach (is_array($raw) ? $raw : [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $scans[] = [
                'client_scan_id' => sanitize_text_field((string) ($entry['client_scan_id'] ?? '')),
                'code' => sanitize_text_field((string) ($entry['code'] ?? '')),
                'scanned_at' => sanitize_text_field((string) ($entry['scanned_at'] ?? '')),
                'offline' => (bool) ($entry['offline'] ?? false),
                // Liet de telefoon de gast binnen? Een oudere scanner stuurt
                // dit niet mee; dan kan er ook geen conflict uit volgen.
                'admitted' => isset($entry['admitted']) ? (bool) $entry['admitted'] : null,
            ];
        }

        $results = $this->scans->processBatch($scans, $device, $eventId);
        $counts = $this->tickets->counts($eventId);

        return $this->respond(
            [
                'results' => $results,
                'counts' => $counts,
                'server_time' => Clock::sql(),
            ]
        );
    }

    public function search(WP_REST_Request $request): WP_REST_Response
    {
        NoCache::disable();

        $device = (array) $request->get_param('_smoothentree_device');
        $eventId = (int) $request->get_param('event_id');
        $term = sanitize_text_field((string) ($request->get_param('q') ?? ''));

        if (! $this->devices->mayScan($device, $eventId) || strlen($term) < 2) {
            return $this->respond(['results' => []]);
        }

        $rows = $this->tickets->searchForEvent($eventId, $term);

        $results = array_map(
            static fn (array $row): array => [
                'id' => (int) $row['id'],
                'code' => (string) $row['code'],
                'status' => (string) $row['status'],
                'name' => (string) ($row['attendee_name'] ?: $row['buyer_name']),
                'seat' => \SmoothEntree\Tickets\Seats::label($row),
                'order_number' => (string) $row['order_number'],
            ],
            $rows
        );

        return $this->respond(['results' => $results]);
    }

    public function undo(WP_REST_Request $request): WP_REST_Response
    {
        NoCache::disable();

        $device = (array) $request->get_param('_smoothentree_device');
        $ticketId = (int) $request->get_param('ticket_id');
        $ticket = $this->tickets->find($ticketId);

        // Een apparaat dat voor een bepaalde avond is aangemeld hoort geen
        // scans van een andere avond ongedaan te kunnen maken. Het token alleen
        // is hier niet genoeg.
        if (null === $ticket || ! $this->devices->mayScan($device, (int) $ticket['event_id'])) {
            return $this->respond(['ok' => false, 'error' => 'forbidden'], 403);
        }

        // Alleen een binnenkomst die dit toestel zelf deed. Bij een conflict
        // zou de telefoon die verloor anders de andere deur terugdraaien.
        return $this->respond(['ok' => $this->scans->undo($ticketId, (int) $device['id'])]);
    }

    private function tokenFrom(WP_REST_Request $request): string
    {
        $header = (string) $request->get_header('authorization');

        if (str_starts_with(strtolower($header), 'bearer ')) {
            return trim(substr($header, 7));
        }

        $param = $request->get_param('token');

        return is_string($param) ? trim($param) : '';
    }

    /** @param array<string, mixed> $data */
    private function respond(array $data, int $status = 200): WP_REST_Response
    {
        $response = new WP_REST_Response($data, $status);
        $response->header('Cache-Control', 'no-store, private');

        return $response;
    }
}
