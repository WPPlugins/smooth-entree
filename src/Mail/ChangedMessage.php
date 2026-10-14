<?php

declare(strict_types=1);

namespace SmoothEntree\Mail;

use SmoothEntree\Events\EventTable;
use SmoothEntree\Events\IcsRoute;
use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Orders\TicketRepository;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Settings;

/**
 * De mail als een avond verschuift: een nieuwe datum, of uitgesteld zonder
 * nieuwe datum.
 *
 * Het kaartje blijft geldig, want het hoort bij de avond en niet bij de
 * datum. Wat de gast wil weten: wanneer het nu is, of hij iets moet doen
 * (nee), en wat hij doet als hij dan niet kan (antwoorden op deze mail).
 */
final class ChangedMessage
{
    public const TYPE = 'changed';

    public function __construct(
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly TicketRepository $tickets = new TicketRepository(),
        private readonly Renderer $renderer = new Renderer(),
    ) {
    }

    public function build(int $orderId): ?Message
    {
        $order = $this->orders->find($orderId);

        if (null === $order || '' === (string) $order['buyer_email'] || str_ends_with((string) $order['buyer_email'], '@anon.invalid')) {
            return null;
        }

        $eventId = (int) $order['event_id'];
        $event = EventTable::find($eventId);

        if (null === $event || 'cancelled' === $event['status']) {
            return null;
        }

        // Alleen wie nog een geldig kaartje heeft, heeft iets aan dit bericht.
        $valid = array_values(
            array_filter(
                $this->tickets->forOrder($orderId),
                static fn (array $t): bool => 'valid' === (string) $t['status']
            )
        );

        if (! $valid) {
            return null;
        }

        $postponed = 'postponed' === $event['status'];
        $eventTitle = (string) get_the_title($eventId);
        $start = Clock::utcToLocal((string) $event['start_utc']);
        $doors = null !== ($event['doors_utc'] ?? null) ? Clock::utcToLocal((string) $event['doors_utc']) : null;
        $locale = (string) $order['locale'];
        $venue = (string) Settings::get('venue_name', get_bloginfo('name'));

        $subject = $this->renderer->inLocale(
            $locale,
            static fn (): string => $postponed
                /* translators: %s: event name */
                ? sprintf(__('%s has been postponed', 'smooth-entree'), $eventTitle)
                /* translators: %s: event name */
                : sprintf(__('New date for %s', 'smooth-entree'), $eventTitle)
        );

        $logo = Branding::mailLogo();

        $rendered = $this->renderer->render(
            'changed',
            $locale,
            [
                'subject' => $subject,
                'logo' => $logo,
                'accent' => Branding::accent(),
                'on_accent' => Branding::onAccent(),
                'preheader' => $postponed
                    ? __('Your ticket stays valid. The new date will follow.', 'smooth-entree')
                    : __('Your ticket stays valid for the new date.', 'smooth-entree'),
                'venue_name' => $venue,
                'order' => $order,
                'event_title' => $eventTitle,
                'event_start' => $start,
                'event_doors' => $doors,
                'postponed' => $postponed,
                'count' => count($valid),
                'message' => (string) get_post_meta($eventId, '_smoothentree_change_message', true),
                'ics_url' => IcsRoute::url($eventId),
                'footer' => esc_html(
                    sprintf(
                        /* translators: %s: venue name */
                        __('This email comes from %s. Something not right? Just reply to this message.', 'smooth-entree'),
                        $venue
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
            type: self::TYPE,
        );
    }
}
