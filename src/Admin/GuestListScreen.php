<?php

declare(strict_types=1);

namespace SmoothEntree\Admin;

use SmoothEntree\Events\EventTable;
use SmoothEntree\Orders\TicketRepository;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Money;
use SmoothEntree\Tickets\Codes;

/**
 * De gastenlijst op papier.
 *
 * Waarvoor: de telefoon aan de deur is leeg, of de wifi ligt eruit en de
 * bardienst wil toch weten wie er komt. Dan wil je een vel papier waarop je
 * kunt afvinken, niet een CSV die je eerst moet openen in Excel.
 *
 * Bewust een scherm en geen apart bestand: printen doe je vanuit de browser,
 * en dan kan de rand van het beheerscherm er met een regel stijl af.
 */
final class GuestListScreen
{
    public const SLUG = 'smoothentree-gastenlijst';

    public function __construct(
        private readonly TicketRepository $tickets = new TicketRepository(),
    ) {
    }

    /** Het adres van de lijst voor een avond. */
    public static function url(int $eventId): string
    {
        return Menu::url(self::SLUG, ['event_id' => $eventId]);
    }

    public function render(): void
    {
        if (! current_user_can(Menu::CAPABILITY)) {
            wp_die(esc_html__('You do not have access to this.', 'smooth-entree'));
        }

        $eventId = isset($_GET['event_id']) ? (int) $_GET['event_id'] : 0;
        $event = $eventId > 0 ? EventTable::find($eventId) : null;

        echo '<div class="wrap smoothentree-guestlist">';

        if (null === $event) {
            echo '<h1>' . esc_html__('Guest list', 'smooth-entree') . '</h1>';
            echo '<p>' . esc_html__('Choose an event under Orders first.', 'smooth-entree') . '</p></div>';

            return;
        }

        $start = Clock::utcToLocal((string) $event['start_utc']);
        // Alleen wie werkelijk naar binnen mag: een terugbetaald of ingetrokken
        // kaartje op de lijst zetten is vragen om een gast die toch binnenkomt.
        $rows = array_values(
            array_filter(
                $this->tickets->manifest($eventId),
                static fn (array $row): bool => in_array((string) $row['status'], ['valid', 'used'], true)
            )
        );
        $counts = $this->tickets->counts($eventId);


        printf(
            '<h1>%s</h1><p class="smoothentree-when">%s &middot; %s</p>',
            esc_html((string) get_the_title($eventId)),
            esc_html(null !== $start ? wp_date('l j F Y H:i', $start->getTimestamp()) : ''),
            esc_html(
                sprintf(
                    /* translators: 1: number checked in, 2: number of tickets */
                    __('%1$d of %2$d checked in', 'smooth-entree'),
                    $counts['checked_in'],
                    $counts['total']
                )
            )
        );

        printf(
            '<p class="smoothentree-noprint"><button type="button" class="button button-primary" data-smoothentree-print>%s</button> '
            . '<span class="smoothentree-muted">%s</span></p>',
            esc_html__('Print', 'smooth-entree'),
            esc_html__('Alphabetical, with a box to tick. Handy when the phone battery is dead.', 'smooth-entree')
        );

        // Wat de deur na de avond moet weten, boven de lijst. Staat er iets,
        // dan krijgt de lijst zelf een kop, anders loopt het in elkaar over.
        $conflicts = $this->renderConflicts($eventId);
        $payAtDoor = $this->renderPayAtDoor($eventId);

        if ($conflicts || $payAtDoor) {
            echo '<h2>' . esc_html__('Tickets', 'smooth-entree') . '</h2>';
        }

        if (! $rows) {
            echo '<p>' . esc_html__('No tickets sold yet.', 'smooth-entree') . '</p></div>';

            return;
        }

        // Op alfabet zoals een mens het leest: Müller bij de M en niet achteraan.
        // Collator zit bij intl, dat op deze server ook de bedragen opmaakt;
        // is het er niet, dan is bytevolgorde goed genoeg.
        $collator = class_exists(\Collator::class) ? new \Collator(get_locale()) : null;

        usort(
            $rows,
            static function (array $a, array $b) use ($collator): int {
                $links = (string) ($a['attendee_name'] ?: $a['buyer_name']);
                $rechts = (string) ($b['attendee_name'] ?: $b['buyer_name']);

                return null !== $collator
                    ? (int) $collator->compare($links, $rechts)
                    : strcasecmp($links, $rechts);
            }
        );

        // Een kolom voor de stoel, alleen als er stoelen zijn.
        $seated = (bool) array_filter(array_column($rows, 'seat'));

        echo '<table class="widefat smoothentree-list"><thead><tr>';
        printf(
            '<th class="vink">%s</th><th>%s</th>%s<th>%s</th><th>%s</th><th>%s</th>',
            esc_html__('Checked in', 'smooth-entree'),
            esc_html__('Name', 'smooth-entree'),
            $seated ? '<th>' . esc_html__('Seat', 'smooth-entree') . '</th>' : '',
            esc_html__('Code', 'smooth-entree'),
            esc_html__('Order', 'smooth-entree'),
            esc_html__('Status', 'smooth-entree')
        );
        echo '</tr></thead><tbody>';

        foreach ($rows as $row) {
            $checkedIn = Clock::utcToLocal((string) $row['checked_in_at']);

            printf(
                '<tr class="%s"><td class="vink">%s</td><td>%s</td>%s<td><code>%s</code></td><td>%s</td><td>%s</td></tr>',
                'used' === $row['status'] ? 'is-binnen' : '',
                'used' === $row['status'] && null !== $checkedIn
                    ? esc_html(wp_date('H:i', $checkedIn->getTimestamp()))
                    : '&#9744;',
                esc_html((string) ($row['attendee_name'] ?: $row['buyer_name'])),
                $seated ? '<td>' . esc_html(\SmoothEntree\Tickets\Seats::label($row)) . '</td>' : '',
                esc_html(Codes::forDisplay((string) $row['code'])),
                esc_html((string) $row['order_number']),
                esc_html(\SmoothEntree\Orders\TicketStatus::label((string) $row['status']))
            );
        }

        echo '</tbody></table></div>';
    }

