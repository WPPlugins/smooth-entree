<?php

declare(strict_types=1);

namespace SmoothEntree\Jobs;

use SmoothEntree\Events\Series;
use SmoothEntree\Mail\CancelledMessage;
use SmoothEntree\Mail\ChangedMessage;
use SmoothEntree\Mail\DeferredMessage;
use SmoothEntree\Mail\Mailer;
use SmoothEntree\Mail\TicketsMessage;
use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Orders\OrderService;
use SmoothEntree\Orders\OrderStatus;
use SmoothEntree\Payments\PaymentSync;
use SmoothEntree\Privacy\Retention;
use SmoothEntree\Support\Settings;

/**
 * Wat er in de achtergrondtaken gebeurt.
 *
 * Alles hier moet twee eigenschappen hebben: het mag vaker draaien dan bedoeld
 * zonder schade (want wp-cron kan taken dubbel starten), en het moet in stukjes
 * werken (want een gedeelde host kapt een langlopend verzoek af).
 */
final class Handlers
{
    public function __construct(
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly OrderService $orderService = new OrderService(),
        private readonly PaymentSync $paymentSync = new PaymentSync(),
        private readonly Mailer $mailer = new Mailer(),
    ) {
    }

    public function register(): void
    {
        Scheduler::handle('smoothentree_send_tickets', [$this, 'sendTickets']);
        Scheduler::handle('smoothentree_send_cancelled', [$this, 'sendCancelled']);
        Scheduler::handle('smoothentree_send_refund', [$this, 'sendCancelled']);
        Scheduler::handle('smoothentree_send_changed', [$this, 'sendChanged']);
        Scheduler::handle('smoothentree_send_reminder', [$this, 'sendReminders']);
        Scheduler::handle('smoothentree_send_deferred', [$this, 'sendDeferred']);
        Scheduler::handle('smoothentree_pay_later', static function (): void {
            Scheduler::touch();
            (new \SmoothEntree\Payments\PayLater())->run();
        });
        Scheduler::handle('smoothentree_expire_reservations', [$this, 'expireReservations']);
        Scheduler::handle('smoothentree_sync_pending_payments', [$this, 'syncPendingPayments']);
        Scheduler::handle('smoothentree_send_pending_tickets', [$this, 'sendPendingTickets']);
        Scheduler::handle('smoothentree_extend_series', [$this, 'extendSeries']);
        Scheduler::handle('smoothentree_retention', [$this, 'applyRetention']);
        Scheduler::handle('smoothentree_connect_refresh', static function (array $args): void {
            \SmoothEntree\Payments\Mollie\MollieConnect::daily($args);
            \SmoothEntree\Payments\Stripe\StripeConnect::daily($args);
        });
    }

    /** @param array<string, mixed> $args */
    public function sendTickets(array $args): void
    {
        Scheduler::touch();

        $orderId = (int) ($args['order_id'] ?? 0);
        if ($orderId <= 0) {
            return;
        }

        // Dubbel verzenden voorkomen. Een gast die twee keer dezelfde mail
        // krijgt denkt dat hij twee keer betaald heeft.
        if ($this->mailer->alreadySent($orderId, 'tickets')) {
            return;
        }

        // Na drie mislukte pogingen stoppen en het aan de beheerder laten. Die
        // ziet het op het dashboard en kan het adres corrigeren.
        if ($this->mailer->attemptsFor($orderId, 'tickets') >= 3) {
            return;
        }

        $message = (new TicketsMessage())->build($orderId);

        if (null === $message) {
            return;
        }

        $this->mailer->send($message);

        $order = $this->orders->find($orderId);
        if (null !== $order && 'sent' !== $order['mail_status'] && 'bounced' !== $order['mail_status']) {
            // Mislukt maar nog pogingen over: opnieuw in de wachtrij, met
            // oplopende vertraging.
            $attempts = $this->mailer->attemptsFor($orderId, 'tickets');
            if ($attempts < 3) {
                Scheduler::enqueue(
                    'smoothentree_send_tickets',
                    ['order_id' => $orderId],
                    [60, 300, 1800][$attempts] ?? 1800
                );
            }
        }
    }

