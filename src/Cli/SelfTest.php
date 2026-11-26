<?php

declare(strict_types=1);

namespace SmoothEntree\Cli;

use SmoothEntree\Events\EventTable;
use SmoothEntree\Events\PostType;
use SmoothEntree\Orders\Checkout;
use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Orders\OrderStatus;
use SmoothEntree\Orders\TicketRepository;
use SmoothEntree\Orders\TicketStatus;
use SmoothEntree\Payments\GatewayRegistry;
use SmoothEntree\Payments\PaymentSync;
use SmoothEntree\Refunds\RefundService;
use SmoothEntree\Scan\Devices;
use SmoothEntree\Scan\ScanService;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;
use SmoothEntree\Support\Hmac;
use SmoothEntree\Support\Settings;
use SmoothEntree\Support\Uuid;
use SmoothEntree\Tax\VatRates;
use SmoothEntree\Tickets\Codes;
use SmoothEntree\Tickets\Inventory;
use SmoothEntree\Tickets\QrCode;
use SmoothEntree\Tickets\TicketTypeRepository;

/**
 * Draait de hele keten een keer door op deze server en ruimt daarna zichzelf op.
 *
 * Waarom dit bestaat: unittests zeggen niets over de server waarop het
 * uiteindelijk draait. Of GD er is, of InnoDB rijvergrendeling doet, of de
 * webhook-URL van buitenaf bereikbaar is, of de mail vertrekt: dat weet je pas
 * op de machine zelf. Deze test beantwoordt dat in twintig seconden, en is dus
 * ook het eerste dat je draait als een cafe belt dat er iets niet klopt.
 *
 * Er wordt een verborgen testavond aangemaakt in het verleden, zodat hij niet
 * in de agenda opduikt, en aan het eind gaat alles weer weg.
 */
final class SelfTest
{
    /** @var array<int, array{level:string, label:string, detail:string}> */
    private array $results = [];

    private int $eventId = 0;

    /** @var array<int, int> */
    private array $orderIds = [];

    private int $deviceId = 0;

    /**
     * Waar de regels naartoe gaan. Op de opdrachtregel naar WP-CLI, in het
     * beheerscherm nergens: daar wordt de uitgebreide lijst achteraf getoond.
     *
     * @var callable(string):void|null
     */
    private $writer = null;

    /** @param callable(string):void $writer */
    public function writeTo(callable $writer): self
    {
        $this->writer = $writer;

        return $this;
    }

    /**
     * De uitkomsten, voor een aanroeper die ze zelf wil tonen.
     *
     * @return array<int, array{level:string, label:string, detail:string}>
     */
    public function results(): array
    {
        return $this->results;
    }

    /**
     * Draait de controles zonder iets naar het scherm te schrijven en zonder
     * af te sluiten. Dit is wat het beheerscherm gebruikt.
     */
    public function execute(bool $keep = false): array
    {
        $this->runChecks($keep);

        return $this->results;
    }

    /**
     * @param array<int, string> $args
     * @param array<string, string> $options
     */
    public function run(array $args, array $options): void
    {
        $this->writer ??= static fn (string $line): mixed => \WP_CLI::log($line);

        /* translators: %s: site address */
        $this->write(sprintf(__('Self-test of ticket sales on %s', 'smooth-entree'), home_url()));
        $this->write('');

        $this->runChecks(! empty($options['keep']));
        $this->report();
    }

    private function runChecks(bool $keep): void
    {

        try {
            $this->checkEnvironment();
            $this->setUpEvent();
            $this->checkInventoryRace();
            $this->checkCheckoutAndPayment();
            $this->checkTicketAndQr();
            $this->checkScan();
            $this->checkRefund();
            $this->checkWebhookReachable();
        } catch (\Throwable $e) {
            $this->fail(__('Unexpected error', 'smooth-entree'), $e->getMessage());
        } finally {
            if (! $keep) {
                $this->cleanUp();
            } else {
                $this->write('');
                /* translators: %d: ID of the test event */
                $this->write(sprintf(__('Test data kept: event %d', 'smooth-entree'), $this->eventId));
            }
        }
    }

