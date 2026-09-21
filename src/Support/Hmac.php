<?php

declare(strict_types=1);

namespace SmoothEntree\Support;

/**
 * De handtekening onder een ticketcode. Hierdoor kan de deurscanner offline
 * zien of een QR uit deze zaal komt, zonder de database te kunnen raadplegen.
 */
final class Hmac
{
    public const OPTION_SECRET = 'smoothentree_secret';

    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ'; // Crockford base32

    /** Korter dan dit is geen handtekening maar ruis. */
    private const MIN_SIGNATURE = 6;

    /** Bestaat het geheim nog niet, dan wordt het hier aangemaakt. */
    public static function secret(): string
    {
        $secret = get_option(self::OPTION_SECRET);

        if (! is_string($secret) || strlen($secret) < 32) {
            $secret = bin2hex(random_bytes(32));
            update_option(self::OPTION_SECRET, $secret, false);
        }

        return $secret;
    }

    /** Acht tekens is genoeg: raden kost 32^8 pogingen aan een fysieke deur. */
    public static function sign(string $code, int $length = 8): string
    {
        $raw = hash_hmac('sha256', $code, self::secret(), true);

        return substr(self::base32($raw), 0, $length);
    }

    public static function verify(string $code, string $signature): bool
    {
        // Een lege of afgeknotte handtekening is geen handtekening. Zonder
        // deze ondergrens zou "CODE." met een lege handtekening als geldig
        // uit de vergelijking komen, want twee lege strings zijn gelijk.
        if (strlen($signature) < self::MIN_SIGNATURE) {
            return false;
        }

        return hash_equals(self::sign($code, strlen($signature)), strtoupper($signature));
    }

    /** Wat er daadwerkelijk in de QR staat. */
    public static function payload(string $code): string
    {
        return $code . '.' . self::sign($code);
    }

    /** @return array{0: string, 1: string} code en handtekening, of lege strings. */
    public static function split(string $payload): array
    {
        $payload = strtoupper(trim($payload));
        $dot = strrpos($payload, '.');

        if (false === $dot) {
            return [$payload, ''];
        }

        return [substr($payload, 0, $dot), substr($payload, $dot + 1)];
    }

    private static function base32(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            if (strlen($chunk) < 5) {
                $chunk = str_pad($chunk, 5, '0');
            }
            $out .= self::ALPHABET[bindec($chunk)];
        }

        return $out;
    }
}