    /**
     * De mail bij een afgelaste avond of een teruggenomen kaartje.
     *
     * Deze was er niet, en dat is precies de mail die je niet mag missen: een
     * gast die zijn geld terugkrijgt zonder bericht belt het cafe, en een gast
     * die niets hoort staat op zondag voor een dichte deur.
     *
     * @param array<string, mixed> $args
     */
    public function sendCancelled(array $args): void
    {
        Scheduler::touch();

        $orderId = (int) ($args['order_id'] ?? 0);

        if ($orderId <= 0) {
            return;
        }

        $order = $this->orders->find($orderId);

        if (null === $order) {
            return;
        }

        /*
         * Een reservering die nooit is afgerond hoeft geen bericht: die gast
         * heeft niets verloren en heeft ook nooit een kaartje gehad.
         *
         * Het gaat om nooit betaald, niet om nul euro. Een gratis reservering
         * op een afgelaste avond is wel afgerond: die gast heeft kaartjes
         * gekregen en staat zondag voor een dichte deur als niemand het zegt.
         */
        if (null === ($order['paid_at'] ?? null) && 'cancelled' === $order['status']) {
            return;
        }

        $refundStatuses = [OrderStatus::REFUNDED, OrderStatus::PARTIALLY_REFUNDED];
        $type = in_array((string) $order['status'], $refundStatuses, true) ? 'refund' : 'cancelled';

        // Bij een terugbetaling telt niet of er ooit een bericht is gegaan,
        // maar of er een is gegaan na de laatste terugbetaling. Anders hoort de
        // gast van de tweede en de derde niets, ook niet als daarmee de hele
        // bestelling terug is.
        $since = 'refund' === $type ? $this->lastRefundAt($orderId) : '';

        $alreadySent = '' !== $since
            ? $this->mailer->sentSince($orderId, $type, $since)
            : $this->mailer->alreadySent($orderId, $type);

        if ($alreadySent) {
            return;
        }

        $message = (new CancelledMessage())->build($orderId, $type);

        if (null !== $message) {
            $this->mailer->send($message);
        }
    }

    /**
     * De mail als een avond een nieuwe datum krijgt of wordt uitgesteld.
     *
     * Een avond kan twee keer verschuiven, en dan hoort de gast het twee
     * keer. Een taak die twee keer draait mag geen tweede mail opleveren: het
     * moment van de wijziging is de grens, net als bij een terugbetaling.
     *
     * @param array<string, mixed> $args
     */
    public function sendChanged(array $args): void
    {
        Scheduler::touch();

        $orderId = (int) ($args['order_id'] ?? 0);
        $since = (string) ($args['since'] ?? '');

        if ($orderId <= 0) {
            return;
        }

        $alreadySent = '' !== $since
            ? $this->mailer->sentSince($orderId, ChangedMessage::TYPE, $since)
            : $this->mailer->alreadySent($orderId, ChangedMessage::TYPE);

        if ($alreadySent) {
            return;
        }

        $message = (new ChangedMessage())->build($orderId);

        if (null !== $message) {
            $this->mailer->send($message);
        }
    }

    /**
     * De herinnering vlak voor de avond, als de zaak die aan heeft staan.
     *
     * Draait elke vijf minuten en pakt een paar bestellingen tegelijk, zodat
     * een avond met tweehonderd gasten de site niet stil legt. Eén keer per
     * bestelling: wat al in de maillog staat, komt niet terug.
     *
     * @param array<string, mixed> $args
     */
    public function sendReminders(array $args = []): void
    {
        if (! Settings::bool('send_reminder')) {
            return;
        }

        Scheduler::touch();

        $hours = max(1, Settings::int('reminder_hours_before'));

        foreach ($this->orders->dueForReminder($hours, max(1, (int) ($args['limit'] ?? 20))) as $orderId) {
            $message = (new TicketsMessage())->build($orderId, true);

            if (null !== $message) {
                $this->mailer->send($message);
            }
        }
    }

