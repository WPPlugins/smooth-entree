<?php

declare(strict_types=1);

namespace SmoothEntree\Orders;

use SmoothEntree\Jobs\Scheduler;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;
use SmoothEntree\Support\Settings;
use SmoothEntree\Tickets\Inventory;
use SmoothEntree\Tickets\Seats;

/**
 * De enige plek waar een order van status verandert.
 *
 * Elke overgang loopt via een rijvergrendeling op de order. Daardoor maakt het
 * niet uit of de webhook, de bedankt-pagina en de opruimtaak op dezelfde
 * seconde binnenkomen: ze staan netjes in de rij, en de tweede ziet dat het al
 * gebeurd is.
 *
 * Zijeffecten die niet in de transactie horen (mail versturen) worden pas na
 * de commit in de wachtrij gezet. Een mail die vertrekt terwijl de transactie
 * daarna terugdraait is niet terug te halen.
 */
final class OrderService
{
    public function __construct(
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly TicketRepository $tickets = new TicketRepository(),
    ) {
    }

    /**
     * Past een statusovergang toe. Geeft terug wat er gebeurd is:
     * applied, noop of forbidden.
     *
     * @param array<string, mixed> $extra extra kolommen voor de order
     * @param bool $restock of teruggenomen kaartjes weer te koop komen. Bij een
     *        afgelaste avond wil je dat niet: er valt niets meer te verkopen,
     *        en een teller die weer op nul verkocht staat maakt het overzicht
     *        onleesbaar.
     */
    public function transition(int $orderId, string $to, array $extra = [], bool $restock = true): string
    {
        $outcome = Db::transaction(
            function () use ($orderId, $to, $extra, $restock): array {
                $order = Db::lockOrder($orderId);

                if (null === $order) {
                    return ['result' => OrderStateMachine::RESULT_FORBIDDEN, 'order' => null, 'from' => ''];
                }

                $from = (string) $order['status'];
                $result = OrderStateMachine::evaluate($from, $to);

                if (OrderStateMachine::RESULT_APPLIED !== $result) {
                    return ['result' => $result, 'order' => $order, 'from' => $from];
                }

                $update = array_merge($extra, ['status' => $to]);
                $update = array_merge($update, $this->timestampsFor($to));

                $overbooked = $this->applyInventory($order, $from, $to, $restock);
                if (null !== $overbooked) {
                    $update['overbooked'] = $overbooked ? 1 : 0;
                }

                $ticketStatus = OrderStateMachine::ticketStatusFor($to);
                if (null !== $ticketStatus) {
                    $this->tickets->bulkStatusForOrder(
                        $orderId,
                        $this->ticketStatusesToReplace($to, $restock),
                        $ticketStatus
                    );
                }

                // Na de kaartjes, want een late betaling zoekt stoelen voor
                // kaartjes die dan weer geldig zijn.
                $this->applySeats($order, $from, $to, $restock);

                if (OrderStatus::PAID === $to) {
                    $update['fee_owed_cents'] = $this->feeOwedFor($order);
                }

                $this->orders->update($orderId, $update);

                return [
                    'result' => OrderStateMachine::RESULT_APPLIED,
                    'order' => array_merge($order, $update),
                    'from' => $from,
                ];
            }
        );

        if (OrderStateMachine::RESULT_APPLIED === $outcome['result'] && is_array($outcome['order'])) {
            $this->afterCommit($outcome['order'], (string) $outcome['from'], $to);
        }

        return (string) $outcome['result'];
    }

    /** Kortere naam voor de meest voorkomende overgang. */
    public function markPaid(int $orderId, ?string $gateway = null): string
    {
        $extra = [];
        if (null !== $gateway) {
            $extra['gateway'] = $gateway;
        }

        return $this->transition($orderId, OrderStatus::PAID, $extra);
    }

    public function expire(int $orderId): string
    {
        return $this->transition($orderId, OrderStatus::EXPIRED);
    }

    public function cancel(int $orderId, string $note = ''): string
    {
        $extra = '' !== $note ? ['admin_note' => $note] : [];

        return $this->transition($orderId, OrderStatus::CANCELLED, $extra);
    }

    /**
     * Voorraad bijwerken bij de overgang. Geeft true terug als er sprake is
     * van overboeking (late betaling die er niet meer bij past), false als het
     * wel paste, en null als voorraad hier niet in het spel is.
     *
     * @param array<string, mixed> $order
     */
    private function applyInventory(array $order, string $from, string $to, bool $restock = true): ?bool
    {
        $orderId = (int) $order['id'];
        $eventId = (int) $order['event_id'];
        $effect = OrderStateMachine::inventoryEffect($from, $to);

        if ('none' === $effect) {
            return null;
        }

        $quantities = $this->orders->quantities($orderId);
        if (! $quantities) {
            return null;
        }

        switch ($effect) {
            case 'commit':
                Inventory::commit($eventId, $quantities);

                return false;

            case 'release':
                Inventory::release($eventId, $quantities);

                return null;

            case 'claim':
                $fits = Inventory::claimSold($eventId, $quantities);

                if (! $fits && 'auto_refund' === Settings::string('overbooking_policy')) {
                    // De refund zelf wordt na de commit in gang gezet; hier
                    // alleen vastleggen dat het niet paste.
                    return true;
                }

                return ! $fits;

            case 'restock':
                if (! $restock) {
                    return null;
                }

                if ((int) ($order['overbooked'] ?? 0) === 1) {
                    // Nooit teruggeboekt, dus ook niet terugstorten in de
                    // voorraad.
                    return null;
                }

                $counted = $this->orders->quantitiesByTicketStatus(
                    $orderId,
                    [TicketStatus::VALID, TicketStatus::USED]
                );
                if ($counted) {
                    Inventory::restock($eventId, $counted);
                }

                return null;
        }

        return null;
    }

