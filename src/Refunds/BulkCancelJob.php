<?php

declare(strict_types=1);

namespace SmoothEntree\Refunds;

use SmoothEntree\Events\EventTable;
use SmoothEntree\Events\PostType;
use SmoothEntree\Jobs\Scheduler;
use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Orders\OrderService;
use SmoothEntree\Orders\OrderStatus;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;

/**
 * Een avond afgelasten en iedereen terugbetalen.
 *
 * De band die om vier uur belt dat de bus stuk is, is geen randgeval maar iets
 * wat een paar keer per jaar gebeurt. Dan wil je niet zestig bestellingen met
 * de hand langs.
 *
 * In stukjes, want een gedeelde host kapt een verzoek van meer dan dertig
 * seconden af en zestig terugbetalingen bij een provider duren langer dan dat.
 * De voortgang staat in een optie, dus het is te volgen en te hervatten: valt
 * er iets om, dan pakt de volgende ronde op waar het gebleven was.
 */
final class BulkCancelJob
{
    public const HOOK = 'smoothentree_bulk_cancel';
    public const OPTION = 'smoothentree_bulk_cancel_';

    private const BATCH = 15;

    public function __construct(
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly RefundService $refunds = new RefundService(),
        private readonly OrderService $orderService = new OrderService(),
    ) {
    }

    public function register(): void
    {
        Scheduler::handle(self::HOOK, [$this, 'run']);
    }

    /**
     * Zet de avond op afgelast en start het terugbetalen. De agenda toont
     * meteen dat het niet doorgaat; het geld volgt in de achtergrond.
     */
    public function start(int $eventId, string $reason = '', string $messageToGuests = ''): void
    {
        update_post_meta($eventId, '_smoothentree_status', 'cancelled');

        // Wat de gasten te lezen krijgen hangt aan de avond, niet aan de
        // losse terugbetaling. Het reden-veld bij een enkele refund is
        // uitdrukkelijk een aantekening voor jezelf, en die hoort niet in een
        // mail naar buiten te belanden.
        if ('' !== $messageToGuests) {
            update_post_meta($eventId, '_smoothentree_cancel_message', $messageToGuests);
        }

        (new EventTable())->syncFromPost($eventId);

        $this->setState(
            $eventId,
            [
                'started_at' => Clock::sql(),
                'reason' => $reason,
                'total' => $this->countRefundable($eventId),
                'done' => 0,
                'failed' => 0,
                'failed_ids' => [],
                'finished_at' => null,
            ]
        );

        Scheduler::enqueue(self::HOOK, ['event_id' => $eventId]);
    }

    /** @param array<string, mixed> $args */
    public function run(array $args): void
    {
        Scheduler::touch();

        $eventId = (int) ($args['event_id'] ?? 0);

        if ($eventId <= 0) {
            return;
        }

        $state = $this->state($eventId);

        if (! $state || null !== $state['finished_at']) {
            return;
        }

        $skip = array_map('intval', (array) ($state['failed_ids'] ?? []));
        $orders = $this->refundableOrders($eventId, self::BATCH, $skip);

        if (! $orders) {
            $state['finished_at'] = Clock::sql();
            $this->setState($eventId, $state);

            do_action('smoothentree_bulk_cancel_finished', $eventId, $state);

            return;
        }

        foreach ($orders as $order) {
            // Een gratis reservering valt niets terug te betalen, maar die gast
            // komt wel voor niets naar de deur als niemand het hem zegt. Die
            // bestelling wordt dus gewoon geannuleerd, met hetzelfde bericht.
            if (0 === (int) $order['total_cents']) {
                $this->orderService->transition(
                    (int) $order['id'],
                    OrderStatus::CANCELLED,
                    [],
                    // Niet terug in de verkoop: de avond gaat niet door.
                    false
                );

                $state['done']++;

                continue;
            }

            $result = $this->refunds->refund(
                (int) $order['id'],
                [],
                (string) ($state['reason'] ?: __('Event cancelled', 'smooth-entree')),
                // Niet terug in de verkoop: de avond gaat niet door.
                false
            );

            if ($result['ok']) {
                $state['done']++;
            } else {
                $state['failed']++;

                /*
                 * Deze bestelling niet nog een keer proberen.
                 *
                 * Wat hier misgaat gaat de volgende ronde ook mis: een
                 * betaling die de provider niet kent, een bedrag dat al terug
                 * is, een rekening zonder saldo. Zonder deze lijst pakt de taak
                 * hem elke ronde opnieuw op, blijft hij zichzelf inplannen, en
                 * staan er na een nacht duizend mislukte pogingen in de
                 * administratie. Nu stopt de taak netjes en blijft er een
                 * lijstje over voor de mens.
                 */
                $state['failed_ids'][] = (int) $order['id'];

                // De reden bij de order zetten, zodat je op het orderscherm
                // ziet welke handmatig moeten.
                $this->orders->update(
                    (int) $order['id'],
                    [
                        'admin_note' => sprintf(
                            /* translators: %s: error message from the payment provider */
                            __('Automatic refund failed: %s', 'smooth-entree'),
                            $result['message']
                        ),
                    ]
                );
            }
        }

        $this->setState($eventId, $state);

        // Meteen door met de volgende stapel.
        Scheduler::enqueue(self::HOOK, ['event_id' => $eventId], 5);
    }

