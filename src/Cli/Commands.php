<?php

declare(strict_types=1);

namespace SmoothEntree\Cli;

use SmoothEntree\Events\EventTable;
use SmoothEntree\Events\PostType;
use SmoothEntree\Import\SourceDetector;
use SmoothEntree\Import\TecImporter;
use SmoothEntree\Mail\Deliverability;
use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Payments\PaymentSync;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Settings;
use SmoothEntree\Tax\VatRates;
use SmoothEntree\Tickets\Inventory;
use SmoothEntree\Tickets\TicketTypeRepository;

/**
 * WP-CLI-opdrachten.
 *
 * Vooral handig bij het opzetten en bij problemen: een importproefrit draaien
 * zonder door schermen te klikken, of vanaf een server nakijken waarom een
 * betaling blijft hangen.
 *
 *   wp smoothentree status
 *   wp smoothentree seed --events=3
 *   wp smoothentree import events --dry-run
 *   wp smoothentree sync
 *   wp smoothentree mailcheck
 */
final class Commands
{
    public static function register(): void
    {
        if (! defined('WP_CLI') || ! WP_CLI) {
            return;
        }

        \WP_CLI::add_command('smoothentree', self::class);
    }

    /**
     * Laat zien of deze site klaar is om kaartjes te verkopen.
     *
     * ## EXAMPLES
     *
     *     wp smoothentree status
     */
    public function status(): void
    {
        $rows = [];

        foreach (\SmoothEntree\Payments\GatewayRegistry::all() as $id => $gateway) {
            $rows[] = [
                'component' => 'gateway: ' . $id,
                'state' => $gateway->isConfigured() ? 'configured' : 'not configured',
            ];
        }

        $rows[] = ['component' => 'mail transport', 'state' => Settings::string('mail_transport')];
        $rows[] = [
            'component' => 'sender',
            'state' => Settings::string('mail_from_email'),
        ];
        $rows[] = [
            'component' => 'events',
            'state' => (string) SourceDetector::countPosts([PostType::POST_TYPE]),
        ];

        $drift = Inventory::findDrift();
        $rows[] = [
            'component' => 'stock counters',
            'state' => $drift ? count($drift) . ' mismatches' : 'match',
        ];

        \WP_CLI\Utils\format_items('table', $rows, ['component', 'state']);
    }

