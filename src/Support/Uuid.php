<?php

declare(strict_types=1);

namespace SmoothEntree\Support;

final class Uuid
{
    public static function v4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public static function isValid(string $value): bool
    {
        return 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value);
    }

    /**
     * Willekeurige token voor een URL (mijn-kaartjes-link, apparaat-token).
     * Hex, want dat overleeft kopieren en plakken in WhatsApp.
     */
    public static function token(int $bytes = 16): string
    {
        return bin2hex(random_bytes($bytes));
    }
}
