<?php
/**
 * Tekstversie van de mail bij een nieuwe datum of uitstel.
 *
 * Alles wat hier wordt afgedrukt gaat door esc_html(), net als overal in de
 * plugin. Mail\Renderer zet de entiteiten daarna terug naar gewone tekens.
 *
 * @var array<string, mixed> $order
 * @var string $event_title
 * @var \DateTimeImmutable|null $event_start
 * @var \DateTimeImmutable|null $event_doors
 * @var bool $postponed
 * @var int $count
 * @var string $message
 * @var string $ics_url
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- dit sjabloon wordt vanuit TemplateLoader::render() ingeladen, dus de variabelen hieronder staan in de scope van die methode.

/* translators: %s: buyer name */
echo esc_html(sprintf(__('Hi %s,', 'smooth-entree'), (string) $order['buyer_name'])) . "\n\n";

if ($postponed) {
    echo esc_html(
        sprintf(
            /* translators: 1: event name, 2: original date */
            __('Unfortunately, %1$s on %2$s has been postponed. The new date is not known yet; you will hear from us as soon as it is.', 'smooth-entree'),
            $event_title,
            $event_start instanceof DateTimeImmutable ? wp_date('j F', $event_start->getTimestamp()) : ''
        )
    );
} else {
    echo esc_html(
        sprintf(
            /* translators: 1: event name, 2: new date and time */
            __('%1$s has moved to a new date: %2$s.', 'smooth-entree'),
            $event_title,
            $event_start instanceof DateTimeImmutable ? wp_date('l j F Y, H:i', $event_start->getTimestamp()) : ''
        )
    );

    if ($event_doors instanceof DateTimeImmutable) {
        /* translators: %s: time the doors open */
        echo ' ' . esc_html(sprintf(__('doors open at %s', 'smooth-entree'), wp_date('H:i', $event_doors->getTimestamp())));
    }
}

echo "\n\n";

if ('' !== $message) {
    echo esc_html($message) . "\n\n";
}

if ($postponed) {
    /* translators: %d: number of tickets */
    echo esc_html(_n('Your ticket stays valid. Keep this email and your ticket email.', 'Your tickets stay valid. Keep this email and your ticket email.', $count, 'smooth-entree')) . "\n";
} else {
    /* translators: %d: number of tickets */
    echo esc_html(_n('Your ticket stays valid for the new date. You do not need to do anything.', 'Your tickets stay valid for the new date. You do not need to do anything.', $count, 'smooth-entree')) . "\n";
}

echo esc_html__('Can you not make it? Reply to this email and we will sort it out with you.', 'smooth-entree') . "\n\n";

if (! $postponed) {
    echo esc_html__('Put the new date in your calendar', 'smooth-entree') . ': ' . esc_url($ics_url) . "\n\n";
}

/* translators: %s: order number */
echo esc_html(sprintf(__('Order %s.', 'smooth-entree'), (string) $order['number'])) . "\n";