    private function checkEnvironment(): void
    {
        $this->assert(
            \SmoothEntree\Install\Migrator::innodbAvailable(),
            'InnoDB',
            __('Needed for row locking; without it the same ticket can be sold twice.', 'smooth-entree')
        );

        $missing = [];
        foreach (['events', 'orders', 'order_lines', 'tickets', 'payments', 'refunds', 'gateway_events', 'scans', 'scan_devices', 'mail_log', 'ticket_types', 'seats', 'scan_doors', 'scan_door_devices', 'scan_main_log'] as $table) {
            if (! \SmoothEntree\Install\Migrator::hasTable(Db::table($table))) {
                $missing[] = $table;
            }
        }

        $this->assert(
            $missing === [],
            __('Tables', 'smooth-entree'),
            /* translators: %s: comma-separated list of missing database tables */
            $missing ? sprintf(__('missing: %s', 'smooth-entree'), implode(', ', $missing)) : __('all present', 'smooth-entree')
        );

        $this->assert(
            QrCode::hasPngSupport(),
            __('GD or Imagick', 'smooth-entree'),
            __('Without it the ticket email gets no QR code, only the code as text.', 'smooth-entree')
        );

        $this->assert(
            32 <= strlen(Hmac::secret()),
            __('Site secret', 'smooth-entree'),
            __('Lets the door scanner check a QR code offline.', 'smooth-entree')
        );

        // Geen provider is geen fout: gratis reserveren werkt dan gewoon. Het
        // is wel iets om te weten, dus een kanttekening.
        $gateways = GatewayRegistry::availableForCheckout();
        if ($gateways) {
            $this->assert(true, __('Payment provider', 'smooth-entree'), implode(', ', array_keys($gateways)));
        } else {
            $this->warn(
                __('Payment provider', 'smooth-entree'),
                __('none configured, only free reservations are possible', 'smooth-entree')
            );
        }
    }

    private function setUpEvent(): void
    {
        // Vooruit in de tijd, want de verkoop sluit bij aanvang, en als
        // concept, zodat een zelftest niet in de agenda van een cafe opduikt.
        $start = Clock::now()->setTimezone(Clock::siteTimezone())->modify('+2 hours');

        $this->eventId = (int) wp_insert_post(
            [
                'post_type' => PostType::POST_TYPE,
                'post_status' => 'draft',
                'post_title' => 'Self-test ' . gmdate('Y-m-d H:i'),
            ]
        );

        update_post_meta($this->eventId, '_smoothentree_start', $start->format('Y-m-d H:i'));
        update_post_meta($this->eventId, '_smoothentree_capacity', 1);
        update_post_meta($this->eventId, '_smoothentree_status', 'scheduled');

        (new EventTable())->syncFromPost($this->eventId);

        $this->typeId = (new TicketTypeRepository())->create(
            [
                'event_id' => $this->eventId,
                'name' => 'Self-test',
                'price_cents' => 600,
                'currency' => Settings::string('currency'),
                'vat_rate' => VatRates::cultureRate(Settings::string('venue_country')),
                'capacity' => 1,
            ]
        );
    }

    private int $typeId = 0;

    /**
     * Twee bestellingen op een kaartje. Er hoort er een te winnen, en de
     * tweede hoort een net antwoord te krijgen in plaats van een fout.
     */
    private function checkInventoryRace(): void
    {
        $checkout = new Checkout();

        $first = $checkout->create($this->cart('First guest', 'first@selftest.invalid'));
        $second = $checkout->create($this->cart('Second guest', 'second@selftest.invalid'));

        if ($first->ok) {
            $this->orderIds[] = (int) $first->orderId;
        }
        if ($second->ok) {
            $this->orderIds[] = (int) $second->orderId;
        }

        $this->assert(
            $first->ok && ! $second->ok,
            __('Last ticket', 'smooth-entree'),
            $first->ok && ! $second->ok
                /* translators: %s: the message the second buyer got */
                ? sprintf(__('one order succeeded, the second got "%s"', 'smooth-entree'), (string) $second->message)
                /* translators: %d: number of orders that got through */
                : sprintf(__('ERROR: %d orders got through for one ticket', 'smooth-entree'), (int) $first->ok + (int) $second->ok)
        );

        $this->assert(
            'sold_out' === $second->errorCode || 'not_enough_left' === $second->errorCode,
            __('Response when sold out', 'smooth-entree'),
            (string) $second->errorCode
        );
    }

