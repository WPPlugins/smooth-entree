<?php

declare(strict_types=1);

namespace SmoothEntree\Admin;

use SmoothEntree\Jobs\Scheduler;
use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Orders\OrderStatus;
use SmoothEntree\Orders\TicketRepository;
use SmoothEntree\Orders\TicketStatus;
use SmoothEntree\Payments\PaymentRepository;
use SmoothEntree\Refunds\BulkCancelJob;
use SmoothEntree\Refunds\RefundService;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Money;
use SmoothEntree\Support\Settings;
use SmoothEntree\Tickets\Codes;
use SmoothEntree\Tickets\TicketPdf;

/**
 * Bestellingen bekijken, terugbetalen, mail opnieuw sturen.
 *
 * Bewust geen WP_List_Table: die klasse is officieel geen publieke API en
 * verandert zonder waarschuwing. Een tabel met de hand is hier vijftig regels
 * en gaat niet stuk bij een WordPress-update.
 */
final class OrdersScreen
{
    public function __construct(
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly TicketRepository $tickets = new TicketRepository(),
        private readonly RefundService $refunds = new RefundService(),
    ) {
    }

    public function render(): void
    {
        echo '<div class="wrap smoothentree-admin">';
        Menu::renderNotice();

        $orderId = isset($_GET['order']) ? (int) $_GET['order'] : 0;

        if ($orderId > 0) {
            $this->renderDetail($orderId);
        } else {
            $this->renderList();
        }

        echo '</div>';
    }

