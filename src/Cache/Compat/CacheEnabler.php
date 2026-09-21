<?php

declare(strict_types=1);

namespace SmoothEntree\Cache\Compat;

use SmoothEntree\Cache\CacheAdapter;

final class CacheEnabler implements CacheAdapter
{
    public function name(): string
    {
        return 'Cache Enabler';
    }

    public function isActive(): bool
    {
        return class_exists('Cache_Enabler');
    }

    public function exclude(array $paths): string
    {
        $stored = get_option('cache_enabler', []);
        if (! is_array($stored)) {
            return '';
        }

        $current = (string) ($stored['excluded_page_paths'] ?? '');
        $parts = array_filter(array_map('trim', explode(',', $current)));

        $changed = false;
        foreach ($paths as $path) {
            $regex = '^/' . preg_quote(trim($path, '/'), '/');
            if (! in_array($regex, $parts, true)) {
                $parts[] = $regex;
                $changed = true;
            }
        }

        if ($changed) {
            $stored['excluded_page_paths'] = implode(',', $parts);
            update_option('cache_enabler', $stored);
        }

        return '';
    }

    public function purgePost(int $postId): void
    {
        if (class_exists('Cache_Enabler') && method_exists('Cache_Enabler', 'clear_page_cache_by_post')) {
            \Cache_Enabler::clear_page_cache_by_post($postId);
        }
    }
}