    private function checkCheckoutAndPayment(): void
    {
        if (! $this->orderIds) {
            $this->fail(__('Payment', 'smooth-entree'), __('no order to test with', 'smooth-entree'));

            return;
        }

        $orderId = $this->orderIds[0];

        // Deurverkoop, want dat kan zonder een echte provider aan te roepen.
        $payment = (new PaymentSync())->start($orderId, 'manual', true);
        $this->assert($payment['ok'], __('Recording the payment', 'smooth-entree'), $payment['ok'] ? __('done', 'smooth-entree') : $payment['error']);

        $order = (new OrderRepository())->find($orderId);
        $this->assert(
            null !== $order && OrderStatus::PAID === $order['status'],
            __('Order marked as paid', 'smooth-entree'),
            (string) ($order['status'] ?? '?')
        );

        // Op een site met een Mollie-koppeling staat er ook een regel
        // servicekosten van Smooth Entree op de order, met eigen btw; die
        // hoort er dan bij.
        $expectedVat = \SmoothEntree\Support\Money::vatFromGross(600, VatRates::cultureRate(Settings::string('venue_country')));
        $platformVat = 0;

        foreach ((new OrderRepository())->lines($orderId) as $line) {
            if ('platform_fee' === (string) ($line['type'] ?? '')) {
                $platformVat += (int) $line['vat_cents'];
            }
        }

        $this->assert(
            null !== $order && (int) $order['vat_cents'] === $expectedVat + $platformVat,
            __('VAT calculated', 'smooth-entree'),
            $platformVat > 0
                /* translators: 1: VAT in cents, 2: VAT in cents on the service fee */
                ? sprintf(__('%1$d cents on 600 cents, of which %2$d cents on the service fee', 'smooth-entree'), (int) ($order['vat_cents'] ?? 0), $platformVat)
                /* translators: %d: VAT in cents */
                : sprintf(__('%d cents on 600 cents', 'smooth-entree'), (int) ($order['vat_cents'] ?? 0))
        );

        $this->assert(
            0 === Inventory::available($this->eventId, $this->typeId),
            __('Stock after the sale', 'smooth-entree'),
            /* translators: %d: number of tickets left */
            sprintf(__('%d left', 'smooth-entree'), Inventory::available($this->eventId, $this->typeId))
        );
    }

    private function checkTicketAndQr(): void
    {
        $tickets = (new TicketRepository())->forOrder($this->orderIds[0] ?? 0);

        $this->assert(
            1 === count($tickets) && TicketStatus::VALID === $tickets[0]['status'],
            __('Ticket created', 'smooth-entree'),
            /* translators: 1: number of tickets, 2: ticket status */
            sprintf(__('%1$d ticket(s), status %2$s', 'smooth-entree'), count($tickets), (string) ($tickets[0]['status'] ?? '?'))
        );

        if (! $tickets) {
            return;
        }

        $code = (string) $tickets[0]['code'];

        $this->assert(Codes::isWellFormed($code), __('Ticket code', 'smooth-entree'), $code);

        $payload = QrCode::payloadFor($code);
        [$parsed, $signature] = Hmac::split($payload);

        $this->assert(
            Hmac::verify($parsed, $signature),
            __('Signature', 'smooth-entree'),
            __('the door scanner can check this offline', 'smooth-entree')
        );

        $this->assert(
            ! Hmac::verify($parsed, 'AAAAAAAA'),
            __('Forgery rejected', 'smooth-entree'),
            __('a wrong signature is not accepted', 'smooth-entree')
        );

        $png = QrCode::png($code);
        $this->assert(
            null !== $png && str_starts_with((string) $png, "\x89PNG"),
            __('QR code as PNG', 'smooth-entree'),
            null === $png ? __('failed (no GD or Imagick?)', 'smooth-entree') : strlen($png) . ' bytes'
        );
    }