    /**
     * De mails bij betalen na een storing: "je plek staat vast" en "je kunt
     * nu betalen". Elk een keer per bestelling.
     *
     * @param array<string, mixed> $args
     */
    public function sendDeferred(array $args): void
    {
        Scheduler::touch();

        $orderId = (int) ($args['order_id'] ?? 0);
        $kind = 'paylink' === ($args['kind'] ?? '') ? 'paylink' : 'held';
        $type = 'paylink' === $kind ? DeferredMessage::TYPE_PAYLINK : DeferredMessage::TYPE_HELD;

        if ($orderId <= 0 || $this->mailer->alreadySent($orderId, $type)) {
            return;
        }

        $message = (new DeferredMessage())->build($orderId, $kind);

        if (null !== $message) {
            $this->mailer->send($message);
        }
    }

    /** Wanneer er voor het laatst geld terugging op deze bestelling. */
    private function lastRefundAt(int $orderId): string
    {
        global $wpdb;

        $when = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT MAX(created_at) FROM %i WHERE order_id = %d',
                \SmoothEntree\Support\Db::table('refunds'),
                $orderId
            )
        );

        return is_string($when) ? $when : '';
    }

    /**
     * De ticketmail van bestellingen die nog wachten.
     *
     * Het vangnet voor een stilstaande cron: een gast die na het betalen zijn
     * tabblad sloot komt niet op de bedankt-pagina, en dan is er niets wat de
     * mail in gang zet tot er toevallig bezoek is. Een paar per keer, zodat
     * een pagina er niet traag van wordt.
     *
     * @param array<string, mixed> $args
     */
    public function sendPendingTickets(array $args = []): void
    {
        $limit = max(1, (int) ($args['limit'] ?? 5));

        foreach ($this->orders->awaitingTickets($limit) as $order) {
            $this->sendTickets(['order_id' => (int) $order['id']]);
        }
    }

    /** @param array<string, mixed> $args */
    public function expireReservations(array $args = []): void
    {
        Scheduler::touch();

        foreach ($this->orders->expiredPending(50) as $order) {
            $orderId = (int) $order['id'];

            // Laatste kans: misschien is er net betaald en is de webhook
            // onderweg of blijven steken. Beter een keer extra vragen dan een
            // betaalde bestelling laten vervallen.
            $payment = (new \SmoothEntree\Payments\PaymentRepository())->latestForOrder($orderId);

            if (null !== $payment && '' !== (string) $payment['gateway_payment_id']) {
                $this->paymentSync->sync((string) $payment['gateway'], (string) $payment['gateway_payment_id']);

                $fresh = $this->orders->find($orderId);
                if (null !== $fresh && 'pending' !== $fresh['status']) {
                    continue;
                }
            }

            // Vastgehouden na een storing en de avond is begonnen: dan betaalt
            // de gast aan de deur, in plaats van zijn plek kwijt te raken.
            if ((new \SmoothEntree\Payments\PayLater($this->orders))->toDoor($order)) {
                continue;
            }

            $this->orderService->expire($orderId);
        }
    }

    /** @param array<string, mixed> $args */
    public function syncPendingPayments(array $args = []): void
    {
        Scheduler::touch();
        $this->paymentSync->syncOpenPayments(25);
    }

    /** @param array<string, mixed> $args */
    public function extendSeries(array $args = []): void
    {
        Scheduler::touch();
        (new Series())->extendAll();
    }

    /** @param array<string, mixed> $args */
    public function applyRetention(array $args = []): void
    {
        Scheduler::touch();

        $months = Settings::int('retention_months');
        if ($months > 0) {
            (new Retention())->anonymizeOlderThan($months);
        }
    }
}