    /**
     * Wie er aan de deur nog moet betalen: gasten die online niet konden
     * betalen door een storing bij de betaaldienst (Payments\PayLater). Hun
     * plek staat vast; de deur int het bedrag en zet de bestelling op betaald.
     */
    private function renderPayAtDoor(int $eventId): bool
    {
        $orders = new \SmoothEntree\Orders\OrderRepository();
        $atDoor = $orders->payAtDoor($eventId);

        if (! $atDoor) {
            return false;
        }

        echo '<h2>' . esc_html__('To pay at the door', 'smooth-entree') . '</h2>';
        echo '<p class="smoothentree-muted">'
            . esc_html__('These guests could not pay online because of a fault at the payment service. Their place is reserved: collect the amount, then mark the order as paid.', 'smooth-entree')
            . '</p>';

        echo '<table class="widefat smoothentree-list"><thead><tr>';
        printf(
            '<th class="vink">%s</th><th>%s</th><th>%s</th><th>%s</th><th>%s</th>',
            esc_html__('Paid', 'smooth-entree'),
            esc_html__('Name', 'smooth-entree'),
            esc_html__('Tickets', 'smooth-entree'),
            esc_html__('Amount', 'smooth-entree'),
            esc_html__('Order', 'smooth-entree')
        );
        echo '</tr></thead><tbody>';

        foreach ($atDoor as $order) {
            printf(
                '<tr><td class="vink">&#9744;</td><td>%s</td><td>%d</td><td>%s</td><td><a href="%s">%s</a></td></tr>',
                esc_html((string) $order['buyer_name']),
                (int) array_sum($orders->quantities((int) $order['id'])),
                esc_html(Money::format((int) $order['total_cents'], (string) $order['currency'])),
                esc_url(Menu::url('smoothentree-orders', ['order' => (int) $order['id']])),
                esc_html((string) $order['number'])
            );
        }

        echo '</tbody></table>';

        return true;
    }

