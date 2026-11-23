<?php

declare(strict_types=1);

namespace SmoothEntree\Admin;

use SmoothEntree\Events\EventQuery;
use SmoothEntree\Mail\Deliverability;
use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Orders\TicketRepository;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;
use SmoothEntree\Support\Money;

/**
 * Het scherm dat een cafehouder op zondagmiddag openslaat.
 *
 * Drie vragen, in deze volgorde: hoeveel mensen komen er vanavond, is er iets
 * misgegaan met een mail, en hoe loopt de verkoop. Alles wat daar niet bij
 * hoort staat op een ander tabblad.
 */
final class Dashboard
{
    public function __construct(
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly TicketRepository $tickets = new TicketRepository(),
    ) {
    }

    public function render(): void
    {
        echo '<div class="wrap smoothentree-admin">';
        echo '<h1>' . esc_html__('Ticket sales', 'smooth-entree') . '</h1>';

        Menu::renderNotice();

        $this->renderPaidOnClosedOrders();
        $this->renderPayLater();
        $this->renderMailProblems();
        $this->renderDoorConflicts();
        (new FirstSteps())->render();
        $this->renderUpcoming();
        $this->renderTotals();
        $this->renderDeliverabilityHint();

        echo '</div>';
    }

    /**
     * Geld dat binnenkwam op een bestelling die al dicht was.
     *
     * Staat helemaal bovenaan omdat het het enige is waarbij de zaak geld
     * heeft ontvangen zonder tegenprestatie. Dat wil je niet pas bij de
     * boekhouding ontdekken.
     */
    private function renderPaidOnClosedOrders(): void
    {
        $rows = (new \SmoothEntree\Payments\PaymentRepository())->paidOnClosedOrders(10);

        if (! $rows) {
            return;
        }

        echo '<div class="notice notice-error"><p><strong>';
        printf(
            esc_html(
                /* translators: %d: number of payments */
                _n(
                    '%d payment came in for an order that was already closed.',
                    '%d payments came in for orders that were already closed.',
                    count($rows),
                    'smooth-entree'
                )
            ),
            count($rows)
        );
        echo '</strong><br>';
        echo esc_html__('These guests paid without getting a ticket. Refund them or give them a ticket after all.', 'smooth-entree');
        echo '</p><ul style="margin-left:18px;list-style:disc;">';

        foreach ($rows as $row) {
            printf(
                '<li>%s &middot; %s (%s) &middot; %s &middot; %s <a href="%s">%s</a></li>',
                esc_html((string) $row['number']),
                esc_html((string) $row['buyer_name']),
                esc_html((string) $row['buyer_email']),
                esc_html(Money::format((int) $row['amount_cents'], (string) $row['currency'])),
                esc_html(\SmoothEntree\Orders\OrderStatus::label((string) $row['order_status'])),
                esc_url(Menu::url('smoothentree-orders', ['order' => (int) $row['order_id']])),
                esc_html__('view', 'smooth-entree')
            );
        }

        echo '</ul></div>';
    }

    /**
     * Gasten die niet konden betalen door een storing bij de betaaldienst.
     * Ook het eerste teken dat er iets mis is met de koppeling: wie dit ziet,
     * weet dat er nu niemand kan betalen.
     */
    private function renderPayLater(): void
    {
        $rows = (new \SmoothEntree\Orders\OrderRepository())->deferredOpen(10);

        if (! $rows) {
            return;
        }

        echo '<div class="notice notice-warning"><p><strong>';
        printf(
            esc_html(
                /* translators: %d: number of orders */
                _n(
                    '%d guest could not pay because of a fault at the payment service.',
                    '%d guests could not pay because of a fault at the payment service.',
                    count($rows),
                    'smooth-entree'
                )
            ),
            count($rows)
        );
        echo '</strong><br>';
        echo esc_html__('Their places are reserved. They get a payment link by email as soon as paying works again; if the event starts first, they pay at the door and appear on the guest list.', 'smooth-entree');
        echo '</p><ul style="margin-left:18px;list-style:disc;">';

        foreach ($rows as $row) {
            printf(
                '<li>%s &middot; %s &middot; %s &middot; %s <a href="%s">%s</a></li>',
                esc_html((string) $row['number']),
                esc_html((string) $row['buyer_name']),
                esc_html(Money::format((int) $row['total_cents'], (string) $row['currency'])),
                esc_html(
                    ! empty($row['pay_at_door'])
                        ? __('pays at the door', 'smooth-entree')
                        : (! empty($row['paylink_sent_at']) ? __('payment link sent', 'smooth-entree') : __('waiting to pay', 'smooth-entree'))
                ),
                esc_url(Menu::url('smoothentree-orders', ['order' => (int) $row['id']])),
                esc_html__('view', 'smooth-entree')
            );
        }

        echo '</ul></div>';
    }

    /**
     * Bovenaan, want dit is het enige op dit scherm waar iemand vanavond nog
     * iets aan kan doen.
     */
    private function renderMailProblems(): void
    {
        $problems = $this->orders->withMailProblems(10);

        if (! $problems) {
            return;
        }

        echo '<div class="notice notice-error"><p><strong>';
        printf(
            esc_html(
                /* translators: %d: number of guests */
                _n(
                    '%d guest did not receive their tickets.',
                    '%d guests did not receive their tickets.',
                    count($problems),
                    'smooth-entree'
                )
            ),
            count($problems)
        );
        echo '</strong></p><ul style="margin-left:18px;list-style:disc;">';

        foreach ($problems as $order) {
            printf(
                '<li>%s &middot; %s (%s) <a href="%s">%s</a></li>',
                esc_html((string) $order['number']),
                esc_html((string) $order['buyer_name']),
                esc_html((string) $order['buyer_email']),
                esc_url(Menu::url('smoothentree-orders', ['order' => (int) $order['id']])),
                esc_html__('view', 'smooth-entree')
            );
        }

        echo '</ul></div>';
    }

