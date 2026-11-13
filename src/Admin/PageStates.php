<?php

declare(strict_types=1);

namespace SmoothEntree\Admin;

use SmoothEntree\Support\Settings;

/**
 * Een label achter de drie pagina's die de plugin zelf aanmaakt, in de lijst
 * met pagina's, zoals WordPress dat doet bij de privacypagina.
 *
 * Zonder label is "Mijn tickets" een pagina met alleen [smoothentree_tickets]
 * erin, en dat leest als: zo zet je tickets op een pagina. Met het label staat
 * erbij waar hij voor is.
 */
final class PageStates
{
    public function register(): void
    {
        add_filter('display_post_states', [$this, 'states'], 10, 2);
    }

    /**
     * @param array<string, string> $states
     * @return array<string, string>
     */
    public function states(array $states, \WP_Post $post): array
    {
        if ('page' !== $post->post_type) {
            return $states;
        }

        $labels = [
            'checkout' => __('Smooth Entree checkout', 'smooth-entree'),
            'thankyou' => __('Smooth Entree thank-you page', 'smooth-entree'),
            'tickets' => __('Smooth Entree tickets page for guests', 'smooth-entree'),
        ];

        foreach (Settings::pages() as $key => $pageId) {
            if ($pageId === (int) $post->ID && isset($labels[$key])) {
                $states['smoothentree_' . $key] = $labels[$key];
            }
        }

        return $states;
    }
}
