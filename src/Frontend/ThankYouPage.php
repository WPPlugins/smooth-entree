<?php

declare(strict_types=1);

namespace SmoothEntree\Frontend;

use SmoothEntree\Cache\NoCache;
use SmoothEntree\Support\Assets;

/**
 * De pagina waar de gast terugkomt na het betalen.
 *
 * De pagina zelf bevat geen ordergegevens: alleen een mountpunt. Daardoor is
 * de HTML ongevaarlijk als een cachelaag hem toch opslaat, en komen de
 * kaartjes via een REST-verzoek met no-store binnen.
 *
 * Waarom niet gewoon serverside renderen: omdat de webhook en de terugkeer van
 * de gast in willekeurige volgorde binnenkomen. Bij een iDEAL-betaling is de
 * gast er soms eerder dan de bevestiging van de bank. Pollen lost dat op
 * zonder dat de gast moet verversen.
 */
final class ThankYouPage
{
    public function register(): void
    {
        add_shortcode('smoothentree_thankyou', [$this, 'shortcode']);
    }

    public function shortcode(): string
    {
        $misplaced = EditorHint::misplacedShortcode('smoothentree_thankyou');

        if (null !== $misplaced) {
            return $misplaced;
        }

        NoCache::disable();

        $uuid = isset($_GET['order']) ? sanitize_text_field((string) wp_unslash($_GET['order'])) : '';
        $token = isset($_GET['t']) ? sanitize_text_field((string) wp_unslash($_GET['t'])) : '';

        if ('' === $uuid || '' === $token) {
            return '<div class="smoothentree-status"><p>'
                . esc_html__('We cannot find this order. Check your email for the link to your tickets.', 'smooth-entree')
                . '</p></div>';
        }

        wp_enqueue_style('smoothentree-front', Assets::url('assets/front.css'), [], Assets::version('assets/front.css'));
        wp_enqueue_script(
            'smoothentree-thankyou',
            Assets::url('assets/thankyou.js'),
            [],
            Assets::version('assets/thankyou.js'),
            true
        );

        wp_localize_script(
            'smoothentree-thankyou',
            'smoothentreeOrder',
            [
                'api' => rest_url(Rest\RestRoutes::NAMESPACE),
                'uuid' => $uuid,
                'token' => $token,
                'i18n' => [
                    'waiting' => __('We are waiting for confirmation from your bank. This usually takes a few seconds.', 'smooth-entree'),
                    'slow' => __('This is taking longer than usual. As soon as the bank confirms, you will get your tickets by email.', 'smooth-entree'),
                    'paid' => __('Done. Your tickets are below.', 'smooth-entree'),
                    /* translators: %s: partially masked email address */
                    'mailed' => __('We also emailed them to %s.', 'smooth-entree'),
                    'mailFailed' => __('The email did not arrive. Keep this page or take a screenshot.', 'smooth-entree'),
                    'failed' => __('The payment did not go through.', 'smooth-entree'),
                    'expired' => __('Your reservation has expired. The tickets have been released.', 'smooth-entree'),
                    'retry' => __('Try again', 'smooth-entree'),
                    'save' => __('Keep this page or take a screenshot: this is your ticket.', 'smooth-entree'),
                    'used' => __('Already scanned', 'smooth-entree'),
                    'backToEvent' => __('Back to the event', 'smooth-entree'),
                    'retryFailed' => __('Paying again is no longer possible. Order a new ticket.', 'smooth-entree'),
                    /* translators: %s: order number */
                    'order' => __('Order %s', 'smooth-entree'),
                    'calendar' => __('Add to calendar', 'smooth-entree'),
                    /* translators: %s: date and time until which the place is reserved */
                    'deferred' => __('Paying is not possible right now, because of a fault at the payment service. Nothing has been charged. Your place is reserved until %s, and you will get an email as soon as you can pay.', 'smooth-entree'),
                    'deferredAgain' => __('Paying works again. Complete your order with the button below.', 'smooth-entree'),
                    'deferredDoor' => __('Your place is reserved. Paying online did not work in time, so you pay at the door.', 'smooth-entree'),
                    'payNow' => __('Pay now', 'smooth-entree'),
                ],
            ]
        );

        return '<div class="smoothentree-status" id="smoothentree-order"><p>'
            . esc_html__('One moment, we are checking your payment...', 'smooth-entree')
            . '</p></div>';
    }
}
