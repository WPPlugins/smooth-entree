<?php

declare(strict_types=1);

namespace SmoothEntree\Cache\Compat;

use SmoothEntree\Cache\CacheAdapter;

final class LiteSpeed implements CacheAdapter
{
    public function name(): string
    {
        return 'LiteSpeed Cache';
    }

    public function isActive(): bool
    {
        return defined('LSCWP_V') || class_exists('LiteSpeed\Core');
    }

    public function exclude(array $paths): string
    {
        $option = 'litespeed.conf.cache-exc';
        $stored = get_option($option, []);
        $list = is_array($stored) ? $stored : [];

        $changed = false;
        foreach ($paths as $path) {
            $uri = '/' . trim($path, '/');
            if (! in_array($uri, $list, true)) {
                $list[] = $uri;
                $changed = true;
            }
        }

        if ($changed) {
            update_option($option, $list);
        }

        return '';
    }

    public function purgePost(int $postId): void
    {
        // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- dit is een haak van LiteSpeed zelf; onder een andere naam luistert er niemand.
        do_action('litespeed_purge_post', $postId);
    }
}
