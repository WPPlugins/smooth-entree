<?php
/**
 * Tekstversie van de mail als betalen even niet lukte.
 *
 * Alles wat hier wordt afgedrukt gaat door esc_html(), net als overal in de
 * plugin. Mail\Renderer zet de entiteiten daarna terug naar gewone tekens.
 *
 * @var array<string, mixed> $order
 * @var bool $paylink
 * @var string $event_title
 * @var \DateTimeImmutable|null $event_start
 * @var \DateTimeImmutable|null $hold_until
 * @var bool $until_start
 * @var string $pay_url
 * @var string $total
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- dit sjabloon wordt vanuit TemplateLoader::render() ingeladen, dus de variabelen hieronder staan in de scope van die methode.

$when = $event_start instanceof DateTimeImmutable ? wp_date('l j F, H:i', $event_start->getTimestamp()) : '';
$until = $hold_until instanceof DateTimeImmutable ? wp_date('l j F, H:i', $hold_until->getTimestamp()) : '';

/* translators: %s: buyer name */
echo esc_html(sprintf(__('Hi %s,', 'smooth-entree'), (string) $order['buyer_name'])) . "\n\n";

if ($paylink) {
    /* translators: 1: event name, 2: date and time */
    echo esc_html(sprintf(__('Paying works again. Complete your order for %1$s on %2$s, and you will get your tickets straight away.', 'smooth-entree'), $event_title, $when)) . "\n\n";
} else {
    echo esc_html__('Paying did not work just now, because of a fault at the payment service. That is not your fault, and nothing has been charged.', 'smooth-entree') . "\n\n";
}

if ($until_start) {
    /* translators: 1: event name, 2: date and time */
    echo esc_html(sprintf(__('Your place for %1$s on %2$s is reserved. If you have not paid by the time the event starts, you simply pay at the door.', 'smooth-entree'), $event_title, $when)) . "\n";
} else {
    /* translators: 1: event name, 2: date and time of the event, 3: date and time the reservation ends */
    echo esc_html(sprintf(__('Your place for %1$s on %2$s is reserved until %3$s. If you have not paid by then, the reservation lapses.', 'smooth-entree'), $event_title, $when, $until)) . "\n";
}

if (! $paylink) {
    echo esc_html__('As soon as paying works again, you will get an email with a link to pay.', 'smooth-entree') . "\n";
}

echo "\n" . esc_html($paylink ? __('Pay now', 'smooth-entree') : __('Try paying now', 'smooth-entree')) . ': ' . esc_url($pay_url) . "\n\n";

/* translators: 1: order number, 2: total amount */
echo esc_html(sprintf(__('Order %1$s, total %2$s.', 'smooth-entree'), (string) $order['number'], $total)) . "\n";
