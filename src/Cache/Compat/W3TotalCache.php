<?php

declare(strict_types=1);

namespace SmoothEntree\Cache\Compat;

use SmoothEntree\Cache\CacheAdapter;

final class W3TotalCache implements CacheAdapter
{
    public function name(): string
    {
        return 'W3 Total Cache';
    }

    public function isActive(): bool
    {
        return defined('W3TC') || defined('W3TC_VERSION');
    }

    /**
     * W3TC bewaart zijn configuratie in een bestand dat we niet zomaar mogen
     * herschrijven. De uitsluiting loopt daarom via het filter in NoCache; hier
     * alleen een melding als de beheerder het toch wil vastleggen.
     */
    public function exclude(array $paths): string
    {
        return sprintf(
            /* translators: %s: comma-separated list of paths */
            __('W3 Total Cache: add these paths under Page Cache > Advanced > Never cache the following pages: %s', 'smooth-entree'),
            implode(', ', array_map(static fn (string $p): string => '/' . $p . '/*', $paths))
        );
    }

    public function purgePost(int $postId): void
    {
        if (function_exists('w3tc_flush_post')) {
            w3tc_flush_post($postId);
        }
    }
}