    /**
     * Maakt voorbeeldavonden aan om mee te testen.
     *
     * ## OPTIONS
     *
     * [--events=<aantal>]
     * : Hoeveel avonden. Standaard 3.
     *
     * [--capacity=<aantal>]
     * : Capaciteit per avond. Laat weg voor onbeperkt.
     *
     * [--last-ticket]
     * : Maakt er een avond bij met precies een kaartje, om de stresstest op los te laten.
     *
     * ## EXAMPLES
     *
     *     wp smoothentree seed --events=3
     *     wp smoothentree seed --last-ticket
     *
     * @param array<int, string> $args
     * @param array<string, string> $options
     */
    public function seed(array $args, array $options): void
    {
        $count = (int) ($options['events'] ?? 3);
        $capacity = isset($options['capacity']) ? (int) $options['capacity'] : null;
        $country = Settings::string('venue_country');

        $acts = [
            'The Sunday Shuffle',
            'Willem en de Wandelgangen',
            'Pubquiz',
            'Open podium',
            'Trio Zuidlaren',
            'Blues op de zondagmiddag',
        ];

        $created = [];
        $eventTable = new EventTable();
        $repository = new TicketTypeRepository();

        for ($i = 0; $i < $count; $i++) {
            $start = Clock::now()
                ->setTimezone(Clock::siteTimezone())
                ->modify(sprintf('+%d days', 3 + $i * 7))
                ->setTime(16, 0);

            $postId = (int) wp_insert_post(
                [
                    'post_type' => PostType::POST_TYPE,
                    'post_status' => 'publish',
                    'post_title' => $acts[$i % count($acts)],
                    'post_content' => 'Zondagmiddag live muziek. Deur open om 15:30, aanvang 16:00.',
                ]
            );

            update_post_meta($postId, '_smoothentree_start', $start->format('Y-m-d H:i'));
            update_post_meta($postId, '_smoothentree_end', $start->modify('+3 hours')->format('Y-m-d H:i'));
            update_post_meta($postId, '_smoothentree_doors', $start->modify('-30 minutes')->format('Y-m-d H:i'));
            update_post_meta($postId, '_smoothentree_status', 'scheduled');

            if (null !== $capacity) {
                update_post_meta($postId, '_smoothentree_capacity', $capacity);
            }

            $eventTable->syncFromPost($postId);

            $typeId = $repository->create(
                [
                    'event_id' => $postId,
                    'name' => 'Voorverkoop',
                    'price_cents' => 600,
                    'currency' => Settings::string('currency'),
                    'vat_rate' => VatRates::cultureRate($country),
                    'capacity' => $capacity,
                ]
            );

            $created[] = ['event_id' => $postId, 'ticket_type_id' => $typeId, 'title' => get_the_title($postId)];
        }

        if (! empty($options['last-ticket'])) {
            $start = Clock::now()->setTimezone(Clock::siteTimezone())->modify('+1 day')->setTime(16, 0);

            $postId = (int) wp_insert_post(
                [
                    'post_type' => PostType::POST_TYPE,
                    'post_status' => 'publish',
                    'post_title' => 'Uitverkocht behalve een',
                    'post_content' => 'Voor de stresstest: er is precies een kaartje.',
                ]
            );

            update_post_meta($postId, '_smoothentree_start', $start->format('Y-m-d H:i'));
            update_post_meta($postId, '_smoothentree_capacity', 1);
            update_post_meta($postId, '_smoothentree_status', 'scheduled');
            $eventTable->syncFromPost($postId);

            // Prijs nul, zodat de test langs de gratis gateway loopt en er geen
            // betaalprovider ingesteld hoeft te zijn. De voorraadlogica die we
            // hier willen testen is voor een gratis en een betaald kaartje
            // precies dezelfde.
            $typeId = $repository->create(
                [
                    'event_id' => $postId,
                    'name' => 'Laatste kaartje',
                    'price_cents' => 0,
                    'currency' => Settings::string('currency'),
                    'vat_rate' => VatRates::cultureRate($country),
                    'capacity' => 1,
                ]
            );

            $created[] = ['event_id' => $postId, 'ticket_type_id' => $typeId, 'title' => get_the_title($postId)];

            \WP_CLI::log('');
            \WP_CLI::log(
                sprintf(
                    'Stress test: node tests/stress/last-ticket.mjs --event %d --type %d',
                    $postId,
                    $typeId
                )
            );
        }

        \WP_CLI\Utils\format_items('table', $created, ['event_id', 'ticket_type_id', 'title']);
        \WP_CLI::success(sprintf('%d events created.', count($created)));
    }

    /**
     * Zet gegevens over vanaf een andere ticketplugin.
     *
     * ## OPTIONS
     *
     * <wat>
     * : events, tickettypes of orders.
     *
     * [--dry-run]
     * : Alleen laten zien wat er zou gebeuren. Sterk aangeraden voor de eerste keer.
     *
     * [--limit=<aantal>]
     * : Hoeveel er per keer. Standaard 500.
     *
     * ## EXAMPLES
     *
     *     wp smoothentree import events --dry-run
     *     wp smoothentree import events
     *
     * @param array<int, string> $args
     * @param array<string, string> $options
     */
    public function import(array $args, array $options): void
    {
        $what = $args[0] ?? '';
        $dryRun = ! empty($options['dry-run']);
        $limit = (int) ($options['limit'] ?? 500);

        $importer = new TecImporter();

        $report = match ($what) {
            'events' => $importer->importEvents(['dry_run' => $dryRun, 'limit' => $limit]),
            'tickettypes' => $importer->importTicketTypes(['dry_run' => $dryRun, 'limit' => $limit]),
            'orders' => $importer->importOrders(['dry_run' => $dryRun, 'limit' => $limit]),
            default => null,
        };

        if (null === $report) {
            \WP_CLI::error('Choose: events, tickettypes or orders.');

            return;
        }

        foreach ($report->counts as $key => $value) {
            \WP_CLI::log(sprintf('%-40s %d', $key, $value));
        }

        foreach ($report->warnings as $warning) {
            \WP_CLI::warning($warning);
        }

        foreach ($report->errors as $error) {
            \WP_CLI::warning($error);
        }

        if ($dryRun) {
            \WP_CLI::success('Dry run done. Nothing was changed.');

            return;
        }

        \WP_CLI::success('Done.');
    }

