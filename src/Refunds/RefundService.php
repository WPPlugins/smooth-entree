<?php

declare(strict_types=1);

namespace SmoothEntree\Refunds;

use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Orders\OrderService;
use SmoothEntree\Orders\OrderStatus;
use SmoothEntree\Orders\TicketRepository;
use SmoothEntree\Orders\TicketStatus;
use SmoothEntree\Payments\Contracts\RefundRequest;
use SmoothEntree\Payments\Contracts\RefundResult;
use SmoothEntree\Payments\GatewayRegistry;
use SmoothEntree\Payments\PaymentRepository;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;
use SmoothEntree\Support\Uuid;

/**
 * Terugbetalen, geheel of per kaartje.
 *
 * De volgorde is met opzet: eerst de refundrij aanmaken, dan pas de provider
 * bellen. Valt de verbinding weg nadat de provider het al heeft uitgevoerd,
 * dan staat er bij ons een rij "in behandeling" en niet niets. De sync-taak
 * koppelt hem daarna alsnog.
 *
 * Andersom (eerst bellen, dan opslaan) zou betekenen dat een time-out geld
 * onzichtbaar maakt, en dat een beheerder die nog eens op de knop drukt twee
 * keer terugbetaalt.
 */
final class RefundService
{
    public function __construct(
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly TicketRepository $tickets = new TicketRepository(),
        private readonly PaymentRepository $payments = new PaymentRepository(),
        private readonly OrderService $orderService = new OrderService(),
    ) {
    }

    /**
     * @param array<int, int> $ticketIds leeg betekent: de hele bestelling
     * @return array{ok:bool, message:string, refund_id:int}
     */
    public function refund(int $orderId, array $ticketIds = [], string $reason = '', bool $restock = true): array
    {
        $order = $this->orders->find($orderId);

        if (null === $order) {
            return $this->fail(__('Order not found.', 'smooth-entree'));
        }

        if (! in_array((string) $order['status'], [OrderStatus::PAID, OrderStatus::PARTIALLY_REFUNDED], true)) {
            return $this->fail(__('This order has not been paid, so there is nothing to refund.', 'smooth-entree'));
        }

        $payment = $this->payments->latestForOrder($orderId);

        if (null === $payment) {
            return $this->fail(__('No payment was found for this order.', 'smooth-entree'));
        }

        $gateway = GatewayRegistry::get((string) $payment['gateway']);

        if (null === $gateway) {
            return $this->fail(__('The payment method of this order no longer exists.', 'smooth-entree'));
        }

        [$amountCents, $ticketIds] = $this->amountFor($order, $ticketIds);

        if ($amountCents <= 0) {
            return $this->fail(__('There is no amount to refund.', 'smooth-entree'));
        }

        $alreadyRefunded = (int) $order['refunded_cents'];
        $maximum = (int) $order['total_cents'] - $alreadyRefunded;

        if ($amountCents > $maximum) {
            $amountCents = $maximum;
        }

        $uuid = Uuid::v4();
        $refundId = $this->insert(
            [
                'uuid' => $uuid,
                'payment_id' => (int) $payment['id'],
                'order_id' => $orderId,
                'amount_cents' => $amountCents,
                'status' => 'pending',
                'reason' => '' !== $reason ? $reason : null,
                'ticket_ids_json' => $ticketIds ? (string) wp_json_encode($ticketIds) : null,
                'restock' => $restock ? 1 : 0,
                'created_by' => get_current_user_id(),
            ]
        );

        $result = $gateway->refund(
            new RefundRequest(
                gatewayPaymentId: (string) $payment['gateway_payment_id'],
                amountCents: $amountCents,
                currency: (string) $order['currency'],
                description: sprintf(
                    /* translators: %s: order number */
                    __('Refund order %s', 'smooth-entree'),
                    (string) $order['number']
                ),
                idempotencyKey: $uuid,
            )
        );

        if (! $result->ok) {
            $this->update($refundId, ['status' => 'failed']);

            return $this->fail($result->errorMessage);
        }

        $this->update(
            $refundId,
            [
                'gateway_refund_id' => $result->gatewayRefundId,
                'status' => $result->status,
            ]
        );

        // Sommige providers bevestigen meteen (deurverkoop, Stripe), andere
        // pas via een webhook. Alleen bij een bevestigde terugbetaling worden
        // de kaartjes ongeldig.
        if (RefundResult::REFUNDED === $result->status) {
            $this->applyRefund($refundId);
        }

        return [
            'ok' => true,
            'message' => RefundResult::REFUNDED === $result->status
                ? __('Refunded.', 'smooth-entree')
                : __('The refund has been started. You will see here when it has completed.', 'smooth-entree'),
            'refund_id' => $refundId,
        ];
    }

