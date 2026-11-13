<?php

declare(strict_types=1);

namespace SmoothEntree\Frontend;

use SmoothEntree\Cache\NoCache;
use SmoothEntree\Events\EventTable;

/**
 * De losse afrekenpagina.
 *
 * In de gewone flow is deze niet nodig: kaartjes kiezen, naam invullen en
 * betalen gebeurt op de evenementpagina zelf, en dat scheelt een stap waar
 * mensen afhaken. Deze pagina bestaat voor themas of situaties waarin een
 * losse pagina handiger is, en als bestemming voor "?event=123".
 *
 * De pagina zet zelf DONOTCACHEPAGE. Dat is niet overdreven: op de pilotsite
 * zag op 3 september iedere bezoeker de winkelwagen van iemand anders omdat
 * precies zo'n pagina wel gecachet werd.
 */
final class CheckoutPage
{
    public function register(): void
    {
        add_shortcode('smoothentree_checkout', [$this, 'shortcode']);
    }

    public function shortcode(): string
    {
        $misplaced = EditorHint::misplacedShortcode('smoothentree_checkout');

        if (null !== $misplaced) {
            return $misplaced;
        }

        NoCache::disable();

        $eventId = isset($_GET['event']) ? (int) $_GET['event'] : 0;

        if ($eventId <= 0) {
            return '<div class="smoothentree-status"><p>'
                . esc_html__('Choose an event from the calendar first.', 'smooth-entree')
                . '</p></div>';
        }

        $event = EventTable::find($eventId);

        if (null === $event) {
            return '<div class="smoothentree-status"><p>'
                . esc_html__('This event no longer exists.', 'smooth-entree')
                . '</p></div>';
        }

        // De koopblok is dezelfde als op de evenementpagina; die code staat in
        // EventTemplate en wordt hier hergebruikt in plaats van gekopieerd.
        $template = new EventTemplate();
        $template->enqueue();

        $widget = $template->renderFor($eventId);

        if ('' === $widget) {
            return $widget;
        }

        // Op de evenementpagina staat de titel er al boven; hier niet, en dan
        // koopt iemand kaartjes zonder dat op het scherm staat waarvoor.
        return sprintf(
            '<h2 class="smoothentree-buy__event"><a href="%s">%s</a></h2>',
            esc_url((string) get_permalink($eventId)),
            esc_html((string) get_the_title($eventId))
        ) . $widget;
    }
}
