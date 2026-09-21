<?php
/**
 * Tekstversie van de afgelastingsmail.
 *
 * Alles wat hier wordt afgedrukt gaat door esc_html(), net als overal in de
 * plugin. Mail\Renderer zet de entiteiten daarna terug naar gewone tekens,
 * want een text/plain-mail kent geen HTML.
 *
 * @var array<string, mixed> $order
 * @var string $event_title
 * @var \DateTimeImmutable|null $event_start
 * @var bool $event_cancelled
 * @var bool $partial
 * @var int $refunded
 * @var string $refunded_formatted
 * @var string $reason
 * @var array<int, array{display_code:string, attendee:string}> $tickets
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- dit sjabloon wordt vanuit TemplateLoader::render() ingeladen, dus de variabelen hieronder staan in de scope van die methode.

/* translators: %s: buyer name */
echo esc_html(sprintf(__('Hi %s,', 'smooth-entree'), (string) $order['buyer_name'])) . "\n\n";

if ($event_cancelled) {
    echo esc_html(
        sprintf(
            /* translators: 1: event name, 2: date */
            __('Unfortunately, %1$s on %2$s has been cancelled.', 'smooth-entree'),
            $event_title,
            $event_start instanceof DateTimeImmutable ? wp_date('j F', $event_start->getTimestamp()) : ''
        )
    );
} elseif ($partial) {
    echo esc_html(
        sprintf(
            /* translators: 1: number of tickets, 2: event name */
            _n(
                '%1$d of your tickets for %2$s has been withdrawn. The rest remain valid.',
                '%1$d of your tickets for %2$s have been withdrawn. The rest remain valid.',
                count($tickets),
                'smooth-entree'
            ),
            count($tickets),
            $event_title
        )
    );
} else {
    /* translators: %s: event name */
    echo esc_html(sprintf(__('Your tickets for %s have been cancelled.', 'smooth-entree'), $event_title));
}

echo "\n\n";

if ('' !== $reason) {
    echo esc_html($reason) . "\n\n";
}

if ($refunded > 0) {
    echo esc_html__('You will get back:', 'smooth-entree') . ' ' . esc_html($refunded_formatted) . "\n";
    echo esc_html__('The amount goes back to the account you paid with. This usually takes a few working days.', 'smooth-entree') . "\n\n";
}

foreach ($tickets as $ticket) {
    echo '- ' . esc_html($ticket['display_code']);

    if ('' !== $ticket['attendee']) {
        echo ' (' . esc_html($ticket['attendee']) . ')';
    }

    echo "\n";
}

if ($tickets) {
    echo "\n";
}

/* translators: %s: order number */
echo esc_html(sprintf(__('Order %s.', 'smooth-entree'), (string) $order['number']));
echo ' ' . esc_html__('Sorry for the inconvenience, and hopefully see you another time.', 'smooth-entree') . "\n";
