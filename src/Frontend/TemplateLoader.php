<?php

declare(strict_types=1);

namespace SmoothEntree\Frontend;

/**
 * Templates met overschrijfmogelijkheid vanuit het thema.
 *
 * Zoekvolgorde: child-thema/smoothentree/..., thema/smoothentree/..., plugin/templates/...
 * Divi-sites willen hun eigen opmaak, en een cafe dat zijn mail wil aanpassen
 * moet dat kunnen zonder de plugin te wijzigen (want dan overleeft het geen
 * update).
 */
final class TemplateLoader
{
    public const THEME_DIR = 'smoothentree';

    /** @param array<string, mixed> $data */
    public static function render(string $relativePath, array $data = []): void
    {
        $file = self::locate($relativePath);

        if (null === $file) {
            return;
        }

        // extract() is hier verdedigbaar: templates lezen prettiger met $order
        // dan met $data['order'], en de sleutels komen uit onze eigen code.
        // EXTR_SKIP zorgt dat $file en $data zelf niet overschreven worden.
        extract($data, EXTR_SKIP); // phpcs:ignore WordPress.PHP.DontExtract

        include $file;
    }

    /** @param array<string, mixed> $data */
    public static function capture(string $relativePath, array $data = []): string
    {
        ob_start();
        self::render($relativePath, $data);

        return (string) ob_get_clean();
    }

    public static function locate(string $relativePath): ?string
    {
        $relativePath = ltrim($relativePath, '/');

        $candidates = [
            get_stylesheet_directory() . '/' . self::THEME_DIR . '/' . $relativePath,
            get_template_directory() . '/' . self::THEME_DIR . '/' . $relativePath,
            SMOOTHENTREE_DIR . 'templates/' . $relativePath,
        ];

        /** @var array<int, string> $candidates */
        $candidates = apply_filters('smoothentree_template_candidates', $candidates, $relativePath);

        foreach ($candidates as $candidate) {
            if (file_exists($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public static function exists(string $relativePath): bool
    {
        return null !== self::locate($relativePath);
    }
}
