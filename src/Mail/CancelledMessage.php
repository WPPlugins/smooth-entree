<?php

declare(strict_types=1);

namespace SmoothEntree\Mail;

use SmoothEntree\Events\EventTable;
use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Orders\OrderStatus;
use SmoothEntree\Orders\TicketRepository;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Money;
use SmoothEntree\Support\Settings;
use SmoothEntree\Tickets\Codes;

/**
 * De mail die niemand wil sturen: de avond gaat niet door, of je kaartje is
 * teruggegaan.
 *
 * Juist deze moet goed zijn. Een gast die zijn geld terugkrijgt zonder bericht
 * belt het cafe, en een gast die niets hoort komt op zondag voor een dichte
 * deur staan. Daarom: waarom het is, wat er met het geld gebeurt, en wanneer.
 *
 * Een aparte klasse en niet een variant van TicketsMessage, omdat er iets
 * anders in staat: geen QR, wel een bedrag en een reden.
 */
final class CancelledMessage
{
    public function __construct(
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly TicketRepository $tickets = new TicketRepository(),
        private readonly Renderer $renderer = new Renderer(),
    ) {
    }

    /**
     * @param 'refund'|'cancelled' $type refund = geld terug, cancelled = alleen
     *        het kaartje ingetrokken
     */
    public function build(int $orderId, string $type = 'refund'): ?Message
    {
        $order = $this->orders->find($orderId);

        if (null === $order || '' === (string) $order['buyer_email']) {
            return null;
        }

        // Naar een geanonimiseerd adres sturen heeft geen zin.
        if (str_ends_with((string) $order['buyer_email'], '@anon.invalid')) {
            return null;
        }

        $eventId = (int) $order['event_id'];
        $event = EventTable::find($eventId);
        $eventTitle = (string) get_the_title($eventId);
        $start = null !== $event ? Clock::utcToLocal((string) $event['start_utc']) : null;
        $locale = (string) $order['locale'];

        $refunded = (int) $order['refunded_cents'];
        $eventCancelled = null !== $event && 'cancelled' === $event['status'];

        $all = $this->tickets->forOrder($orderId);
        $affected = array_values(
            array_filter(
                $all,
                static fn (array $t): bool => in_array((string) $t['status'], ['refunded', 'cancelled'], true)
            )
        );

        // Blijft er nog een geldig kaartje over, dan gaat dit bericht over een
        // deel van de bestelling en niet over de hele avond.
        $partial = count($affected) < count($all);

        // Niets ingetrokken en de avond gaat gewoon door: dan valt er ook
        // niets te melden. Zonder deze regel kan een taak die op het verkeerde
        // moment draait een gast een bericht sturen over nul kaartjes.
        if ([] === $affected && ! $eventCancelled) {
            return null;
        }

        $subject = $this->renderer->inLocale(
            $locale,
            static function () use ($eventCancelled, $partial, $affected, $eventTitle): string {
                if ($eventCancelled) {
                    /* translators: %s: event name */
                    return sprintf(__('%s has been cancelled', 'smooth-entree'), $eventTitle);
                }

                if ($partial) {
                    return sprintf(
                        /* translators: 1: number of tickets, 2: event name */
                        _n(
                            '%1$d ticket for %2$s has been withdrawn',
                            '%1$d tickets for %2$s have been withdrawn',
                            count($affected),
                            'smooth-entree'
                        ),
                        count($affected),
                        $eventTitle
                    );
                }

                /* translators: %s: event name */
                return sprintf(__('Your tickets for %s have been cancelled', 'smooth-entree'), $eventTitle);
            }
        );

        $logo = Branding::mailLogo();

        $rendered = $this->renderer->render(
            'cancelled',
            $locale,
            [
                'subject' => $subject,
                'logo' => $logo,
                'accent' => Branding::accent(),
                'preheader' => $refunded > 0
                    ? __('Your money will be returned to your account.', 'smooth-entree')
                    : __('Your tickets have been withdrawn.', 'smooth-entree'),
                'venue_name' => (string) Settings::get('venue_name', get_bloginfo('name')),
                'order' => $order,
                'event_title' => $eventTitle,
                'event_start' => $start,
                'event_cancelled' => $eventCancelled,
                'partial' => $partial,
                'refunded' => $refunded,
                'refunded_formatted' => Money::format($refunded, (string) $order['currency']),
                // Uitdrukkelijk de boodschap die bij de avond hoort, en niet
                // de interne aantekening op de bestelling: die is voor jezelf.
                'reason' => (string) get_post_meta($eventId, '_smoothentree_cancel_message', true),
                'tickets' => array_map(
                    static fn (array $t): array => [
                        'display_code' => Codes::forDisplay((string) $t['code']),
                        'attendee' => (string) ($t['attendee_name'] ?? ''),
                    ],
                    $affected
                ),
                'footer' => esc_html(
                    sprintf(
                        /* translators: %s: venue name */
                        __('This email comes from %s. Something not right? Just reply to this message.', 'smooth-entree'),
                        (string) Settings::get('venue_name', get_bloginfo('name'))
                    )
                ),
            ]
        );

        return new Message(
            to: (string) $order['buyer_email'],
            subject: $rendered['subject'],
            html: $rendered['html'],
            text: $rendered['text'],
            fromName: (string) Settings::get('mail_from_name', get_bloginfo('name')),
            fromEmail: (string) Settings::get('mail_from_email', get_option('admin_email')),
            replyTo: (string) Settings::get('mail_reply_to', ''),
            inlineImages: null !== $logo ? [['path' => $logo['path'], 'cid' => $logo['cid'], 'name' => $logo['name']]] : [],
            orderId: $orderId,
            // Het soort waarmee de aanroeper hem opvraagt, zodat de maillog en
            // de controle op dubbel versturen over hetzelfde gaan.
            type: 'refund' === $type ? 'refund' : 'cancelled',
        );
    }
}