    /**
     * Gasten die een deurtelefoon binnenliet terwijl het kaartje toch niet
     * geldig was: al gebruikt op een andere telefoon, of intussen
     * terugbetaald. Gebeurt als de telefoons geen verbinding hebben, want dan
     * zien ze elkaars scans niet. Achteraf wil je weten wie het was en waar.
     */
    private function renderConflicts(int $eventId): bool
    {
        $conflicts = (new \SmoothEntree\Scan\ScanService())->conflicts($eventId);

        if (! $conflicts) {
            return false;
        }

        echo '<h2>' . esc_html__('Let in, but not valid after all', 'smooth-entree') . '</h2>';
        echo '<p class="smoothentree-muted">'
            . esc_html__('A door phone let these guests in, but the ticket had already been used on another phone or was no longer valid.', 'smooth-entree')
            . ' '
            . esc_html__('This happens when door phones have no connection: until they are back online, they cannot see each other\'s scans.', 'smooth-entree')
            . '</p>';

        echo '<table class="widefat smoothentree-list"><thead><tr>';
        printf(
            '<th>%s</th><th>%s</th><th>%s</th><th>%s</th>',
            esc_html__('Name', 'smooth-entree'),
            esc_html__('Let in', 'smooth-entree'),
            esc_html__('Reason', 'smooth-entree'),
            esc_html__('Order', 'smooth-entree')
        );
        echo '</tr></thead><tbody>';

        foreach ($conflicts as $conflict) {
            printf(
                '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                esc_html('' !== $conflict['name'] ? $conflict['name'] : Codes::forDisplay($conflict['code'])),
                esc_html(self::timeAndDevice($conflict['scanned_at'], $conflict['device'])),
                esc_html(self::conflictReason($conflict)),
                $conflict['order_id'] > 0
                    ? sprintf(
                        '<a href="%s">%s</a>',
                        esc_url(Menu::url('smoothentree-orders', ['order' => $conflict['order_id']])),
                        esc_html__('view', 'smooth-entree')
                    )
                    : ''
            );
        }

        echo '</tbody></table>';

        return true;
    }

    /** "21:14, Telefoon bar". */
    private static function timeAndDevice(?string $utc, string $device): string
    {
        $moment = Clock::utcToLocal((string) $utc);
        $time = null !== $moment ? wp_date('H:i', $moment->getTimestamp()) : '';

        return implode(', ', array_filter([$time, $device], static fn (string $part): bool => '' !== $part));
    }

    /**
     * Waarom het kaartje toch niet geldig was. Dezelfde woorden als op de
     * telefoon, zodat de bardienst en de beheerder hetzelfde lezen.
     *
     * @param array{result:string, first_at:?string, first_device:string, status:string} $conflict
     */
    private static function conflictReason(array $conflict): string
    {
        switch ($conflict['result']) {
            case \SmoothEntree\Scan\ScanService::DUPLICATE:
                $moment = Clock::utcToLocal((string) $conflict['first_at']);

                return sprintf(
                    /* translators: 1: time, 2: name of the door phone */
                    __('Already let in at %1$s on %2$s', 'smooth-entree'),
                    null !== $moment ? wp_date('H:i', $moment->getTimestamp()) : '?',
                    '' !== $conflict['first_device'] ? $conflict['first_device'] : '?'
                );
            case \SmoothEntree\Scan\ScanService::CANCELLED:
                return \SmoothEntree\Orders\TicketStatus::REFUNDED === $conflict['status']
                    ? __('This ticket has been refunded.', 'smooth-entree')
                    : __('This ticket has been cancelled.', 'smooth-entree');
            case \SmoothEntree\Scan\ScanService::NOT_PAID:
                return __('Not paid', 'smooth-entree');
            case \SmoothEntree\Scan\ScanService::WRONG_EVENT:
                return __('Different event', 'smooth-entree');
            default:
                return __('Unknown ticket', 'smooth-entree');
        }
    }
}
