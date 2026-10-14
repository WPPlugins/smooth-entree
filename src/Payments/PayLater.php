<?php

declare(strict_types=1);

namespace SmoothEntree\Payments;

use SmoothEntree\Events\EventTable;
use SmoothEntree\Jobs\Scheduler;
use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Orders\OrderStatus;
use SmoothEntree\Support\Clock;
use SmoothEntree\Tickets\TicketTypeRepository;

/**
 * Bestellen als betalen even niet lukt.
 *
 * Ligt de betaaldienst eruit, of smoothentree.com, dan kan een gast niet
 * betalen. Zonder dit ging zijn bestelling meteen weer weg, en moest hij het
 * later zelf nog eens proberen, als hij eraan dacht. Nu:
 *
 *   1. de plek wordt vastgehouden: 24 uur, maar nooit voorbij de aanvang;
 *   2. de gast krijgt een mail dat zijn plek vaststaat;
 *   3. elke vijf minuten kijkt run() of betalen weer kan, en dan krijgt hij
 *      een mail met een link om te betalen;
 *   4. loopt het vasthouden tot de aanvang en is er nog niet betaald, dan
 *      betaalt hij aan de deur. De gastenlijst, de bestellingen en de scanner
 *      laten dat zien.
 *
 * Alleen bij een storing, niet bij een weigering: een verkeerd ingestelde
 * betaaldienst mag niet bij elke poging een plek een dag lang vasthouden.
 * Zie PaymentResult::isUnavailableStatus().
 */
final class PayLater
{
    public const HOLD_HOURS = 24;

    public function __construct(
        private readonly OrderRepository $orders = new OrderRepository(),
    ) {
    }

    /** Houdt de plek vast na een betaling die door een storing niet lukte. */
    public function defer(int $orderId): bool
    {
        $order = $this->orders->find($orderId);

        if (null === $order || OrderStatus::PENDING !== $order['status']) {
            return false;
        }

        $event = EventTable::find((int) $order['event_id']);

        if (null === $event || 'scheduled' !== (string) $event['status']) {
            return false;
        }

        $now = Clock::sql();
        $hold = min(Clock::sql(Clock::now()->modify(sprintf('+%d hours', self::HOLD_HOURS))), (string) $event['start_utc']);

        if ($hold <= $now) {
            return false;
        }

        $this->orders->update(
            $orderId,
            [
                'reserved_until' => $hold,
                'payment_deferred_at' => $now,
            ]
        );

        Scheduler::enqueue('smoothentree_send_deferred', ['order_id' => $orderId, 'kind' => 'held']);

        return true;
    }

    /** Wacht deze bestelling op betalen na een storing? */
    public static function isDeferred(array $order): bool
    {
        return OrderStatus::PENDING === ($order['status'] ?? '') && ! empty($order['payment_deferred_at']);
    }

    /**
     * Elke vijf minuten: kan er weer betaald worden? Eén proef op de oudste
     * vastgehouden bestelling; lukt die, dan krijgt iedereen zijn betaallink.
     * De betaling van die proef blijft open en is meteen die van de gast.
     */
    public function run(): int
    {
        $waiting = $this->orders->deferredAwaitingLink(25);

        if (! $waiting) {
            return 0;
        }

        $first = $waiting[0];
        $payment = (new PaymentSync())->start((int) $first['id']);

        if (! $payment['ok']) {
            return 0;
        }

        foreach ($waiting as $order) {
            $this->orders->update((int) $order['id'], ['paylink_sent_at' => Clock::sql()]);
            Scheduler::enqueue('smoothentree_send_deferred', ['order_id' => (int) $order['id'], 'kind' => 'paylink']);
        }

        return count($waiting);
    }

    /**
     * De verloopronde vraagt dit voor een vastgehouden bestelling die afloopt.
     * Liep het vasthouden tot de aanvang, dan wordt het betalen aan de deur,
     * tot de deur dichtgaat. Anders (de 24 uur waren eerder om) vervalt de
     * bestelling gewoon.
     *
     * @param array<string, mixed> $order
     */
    public function toDoor(array $order): bool
    {
        if (! self::isDeferred($order) || ! empty($order['pay_at_door'])) {
            return false;
        }

        $event = EventTable::find((int) $order['event_id']);

        if (null === $event || 'scheduled' !== (string) $event['status']) {
            return false;
        }

        $now = Clock::sql();

        if ((string) $event['start_utc'] > $now || (string) $order['reserved_until'] < (string) $event['start_utc']) {
            return false;
        }

        $closes = TicketTypeRepository::doorClosesAt($event);

        if (null === $closes || $closes <= $now) {
            return false;
        }

        $this->orders->update((int) $order['id'], ['pay_at_door' => 1, 'reserved_until' => $closes]);

        return true;
    }
}
