<?php

declare(strict_types=1);

namespace SmoothEntree\Cache\Compat;

use SmoothEntree\Cache\CacheAdapter;

/**
 * WP Fastest Cache, de plugin die op de pilotsite de afrekenpagina cachete.
 *
 * Belangrijk detail dat een uur zoeken kostte: WPFC serveert cache op twee
 * manieren, via .htaccess en via PHP. De PHP-laag leest uitsluitend de optie
 * WpFastestCacheExclude uit de database. Alleen .htaccess aanpassen is dus
 * niet genoeg; het omgekeerde ook niet.
 */
final class WpFastestCache implements CacheAdapter
{
    private const OPTION = 'WpFastestCacheExclude';

    public function name(): string
    {
        return 'WP Fastest Cache';
    }

    public function isActive(): bool
    {
        return class_exists('WpFastestCache') || defined('WPFC_MAIN_PATH');
    }

    public function exclude(array $paths): string
    {
        $stored = get_option(self::OPTION);
        $rules = is_string($stored) ? json_decode($stored, true) : [];
        if (! is_array($rules)) {
            $rules = [];
        }

        $existing = [];
        foreach ($rules as $rule) {
            if (is_array($rule) && isset($rule['content'])) {
                $existing[] = strtolower((string) $rule['content']);
            }
        }

        $added = 0;
        foreach ($paths as $path) {
            if (in_array(strtolower($path), $existing, true)) {
                continue;
            }

            $rules[] = [
                'prefix' => str_contains($path, '=') ? 'contain' : 'startwith',
                'content' => $path,
                'type' => 'page',
            ];
            $added++;
        }

        if ($added > 0) {
            update_option(self::OPTION, wp_json_encode(array_values($rules)));
        }

        return '';
    }

    public function purgePost(int $postId): void
    {
        if (function_exists('wpfc_clear_post_cache_by_id')) {
            wpfc_clear_post_cache_by_id($postId);
        }
    }
}
