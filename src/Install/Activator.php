<?php

declare(strict_types=1);

namespace SmoothEntree\Install;

use SmoothEntree\Cache\CompatRegistry;
use SmoothEntree\Events\PostType;
use SmoothEntree\Scan\AppRoute;
use SmoothEntree\Support\Hmac;
use SmoothEntree\Support\Settings;

final class Activator
{
    public const OPTION_ACTIVATED_AT = 'smoothentree_activated_at';
    public const OPTION_NOTICES = 'smoothentree_install_notices';

    public static function activate(): void
    {
        $notices = [];

        // Bij het activeren is de init van de plugin nog niet geweest, dus de
        // meegeleverde vertalingen zijn nog niet aangemeld. En de pagina's en
        // het webadres van de agenda horen in de taal van de site, niet in die
        // van de beheerder die toevallig op Activeren klikt.
        load_plugin_textdomain('smooth-entree', false, dirname(SMOOTHENTREE_BASENAME) . '/languages');
        $switched = switch_to_locale(get_locale());

        if (! Migrator::innodbAvailable()) {
            $notices[] = __('This database has no InnoDB. Ticket sales will not work reliably with simultaneous visitors. Ask your hosting provider for InnoDB.', 'smooth-entree');
        }

        Migrator::migrate();
        Hmac::secret();

        if (! get_option(Settings::OPTION)) {
            $defaults = Settings::defaults();
            $defaults['venue_name'] = (string) get_bloginfo('name');
            $defaults['venue_country'] = self::countryFromLocale(get_locale());
            $defaults['event_slug'] = self::slug(_x('events', 'URL slug for the events calendar', 'smooth-entree'), 'events');
            $defaults['mail_from_name'] = (string) get_bloginfo('name');
            $defaults['mail_from_email'] = self::suggestFromAddress();
            update_option(Settings::OPTION, $defaults, true);
            Settings::flush();
        }

        self::createPages();

        if ($switched) {
            restore_previous_locale();
        }

        // Alle regels moeten geregistreerd zijn voordat ze worden
        // weggeschreven, anders geven /agenda/ en /smoothentree/scan/ een 404 tot
        // iemand toevallig de permalinks opslaat.
        (new PostType())->register();
        (new AppRoute())->addRewrite();
        flush_rewrite_rules(false);

        // Cache-uitsluitingen meteen zetten. Dit is de les van 3 september:
        // een gecachete afrekenpagina laat gasten elkaars winkelwagen zien.
        $cacheNotices = CompatRegistry::applyExclusions();
        $notices = array_merge($notices, $cacheNotices);

        update_option(self::OPTION_ACTIVATED_AT, time(), false);
        update_option(self::OPTION_NOTICES, $notices, false);
    }

    public static function deactivate(): void
    {
        flush_rewrite_rules(false);

        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('', [], 'smoothentree');
        }
    }

    /**
     * De drie pagina's die de plugin nodig heeft. Bestaat er al een pagina met
     * dezelfde shortcode, dan wordt die hergebruikt: bij een herinstallatie
     * wil je geen tweede "Bedankt"-pagina in het menu.
     */
    private static function createPages(): void
    {
        $wanted = [
            'checkout' => [
                'title' => __('Checkout', 'smooth-entree'),
                'slug' => self::slug(_x('checkout', 'URL slug of the checkout page', 'smooth-entree'), 'checkout'),
                'shortcode' => 'smoothentree_checkout',
            ],
            'thankyou' => [
                'title' => __('Thank you', 'smooth-entree'),
                'slug' => self::slug(_x('thank-you', 'URL slug of the thank-you page', 'smooth-entree'), 'thank-you'),
                'shortcode' => 'smoothentree_thankyou',
            ],
            'tickets' => [
                'title' => __('My tickets', 'smooth-entree'),
                'slug' => self::slug(_x('my-tickets', 'URL slug of the page with the guest\'s tickets', 'smooth-entree'), 'my-tickets'),
                'shortcode' => 'smoothentree_tickets',
            ],
        ];

        $pages = Settings::pages();

        foreach ($wanted as $key => $spec) {
            $existingId = $pages[$key] ?? 0;
            if ($existingId > 0 && 'page' === get_post_type($existingId) && 'trash' !== get_post_status($existingId)) {
                continue;
            }

            $found = self::findPageWithShortcode($spec['shortcode']);
            if ($found > 0) {
                $pages[$key] = $found;
                continue;
            }

            $pages[$key] = (int) wp_insert_post(
                [
                    'post_title' => $spec['title'],
                    'post_name' => $spec['slug'],
                    'post_content' => '[' . $spec['shortcode'] . ']',
                    'post_status' => 'publish',
                    'post_type' => 'page',
                    'comment_status' => 'closed',
                    'ping_status' => 'closed',
                ]
            );
        }

        update_option(Settings::OPTION_PAGES, $pages, true);
    }

    private static function findPageWithShortcode(string $shortcode): int
    {
        global $wpdb;

        $id = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts}
                  WHERE post_type = 'page' AND post_status IN ('publish','draft')
                    AND post_content LIKE %s
                  ORDER BY ID ASC LIMIT 1",
                '%[' . $wpdb->esc_like($shortcode) . '%'
            )
        );

        return null === $id ? 0 : (int) $id;
    }

    private static function suggestFromAddress(): string
    {
        $host = wp_parse_url((string) home_url(), PHP_URL_HOST);
        if (! is_string($host) || '' === $host) {
            return (string) get_option('admin_email');
        }

        $local = self::slug(_x('tickets', 'first part of the suggested sender address, before the @', 'smooth-entree'), 'tickets');

        return $local . '@' . preg_replace('/^www\./', '', $host);
    }

    /**
     * Een vertaalde slug, met een terugval voor als een vertaler er iets van
     * maakt wat na het opschonen leeg is (bijvoorbeeld alleen tekens die
     * sanitize_title niet kent).
     */
    private static function slug(string $translated, string $fallback): string
    {
        $slug = sanitize_title($translated);

        return '' !== $slug ? $slug : $fallback;
    }

    /**
     * Het land van de zaak raden uit de taal van de site: de_AT wordt AT,
     * nl_BE wordt BE. Staat dat land niet in de btw-tabel, of heeft de taal
     * geen land (zoals "fi"), dan blijft het bij de standaard; die is in de
     * instellingen met een klik te wijzigen.
     */
    private static function countryFromLocale(string $locale): string
    {
        $parts = explode('_', $locale);
        $country = strtoupper($parts[1] ?? '');

        $byLanguage = ['fi' => 'FI', 'et' => 'EE', 'lv' => 'LV', 'el' => 'GR', 'hr' => 'HR', 'ja' => 'JP'];
        if ('' === $country || 2 !== strlen($country)) {
            $country = $byLanguage[$parts[0]] ?? '';
        }

        return \SmoothEntree\Tax\VatRates::isKnown($country) ? $country : Settings::defaults()['venue_country'];
    }
}
