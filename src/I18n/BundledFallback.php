<?php

declare(strict_types=1);

namespace SmoothEntree\I18n;

/**
 * De eigen vertaling als vangnet onder het taalpakket van wordpress.org.
 *
 * Staat er een taalpakket in wp-content/languages/plugins, dan laadt WordPress
 * alleen dat en niet de vertaling in de map van de plugin. Een string die op
 * translate.wordpress.org nog niet is goedgekeurd, stond dan in het Engels,
 * terwijl de plugin hem zelf wel vertaald meelevert (gezien bij 0.5.0: 66
 * strings in acht talen, in het Spaans 289). Daarom laden we de eigen
 * vertaling erachter: wat het pakket heeft, wint; wat het mist, komt uit de
 * plugin.
 *
 * Bij switch_to_locale (een mail in de taal van de koper) laadt WordPress de
 * vertaling opnieuw, weer alleen het pakket; daarom ook op change_locale.
 */
final class BundledFallback
{
    public const DOMAIN = 'smooth-entree';

    public static function register(): void
    {
        add_action('change_locale', [self::class, 'load']);
    }

    /** Laad pakket en eigen vertaling voor deze taal, in die volgorde. */
    public static function load(string $locale = ''): void
    {
        $locale = '' !== $locale ? $locale : determine_locale();

        if ('en_US' === $locale || '' === $locale) {
            return;
        }

        $pack = self::pack($locale);
        $own = self::own($locale);

        // Zonder taalpakket vindt WordPress de eigen vertaling zelf al.
        if (null === $pack || null === $own) {
            return;
        }

        // Eerst het pakket, zodat het voorgaat; is het domein al geladen (door
        // WordPress zelf, of door een __() die eerder viel), dan is dat het
        // pakket en hoeft het niet nog eens.
        if (! is_textdomain_loaded(self::DOMAIN)) {
            load_textdomain(self::DOMAIN, $pack, $locale);
        }

        load_textdomain(self::DOMAIN, $own, $locale);
    }

    /** Het taalpakket van wordpress.org voor deze taal, als .mo-pad. */
    public static function pack(string $locale): ?string
    {
        return self::find(WP_LANG_DIR . '/plugins/' . self::DOMAIN . '-' . $locale);
    }

    /** De vertaling die de plugin zelf meelevert, als .mo-pad. */
    public static function own(string $locale): ?string
    {
        return self::find(SMOOTHENTREE_DIR . 'languages/' . self::DOMAIN . '-' . $locale);
    }

    /**
     * load_textdomain() wil een .mo-pad en kiest zelf de .l10n.php ernaast als
     * die er is (sinds WordPress 6.5). Een pakket kan ook alleen een
     * .l10n.php hebben; dan geven we toch het .mo-pad door.
     */
    private static function find(string $base): ?string
    {
        if (is_readable($base . '.mo') || is_readable($base . '.l10n.php')) {
            return $base . '.mo';
        }

        return null;
    }
}