    /**
     * Wordt aangeroepen zodra de provider de terugbetaling bevestigt: vanuit
     * de webhook of vanuit de sync-taak.
     */
    public function applyRefund(int $refundId): void
    {
        $refund = $this->find($refundId);

        if (null === $refund) {
            return;
        }

        /*
         * Deze terugbetaling nu opeisen, en alleen doorgaan als dat lukt.
         *
         * Waarom een voorwaardelijke UPDATE en niet eerst kijken en dan doen:
         * een provider die zijn webhook opnieuw stuurt terwijl de sync-taak
         * dezelfde terugbetaling oppakt, levert twee aanroepen op die allebei
         * "nog niet gedaan" zien. Dan zou het bedrag twee keer bij het
         * terugbetaalde totaal komen en het kaartje twee keer terug in de
         * voorraad. Wie de rij als eerste op refunded zet, mag hem afmaken.
         */
        if (! $this->claim($refundId)) {
            return;
        }

        $orderId = (int) $refund['order_id'];
        $order = $this->orders->find($orderId);

        if (null === $order) {
            return;
        }

        $ticketIds = json_decode((string) ($refund['ticket_ids_json'] ?? '[]'), true);
        $ticketIds = is_array($ticketIds) ? array_map('intval', $ticketIds) : [];

        if ($ticketIds) {
            /*
             * Een kaartje dat al gescand is hangt af van de keuze bij "kaartjes
             * weer in de verkoop". Gaat de plek terug in de verkoop, dan wordt
             * ook dit kaartje ongeldig; blijft de plek bezet, dan blijft het op
             * gescand staan. Zo blijven de teller en de kaartjes het over
             * hetzelfde hebben. Het tijdstip van binnenkomst blijft in beide
             * gevallen staan.
             */
            $vervangbaar = $refund['restock']
                ? [TicketStatus::VALID, TicketStatus::USED]
                : [TicketStatus::VALID];

            foreach ($ticketIds as $ticketId) {
                $ticket = $this->tickets->find($ticketId);

                if (null !== $ticket && in_array((string) $ticket['status'], $vervangbaar, true)) {
                    $this->tickets->update($ticketId, ['status' => TicketStatus::REFUNDED]);
                }
            }
        }

        // Eerst het bedrag, en los van de statusovergang: een tweede
        // deelrefund verandert de status niet en zou anders het bedrag van de
        // eerste laten staan.
        $refundedTotal = $this->orders->addRefunded($orderId, (int) $refund['amount_cents']);
        $fullyRefunded = $refundedTotal >= (int) $order['total_cents'];

        // Wie de voorraad terugboekt hangt af van hoe deze terugbetaling
        // bedoeld was.
        //
        // Gaat het om specifieke kaartjes, dan doen we het hier, want die
        // kaartjes staan hierboven al op refunded en de toestandsmachine ziet
        // ze dus niet meer meetellen. Zonder deze verdeling raakte het laatste
        // kaartje van een stapsgewijze terugbetaling uit de voorraad: de
        // machine boekte terug wat nog geldig was (niets), en de tak hieronder
        // sloeg over omdat de order inmiddels volledig terugbetaald was. Een
        // caferekening van een stoel per keer.
        $perTicket = [] !== $ticketIds;

        $this->orderService->transition(
            $orderId,
            $fullyRefunded ? OrderStatus::REFUNDED : OrderStatus::PARTIALLY_REFUNDED,
            [],
            $refund['restock'] && ! $perTicket
        );

        if ($perTicket && $refund['restock']) {
            $quantities = [];

            foreach ($ticketIds as $ticketId) {
                $ticket = $this->tickets->find($ticketId);

                // Alleen de kaartjes die hierboven werkelijk zijn ingetrokken.
                // Een kaartje dat al eerder was terugbetaald telt hier niet
                // nog een keer mee.
                if (null !== $ticket && TicketStatus::REFUNDED === $ticket['status']) {
                    $typeId = (int) $ticket['ticket_type_id'];
                    $quantities[$typeId] = ($quantities[$typeId] ?? 0) + 1;
                }
            }

            if ($quantities) {
                \SmoothEntree\Tickets\Inventory::restock((int) $order['event_id'], $quantities);
            }

            // En hun stoelen weer vrij, net als de voorraad.
            \SmoothEntree\Tickets\Seats::releaseTickets(
                array_values(
                    array_filter(
                        $ticketIds,
                        fn (int $id): bool => TicketStatus::REFUNDED === (string) ($this->tickets->find($id)['status'] ?? '')
                    )
                )
            );
        }

        do_action('smoothentree_refund_applied', $refundId, $orderId);
    }

