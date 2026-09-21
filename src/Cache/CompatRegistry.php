<?php

declare(strict_types=1);

namespace SmoothEntree\Cache;

use SmoothEntree\Support\Settings;

/**
 * Cache-plugins zijn de grootste bron van ellende bij kaartverkoop op
 * WordPress. Op de pilotsite zag elke bezoeker op 3 september de winkelwagen
 * van iemand anders omdat WP Fastest Cache de afrekenpagina had opgeslagen.
 *
 * Deze klasse doet twee dingen: bij activatie de uitsluitingen zetten bij de
 * cache-plugin die actief is, en tijdens elk request de headers zetten voor
 * pagina's die nooit gecachet mogen worden.
 */
final class CompatRegistry
{
    /** Padfragmenten die per definitie bezoekersafhankelijk zijn. */
    public static function excludedPaths(): array
    {
        $pages = Settings::pages();
        $paths = ['smoothentree/scan', 'smoothentree-gateway'];

        foreach (['checkout', 'thankyou', 'tickets'] as $key) {
            $id = $pages[$key] ?? 0;
            if ($id > 0) {
                $path = trim((string) wp_parse_url((string) get_permalink($id), PHP_URL_PATH), '/');
                if ('' !== $path) {
                    $paths[] = $path;
                }
            }
        }

        return array_values(array_unique($paths));
    }

    /**
     * @return array<int, string> meldingen voor de beheerder
     */
    public static function applyExclusions(): array
    {
        $paths = self::excludedPaths();
        $notices = [];
        $handled = false;

        foreach (self::adapters() as $adapter) {
            if (! $adapter->isActive()) {
                continue;
            }

            $handled = true;
            $result = $adapter->exclude($paths);
            if ('' !== $result) {
                $notices[] = $result;
            }
        }

        if (! $handled && self::someCacheLikelyActive()) {
            $notices[] = sprintf(
                /* translators: %s: comma-separated list of paths */
                __('A caching plugin seems to be active that Smooth Entree cannot configure automatically. Exclude these paths from caching by hand: %s', 'smooth-entree'),
                implode(', ', array_map(static fn (string $p): string => '/' . $p . '/', $paths))
            );
        }

        return $notices;
    }

    /** @return array<int, CacheAdapter> */
    public static function adapters(): array
    {
        return [
            new Compat\WpFastestCache(),
            new Compat\WpRocket(),
            new Compat\LiteSpeed(),
            new Compat\W3TotalCache(),
            new Compat\CacheEnabler(),
        ];
    }

    /** @return array<int, string> namen van actieve cache-plugins */
    public static function activeAdapterNames(): array
    {
        $names = [];
        foreach (self::adapters() as $adapter) {
            if ($adapter->isActive()) {
                $names[] = $adapter->name();
            }
        }

        return $names;
    }

    private static function someCacheLikelyActive(): bool
    {
        if (defined('WP_CACHE') && WP_CACHE) {
            return true;
        }

        return file_exists(WP_CONTENT_DIR . '/advanced-cache.php');
    }
}
