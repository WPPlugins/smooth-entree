<?php

declare(strict_types=1);

namespace SmoothEntree\Frontend;

use SmoothEntree\Cache\NoCache;
use SmoothEntree\Events\EventTable;
use SmoothEntree\Mail\Branding;
use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Orders\OrderStatus;
use SmoothEntree\Orders\TicketRepository;
use SmoothEntree\Support\Assets;
use SmoothEntree\Support\Clock;
use SmoothEntree\Tickets\Codes;
use SmoothEntree\Tickets\QrCode;
use SmoothEntree\Tickets\TicketPdf;

/**
 * De kaartjespagina met een token in de link.
 *
 * Dit is het vangnet voor de mail die niet aankomt: de beheerder kan deze link
 * uit het orderscherm kopieren en via WhatsApp sturen. Voor een cafe is dat
 * geen randgeval maar wekelijkse praktijk.
 *
 * Serverside gerenderd (in tegenstelling tot de bedankt-pagina), want hier is
 * de status allang bekend en hoeft er niets gepollt te worden.
 */
final class MyTicketsPage
{
    public function __construct(
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly TicketRepository $tickets = new TicketRepository(),
    ) {
    }

    public function register(): void
    {
        add_shortcode('smoothentree_tickets', [$this, 'shortcode']);
        add_action('template_redirect', [$this, 'maybeSendPdf']);
    }

    /**
     * De kaartjes als pdf, op hetzelfde adres als de pagina met
     * &smoothentree_pdf=1 erachter. Dezelfde controle als de pagina zelf: wie
     * de link uit de mail heeft, mag de kaartjes zien, en verder niemand.
     */
    public function maybeSendPdf(): void
    {
        if (! isset($_GET['smoothentree_pdf']) || ! Branding::attachPdf()) {
            return;
        }

        $order = $this->orderFromLink();

        if (null === $order || ! OrderStatus::grantsAccess((string) $order['status'])) {
            return;
        }

        $pdf = (new TicketPdf())->forOrder((int) $order['id']);

        if (null !== $pdf) {
            TicketPdf::send($pdf, TicketPdf::filename((string) $order['number']));
        }
    }

    /**
     * De bestelling uit ?order=&t=, of null als die er niet is of het token
     * niet klopt.
     *
     * @return array<string, mixed>|null
     */
    private function orderFromLink(): ?array
    {
        $uuid = isset($_GET['order']) ? sanitize_text_field((string) wp_unslash($_GET['order'])) : '';
        $token = isset($_GET['t']) ? sanitize_text_field((string) wp_unslash($_GET['t'])) : '';

        if ('' === $uuid || '' === $token) {
            return null;
        }

        $order = $this->orders->findByUuid($uuid);

        return null !== $order && hash_equals((string) $order['access_token'], $token) ? $order : null;
    }

    public function shortcode(): string
    {
        $misplaced = EditorHint::misplacedShortcode('smoothentree_tickets');

        if (null !== $misplaced) {
            return $misplaced;
        }

        NoCache::disable();

        if (empty($_GET['order']) || empty($_GET['t'])) {
            return $this->notice(__('Use the link in your email to see your tickets.', 'smooth-entree'));
        }

        $order = $this->orderFromLink();

        if (null === $order) {
            return $this->notice(__('This link is no longer valid.', 'smooth-entree'));
        }

        if (! OrderStatus::grantsAccess((string) $order['status'])) {
            return $this->notice($this->statusText((string) $order['status']));
        }

        wp_enqueue_style('smoothentree-front', Assets::url('assets/front.css'), [], Assets::version('assets/front.css'));

        $eventId = (int) $order['event_id'];
        $event = EventTable::find($eventId);

        $tickets = [];
        foreach ($this->tickets->forOrder((int) $order['id']) as $ticket) {
            if (! in_array((string) $ticket['status'], ['valid', 'used'], true)) {
                continue;
            }

            $tickets[] = [
                'code' => (string) $ticket['code'],
                'display_code' => Codes::forDisplay((string) $ticket['code']),
                'qr' => QrCode::dataUri((string) $ticket['code'], 10),
                'attendee' => (string) ($ticket['attendee_name'] ?? ''),
                'seat' => \SmoothEntree\Tickets\Seats::label($ticket),
                'used' => 'used' === $ticket['status'],
            ];
        }

        return TemplateLoader::capture(
            'checkout/my-tickets.php',
            [
                'order' => $order,
                'event_title' => (string) get_the_title($eventId),
                'event_url' => (string) get_permalink($eventId),
                'start' => null !== $event ? Clock::utcToLocal((string) $event['start_utc']) : null,
                'cancelled' => null !== $event && 'cancelled' === $event['status'],
                'tickets' => $tickets,
                'pdf_url' => Branding::attachPdf()
                    ? add_query_arg(
                        ['order' => (string) $order['uuid'], 't' => (string) $order['access_token'], 'smoothentree_pdf' => '1'],
                        (string) get_permalink()
                    )
                    : '',
            ]
        );
    }

    private function statusText(string $status): string
    {
        return match ($status) {
            OrderStatus::PENDING => __('This order has not been paid yet.', 'smooth-entree'),
            OrderStatus::EXPIRED => __('This reservation has expired.', 'smooth-entree'),
            OrderStatus::REFUNDED => __('This order has been refunded.', 'smooth-entree'),
            OrderStatus::CANCELLED => __('This order has been cancelled.', 'smooth-entree'),
            default => __('There are no valid tickets for this order.', 'smooth-entree'),
        };
    }

    private function notice(string $text): string
    {
        return '<div class="smoothentree-status"><p>' . esc_html($text) . '</p></div>';
    }
}