    /**
     * Openstaande terugbetalingen bijwerken. Draait mee met de sync-taak,
     * zodat een gemiste webhook geen refund laat hangen.
     */
    public function syncPending(int $limit = 20): int
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i' . "
                  WHERE status IN ('pending','processing')
                  ORDER BY id ASC LIMIT %d",
                Db::table('refunds'),
                $limit
            ),
            ARRAY_A
        );

        $handled = 0;

        foreach (is_array($rows) ? $rows : [] as $refund) {
            $payment = $this->payments->find((int) $refund['payment_id']);

            if (null === $payment) {
                continue;
            }

            $gateway = GatewayRegistry::get((string) $payment['gateway']);

            if (null === $gateway || '' === (string) $refund['gateway_refund_id']) {
                continue;
            }

            $status = $gateway->fetchRefund(
                (string) $refund['gateway_refund_id'],
                (string) $payment['gateway_payment_id']
            );

            if ($status->ok && RefundResult::REFUNDED === $status->status) {
                $this->applyRefund((int) $refund['id']);
                $handled++;
            }
        }

        return $handled;
    }

    /**
     * @param array<string, mixed> $order
     * @param array<int, int> $ticketIds
     * @return array{0:int, 1:array<int, int>}
     */
    private function amountFor(array $order, array $ticketIds): array
    {
        if (! $ticketIds) {
            // Hele bestelling: het volledige nog niet terugbetaalde bedrag.
            return [(int) $order['total_cents'] - (int) $order['refunded_cents'], []];
        }

        $lines = [];
        foreach ($this->orders->lines((int) $order['id']) as $line) {
            $lines[(int) $line['id']] = $line;
        }

        $amount = 0;
        $valid = [];

        foreach ($ticketIds as $ticketId) {
            $ticket = $this->tickets->find((int) $ticketId);

            if (null === $ticket || (int) $ticket['order_id'] !== (int) $order['id']) {
                continue;
            }

            if (in_array((string) $ticket['status'], [TicketStatus::REFUNDED, TicketStatus::VOID], true)) {
                continue;
            }

            $line = $lines[(int) $ticket['order_line_id']] ?? null;

            if (null === $line) {
                continue;
            }

            // De prijs van dit ene kaartje: de eenheidsprijs uit de snapshot
            // op de regel, niet de huidige prijs van het tickettype.
            $amount += (int) $line['unit_price_cents'];
            $valid[] = (int) $ticketId;
        }

        return [$amount, $valid];
    }

    /** @param array<string, mixed> $data */
    private function insert(array $data): int
    {
        global $wpdb;

        $now = Clock::sql();
        $wpdb->insert(Db::table('refunds'), array_merge(['created_at' => $now, 'updated_at' => $now], $data));

        return (int) $wpdb->insert_id;
    }

    /** @param array<string, mixed> $data */
    private function update(int $id, array $data): void
    {
        global $wpdb;

        $data['updated_at'] = Clock::sql();
        $wpdb->update(Db::table('refunds'), $data, ['id' => $id]);
    }

    /**
     * De terugbetaling als verwerkt opeisen, maar alleen als dat nog niet zo
     * was.
     *
     * Geeft terug of deze aanroep hem gezet heeft. Nul gewijzigde rijen
     * betekent dat iemand anders sneller was.
     */
    private function claim(int $refundId): bool
    {
        global $wpdb;

        $table = Db::table('refunds');

        // 'applied' is onze eigen eindstatus: de provider heeft het geld
        // teruggestuurd en wij hebben de gevolgen verwerkt. Dat is iets anders
        // dan 'refunded', wat alleen zegt wat de provider ervan vindt. Het
        // verschil is precies wat een tweede verwerking tegenhoudt.
        $changed = $wpdb->query(
            $wpdb->prepare(
                "UPDATE {$table}
                    SET status = 'applied', updated_at = %s
                  WHERE id = %d AND status <> 'applied'",
                Clock::sql(),
                $refundId
            )
        );

        return is_int($changed) && $changed > 0;
    }

    /** @return array<string, mixed>|null */
    private function find(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE id = %d', Db::table('refunds'), $id),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /** @return array<int, array<string, mixed>> */
    public function forOrder(int $orderId): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE order_id = %d ORDER BY id DESC',
                Db::table('refunds'),
                $orderId
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /** @return array{ok:bool, message:string, refund_id:int} */
    private function fail(string $message): array
    {
        return ['ok' => false, 'message' => $message, 'refund_id' => 0];
    }
}
