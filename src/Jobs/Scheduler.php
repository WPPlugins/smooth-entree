<?php

declare(strict_types=1);

namespace SmoothEntree\Jobs;

/**
 * Achtergrondwerk op een site waar je de server niet beheert.
 *
 * Action Scheduler wanneer die er is (WooCommerce brengt hem mee, en veel
 * hosting draait hem al), anders wp-cron. En omdat wp-cron alleen loopt als er
 * bezoek is, heeft elke taak een tweede ingang: runDueFor() draait de taken
 * van een specifieke order meteen, aangeroepen vanaf de bedankt-pagina en bij
 * het openen van een orderscherm.
 *
 * Zonder dat vangnet zou een cafe zonder bezoekers op maandagochtend geen
 * ticketmail versturen, en dat merk je pas als de gast belt.
 */
final class Scheduler
{
    public const GROUP = 'smoothentree';

    /** @var array<string, callable> */
    private static array $handlers = [];

    public function register(): void
    {
        $hooks = [
            'smoothentree_send_tickets',
            'smoothentree_send_cancelled',
            'smoothentree_send_refund',
            'smoothentree_send_changed',
            'smoothentree_send_deferred',
            'smoothentree_pay_later',
            'smoothentree_send_reminder',
            'smoothentree_expire_reservations',
            'smoothentree_sync_pending_payments',
            'smoothentree_send_pending_tickets',
            'smoothentree_extend_series',
            'smoothentree_retention',
            'smoothentree_bulk_cancel',
            'smoothentree_connect_refresh',
        ];

        foreach ($hooks as $hook) {
            add_action($hook, [self::class, 'dispatch'], 10, 1);
        }

        add_action('init', [self::class, 'scheduleRecurring'], 20);

        // Vangnet: bij elke admin-pagina en elke checkout-request kijken of er
        // taken klaarstaan die door een stilstaande cron zijn blijven liggen.
        add_action('admin_init', [self::class, 'runOverdueSweep']);
    }

    /** @param array<string, mixed> $args */
    public static function enqueue(string $hook, array $args = [], int $delaySeconds = 0): void
    {
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action(time() + $delaySeconds, $hook, [$args], self::GROUP);

            return;
        }

        wp_schedule_single_event(time() + max(1, $delaySeconds), $hook, [$args]);
    }

    /** @param array<string, mixed> $args */
    public static function enqueueUnique(string $hook, array $args = [], int $delaySeconds = 0): void
    {
        if (function_exists('as_has_scheduled_action')
            && as_has_scheduled_action($hook, [$args], self::GROUP)) {
            return;
        }

        self::enqueue($hook, $args, $delaySeconds);
    }

    public static function scheduleRecurring(): void
    {
        $recurring = [
            'smoothentree_expire_reservations' => 5 * MINUTE_IN_SECONDS,
            'smoothentree_sync_pending_payments' => 5 * MINUTE_IN_SECONDS,
            'smoothentree_send_pending_tickets' => 5 * MINUTE_IN_SECONDS,
            'smoothentree_send_reminder' => 5 * MINUTE_IN_SECONDS,
            'smoothentree_pay_later' => 5 * MINUTE_IN_SECONDS,
            'smoothentree_extend_series' => DAY_IN_SECONDS,
            'smoothentree_retention' => DAY_IN_SECONDS,
            'smoothentree_connect_refresh' => DAY_IN_SECONDS,
        ];

        foreach ($recurring as $hook => $interval) {
            if (function_exists('as_has_scheduled_action')) {
                if (! as_has_scheduled_action($hook, [], self::GROUP)) {
                    as_schedule_recurring_action(time() + 60, $interval, $hook, [], self::GROUP);
                }
                continue;
            }

            if (! wp_next_scheduled($hook)) {
                wp_schedule_event(time() + 60, DAY_IN_SECONDS === $interval ? 'daily' : 'smoothentree_five_minutes', $hook);
            }
        }
    }

    /**
     * De handler achter een hook. Klassen registreren zich hier zodat de
     * hooknamen op een plek staan.
     */
    public static function handle(string $hook, callable $handler): void
    {
        self::$handlers[$hook] = $handler;
    }

    /** @param mixed $args */
    public static function dispatch($args = []): void
    {
        $hook = (string) (current_action() ?: '');
        $handler = self::$handlers[$hook] ?? null;

        if (null === $handler) {
            return;
        }

        $handler(is_array($args) ? $args : []);
    }

    /**
     * Draait de taken die bij deze order horen meteen. Aangeroepen vanaf de
     * bedankt-pagina: als de gast daar staat is er per definitie een request,
     * dus kan de mail nu de deur uit.
     */
    public static function runDueFor(int $orderId): void
    {
        $handler = self::$handlers['smoothentree_send_tickets'] ?? null;

        if (null !== $handler) {
            $handler(['order_id' => $orderId]);
        }
    }

    /**
     * Als wp-cron stilstaat blijven taken liggen. Deze sweep draait er per
     * admin-request hooguit een paar, zodat een beheerder die inlogt de boel
     * weer op gang brengt zonder dat de pagina traag wordt.
     */
    public static function runOverdueSweep(): void
    {
        if (wp_doing_ajax() || (defined('DOING_CRON') && DOING_CRON)) {
            return;
        }

        $last = (int) get_option('smoothentree_sweep_last', 0);
        if (time() - $last < 5 * MINUTE_IN_SECONDS) {
            return;
        }

        update_option('smoothentree_sweep_last', time(), false);

        $sweep = [
            'smoothentree_expire_reservations',
            'smoothentree_sync_pending_payments',
            // Ook de kaartjes die nog niet verstuurd zijn: een beheerder die
            // inlogt brengt daarmee de post weer op gang.
            'smoothentree_send_pending_tickets',
        ];

        foreach ($sweep as $hook) {
            $handler = self::$handlers[$hook] ?? null;
            if (null !== $handler) {
                $handler([]);
            }
        }
    }

    /** Draait er uberhaupt een cron op deze site? Voor het healthscherm. */
    public static function cronHealth(): array
    {
        $usingActionScheduler = function_exists('as_schedule_single_action');
        $disabled = defined('DISABLE_WP_CRON') && DISABLE_WP_CRON;
        $lastRun = (int) get_option('smoothentree_cron_last_run', 0);

        return [
            'action_scheduler' => $usingActionScheduler,
            'wp_cron_disabled' => $disabled,
            'last_run' => $lastRun,
            'stale' => $lastRun > 0 && (time() - $lastRun) > 30 * MINUTE_IN_SECONDS,
        ];
    }

    public static function touch(): void
    {
        update_option('smoothentree_cron_last_run', time(), false);
    }
}
