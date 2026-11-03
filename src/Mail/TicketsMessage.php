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
use SmoothEntree\Tickets\TicketPdf;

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
 * - Een PDF-bijlage alleen als de zaak daarvoor kiest (Mail\Branding). Een
 *   bijlage maakt een mail zwaarder en spamfilters iets wantrouwiger, en de
 *   meeste gasten laten toch gewoon hun telefoon zien. Maar wie leden heeft
 *   die hun kaartje printen, moet die keuze kunnen maken.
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

    /**
     * De ticketmail, of met $reminder de herinnering vlak voor de avond: dezelfde
     * kaartjes, zodat de gast ze bij de hand heeft, met een eigen onderwerp en
     * een regel bovenaan.
     */
    public function build(int $orderId, bool $reminder = false): ?Message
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

        $eventId = (int) $order['event_id'];
        $start = Clock::utcToLocal((string) (\SmoothEntree\Events\EventTable::find($eventId)['start_utc'] ?? null));

        $attachments = Branding::attachPdf() ? ((new TicketPdf())->attachment($orderId) ?? []) : [];

        return $this->compose(
            [
                'order' => $order,
                'event_title' => (string) get_the_title($eventId),
                'event_start' => $start,
                'event_url' => (string) get_permalink($eventId),
                'note' => (string) get_post_meta($eventId, '_smoothentree_mail_note', true),
                'codes' => array_map(
                    static fn (array $t): array => [
                        'code' => (string) $t['code'],
                        'attendee' => (string) ($t['attendee_name'] ?? ''),
                        'seat' => \SmoothEntree\Tickets\Seats::label($t),
                    ],
                    $tickets
                ),
                'tickets_url' => $this->ticketsUrl($order),
                'ics_url' => \SmoothEntree\Events\IcsRoute::url($eventId),
                'reminder' => $reminder,
            ],
            $attachments
        );
    }

    /**
     * Een voorbeeld met verzonnen gegevens, voor het instellingenscherm: als
     * proefmail en als voorbeeld op het scherm. De QR-codes zijn echt, maar
     * horen bij geen enkel bestaand kaartje.
     */
    public function sample(string $to): Message
    {
        $order = [
            'id' => 0,
            'number' => '2026-000123',
            'buyer_name' => __('Sample Guest', 'smooth-entree'),
            'buyer_email' => $to,
            'locale' => determine_locale(),
            'total_cents' => 2500,
            'currency' => 'EUR',
        ];

        $attachments = Branding::attachPdf() ? (TicketPdf::writeTemp((new TicketPdf())->sample(), $order['number']) ?? []) : [];

        return $this->compose(
            [
                'order' => $order,
                'event_title' => __('Sample event', 'smooth-entree'),
                'event_start' => new \DateTimeImmutable('+2 weeks 20:30', wp_timezone()),
                'event_url' => home_url('/'),
                'note' => '',
                'codes' => [['code' => 'SAMPLE0001', 'attendee' => ''], ['code' => 'SAMPLE0002', 'attendee' => '']],
                'tickets_url' => home_url('/'),
                'ics_url' => home_url('/'),
                'reminder' => false,
            ],
            $attachments
        );
    }

    /**
     * Van gegevens naar een mail. Gedeeld door de echte mail en het
     * voorbeeld, zodat het voorbeeld nooit afwijkt van wat een gast krijgt.
     *
     * @param array{order:array<string, mixed>, event_title:string, event_start:?\DateTimeImmutable, event_url:string, note:string, codes:array<int, array{code:string, attendee:string}>, tickets_url:string, ics_url:string} $d
     * @param array<int, string> $attachments
     */
    private function compose(array $d, array $attachments): Message
    {
        $order = $d['order'];
        $locale = (string) $order['locale'];

        $inline = [];
        $ticketRows = [];

        foreach ($d['codes'] as $index => $ticket) {
            $code = $ticket['code'];
            $cid = 'qr' . $index;
            $path = QrCode::toTempFile($code, 10);

            if (null !== $path) {
                $inline[] = ['path' => $path, 'cid' => $cid, 'name' => 'kaartje-' . $code . '.png'];
            }

            $ticketRows[] = [
                'code' => $code,
                'display_code' => Codes::forDisplay($code),
                'cid' => null !== $path ? $cid : null,
                'attendee' => $ticket['attendee'],
                'seat' => (string) ($ticket['seat'] ?? ''),
            ];
        }

        $logo = Branding::mailLogo();
        if (null !== $logo) {
            $inline[] = ['path' => $logo['path'], 'cid' => $logo['cid'], 'name' => $logo['name']];
        }

        $eventTitle = $d['event_title'];
        $start = $d['event_start'];

        $reminder = ! empty($d['reminder']);

        $subject = $this->renderer->inLocale(
            $locale,
            static fn (): string => $reminder
                ? sprintf(
                    /* translators: 1: event name, 2: date */
                    __('Reminder: %1$s on %2$s', 'smooth-entree'),
                    $eventTitle,
                    null !== $start ? wp_date('j F', $start->getTimestamp()) : ''
                )
                : sprintf(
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
                'preheader' => $reminder
                    ? __('See you soon. Your tickets are in this email.', 'smooth-entree')
                    : sprintf(
                        /* translators: %d: number of tickets */
                        _n('%d ticket, show the QR code at the door.', '%d tickets, show the QR code at the door.', count($ticketRows), 'smooth-entree'),
                        count($ticketRows)
                    ),
                'reminder' => $reminder,
                'venue_name' => (string) Settings::get('venue_name', get_bloginfo('name')),
                'logo' => $logo,
                'accent' => Branding::accent(),
                'on_accent' => Branding::onAccent(),
                'intro' => Branding::intro(),
                'note' => trim($d['note']),
                'order' => $order,
                'event_title' => $eventTitle,
                'event_start' => $start,
                'event_url' => $d['event_url'],
                'tickets' => $ticketRows,
                'total' => Money::format((int) $order['total_cents'], (string) $order['currency']),
                'tickets_url' => $d['tickets_url'],
                'ics_url' => $d['ics_url'],
                'pdf_attached' => [] !== $attachments,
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
            bcc: (int) $order['id'] > 0 && ! $reminder ? (string) Settings::get('mail_bcc', '') : '',
            inlineImages: $inline,
            attachments: $attachments,
            // Het voorbeeld hoort bij geen bestelling: een eigen soort in de
            // maillog, en geen bestelling die op verstuurd springt.
            orderId: (int) $order['id'] > 0 ? (int) $order['id'] : null,
            type: (int) $order['id'] > 0 ? ($reminder ? 'reminder' : 'tickets') : 'test',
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

    /**
     * De voettekst: eerst wat de zaak er zelf onder wil (adres, openingstijden,
     * een sponsor), dan de vaste regel met de link naar de voorwaarden.
     */
    private function footer(): string
    {
        $venue = (string) Settings::get('venue_name', get_bloginfo('name'));
        $terms = (string) Settings::get('terms_url', '');
        $own = Branding::footer();

        $footer = '' !== $own ? nl2br(esc_html($own)) . '<br><br>' : '';

        $footer .= esc_html(
            sprintf(
                /* translators: %s: venue name */
                __('This email was sent by %s because you bought tickets.', 'smooth-entree'),
                $venue
            )
        );

        if ('' !== $terms) {
            $footer .= ' <a href="' . esc_url($terms) . '" style="color:#8a8a8a;">'
                . esc_html__('Terms and conditions', 'smooth-entree') . '</a>';
        }

        return $footer;
    }
}
