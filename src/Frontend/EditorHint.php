<?php

declare(strict_types=1);

namespace SmoothEntree\Frontend;

use SmoothEntree\Cache\NoCache;
use SmoothEntree\Events\PostType;

/**
 * Een aanwijzing op de site die alleen de beheerder ziet.
 *
 * Een beheerder bekijkt zijn nieuwe evenement, ziet geen kaartverkoop en gaat
 * zoeken. Het enige wat hij dan vindt, is de pagina "Mijn tickets" met
 * [smoothentree_tickets] erin, en die zet hij op het evenement. Zo ging het in
 * november 2026 bij de eerste zaak die de plugin zelf vond. Daarom zeggen we
 * het op de plek zelf, tegen wie het evenement mag bewerken. Een gast ziet
 * niets: voor hem verandert er niets aan de pagina.
 */
final class EditorHint
{
    /** Op de plek van de kaartverkoop, zolang er geen tickettype op de site staat. */
    public static function noTicketTypes(int $eventId): string
    {
        return self::box(
            $eventId,
            __('Ticket sales appear here as soon as this event has a ticket type with "on the site" ticked.', 'smooth-entree'),
            __('Add a ticket type', 'smooth-entree')
        );
    }

    /**
     * Voor de shortcode van een van de vaste pagina's (afrekenen, bedankt,
     * mijn tickets) die op een evenement is gezet. Null buiten een
     * evenementpagina: daar doet de shortcode gewoon zijn werk.
     */
    public static function misplacedShortcode(string $shortcode): ?string
    {
        if (! is_singular(PostType::POST_TYPE)) {
            return null;
        }

        return self::box(
            (int) get_queried_object_id(),
            sprintf(
                /* translators: %s: a shortcode, such as [smoothentree_tickets] */
                __('The shortcode %s does not belong on an event page. Ticket sales appear below the description by themselves, so you can remove it.', 'smooth-entree'),
                '[' . $shortcode . ']'
            ),
            __('Edit event', 'smooth-entree')
        );
    }

    private static function box(int $eventId, string $text, string $linkText): string
    {
        if ($eventId <= 0 || ! current_user_can('edit_post', $eventId)) {
            return '';
        }

        // Deze HTML is voor een ingelogde beheerder. Belandt hij toch in een
        // paginacache, dan krijgt elke gast hem te zien.
        NoCache::disable();

        $edit = (string) get_edit_post_link($eventId, 'url');

        return '<div class="smoothentree-editor-hint" role="note"><p><strong>'
            . esc_html__('Guests do not see this note.', 'smooth-entree')
            . '</strong> ' . esc_html($text) . '</p>'
            . ('' !== $edit ? '<p><a href="' . esc_url($edit . '#smoothentree-tickets') . '">' . esc_html($linkText) . '</a></p>' : '')
            . '</div>';
    }
}
