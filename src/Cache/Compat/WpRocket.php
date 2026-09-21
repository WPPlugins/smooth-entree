<?php

declare(strict_types=1);

namespace SmoothEntree\Cache\Compat;

use SmoothEntree\Cache\CacheAdapter;

final class WpRocket implements CacheAdapter
{
    public function name(): string
    {
        return 'WP Rocket';
    }

    public function isActive(): bool
    {
        return defined('WP_ROCKET_VERSION');
    }

    /**
     * WP Rocket leest uitsluitingen uit een filter, dus hier hoeft bij
     * activatie niets naar de database. Het filter zelf staat in NoCache.
     */
    public function exclude(array $paths): string
    {
        if (function_exists('rocket_clean_domain')) {
            rocket_clean_domain();
        }

        return '';
    }

    public function purgePost(int $postId): void
    {
        if (function_exists('rocket_clean_post')) {
            rocket_clean_post($postId);
        }
    }
}
