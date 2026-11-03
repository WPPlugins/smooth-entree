<?php
/**
 * Tekstversie van de ticketmail. Niet optioneel: een mail zonder
 * tekstalternatief scoort slechter bij spamfilters, en dat is precies wat je
 * bij een kaartje niet wilt.
 *
 * Alles wat hier wordt afgedrukt gaat door esc_html(), net als overal in de
 * plugin. Mail\Renderer zet de entiteiten daarna terug naar gewone tekens,
 * want een text/plain-mail kent geen HTML.
 *
 * @var array<string, mixed> $order
 * @var string $event_title
 * @var \DateTimeImmutable|null $event_start
 * @var array<int, array{code:string, display_code:string, cid:?string, attendee:string, seat?:string}> $tickets
 * @var string $total
 * @var string $tickets_url
 * @var string $ics_url
 * @var string $intro
 * @var string $note
 * @var bool   $pdf_attached
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- dit sjabloon wordt vanuit TemplateLoader::render() ingeladen, dus de variabelen hieronder staan in de scope van die methode.

/* translators: %s: buyer name */
echo esc_html(sprintf(__('Hi %s,', 'smooth-entree'), (string) $order['buyer_name'])) . "\n\n";

if (! empty($reminder)) {
    echo esc_html(
        sprintf(
            /* translators: 1: event name, 2: date and time */
            __('A reminder: %1$s is on %2$s. Your tickets are below again, so you have them at hand.', 'smooth-entree'),
            $event_title,
            $event_start instanceof DateTimeImmutable ? wp_date('l j F, H:i', $event_start->getTimestamp()) : ''
        )
    ) . "\n\n";
}

if ('' !== (string) ($intro ?? '')) {
    echo esc_html((string) $intro) . "\n\n";
}

echo esc_html__('Your tickets:', 'smooth-entree') . "\n\n";

echo esc_html($event_title) . "\n";

if ($event_start instanceof DateTimeImmutable) {
    echo esc_html(wp_date('l j F Y H:i', $event_start->getTimestamp())) . "\n";
}

echo "\n";

if ('' !== (string) ($note ?? '')) {
    echo esc_html((string) $note) . "\n\n";
}

foreach ($tickets as $index => $ticket) {
    echo esc_html(
        sprintf(
            /* translators: 1: number of this ticket, 2: total number */
            __('Ticket %1$d of %2$d', 'smooth-entree'),
            (int) $index + 1,
            count($tickets)
        )
    ) . "\n";

    if ('' !== ($ticket['seat'] ?? '')) {
        echo esc_html($ticket['seat']) . "\n";
    }

    if ('' !== $ticket['attendee']) {
        echo esc_html($ticket['attendee']) . "\n";
    }

    echo esc_html($ticket['display_code']) . "\n\n";
}

echo esc_html__('Show the QR code or this code at the door.', 'smooth-entree') . "\n";

if (! empty($pdf_attached)) {
    echo esc_html__('They are also attached as a PDF, if you prefer to print them.', 'smooth-entree') . "\n";
}

echo "\n";

echo esc_html__('View tickets online:', 'smooth-entree') . "\n";
echo esc_url($tickets_url) . "\n\n";

echo esc_html__('Add to your calendar:', 'smooth-entree') . "\n";
echo esc_url($ics_url) . "\n\n";

echo esc_html(
    sprintf(
        /* translators: 1: order number, 2: total amount */
        __('Order %1$s, total %2$s.', 'smooth-entree'),
        (string) $order['number'],
        $total
    )
) . "\n";
