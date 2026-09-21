<?php

declare(strict_types=1);

namespace SmoothEntree\Cache;

use SmoothEntree\Support\Settings;

/**
 * Zorgt dat de bezoekersafhankelijke pagina's nooit gecachet worden, op welke
 * laag dan ook: de plugin zelf, de bekende cache-plugins, en tussenliggende
 * proxies.
 */
final class NoCache
{
    public function register(): void
    {
        add_action('template_redirect', [$this, 'maybeDisableCache'], 0);
        add_filter('rocket_cache_reject_uri', [$this, 'filterPaths']);
        add_filter('w3tc_can_cache', [$this, 'filterCanCache'], 10, 1);
        add_filter('litespeed_control_cacheable', [$this, 'filterCanCache'], 10, 1);
        add_filter('rest_post_dispatch', [$this, 'noStoreOnRest'], 10, 3);
    }

    public function maybeDisableCache(): void
    {
        if (! $this->isSensitiveRequest()) {
            return;
        }

        self::disable();
    }

    /** Overal aan te roepen zodra duidelijk is dat een response persoonlijk is. */
    public static function disable(): void
    {
        // Deze drie namen liggen vast: cacheplugins kijken hiernaar en naar
        // niets anders. Een eigen voorvoegsel zou ze onzichtbaar maken.
        // phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound
        if (! defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        if (! defined('DONOTCACHEOBJECT')) {
            define('DONOTCACHEOBJECT', true);
        }
        if (! defined('DONOTCACHEDB')) {
            define('DONOTCACHEDB', true);
        }
        // phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound

        if (! headers_sent()) {
            nocache_headers();
            header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private', true);
        }

        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- dit is een haak van LiteSpeed zelf; onder een andere naam luistert er niemand.
        do_action('litespeed_control_set_nocache', 'smoothentree: personal page');
    }

    /** @param array<int, string> $uris */
    public function filterPaths(array $uris): array
    {
        foreach (CompatRegistry::excludedPaths() as $path) {
            $uris[] = '/' . trim($path, '/') . '/(.*)';
        }

        return $uris;
    }

    public function filterCanCache(mixed $can): mixed
    {
        return $this->isSensitiveRequest() ? false : $can;
    }

    /**
     * REST-antwoorden van deze plugin bevatten voorraad, winkelwagens en
     * kaartjes. Die mogen niet in een tussencache belanden.
     *
     * @param mixed $result
     * @param mixed $server
     * @param mixed $request
     */
    public function noStoreOnRest($result, $server, $request)
    {
        $route = is_object($request) && method_exists($request, 'get_route') ? (string) $request->get_route() : '';

        if (str_starts_with($route, '/smoothentree/')) {
            if (is_object($result) && method_exists($result, 'header')) {
                $result->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0, private');
            }
            self::disable();
        }

        return $result;
    }

    private function isSensitiveRequest(): bool
    {
        // Ook $_SERVER komt van buiten: eerst schoonmaken, dan pas lezen.
        $uri = isset($_SERVER['REQUEST_URI'])
            ? sanitize_text_field((string) wp_unslash($_SERVER['REQUEST_URI']))
            : '';

        if (isset($_GET['smoothentree-gateway']) || str_contains($uri, 'smoothentree-gateway')) {
            return true;
        }

        if (str_contains($uri, '/smoothentree/scan')) {
            return true;
        }

        $pages = Settings::pages();
        foreach (['checkout', 'thankyou', 'tickets'] as $key) {
            $id = $pages[$key] ?? 0;
            if ($id > 0 && is_page($id)) {
                return true;
            }
        }

        return false;
    }
}