    private function checkScan(): void
    {
        $tickets = (new TicketRepository())->forOrder($this->orderIds[0] ?? 0);

        if (! $tickets) {
            return;
        }

        $devices = new Devices();
        $created = $devices->create('Self-test ' . gmdate('His'));
        $this->deviceId = $created['id'];

        $device = $devices->authenticate($created['token']);
        $this->assert(null !== $device, __('Registering a device', 'smooth-entree'), null !== $device ? __('token works', 'smooth-entree') : __('token not recognised', 'smooth-entree'));

        $this->assert(
            null === $devices->authenticate('onzin'),
            __('Wrong token rejected', 'smooth-entree'),
            __('a random token gives no access', 'smooth-entree')
        );

        if (null === $device) {
            return;
        }

        $scanner = new ScanService();
        $payload = QrCode::payloadFor((string) $tickets[0]['code']);

        $first = $scanner->processOne(
            ['client_scan_id' => Uuid::v4(), 'code' => $payload, 'scanned_at' => Clock::sql()],
            $device,
            $this->eventId
        );

        $this->assert(ScanService::OK === $first['result'], __('First scan', 'smooth-entree'), $first['result']);

        $second = $scanner->processOne(
            ['client_scan_id' => Uuid::v4(), 'code' => $payload, 'scanned_at' => Clock::sql()],
            $device,
            $this->eventId
        );

        $this->assert(
            ScanService::DUPLICATE === $second['result'],
            __('Second scan of the same guest', 'smooth-entree'),
            $second['result'] . ': ' . $second['message']
        );

        // Twee telefoons zonder verbinding: deze liet de gast ook binnen,
        // terwijl hij al binnen was. Dat moet als conflict terugkomen, bij de
        // gastenlijst staan, en een ander toestel mag de binnenkomst niet
        // terugdraaien. Een gewone weigering (de tweede scan hierboven, waar
        // de telefoon zelf al rood gaf) is geen conflict.
        $offline = $scanner->processOne(
            ['client_scan_id' => Uuid::v4(), 'code' => $payload, 'scanned_at' => Clock::sql(), 'offline' => true, 'admitted' => true],
            $device,
            $this->eventId
        );
        $listed = count($scanner->conflicts($this->eventId));
        $undoneByOther = $scanner->undo((int) $tickets[0]['id'], 0);

        $this->assert(
            true === $offline['conflict'] && false === $second['conflict'] && 1 === $listed && ! $undoneByOther,
            __('Let in on two phones without a connection', 'smooth-entree'),
            sprintf('%s, %d', $offline['result'], $listed)
        );

        $forged = $scanner->processOne(
            ['client_scan_id' => Uuid::v4(), 'code' => $tickets[0]['code'] . '.AAAAAAAA', 'scanned_at' => Clock::sql()],
            $device,
            $this->eventId
        );

        $this->assert(
            ScanService::UNSIGNED === $forged['result'],
            __('Forged QR code at the door', 'smooth-entree'),
            $forged['result']
        );
    }

    private function checkRefund(): void
    {
        if (! $this->orderIds) {
            return;
        }

        $orderId = $this->orderIds[0];
        $result = (new RefundService())->refund($orderId, [], 'Self-test', true);

        $this->assert($result['ok'], __('Refund', 'smooth-entree'), $result['message']);

        $order = (new OrderRepository())->find($orderId);
        $this->assert(
            null !== $order && OrderStatus::REFUNDED === $order['status'],
            __('Order after the refund', 'smooth-entree'),
            (string) ($order['status'] ?? '?')
        );

        $this->assert(
            1 === Inventory::available($this->eventId, $this->typeId),
            __('Ticket back on sale', 'smooth-entree'),
            /* translators: %d: number of tickets available */
            sprintf(__('%d available', 'smooth-entree'), Inventory::available($this->eventId, $this->typeId))
        );
    }