    private function renderList(): void
    {
        $search = isset($_GET['s']) ? sanitize_text_field((string) wp_unslash($_GET['s'])) : '';
        $status = isset($_GET['status']) ? sanitize_key((string) wp_unslash($_GET['status'])) : '';
        $eventId = isset($_GET['event_id']) ? (int) $_GET['event_id'] : 0;
        $page = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;

        $result = $this->orders->search(
            [
                'search' => $search,
                'status' => $status,
                'event_id' => $eventId,
                'page' => $page,
                'per_page' => 25,
            ]
        );

        printf(
            '<h1>%s <span class="smoothentree-export">%s</span></h1>',
            esc_html__('Orders', 'smooth-entree'),
            wp_kses_post(Export::links($eventId))
        );

        $this->renderBulkRefund($eventId);
        $this->renderDoorSale();

        echo '<form method="get" class="smoothentree-filters">';
        echo '<input type="hidden" name="page" value="smoothentree-orders">';
        printf(
            '<input type="search" name="s" value="%s" placeholder="%s">',
            esc_attr($search),
            esc_attr__('Name, email or order number', 'smooth-entree')
        );

        echo '<select name="status"><option value="">' . esc_html__('All statuses', 'smooth-entree') . '</option>';
        foreach (OrderStatus::labels() as $value => $label) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr($value),
                selected($status, $value, false),
                esc_html($label)
            );
        }
        echo '</select>';

        echo '<button class="button">' . esc_html__('Search', 'smooth-entree') . '</button>';
        echo '</form>';

        if (! $result['rows']) {
            echo '<p>' . esc_html__('No orders found.', 'smooth-entree') . '</p>';

            return;
        }

        echo '<table class="widefat striped"><thead><tr>';
        foreach (
            [
                __('Number', 'smooth-entree'),
                __('Guest', 'smooth-entree'),
                __('Event', 'smooth-entree'),
                __('Amount', 'smooth-entree'),
                __('Status', 'smooth-entree'),
                __('Email', 'smooth-entree'),
                __('When', 'smooth-entree'),
            ] as $heading
        ) {
            echo '<th>' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';

        foreach ($result['rows'] as $order) {
            $created = Clock::utcToLocal((string) $order['created_at']);

            printf(
                '<tr>'
                . '<td><a href="%s"><strong>%s</strong></a></td>'
                . '<td>%s<br><span class="smoothentree-muted">%s</span></td>'
                . '<td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td>'
                . '</tr>',
                esc_url(Menu::url('smoothentree-orders', ['order' => (int) $order['id']])),
                esc_html((string) $order['number']),
                esc_html((string) $order['buyer_name']),
                esc_html((string) $order['buyer_email']),
                esc_html((string) get_the_title((int) $order['event_id'])),
                esc_html(Money::format((int) $order['total_cents'], (string) $order['currency'])),
                wp_kses_post($this->statusTag((string) $order['status'], $order)),
                wp_kses_post($this->mailTag((string) $order['mail_status'])),
                esc_html(null !== $created ? wp_date('j M H:i', $created->getTimestamp()) : '')
            );
        }

        echo '</tbody></table>';

        $this->renderPagination($result['total'], $page, 25);
    }

    /**
     * Iedereen terugbetalen bij een afgelaste avond.
     *
     * Alleen zichtbaar wanneer je op een avond filtert en die avond ook
     * werkelijk op afgelast staat. Terugbetalen is niet terug te draaien, dus
     * het moet geen knop zijn waar je per ongeluk langs komt.
     */
    private function renderBulkRefund(int $eventId): void
    {
        if ($eventId <= 0) {
            return;
        }

        $event = \SmoothEntree\Events\EventTable::find($eventId);

        if (null === $event) {
            return;
        }

        $job = new BulkCancelJob();
        $state = $job->state($eventId);

        if (null !== $state && null === $state['finished_at']) {
            printf(
                '<div class="notice notice-info"><p>%s</p></div>',
                esc_html(
                    sprintf(
                        /* translators: 1: number handled, 2: total, 3: number failed */
                        __('Refunding in progress: %1$d of %2$d done, %3$d failed. Refresh this page to see the progress.', 'smooth-entree'),
                        (int) $state['done'],
                        (int) $state['total'],
                        (int) $state['failed']
                    )
                )
            );

            return;
        }

        if (null !== $state && null !== $state['finished_at']) {
            printf(
                '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
                esc_html(
                    sprintf(
                        /* translators: 1: number refunded, 2: number failed */
                        __('Refunding done: %1$d refunded, %2$d failed. The failed ones are in the list with a note.', 'smooth-entree'),
                        (int) $state['done'],
                        (int) $state['failed']
                    )
                )
            );

            // Meteen de weg wijzen naar wat met de hand moet. Deze melding is
            // de laatste keer dat de lijst bestaat, want hierna wordt de stand
            // opgeruimd.
            $this->renderFailedList(array_map('intval', (array) ($state['failed_ids'] ?? [])));

            $job->forget($eventId);

            return;
        }

        if ('cancelled' !== $event['status']) {
            return;
        }

        $refundable = $this->orders->search(['event_id' => $eventId, 'status' => OrderStatus::PAID, 'per_page' => 1]);

        if (0 === $refundable['total']) {
            return;
        }

        echo '<div class="notice notice-warning"><p><strong>';
        printf(
            esc_html(
                /* translators: %d: number of orders */
                _n(
                    'This event is cancelled and there is %d paid order open.',
                    'This event is cancelled and there are %d paid orders open.',
                    $refundable['total'],
                    'smooth-entree'
                )
            ),
            (int) $refundable['total']
        );
        echo '</strong></p>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        Menu::printFormFields('order_bulk_refund');
        printf('<input type="hidden" name="event_id" value="%d">', (int) $eventId);
        printf(
            '<p><label>%s<br><textarea name="guest_message" class="large-text" rows="2">%s</textarea></label>'
            . '<span class="smoothentree-muted">%s</span></p>',
            esc_html__('What guests will read', 'smooth-entree'),
            esc_textarea(__('Unfortunately the band cannot make it.', 'smooth-entree')),
            esc_html__('Goes into the email. Leave empty for the standard text only.', 'smooth-entree')
        );
        printf(
            '<p><label>%s<br><input type="text" name="reason" class="regular-text" value="%s"></label></p>',
            esc_html__('Note to self', 'smooth-entree'),
            esc_attr__('Event cancelled', 'smooth-entree')
        );
        printf(
            '<p><button class="button button-primary" data-smoothentree-confirm="%s">%s</button> '
            . '<span class="smoothentree-muted">%s</span></p>',
            esc_attr__('Refund everyone? This cannot be undone.', 'smooth-entree'),
            esc_html__('Refund everyone', 'smooth-entree'),
            esc_html__('Happens in the background, in small steps. The tickets do not go back on sale.', 'smooth-entree')
        );
        echo '</form></div>';
    }

    /**
     * Aan de deur verkopen.
     *
     * Iemand loopt binnen zonder kaartje en legt zes euro op de bar. Zonder
     * dit scherm bestaat die gast nergens: niet in de telling aan de deur, niet
     * in de omzet en niet in de btw-aangifte. Met dit scherm is het drie
     * kliks, en staat hij er net zo in als een gast die online kocht.
     *
     * Een uitklapblok, want dit is niet wat je hier meestal komt doen.
     */
    private function renderDoorSale(): void
    {
        $options = $this->doorSaleOptions();

        if (! $options) {
            return;
        }

        echo '<details class="smoothentree-doorsale"><summary>' . esc_html__('Sell at the door', 'smooth-entree') . '</summary>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        Menu::printFormFields('order_door_sale');
        echo '<p><label>' . esc_html__('Which event and which ticket', 'smooth-entree') . '<br><select name="ticket_type_id">';

        foreach ($options as $group) {
            printf('<optgroup label="%s">', esc_attr($group['label']));

            foreach ($group['types'] as $option) {
                printf(
                    '<option value="%d">%s</option>',
                    (int) $option['id'],
                    esc_html($option['label'])
                );
            }

            echo '</optgroup>';
        }

        echo '</select></label></p>';

        printf(
            '<p><label>%s <input type="number" name="qty" value="1" min="1" max="20" style="width:5em"></label>'
            . ' <label style="margin-left:14px">%s <input type="text" name="buyer_name" class="regular-text"'
            . ' placeholder="%s"></label></p>',
            esc_html__('Quantity', 'smooth-entree'),
            esc_html__('Name (optional)', 'smooth-entree'),
            esc_attr__('At the door', 'smooth-entree')
        );

        printf(
            '<p><label>%s <input type="email" name="buyer_email" class="regular-text" placeholder="%s"></label>'
            . ' <span class="smoothentree-muted">%s</span></p>',
            esc_html__('Email address (optional)', 'smooth-entree'),
            esc_attr__('only if the guest wants to receive their ticket', 'smooth-entree'),
            esc_html__('Leaving it empty means no email.', 'smooth-entree')
        );

        printf(
            '<p><label><input type="radio" name="method" value="cash" checked> %s</label>'
            . ' <label style="margin-left:14px"><input type="radio" name="method" value="card"> %s</label></p>',
            esc_html__('Cash', 'smooth-entree'),
            esc_html__('Card', 'smooth-entree')
        );

        printf(
            '<p><label><input type="checkbox" name="admit" value="1" checked> %s</label></p>',
            esc_html__('Check in right away (counts at the door)', 'smooth-entree')
        );

        printf(
            '<p><button class="button button-primary">%s</button> <span class="smoothentree-muted">%s</span></p>',
            esc_html__('Sell', 'smooth-entree'),
            esc_html__('No email is sent; the guest is standing right in front of you.', 'smooth-entree')
        );

        echo '</form></details>';
    }

    /**
     * Wat je aan de bar kunt verkopen: de avond van vanavond en alles wat
     * nog komt, per avond gegroepeerd.
     *
     * Vanavond ook als hij al begonnen is: dan lopen juist de mensen zonder
     * kaartje binnen. Eerst stonden hier de eerstvolgende twintig avonden
     * vanaf nu, en dan verdween de avond van vanavond op het moment dat de
     * band begon. En niet alleen vanavond, want aan de bar wordt ook gevraagd
     * of er alvast een kaartje voor volgende zondag kan.
     *
     * @return array<int, array{label:string, types:array<int, array{id:int, label:string}>}>
     */
    private function doorSaleOptions(): array
    {
        $types = new \SmoothEntree\Tickets\TicketTypeRepository();
        $groups = [];

        $since = \SmoothEntree\Support\Clock::now()->modify(
            sprintf('-%d hours', \SmoothEntree\Tickets\TicketTypeRepository::DOOR_HOURS_AFTER_START)
        );

        $events = \SmoothEntree\Events\EventQuery::upcoming(
            [
                'from' => \SmoothEntree\Support\Clock::sql($since),
                'status' => ['scheduled'],
                'limit' => 200,
            ]
        );

        foreach ($events as $event) {
            if (! \SmoothEntree\Tickets\TicketTypeRepository::isOnSaleAtDoor([], $event)) {
                continue;
            }

            $eventId = (int) $event['post_id'];
            $start = \SmoothEntree\Support\Clock::utcToLocal((string) $event['start_utc']);
            $options = [];

            foreach ($types->forEvent($eventId) as $type) {
                $options[] = [
                    'id' => (int) $type['id'],
                    'label' => sprintf(
                        '%s, %s',
                        (string) $type['name'],
                        0 === (int) $type['price_cents']
                            ? __('Free', 'smooth-entree')
                            : Money::format((int) $type['price_cents'], (string) ($type['currency'] ?: 'EUR'))
                    ),
                ];
            }

            if ($options) {
                $groups[] = [
                    'label' => trim(
                        sprintf(
                            '%s %s',
                            null !== $start ? wp_date('D j M H:i', $start->getTimestamp()) : '',
                            get_the_title($eventId)
                        )
                    ),
                    'types' => $options,
                ];
            }
        }

        return $groups;
    }

    /**
     * De bestellingen die met de hand terugbetaald moeten worden, met een link
     * erbij. Zonder die links is "de mislukte staan in de lijst" bij honderd
     * bestellingen geen antwoord maar een zoekopdracht.
     *
     * @param array<int, int> $orderIds
     */
    private function renderFailedList(array $orderIds): void
    {
        if (! $orderIds) {
            return;
        }

        $links = [];

        foreach ($orderIds as $orderId) {
            $order = $this->orders->find($orderId);

            if (null === $order) {
                continue;
            }

            $links[] = sprintf(
                '<a href="%s">%s</a>',
                esc_url(Menu::url('smoothentree-orders', ['order' => $orderId])),
                esc_html((string) $order['number'])
            );
        }

        if (! $links) {
            return;
        }

        printf(
            '<div class="notice notice-warning"><p>%s %s</p></div>',
            esc_html__('These need to be done by hand:', 'smooth-entree'),
            wp_kses_post(implode(', ', $links))
        );
    }

    /**
     * De status van een terugbetaling in gewone taal. Zonder dit staat er
     * "applied" op het scherm van een cafehouder.
     */
    /**
     * Het blokje waarmee je een bestelling met de hand op betaald zet.
     *
     * Staat alleen bij bestellingen waar dat kan: in afwachting of verlopen.
     *
     * @param array<string, mixed> $order
     */
    private function renderMarkPaidBox(array $order): void
    {
        $status = (string) $order['status'];

        if (! in_array($status, [OrderStatus::PENDING, OrderStatus::EXPIRED], true)) {
            return;
        }

        echo '<h2>' . esc_html__('Paid after all', 'smooth-entree') . '</h2>';

        if (\SmoothEntree\Payments\PayLater::isDeferred($order)) {
            printf(
                '<p><strong>%s</strong></p>',
                esc_html(
                    ! empty($order['pay_at_door'])
                        ? __('This guest could not pay online because of a fault at the payment service, and pays at the door. Mark it here when they have paid.', 'smooth-entree')
                        : __('This guest could not pay because of a fault at the payment service. Their place is reserved, and they get a payment link by email as soon as paying works again.', 'smooth-entree')
                )
            );
        }
        printf(
            '<p class="smoothentree-muted">%s</p>',
            esc_html__(
                'For money that came in outside the plugin: a bank transfer, cash afterwards, or a provider notification that never arrived. The guest then simply gets their tickets.',
                'smooth-entree'
            )
        );

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        Menu::printFormFields('order_mark_paid');
        printf('<input type="hidden" name="order_id" value="%d">', (int) $order['id']);
        printf(
            '<p><input type="text" name="paid_note" class="regular-text" placeholder="%s"></p>',
            esc_attr__('Note, for example: bank transfer 4 Sep', 'smooth-entree')
        );
        printf('<p><button class="button">%s</button></p>', esc_html__('Mark as paid', 'smooth-entree'));
        echo '</form>';
    }

    /**
     * Met de hand op betaald zetten.
     *
     * Voor het geval dat de gast wel betaald heeft maar de melding van de
     * provider nooit aankwam, of voor geld dat buiten de plugin om binnenkomt:
     * een overboeking, of iemand die na afloop van zijn reservering alsnog
     * contant afrekent. Zonder dit blijft de enige uitweg de bestelling
     * opnieuw laten maken, en dan raakt de gast zijn plek kwijt.
     */
    private function handleMarkPaid(int $orderId): string
    {
        $order = $this->orders->find($orderId);

        if (null === $order) {
            return Menu::notice('smoothentree-orders', __('Order not found.', 'smooth-entree'), 'error');
        }

        $note = isset($_POST['paid_note']) ? sanitize_text_field((string) wp_unslash($_POST['paid_note'])) : '';

        // Alleen een eigen betaalregel maken als er nog geen betaling is.
        // Staat er een betaling van de provider bij, dan blijft die staan: die
        // is het bewijs, deze knop is alleen de menselijke beslissing.
        if (null === (new \SmoothEntree\Payments\PaymentRepository())->latestForOrder($orderId)) {
            (new \SmoothEntree\Payments\PaymentSync())->start($orderId, 'manual', true);
        }

        $this->orders->update(
            $orderId,
            [
                'admin_note' => '' !== $note
                    ? $note
                    : __('Marked as paid by hand', 'smooth-entree'),
            ]
        );

        (new \SmoothEntree\Orders\OrderService())->transition($orderId, OrderStatus::PAID);

        // Niet op de uitkomst van de overgang afgaan maar op wat er staat: de
        // interne betaalmethode zet de bestelling zelf al op betaald, en dan
        // is de overgang daarna een no-op. Dat is geen fout.
        $fresh = $this->orders->find($orderId);
        $ok = null !== $fresh && OrderStatus::PAID === (string) $fresh['status'];

        return Menu::notice(
            'smoothentree-orders',
            $ok
                ? __('Marked as paid. The tickets are being sent now.', 'smooth-entree')
                : __('That was not possible: this order already has a different status.', 'smooth-entree'),
            $ok ? 'success' : 'error',
            ['order' => $orderId]
        );
    }

    /**
     * Een verkoop aan de deur: bestelling maken, meteen op betaald zetten met
     * de interne methode, en desgewenst meteen binnenlaten.
     */
    private function handleDoorSale(): string
    {
        $typeId = isset($_POST['ticket_type_id']) ? (int) $_POST['ticket_type_id'] : 0;
        $qty = isset($_POST['qty']) ? max(1, min(20, (int) $_POST['qty'])) : 1;
        $name = isset($_POST['buyer_name']) ? sanitize_text_field((string) wp_unslash($_POST['buyer_name'])) : '';
        $email = isset($_POST['buyer_email']) ? sanitize_email((string) wp_unslash($_POST['buyer_email'])) : '';
        $method = isset($_POST['method']) && 'card' === $_POST['method'] ? 'card' : 'cash';
        $admit = ! empty($_POST['admit']);

        $type = (new \SmoothEntree\Tickets\TicketTypeRepository())->find($typeId);

        if (null === $type) {
            return Menu::notice('smoothentree-orders', __('That ticket no longer exists.', 'smooth-entree'), 'error');
        }

        if ('' !== $email && ! is_email($email)) {
            return Menu::notice('smoothentree-orders', __('That email address is not valid.', 'smooth-entree'), 'error');
        }

        $result = (new \SmoothEntree\Orders\Checkout())->create(
            [
                'event_id' => (int) $type['event_id'],
                'items' => [['ticket_type_id' => $typeId, 'qty' => $qty]],
                // Zonder e-mailadres kan de checkout niets, en een adres
                // verzinnen dat bestaat is erger dan een adres dat duidelijk
                // nergens heen gaat.
                'buyer' => [
                    'name' => '' !== $name ? $name : __('At the door', 'smooth-entree'),
                    'email' => $email,
                ],
                'source' => 'admin',
            ]
        );

        if (! $result->ok) {
            return Menu::notice('smoothentree-orders', $result->message, 'error');
        }

        $orderId = $result->orderId;

        // Lukt de interne betaling niet, dan blijft de bestelling in afwachting
        // staan in plaats van betaald te heten zonder dat er ergens een
        // betaalregel is. Dan klopt de kas straks niet met de administratie.
        $payment = (new \SmoothEntree\Payments\PaymentSync())->start($orderId, 'manual', true);

        if (empty($payment['ok'])) {
            return Menu::notice(
                'smoothentree-orders',
                (string) ($payment['error'] ?: __('The sale could not be recorded.', 'smooth-entree')),
                'error',
                ['order' => $orderId]
            );
        }

        $this->orders->update(
            $orderId,
            [
                'admin_note' => 'cash' === $method
                    ? __('At the door, cash', 'smooth-entree')
                    : __('At the door, card', 'smooth-entree'),
            ]
        );

        (new \SmoothEntree\Orders\OrderService())->transition($orderId, OrderStatus::PAID);

        $binnen = $admit ? $this->admitOrder($orderId, (int) $type['event_id']) : 0;

        return Menu::notice(
            'smoothentree-orders',
            $admit
                ? sprintf(
                    /* translators: 1: number of tickets, 2: number checked in */
                    __('%1$d ticket(s) sold, %2$d checked in right away.', 'smooth-entree'),
                    $qty,
                    $binnen
                )
                : sprintf(
                    /* translators: %d: number of tickets */
                    __('%d ticket(s) sold.', 'smooth-entree'),
                    $qty
                ),
            'success',
            ['order' => $orderId]
        );
    }

    /** Geeft terug hoeveel kaartjes er daadwerkelijk binnengelaten zijn. */
    private function admitOrder(int $orderId, int $eventId): int
    {
        $devices = new \SmoothEntree\Scan\Devices();
        $device = ['id' => $devices->internalId(), 'event_scope' => null];
        $service = new \SmoothEntree\Scan\ScanService();
        $binnen = 0;

        foreach ($this->tickets->forOrder($orderId) as $ticket) {
            $outcome = $service->processOne(
                [
                    'client_scan_id' => \SmoothEntree\Support\Uuid::v4(),
                    'code' => (string) $ticket['code'],
                    'scanned_at' => \SmoothEntree\Support\Clock::sql(),
                    'offline' => false,
                ],
                $device,
                $eventId
            );

            if ('ok' === ($outcome['result'] ?? '')) {
                $binnen++;
            }
        }

        return $binnen;
    }

    private static function refundLabel(string $status): string
    {
        return match ($status) {
            'applied', 'refunded' => __('refunded', 'smooth-entree'),
            'pending', 'processing' => __('in progress', 'smooth-entree'),
            'failed' => __('failed', 'smooth-entree'),
            default => $status,
        };
    }

    private function renderDetail(int $orderId): void
    {
        $order = $this->orders->find($orderId);

        if (null === $order) {
            echo '<h1>' . esc_html__('Order not found', 'smooth-entree') . '</h1>';

            // Zonder deze regel is dit een doodlopend scherm: geen bestelling,
            // geen weg terug, alleen het menu links.
            printf(
                '<p><a href="%s">&larr; %s</a></p>',
                esc_url(Menu::url('smoothentree-orders')),
                esc_html__('back to the list', 'smooth-entree')
            );

            return;
        }

        $tickets = $this->tickets->forOrder($orderId);
        $lines = $this->orders->lines($orderId);
        $payments = (new PaymentRepository())->forOrder($orderId);
        $refunds = $this->refunds->forOrder($orderId);

        printf(
            '<h1>%s <span class="smoothentree-muted">%s</span></h1>',
            esc_html((string) $order['number']),
            wp_kses_post($this->statusTag((string) $order['status'], $order))
        );

        printf(
            '<p><a href="%s">&larr; %s</a></p>',
            esc_url(Menu::url('smoothentree-orders')),
            esc_html__('back to the list', 'smooth-entree')
        );

        echo '<div class="smoothentree-cols">';

        // --- linkerkolom: wat er gekocht is -------------------------------
        echo '<div class="smoothentree-col">';
        echo '<h2>' . esc_html__('Order', 'smooth-entree') . '</h2>';
        echo '<table class="widefat"><tbody>';

        foreach ($lines as $line) {
            printf(
                '<tr><td>%d&times; %s</td><td style="text-align:right">%s</td></tr>',
                (int) $line['qty'],
                esc_html((string) $line['description']),
                esc_html(Money::format((int) $line['total_cents'], (string) $order['currency']))
            );
        }

        printf(
            '<tr><td><strong>%s</strong></td><td style="text-align:right"><strong>%s</strong></td></tr>',
            esc_html__('Total', 'smooth-entree'),
            esc_html(Money::format((int) $order['total_cents'], (string) $order['currency']))
        );

        printf(
            '<tr><td>%s</td><td style="text-align:right">%s</td></tr>',
            esc_html__('of which VAT', 'smooth-entree'),
            esc_html(Money::format((int) $order['vat_cents'], (string) $order['currency']))
        );

        if ((int) $order['refunded_cents'] > 0) {
            printf(
                '<tr><td>%s</td><td style="text-align:right">-%s</td></tr>',
                esc_html__('refunded', 'smooth-entree'),
                esc_html(Money::format((int) $order['refunded_cents'], (string) $order['currency']))
            );
        }

        echo '</tbody></table>';

        echo '<h2>' . esc_html__('Tickets', 'smooth-entree') . '</h2>';
        echo '<table class="widefat striped"><tbody>';

        $seatPlan = \SmoothEntree\Tickets\SeatPlan::forEvent((int) $order['event_id']);
        $seatedTypes = \SmoothEntree\Tickets\SeatPlan::seatedTypes($seatPlan);

        foreach ($tickets as $ticket) {
            $checkedIn = Clock::utcToLocal((string) $ticket['checked_in_at']);

            printf(
                '<tr><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                esc_html(Codes::forDisplay((string) $ticket['code'])),
                esc_html((string) ($ticket['attendee_name'] ?? '')),
                $this->seatCell($ticket, $seatedTypes), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- seatCell escapet alles zelf.
                esc_html(TicketStatus::label((string) $ticket['status'])),
                esc_html(null !== $checkedIn ? wp_date('j M H:i', $checkedIn->getTimestamp()) : '')
            );
        }

        echo '</tbody></table>';
        echo '</div>';

        // --- rechterkolom: wat je ermee kunt doen -------------------------
        echo '<div class="smoothentree-col">';

        echo '<h2>' . esc_html__('Guest', 'smooth-entree') . '</h2>';
        printf(
            '<p><strong>%s</strong><br>%s<br>%s</p>',
            esc_html((string) $order['buyer_name']),
            esc_html((string) $order['buyer_email']),
            esc_html((string) ($order['buyer_phone'] ?? ''))
        );

        $this->renderMarkPaidBox($order);
        $this->renderMailBox($order);
        $this->renderRefundBox($order, $tickets);

        if ($payments) {
            echo '<h2>' . esc_html__('Payment', 'smooth-entree') . '</h2><ul class="smoothentree-list">';
            foreach ($payments as $payment) {
                printf(
                    '<li>%s &middot; %s &middot; <code>%s</code></li>',
                    esc_html((string) $payment['gateway']),
                    esc_html((string) $payment['status']),
                    esc_html((string) $payment['gateway_payment_id'])
                );
            }
            echo '</ul>';
        }

        if ($refunds) {
            echo '<h2>' . esc_html__('Refunds', 'smooth-entree') . '</h2><ul class="smoothentree-list">';
            foreach ($refunds as $refund) {
                printf(
                    '<li>%s &middot; %s</li>',
                    esc_html(Money::format((int) $refund['amount_cents'], (string) $order['currency'])),
                    esc_html(self::refundLabel((string) $refund['status']))
                );
            }
            echo '</ul>';
        }

        echo '</div></div>';
    }

    /** @param array<string, mixed> $order */
    private function renderMailBox(array $order): void
    {
        $ticketsUrl = add_query_arg(
            ['order' => (string) $order['uuid'], 't' => (string) $order['access_token']],
            (string) get_permalink(Settings::pageId('tickets'))
        );

        echo '<h2>' . esc_html__('Ticket delivery', 'smooth-entree') . '</h2>';

        printf(
            '<p>%s %s</p>',
            esc_html__('Email status:', 'smooth-entree'),
            wp_kses_post($this->mailTag((string) $order['mail_status']))
        );

        echo '<p class="smoothentree-muted">' . esc_html__('This link works without logging in. Handy to send through a messaging app if the email does not arrive.', 'smooth-entree') . '</p>';
        printf('<p><input type="text" class="widefat" readonly value="%s" data-smoothentree-select></p>', esc_attr($ticketsUrl));

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        Menu::printFormFields('order_resend_mail');
        printf('<input type="hidden" name="order_id" value="%d">', (int) $order['id']);
        printf(
            '<p><input type="email" name="email" class="widefat" value="%s"></p>',
            esc_attr((string) $order['buyer_email'])
        );
        echo '<button class="button">' . esc_html__('Email tickets (again)', 'smooth-entree') . '</button>';
        echo '</form>';

        // Ook als de zaak geen pdf meestuurt: om voor iemand aan de bar een
        // kaartje te printen.
        printf(
            '<p><a class="button" href="%s" target="_blank" rel="noopener">%s</a></p>',
            esc_url(
                wp_nonce_url(
                    admin_url('admin-post.php?action=smoothentree_order_pdf&order_id=' . (int) $order['id']),
                    'smoothentree_order_pdf_' . (int) $order['id']
                )
            ),
            esc_html__('Open the tickets as a PDF', 'smooth-entree')
        );
    }

    /** De kaartjes van een bestelling als pdf, via admin-post.php. */
    public static function downloadPdf(): void
    {
        $orderId = isset($_GET['order_id']) ? absint(wp_unslash($_GET['order_id'])) : 0;

        if (! current_user_can(Menu::CAPABILITY)) {
            wp_die(esc_html__('You do not have access to this.', 'smooth-entree'));
        }

        check_admin_referer('smoothentree_order_pdf_' . $orderId);

        $pdf = (new TicketPdf())->forOrder($orderId);

        if (null === $pdf) {
            wp_die(esc_html__('There are no valid tickets for this order.', 'smooth-entree'));
        }

        $order = (new OrderRepository())->find($orderId);
        TicketPdf::send($pdf, TicketPdf::filename((string) ($order['number'] ?? $orderId)));
    }

    /**
     * @param array<string, mixed> $order
     * @param array<int, array<string, mixed>> $tickets
     */
    private function renderRefundBox(array $order, array $tickets): void
    {
        if (! in_array((string) $order['status'], [OrderStatus::PAID, OrderStatus::PARTIALLY_REFUNDED], true)) {
            return;
        }

        $refundable = array_values(
            array_filter(
                $tickets,
                static fn (array $t): bool => in_array(
                    (string) $t['status'],
                    [TicketStatus::VALID, TicketStatus::USED],
                    true
                )
            )
        );

        if (! $refundable) {
            return;
        }

        echo '<h2>' . esc_html__('Refund', 'smooth-entree') . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        Menu::printFormFields('order_refund');
        printf('<input type="hidden" name="order_id" value="%d">', (int) $order['id']);

        echo '<p>' . esc_html__('Choose what to refund. Ticking nothing means the whole order.', 'smooth-entree') . '</p>';

        $binnen = false;

        foreach ($refundable as $ticket) {
            $gescand = TicketStatus::USED === (string) $ticket['status'];
            $binnen = $binnen || $gescand;

            printf(
                '<label class="smoothentree-check"><input type="checkbox" name="tickets[]" value="%d"> <code>%s</code> %s%s</label>',
                (int) $ticket['id'],
                esc_html(Codes::forDisplay((string) $ticket['code'])),
                esc_html((string) ($ticket['attendee_name'] ?? '')),
                $gescand ? ' <span class="smoothentree-muted">' . esc_html__('(already checked in)', 'smooth-entree') . '</span>' : ''
            );
        }

        printf(
            '<p><input type="text" name="reason" class="widefat" placeholder="%s"></p>',
            esc_attr__('Reason (for yourself)', 'smooth-entree')
        );

        echo '<label class="smoothentree-check"><input type="checkbox" name="restock" value="1" checked> '
            . esc_html__('Tickets back on sale', 'smooth-entree') . '</label>';

        // Bij een gast die al binnen is doet dit vinkje meer dan de voorraad:
        // het bepaalt of zijn plek vrijkomt en zijn kaartje aan de deur nog
        // werkt. Dat hoort erbij te staan op het moment dat je het aanvinkt.
        if ($binnen) {
            echo '<p class="smoothentree-muted">'
                . esc_html__('For a guest who is already inside: on means their place becomes free and their ticket no longer works at the door. Off means they stay and keep their place.', 'smooth-entree')
                . '</p>';
        }

        echo '<p class="smoothentree-muted">'
            . esc_html__('You do not get the payment provider\'s transaction costs back; those stay with the venue.', 'smooth-entree')
            . '</p>';

        echo '<button class="button button-primary">' . esc_html__('Refund', 'smooth-entree') . '</button>';
        echo '</form>';
    }

    /**
     * De stoel van een kaartje, met een keuzelijst om de gast te verplaatsen:
     * een stel dat toch naast elkaar wil, of iemand die niet goed ter been is.
     * Alleen bij een kaartje dat meetelt; een terugbetaald kaartje laat
     * alleen zien waar het zat.
     *
     * @param array<string, mixed> $ticket
     * @param array<int, int> $seatedTypes
     */
    private function seatCell(array $ticket, array $seatedTypes): string
    {
        $label = \SmoothEntree\Tickets\Seats::label($ticket);
        $active = in_array((string) $ticket['status'], [TicketStatus::VALID, TicketStatus::USED, TicketStatus::PENDING], true);

        if (! $active || ! in_array((int) $ticket['ticket_type_id'], $seatedTypes, true)) {
            return esc_html($label);
        }

        $free = \SmoothEntree\Tickets\Seats::freeFor((int) $ticket['event_id'], (int) $ticket['ticket_type_id']);

        if ('' === $label) {
            $label = __('no seat', 'smooth-entree');
        }

        if (! $free) {
            return esc_html($label);
        }

        ob_start();
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="smoothentree-inline-form">';
        Menu::printFormFields('order_move_seat');
        printf('<input type="hidden" name="order_id" value="%d"><input type="hidden" name="ticket_id" value="%d">', (int) $ticket['order_id'], (int) $ticket['id']);
        printf('<strong>%s</strong> ', esc_html($label));
        printf('<select name="seat" aria-label="%s"><option value="">%s</option>', esc_attr__('Move to seat', 'smooth-entree'), esc_html__('Move to...', 'smooth-entree'));
        foreach ($free as $key => $name) {
            printf('<option value="%s">%s</option>', esc_attr($key), esc_html($name));
        }
        echo '</select> <button class="button button-small">' . esc_html__('Move', 'smooth-entree') . '</button></form>';

        return (string) ob_get_clean();
    }

    /** Verwerkt de formulieren van dit scherm. */
    public function handle(string $task): string
    {
        $orderId = isset($_POST['order_id']) ? (int) $_POST['order_id'] : 0;

        if ('order_move_seat' === $task) {
            // phpcs:disable WordPress.Security.NonceVerification.Missing -- Menu controleert de nonce voordat het een order_-taak doorgeeft.
            $ticketId = isset($_POST['ticket_id']) ? (int) $_POST['ticket_id'] : 0;
            $seat = isset($_POST['seat']) ? sanitize_text_field((string) wp_unslash($_POST['seat'])) : '';
            // phpcs:enable WordPress.Security.NonceVerification.Missing
            $ticket = (new \SmoothEntree\Orders\TicketRepository())->find($ticketId);

            if (null === $ticket || (int) $ticket['order_id'] !== $orderId || '' === $seat) {
                return Menu::notice('smoothentree-orders', __('Choose a seat first.', 'smooth-entree'), 'error', ['order' => $orderId]);
            }

            $error = \SmoothEntree\Tickets\Seats::move($ticketId, $seat);

            return Menu::notice(
                'smoothentree-orders',
                '' === $error
                    ? __('The guest has a new seat. Send the tickets again so the email shows it.', 'smooth-entree')
                    : __('That seat is no longer free. Choose another one.', 'smooth-entree'),
                '' === $error ? 'success' : 'error',
                ['order' => $orderId]
            );
        }

        if ('order_refund' === $task) {
            $ticketIds = array_map('absint', (array) wp_unslash($_POST['tickets'] ?? []));
            $reason = isset($_POST['reason']) ? sanitize_text_field((string) wp_unslash($_POST['reason'])) : '';
            $restock = ! empty($_POST['restock']);

            $result = $this->refunds->refund($orderId, $ticketIds, $reason, $restock);

            return Menu::notice(
                'smoothentree-orders',
                $result['message'],
                $result['ok'] ? 'success' : 'error',
                ['order' => $orderId]
            );
        }

        if ('order_mark_paid' === $task) {
            return $this->handleMarkPaid($orderId);
        }

        if ('order_door_sale' === $task) {
            return $this->handleDoorSale();
        }

        if ('order_bulk_refund' === $task) {
            $eventId = isset($_POST['event_id']) ? (int) $_POST['event_id'] : 0;
            $reason = isset($_POST['reason']) ? sanitize_text_field((string) wp_unslash($_POST['reason'])) : '';

            $guestMessage = isset($_POST['guest_message'])
                ? sanitize_textarea_field((string) wp_unslash($_POST['guest_message']))
                : '';

            (new BulkCancelJob())->start($eventId, $reason, $guestMessage);

            return Menu::notice(
                'smoothentree-orders',
                __('Refund started. Refresh the page to see the progress.', 'smooth-entree'),
                'success',
                ['event_id' => $eventId]
            );
        }

        if ('order_resend_mail' === $task) {
            $email = isset($_POST['email']) ? sanitize_email((string) wp_unslash($_POST['email'])) : '';

            if (is_email($email)) {
                $this->orders->update($orderId, ['buyer_email' => $email, 'mail_status' => 'queued']);
            }

            // Rechtstreeks versturen in plaats van in de wachtrij: de
            // beheerder staat te wachten en wil nu weten of het lukt.
            Scheduler::runDueFor($orderId);

            $order = $this->orders->find($orderId);
            $ok = null !== $order && 'sent' === $order['mail_status'];

            return Menu::notice(
                'smoothentree-orders',
                $ok
                    ? __('Email sent.', 'smooth-entree')
                    : __('Sending failed. Check the Health screen to see what is wrong with email.', 'smooth-entree'),
                $ok ? 'success' : 'error',
                ['order' => $orderId]
            );
        }

        return Menu::url('smoothentree-orders');
    }

    private function renderPagination(int $total, int $page, int $perPage): void
    {
        $pages = (int) ceil($total / $perPage);

        if ($pages <= 1) {
            return;
        }

        echo '<div class="tablenav"><div class="tablenav-pages">';
        echo wp_kses_post(
            (string) paginate_links(
                [
                    'base' => add_query_arg('paged', '%#%'),
                    'format' => '',
                    'current' => $page,
                    'total' => $pages,
                ]
            )
        );
        echo '</div></div>';
    }

    /** @param array<string, mixed> $order */
    private function statusTag(string $status, array $order = []): string
    {
        $kind = match ($status) {
            OrderStatus::PAID => 'good',
            OrderStatus::PENDING => 'wait',
            OrderStatus::REFUNDED, OrderStatus::CANCELLED, OrderStatus::EXPIRED => 'bad',
            default => 'neutral',
        };

        $tag = sprintf(
            '<span class="smoothentree-tag is-%s">%s</span>',
            esc_attr($kind),
            esc_html(OrderStatus::label($status))
        );

        // Betalen lukte niet door een storing: zeggen waar de gast op wacht,
        // of dat hij aan de deur betaalt.
        if (\SmoothEntree\Payments\PayLater::isDeferred($order)) {
            $tag .= ' ' . sprintf(
                '<span class="smoothentree-tag is-%s">%s</span>',
                ! empty($order['pay_at_door']) ? 'bad' : 'wait',
                esc_html(! empty($order['pay_at_door']) ? __('pays at the door', 'smooth-entree') : __('waiting to pay', 'smooth-entree'))
            );
        }

        return $tag;
    }

    private function mailTag(string $status): string
    {
        $labels = [
            'none' => __('not yet', 'smooth-entree'),
            'queued' => __('queued', 'smooth-entree'),
            'sent' => __('sent', 'smooth-entree'),
            'delivered' => __('delivered', 'smooth-entree'),
            'failed' => __('failed', 'smooth-entree'),
            'bounced' => __('bounced', 'smooth-entree'),
        ];

        $kind = in_array($status, ['failed', 'bounced'], true)
            ? 'bad'
            : (in_array($status, ['sent', 'delivered'], true) ? 'good' : 'neutral');

        return sprintf(
            '<span class="smoothentree-tag is-%s">%s</span>',
            esc_attr($kind),
            esc_html($labels[$status] ?? $status)
        );
    }
}