    /**
     * Kijkt bij de betaalprovider na hoe het staat met openstaande betalingen.
     *
     * ## OPTIONS
     *
     * [--limit=<aantal>]
     * : Hoeveel betalingen. Standaard 50.
     *
     * ## EXAMPLES
     *
     *     wp smoothentree sync
     *
     * @param array<int, string> $args
     * @param array<string, string> $options
     */
    public function sync(array $args, array $options): void
    {
        $count = (new PaymentSync())->syncOpenPayments((int) ($options['limit'] ?? 50));

        \WP_CLI::success(sprintf('%d payments checked.', $count));
    }

    /**
     * Controleert of de ticketmail een kans maakt om aan te komen.
     *
     * ## OPTIONS
     *
     * [--send=<adres>]
     * : Stuurt ook een testmail naar dit adres.
     *
     * ## EXAMPLES
     *
     *     wp smoothentree mailcheck
     *     wp smoothentree mailcheck --send=jij@voorbeeld.nl
     *
     * @param array<int, string> $args
     * @param array<string, string> $options
     */
    public function mailcheck(array $args, array $options): void
    {
        $deliverability = new Deliverability();
        $rows = [];

        foreach ($deliverability->check() as $check) {
            $rows[] = [
                'check' => $check['label'],
                'state' => $check['status'],
                'detail' => $check['detail'],
            ];
        }

        \WP_CLI\Utils\format_items('table', $rows, ['check', 'state', 'detail']);

        if (! empty($options['send'])) {
            $result = $deliverability->sendTest((string) $options['send']);

            if ($result['ok']) {
                \WP_CLI::success($result['message']);
            } else {
                \WP_CLI::error($result['message']);
            }
        }
    }

    /**
     * Bouwt de agenda-tabel opnieuw op uit de evenementen en telt de voorraad
     * opnieuw uit de kaartjes.
     *
     * ## EXAMPLES
     *
     *     wp smoothentree rebuild
     */
    public function rebuild(): void
    {
        $count = EventTable::rebuildAll();

        \WP_CLI::success(sprintf('%d events read again and counters repaired.', $count));
    }

    /**
     * Draait de hele keten een keer door op deze server en ruimt daarna op.
     *
     * Verkoopt een kaartje, laat een tweede gast ertegenaan lopen, betaalt,
     * maakt een QR, scant hem aan de deur, weigert een vervalsing, betaalt
     * terug, en kijkt of de betaalprovider dit adres kan bereiken.
     *
     * ## OPTIONS
     *
     * [--keep]
     * : De testgegevens laten staan om zelf te bekijken. Standaard wordt alles opgeruimd.
     *
     * ## EXAMPLES
     *
     *     wp smoothentree selftest
     *
     * @param array<int, string> $args
     * @param array<string, string> $options
     */
    public function selftest(array $args, array $options): void
    {
        (new SelfTest())->run($args, $options);
    }

    /**
     * Laat de laatste bestellingen zien.
     *
     * ## OPTIONS
     *
     * [--limit=<aantal>]
     * : Standaard 20.
     *
     * ## EXAMPLES
     *
     *     wp smoothentree orders
     *
     * @param array<int, string> $args
     * @param array<string, string> $options
     */
    public function orders(array $args, array $options): void
    {
        $result = (new OrderRepository())->search(['per_page' => (int) ($options['limit'] ?? 20)]);

        $rows = array_map(
            static fn (array $order): array => [
                'nummer' => $order['number'],
                'gast' => $order['buyer_name'],
                'bedrag' => number_format((int) $order['total_cents'] / 100, 2, ',', '.'),
                'status' => $order['status'],
                'mail' => $order['mail_status'],
            ],
            $result['rows']
        );

        \WP_CLI\Utils\format_items('table', $rows, ['nummer', 'gast', 'bedrag', 'status', 'mail']);
    }
}
