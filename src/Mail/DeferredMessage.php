<?php

declare(strict_types=1);

namespace SmoothEntree\Mail;

use SmoothEntree\Events\EventTable;
use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Payments\PayLater;
use SmoothEntree\Payments\PaymentSync;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Money;
use SmoothEntree\Support\Settings;

/**
 * De mails als betalen even niet lukte door een storing (Payments\PayLater).
 *
 *   held     je plek staat vast; je krijgt een mail zodra je kunt betalen
 *   paylink  betalen kan weer: hier is de link
 *
 * Wat de gast moet weten: het lag niet aan hem, er is niets afgeschreven, tot
 * wanneer zijn plek vaststaat, en wat er gebeurt als hij niet op tijd betaalt
 * (aan de deur betalen, of de reservering vervalt).
 */
final class DeferredMessage
{
    public const TYPE_HELD = 'deferred';
    public const TYPE_PAYLINK = 'paylink';

    public function __construct(
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly Renderer $renderer = new Renderer(),
    ) {
    }

    /** @param 'held'|'paylink' $kind */
    public function build(int $orderId, string $kind): ?Message
    {
        $order = $this->orders->find($orderId);

        if (null === $order || ! PayLater::isDeferred($order) || '' === (string) $order['buyer_email']) {
            return null;
        }

        $eventId = (int) $order['event_id'];
        $event = EventTable::find($eventId);

        if (null === $event) {
            return null;
        }

        $paylink = 'paylink' === $kind;
        $eventTitle = (string) get_the_title($eventId);
        $start = Clock::utcToLocal((string) $event['start_utc']);
        $holdUntil = Clock::utcToLocal((string) $order['reserved_until']);
        // Loopt het vasthouden tot de aanvang, dan betaalt de gast anders aan
        // de deur; anders vervalt de reservering.
        $untilStart = (string) $order['reserved_until'] >= (string) $event['start_utc'];
        $locale = (string) $order['locale'];
        $venue = (string) Settings::get('venue_name', get_bloginfo('name'));

        $subject = $this->renderer->inLocale(
            $locale,
            static fn (): string => $paylink
                /* translators: %s: event name */
                ? sprintf(__('You can now pay for %s', 'smooth-entree'), $eventTitle)
                /* translators: %s: event name */
                : sprintf(__('Your place for %s is reserved', 'smooth-entree'), $eventTitle)
        );

        $logo = Branding::mailLogo();

        $rendered = $this->renderer->render(
            'deferred',
            $locale,
            [
                'subject' => $subject,
                'logo' => $logo,
                'accent' => Branding::accent(),
                'on_accent' => Branding::onAccent(),
                'preheader' => $paylink
                    ? __('Paying works again. Complete your order to get your tickets.', 'smooth-entree')
                    : __('Paying did not work just now. You will get an email with a link.', 'smooth-entree'),
                'venue_name' => $venue,
                'order' => $order,
                'paylink' => $paylink,
                'event_title' => $eventTitle,
                'event_start' => $start,
                'hold_until' => $holdUntil,
                'until_start' => $untilStart,
                'pay_url' => PaymentSync::thankYouUrl($order),
                'total' => Money::format((int) $order['total_cents'], (string) $order['currency']),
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
            type: $paylink ? self::TYPE_PAYLINK : self::TYPE_HELD,
        );
    }
}
