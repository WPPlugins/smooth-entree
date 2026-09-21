<?php

declare(strict_types=1);

namespace SmoothEntree\Frontend;

use SmoothEntree\Cache\NoCache;
use SmoothEntree\Events\EventTable;
use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Orders\OrderStatus;
use SmoothEntree\Orders\TicketRepository;
use SmoothEntree\Support\Assets;
use SmoothEntree\Support\Clock;
use SmoothEntree\Tickets\Codes;
use SmoothEntree\Tickets\QrCode;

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
    }

    public function shortcode(): string
    {
        NoCache::disable();

        $uuid = isset($_GET['order']) ? sanitize_text_field((string) wp_unslash($_GET['order'])) : '';
        $token = isset($_GET['t']) ? sanitize_text_field((string) wp_unslash($_GET['t'])) : '';

        if ('' === $uuid || '' === $token) {
            return $this->notice(__('Use the link in your email to see your tickets.', 'smooth-entree'));
        }

        $order = $this->orders->findByUuid($uuid);

        if (null === $order || ! hash_equals((string) $order['access_token'], $token)) {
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
