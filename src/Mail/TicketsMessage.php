<?php

declare(strict_types=1);

namespace SmoothEntree\Mail;

use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Orders\TicketRepository;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Money;
use SmoothEntree\Support\Settings;
use SmoothEntree\Tickets\Codes;
use SmoothEntree\Tickets\QrCode;

/**
 * De belangrijkste mail van de hele plugin: de kaartjes.
 *
 * Uitgangspunten, allemaal met het oog op aankomen en bruikbaar zijn:
 *
 * - Een mail per bestelling, niet per kaartje.
 * - De QR als ingesloten afbeelding (cid), want Gmail blokkeert data-URI's en
 *   Outlook blokkeert externe afbeeldingen standaard.
 * - De code ook als tekst, zodat een gast met blokkeerde afbeeldingen alsnog
 *   naar binnen kan.
 * - Geen PDF-bijlage: bijlagen verhogen de spamscore en de meeste gasten laten
 *   toch gewoon hun telefoon zien.
 * - Geen trackingpixel.
 * - Een link naar de kaartjespagina, voor als de mail wel aankomt maar de
 *   afbeeldingen niet.
 */
final class TicketsMessage
{
    public function __construct(
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly TicketRepository $tickets = new TicketRepository(),
        private readonly Renderer $renderer = new Renderer(),
    ) {
    }

    public function build(int $orderId): ?Message
    {
        $order = $this->orders->find($orderId);

        if (null === $order || '' === (string) $order['buyer_email']) {
            return null;
        }

        $tickets = array_values(
            array_filter(
                $this->tickets->forOrder($orderId),
                static fn (array $t): bool => in_array((string) $t['status'], ['valid', 'used'], true)
            )
        );

        if (! $tickets) {
            return null;
        }

        $locale = (string) $order['locale'];
        $eventId = (int) $order['event_id'];
        $eventTitle = (string) get_the_title($eventId);
        $start = Clock::utcToLocal((string) (\SmoothEntree\Events\EventTable::find($eventId)['start_utc'] ?? null));

        $inline = [];
        $ticketRows = [];

        foreach ($tickets as $index => $ticket) {
            $code = (string) $ticket['code'];
            $cid = 'qr' . $index;
            $path = QrCode::toTempFile($code, 10);

            if (null !== $path) {
                $inline[] = ['path' => $path, 'cid' => $cid, 'name' => 'kaartje-' . $code . '.png'];
            }

            $ticketRows[] = [
                'code' => $code,
                'display_code' => Codes::forDisplay($code),
                'cid' => null !== $path ? $cid : null,
                'attendee' => (string) ($ticket['attendee_name'] ?? ''),
            ];
        }

        $subject = $this->renderer->inLocale(
            $locale,
            static fn (): string => sprintf(
                /* translators: 1: event name, 2: date */
                __('Your tickets for %1$s on %2$s', 'smooth-entree'),
                $eventTitle,
                null !== $start ? wp_date('j F', $start->getTimestamp()) : ''
            )
        );

        $rendered = $this->renderer->render(
            'tickets',
            $locale,
            [
                'subject' => $subject,
                'preheader' => sprintf(
                    /* translators: %d: number of tickets */
                    _n('%d ticket, show the QR code at the door.', '%d tickets, show the QR code at the door.', count($ticketRows), 'smooth-entree'),
                    count($ticketRows)
                ),
                'venue_name' => (string) Settings::get('venue_name', get_bloginfo('name')),
                'order' => $order,
                'event_title' => $eventTitle,
                'event_start' => $start,
                'event_url' => (string) get_permalink($eventId),
                'tickets' => $ticketRows,
                'total' => Money::format((int) $order['total_cents'], (string) $order['currency']),
                'tickets_url' => $this->ticketsUrl($order),
                'ics_url' => \SmoothEntree\Events\IcsRoute::url($eventId),
                'footer' => $this->footer(),
            ]
        );

        return new Message(
            to: (string) $order['buyer_email'],
            subject: $rendered['subject'],
            html: $rendered['html'],
            text: $rendered['text'],
            fromName: $this->fromName(),
            fromEmail: $this->fromEmail(),
            replyTo: (string) Settings::get('mail_reply_to', ''),
            bcc: (string) Settings::get('mail_bcc', ''),
            inlineImages: $inline,
            attachments: [],
            orderId: $orderId,
            type: 'tickets',
        );
    }

    /** @param array<string, mixed> $order */
    private function ticketsUrl(array $order): string
    {
        $pageId = Settings::pageId('tickets');
        $base = $pageId > 0 ? (string) get_permalink($pageId) : home_url('/');

        return add_query_arg(
            ['order' => (string) $order['uuid'], 't' => (string) $order['access_token']],
            $base
        );
    }

    private function fromName(): string
    {
        $name = (string) Settings::get('mail_from_name', '');

        return '' !== $name ? $name : (string) get_bloginfo('name');
    }

    private function fromEmail(): string
    {
        $email = (string) Settings::get('mail_from_email', '');

        return is_email($email) ? $email : (string) get_option('admin_email');
    }

    private function footer(): string
    {
        $venue = (string) Settings::get('venue_name', get_bloginfo('name'));
        $terms = (string) Settings::get('terms_url', '');

        $footer = sprintf(
            /* translators: %s: venue name */
            __('This email was sent by %s because you bought tickets.', 'smooth-entree'),
            $venue
        );

        if ('' !== $terms) {
            $footer .= ' <a href="' . esc_url($terms) . '" style="color:#8a8a8a;">'
                . esc_html__('Terms and conditions', 'smooth-entree') . '</a>';
        }

        return $footer;
    }
}