    /**
     * Gasten die een deurtelefoon binnenliet terwijl het kaartje toch niet
     * geldig was, meestal omdat twee telefoons tegelijk zonder verbinding
     * stonden. De details staan bij de gastenlijst van die avond.
     */
    private function renderDoorConflicts(): void
    {
        $perEvent = (new \SmoothEntree\Scan\ScanService())->recentConflicts();

        if (! $perEvent) {
            return;
        }

        $total = array_sum($perEvent);

        echo '<div class="notice notice-warning"><p><strong>';
        printf(
            esc_html(
                /* translators: %d: number of guests */
                _n(
                    '%d guest was let in at the door with a ticket that was not valid after all.',
                    '%d guests were let in at the door with a ticket that was not valid after all.',
                    $total,
                    'smooth-entree'
                )
            ),
            (int) $total
        );
        echo '</strong><br>';
        echo esc_html__('This happens when door phones have no connection: until they are back online, they cannot see each other\'s scans.', 'smooth-entree');
        echo '</p><ul style="margin-left:18px;list-style:disc;">';

        foreach ($perEvent as $eventId => $count) {
            printf(
                '<li>%s (%d) <a href="%s">%s</a></li>',
                esc_html((string) get_the_title($eventId)),
                (int) $count,
                esc_url(GuestListScreen::url($eventId)),
                esc_html__('Guest list', 'smooth-entree')
            );
        }

        echo '</ul></div>';
    }

    private function renderUpcoming(): void
    {
        $events = EventQuery::upcoming(['limit' => 6]);

        echo '<h2>' . esc_html__('Upcoming events', 'smooth-entree') . '</h2>';

        if (! $events) {
            echo '<p>' . esc_html__('Nothing on the calendar yet.', 'smooth-entree') . '</p>';

            return;
        }

        echo '<table class="widefat striped"><thead><tr>';
        echo '<th>' . esc_html__('Event', 'smooth-entree') . '</th>';
        echo '<th>' . esc_html__('When', 'smooth-entree') . '</th>';
        echo '<th>' . esc_html__('Sold', 'smooth-entree') . '</th>';
        echo '<th>' . esc_html__('Checked in', 'smooth-entree') . '</th>';
        echo '<th>' . esc_html__('Revenue', 'smooth-entree') . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($events as $event) {
            $eventId = (int) $event['post_id'];
            $counts = $this->tickets->counts($eventId);
            $start = Clock::utcToLocal((string) $event['start_utc']);
            $capacity = null === $event['capacity'] ? null : (int) $event['capacity'];

            printf(
                '<tr><td><a href="%s"><strong>%s</strong></a>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                esc_url((string) get_edit_post_link($eventId)),
                esc_html((string) get_the_title($eventId)),
                'cancelled' === $event['status']
                    ? ' <span class="smoothentree-tag is-bad">' . esc_html__('cancelled', 'smooth-entree') . '</span>'
                    : '',
                esc_html(null !== $start ? wp_date('D j M H:i', $start->getTimestamp()) : ''),
                esc_html(
                    null !== $capacity
                        ? sprintf('%d / %d', $counts['total'], $capacity)
                        : (string) $counts['total']
                ),
                esc_html((string) $counts['checked_in']),
                esc_html(Money::format($this->revenueFor($eventId)))
            );
        }

        echo '</tbody></table>';
    }

    private function renderTotals(): void
    {
        global $wpdb;

        $orders = Db::table('orders');
        $since = Clock::sql(Clock::now()->modify('-12 months'));

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT COUNT(*) AS orders, COALESCE(SUM(total_cents - refunded_cents), 0) AS revenue
                   FROM %i
                  WHERE status IN ('paid','partially_refunded') AND paid_at >= %s",
                $orders,
                $since
            ),
            ARRAY_A
        );

        echo '<h2>' . esc_html__('Last twelve months', 'smooth-entree') . '</h2>';
        echo '<p class="smoothentree-stats">';
        printf(
            /* translators: 1: number of orders, 2: amount */
            esc_html__('%1$s orders, %2$s revenue.', 'smooth-entree'),
            '<strong>' . esc_html((string) (int) ($row['orders'] ?? 0)) . '</strong>',
            '<strong>' . esc_html(Money::format((int) ($row['revenue'] ?? 0))) . '</strong>'
        );
        echo '</p>';
    }

    private function renderDeliverabilityHint(): void
    {
        if (! (new Deliverability())->hasProblems()) {
            return;
        }

        printf(
            '<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
            esc_html__('The email settings are not right yet. Tickets will often end up in the spam folder.', 'smooth-entree'),
            esc_url(Menu::url('smoothentree-health')),
            esc_html__('See the Health screen', 'smooth-entree')
        );
    }

    private function revenueFor(int $eventId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COALESCE(SUM(total_cents - refunded_cents), 0) FROM %i' . "
                  WHERE event_id = %d AND status IN ('paid','partially_refunded')",
                Db::table('orders'),
                $eventId
            )
        );
    }
}