    /**
     * @return array{started_at:string, reason:string, total:int, done:int, failed:int, finished_at:?string}|null
     */
    public function state(int $eventId): ?array
    {
        $state = get_option(self::OPTION . $eventId);

        return is_array($state) ? $state : null;
    }

    public function forget(int $eventId): void
    {
        delete_option(self::OPTION . $eventId);
    }

    /** @param array<string, mixed> $state */
    private function setState(int $eventId, array $state): void
    {
        update_option(self::OPTION . $eventId, $state, false);
    }

    /**
     * Bestellingen die nog geld terug moeten krijgen. Bewust elke ronde
     * opnieuw opgevraagd in plaats van een lijst vooraf: dan pikt een hervatte
     * ronde vanzelf op wat er nog staat, ook als er tussendoor iets met de
     * hand is afgehandeld.
     *
     * @param array<int, int> $skip bestellingen die al een keer mislukt zijn
     * @return array<int, array<string, mixed>>
     */
    private function refundableOrders(int $eventId, int $limit, array $skip = []): array
    {
        global $wpdb;

        $ids = array_values(array_unique(array_map('intval', $skip)));
        $exclude = $ids ? ' AND id NOT IN (' . implode(',', array_fill(0, count($ids), '%d')) . ')' : '';

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter -- $exclude is hierboven uit vaste tekst gezet; de nummers gaan als %d mee.
            $wpdb->prepare(
                'SELECT * FROM %i' . "
                  WHERE event_id = %d
                    AND status IN ('paid','partially_refunded')
                    AND (total_cents = 0 OR refunded_cents < total_cents)
                    {$exclude}
                  ORDER BY id ASC
                  LIMIT %d",
                Db::table('orders'),
                ...array_merge([$eventId], $ids, [$limit])
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    private function countRefundable(int $eventId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i' . "
                  WHERE event_id = %d
                    AND status IN ('paid','partially_refunded')
                    AND (total_cents = 0 OR refunded_cents < total_cents)",
                Db::table('orders'),
                $eventId
            )
        );
    }

    /** Avonden waarvoor nu een terugbetaalronde loopt. Voor het dashboard. */
    public static function running(): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like(self::OPTION) . '%'
            ),
            ARRAY_A
        );

        $running = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $state = maybe_unserialize((string) $row['option_value']);

            if (! is_array($state) || null !== ($state['finished_at'] ?? null)) {
                continue;
            }

            $eventId = (int) substr((string) $row['option_name'], strlen(self::OPTION));

            if (PostType::POST_TYPE !== get_post_type($eventId)) {
                continue;
            }

            $running[$eventId] = $state;
        }

        return $running;
    }
}