    /**
     * Genummerde plaatsen volgen de voorraad. Komt een kaartje terug in de
     * verkoop, dan ook zijn stoel; blijft de plek bezet (afgelaste avond,
     * of "niet terug in de verkoop" bij een terugbetaling), dan de stoel ook.
     *
     * @param array<string, mixed> $order
     */
    private function applySeats(array $order, string $from, string $to, bool $restock): void
    {
        switch (OrderStateMachine::inventoryEffect($from, $to)) {
            case 'release':
                Seats::releaseOrder((int) $order['id']);

                return;

            case 'restock':
                if ($restock) {
                    Seats::releaseOrder((int) $order['id']);
                }

                return;

            case 'claim':
                // Toen de bestelling verliep is de stoel vrijgegeven. Dezelfde
                // terug als dat kan, anders een andere in hetzelfde vak.
                Seats::reclaimOrder((int) $order['id'], (int) $order['event_id']);

                return;
        }
    }

    /** @return array<string, string> */
    private function timestampsFor(string $to): array
    {
        $now = Clock::sql();

        return match ($to) {
            OrderStatus::PAID => ['paid_at' => $now],
            OrderStatus::EXPIRED => ['expired_at' => $now],
            OrderStatus::CANCELLED => ['cancelled_at' => $now],
            default => [],
        };
    }

    /**
     * Welke kaartjesstatussen mogen worden overschreven.
     *
     * Het lastige geval is een gast die al binnen was en daarna zijn geld
     * terugkrijgt. Dan hangt het af van wat de uitbater kiest bij "kaartjes
     * weer in de verkoop":
     *
     * - Wel terug in de verkoop: de gast is weg, de plek is vrij, en dan hoort
     *   het kaartje ook ongeldig te worden. Anders staat de teller lager dan
     *   het aantal kaartjes dat nog meetelt en meldt de voorraadcontrole voor
     *   altijd een afwijking.
     * - Niet terug in de verkoop: de plek blijft bezet, en dan blijft het
     *   kaartje op "gescand" staan.
     *
     * Dat hij binnen is geweest blijft in beide gevallen zichtbaar: het
     * tijdstip staat op het kaartje en de scan staat in de log.
     *
     * @return array<int, string>
     */
    private function ticketStatusesToReplace(string $to, bool $restock = true): array
    {
        // Een betaling die binnenkomt nadat de bestelling verliep: de
        // kaartjes stonden toen op ongeldig en worden nu weer geldig. Zonder
        // VOID hier kreeg de gast een mail met kaartjes die de scanner
        // weigert.
        return match ($to) {
            OrderStatus::PAID => [TicketStatus::PENDING, TicketStatus::VOID],
            OrderStatus::EXPIRED, OrderStatus::CANCELLED => [TicketStatus::PENDING, TicketStatus::VALID],
            OrderStatus::REFUNDED => $restock
                ? [TicketStatus::VALID, TicketStatus::USED]
                : [TicketStatus::VALID],
            default => [TicketStatus::PENDING],
        };
    }

    /**
     * Wat er bij deze order aan platformvergoeding hoort. Zie
     * docs/05-verdienmodel-en-providers.md: dit wordt vastgelegd ook als er
     * (nog) niets mee gebeurt, zodat je later kunt kiezen zonder historie te
     * missen.
     *
     * @param array<string, mixed> $order
     */
    private function feeOwedFor(array $order): int
    {
        if (! Settings::bool('track_fee_owed')) {
            return 0;
        }

        $perTicket = Settings::int('platform_fee_cents');
        if ($perTicket <= 0) {
            return 0;
        }

        $count = array_sum($this->orders->quantities((int) $order['id']));

        return $perTicket * $count;
    }

    /**
     * Alles wat buiten de transactie hoort: mail, opruimen, overboeking
     * afhandelen.
     *
     * @param array<string, mixed> $order
     */
    private function afterCommit(array $order, string $from, string $to): void
    {
        $orderId = (int) $order['id'];

        do_action('smoothentree_order_transitioned', $orderId, $from, $to, $order);

        if (OrderStatus::PAID === $to) {
            if ((int) ($order['overbooked'] ?? 0) === 1
                && 'auto_refund' === Settings::string('overbooking_policy')) {
                do_action('smoothentree_order_overbooked', $orderId);

                return;
            }

            Scheduler::enqueue('smoothentree_send_tickets', ['order_id' => $orderId]);

            return;
        }

        // Ook bij een deelrefund, want ook dan is er een kaartje minder en
        // komt er geld terug. Zonder bericht merkt de gast het pas aan de deur
        // of op zijn rekeningafschrift.
        if (OrderStatus::REFUNDED === $to
            || OrderStatus::PARTIALLY_REFUNDED === $to
            || OrderStatus::CANCELLED === $to
        ) {
            Scheduler::enqueue('smoothentree_send_cancelled', ['order_id' => $orderId]);
        }
    }
}