    /**
     * Kan de betaalprovider ons uberhaupt bereiken? Dit is de controle die het
     * vaakst iets oplevert: een beveiligingsplugin of een firewall die POST
     * van buitenaf blokkeert, en dan blijven bestellingen op "in afwachting"
     * staan zonder dat iemand snapt waarom.
     */
    private function checkWebhookReachable(): void
    {
        $url = \SmoothEntree\Payments\WebhookEndpoint::url('paynl');

        $response = wp_remote_post($url, ['timeout' => 10, 'body' => ['test' => '1']]);

        if (is_wp_error($response)) {
            $this->warn(
                __('Webhook reachable', 'smooth-entree'),
                /* translators: %s: error message */
                sprintf(__('this server cannot reach itself (%s). That says little about what the provider can reach from outside; test with a real transaction.', 'smooth-entree'), $response->get_error_message())
            );

            return;
        }

        $code = (int) wp_remote_retrieve_response_code($response);
        $body = trim((string) wp_remote_retrieve_body($response));

        // Het adres is dat van een provider die standaard uit staat. Dan zegt
        // ons eigen eindpunt "unknown gateway", en ook dat is een antwoord
        // van de plugin zelf: het verzoek is dus aangekomen.
        $answered = (200 === $code && str_starts_with($body, 'FALSE|'))
            || (404 === $code && 'unknown gateway' === $body);

        if ($answered) {
            $this->assert(true, __('Webhook reachable', 'smooth-entree'), __('responds the way the provider expects', 'smooth-entree'));

            return;
        }

        $this->warn(
            __('Webhook reachable', 'smooth-entree'),
            /* translators: 1: HTTP status code, 2: start of the response */
            sprintf(__('http %1$d, response "%2$s". A security plugin may be blocking POST requests from outside.', 'smooth-entree'), $code, substr($body, 0, 50))
        );
    }

    /** @return array<string, mixed> */
    private function cart(string $name, string $email): array
    {
        return [
            'event_id' => $this->eventId,
            'items' => [['ticket_type_id' => $this->typeId, 'qty' => 1]],
            'buyer' => ['name' => $name, 'email' => $email],
        ];
    }

    private function cleanUp(): void
    {
        global $wpdb;

        foreach ($this->orderIds as $orderId) {
            $wpdb->delete(Db::table('tickets'), ['order_id' => $orderId]);
            $wpdb->delete(Db::table('order_lines'), ['order_id' => $orderId]);
            $wpdb->delete(Db::table('refunds'), ['order_id' => $orderId]);
            $wpdb->delete(Db::table('payments'), ['order_id' => $orderId]);
            $wpdb->delete(Db::table('mail_log'), ['order_id' => $orderId]);
            $wpdb->delete(Db::table('orders'), ['id' => $orderId]);
        }

        if ($this->deviceId > 0) {
            $wpdb->delete(Db::table('scans'), ['device_id' => $this->deviceId]);
            $wpdb->delete(Db::table('scan_devices'), ['id' => $this->deviceId]);
        }

        if ($this->typeId > 0) {
            $wpdb->delete(Db::table('ticket_types'), ['id' => $this->typeId]);
        }

        if ($this->eventId > 0) {
            $wpdb->delete(Db::table('events'), ['post_id' => $this->eventId]);
            wp_delete_post($this->eventId, true);
        }
    }

    private function assert(bool $ok, string $label, string $detail = ''): void
    {
        $this->record($ok ? 'ok' : 'fail', $label, $detail);
    }

    private function fail(string $label, string $detail): void
    {
        $this->record('fail', $label, $detail);
    }

    /**
     * Iets dat aandacht verdient maar geen bewijs van een fout is. De
     * loopback-controle is daar het voorbeeld van: dat wij onszelf niet kunnen
     * bereiken zegt weinig over wat een betaalprovider van buitenaf kan.
     */
    private function warn(string $label, string $detail): void
    {
        $this->record('warn', $label, $detail);
    }

    private function record(string $level, string $label, string $detail): void
    {
        $this->results[] = ['level' => $level, 'label' => $label, 'detail' => $detail];

        $this->write(sprintf('  %-6s %-28s %s', $level, $label, $detail));
    }

    private function write(string $line): void
    {
        if (null !== $this->writer) {
            ($this->writer)($line);
        }
    }

    private function report(): void
    {
        $failed = array_filter($this->results, static fn (array $r): bool => 'fail' === $r['level']);
        $warned = array_filter($this->results, static fn (array $r): bool => 'warn' === $r['level']);

        $this->write('');

        if (! $failed) {
            \WP_CLI::success(
                sprintf(
                    'All %d checks passed%s.',
                    count($this->results),
                    $warned ? sprintf(', %d with a note', count($warned)) : ''
                )
            );

            return;
        }

        \WP_CLI::error(
            sprintf('%d of %d checks failed.', count($failed), count($this->results)),
            false
        );

        foreach ($failed as $result) {
            $this->write('  - ' . $result['label'] . ': ' . $result['detail']);
        }

        exit(1);
    }
}
