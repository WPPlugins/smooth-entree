<?php

declare(strict_types=1);

namespace SmoothEntree\Mail;

use SmoothEntree\Support\Settings;

/**
 * De eigen huisstijl van de zaak in de ticketmail en op het pdf-kaartje: een
 * logo, een kleur, een eigen begintekst en een eigen voettekst.
 *
 * Alles is optioneel. Zonder instellingen ziet de mail eruit zoals altijd:
 * de naam van de zaak bovenaan en zwarte knoppen.
 *
 * Het logo gaat als ingesloten afbeelding (cid) mee, net als de QR-codes.
 * Een externe afbeelding blokkeert Outlook standaard, en een logo dat pas na
 * "afbeeldingen weergeven" verschijnt is erger dan geen logo.
 */
final class Branding
{
    public const DEFAULT_ACCENT = '#1c1c1c';
    public const LOGO_CID = 'logo';

    /** Zo groot staat het logo hoogstens in de mail, in pixels. */
    private const LOGO_MAX_WIDTH = 200;
    private const LOGO_MAX_HEIGHT = 80;

    public static function accent(): string
    {
        $color = sanitize_hex_color(Settings::string('mail_accent'));

        return is_string($color) && '' !== $color ? self::longHex($color) : self::DEFAULT_ACCENT;
    }

    /**
     * Wit of bijna zwart, wat het best leesbaar is op de eigen kleur. Een zaak
     * met geel als huiskleur krijgt zo geen witte tekst op een gele knop.
     */
    public static function onAccent(): string
    {
        [$r, $g, $b] = self::rgb(self::accent());

        $lin = static fn (float $c): float => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        $luminance = 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);

        // Het omslagpunt waar zwart en wit even veel contrast geven.
        return $luminance > 0.179 ? '#1c1c1c' : '#ffffff';
    }

    /** @return array{0:float,1:float,2:float} de eigen kleur, van 0 tot 1 */
    public static function accentRgb(): array
    {
        return self::rgb(self::accent());
    }

    public static function intro(): string
    {
        return trim(Settings::string('mail_intro'));
    }

    public static function footer(): string
    {
        return trim(Settings::string('mail_footer'));
    }

    public static function attachPdf(): bool
    {
        return Settings::bool('pdf_attach');
    }

    public static function logoId(): int
    {
        $id = Settings::int('mail_logo_id');

        return $id > 0 && wp_attachment_is_image($id) ? $id : 0;
    }

    /**
     * Het logo voor in de mail: het bestand en de maat waarop het getoond
     * wordt. Liefst een verkleinde versie uit de mediabibliotheek, zodat een
     * logo van vier megapixel de mail niet zwaar maakt.
     *
     * @return array{path:string, cid:string, name:string, width:int, height:int}|null
     */
    public static function mailLogo(): ?array
    {
        $id = self::logoId();

        if (0 === $id) {
            return null;
        }

        $path = (string) get_attached_file($id);
        $meta = wp_get_attachment_metadata($id);
        $width = (int) ($meta['width'] ?? 0);
        $height = (int) ($meta['height'] ?? 0);

        // Een verkleinde versie die nog minstens zo breed is als het logo in
        // de mail; liefst de grotere, voor scherpte op een telefoonscherm.
        foreach (['medium_large', 'medium'] as $size) {
            $smaller = image_get_intermediate_size($id, $size);

            if (! is_array($smaller) || empty($smaller['path']) || (int) $smaller['width'] < self::LOGO_MAX_WIDTH) {
                continue;
            }

            $candidate = trailingslashit((string) wp_get_upload_dir()['basedir']) . $smaller['path'];

            if (is_readable($candidate)) {
                $path = $candidate;
                break;
            }
        }

        $type = wp_check_filetype($path);
        if ('' === $path || ! is_readable($path) || ! in_array($type['type'], ['image/png', 'image/jpeg', 'image/gif'], true)) {
            return null;
        }

        if ($width <= 0 || $height <= 0) {
            return null;
        }

        $scale = min(1, self::LOGO_MAX_WIDTH / $width, self::LOGO_MAX_HEIGHT / $height);

        return [
            'path' => $path,
            'cid' => self::LOGO_CID,
            'name' => 'logo.' . ('image/jpeg' === $type['type'] ? 'jpg' : ('image/gif' === $type['type'] ? 'gif' : 'png')),
            'width' => max(1, (int) round($width * $scale)),
            'height' => max(1, (int) round($height * $scale)),
        ];
    }

    /**
     * Het logo als JPEG voor het pdf-kaartje, op een witte achtergrond. Een
     * PDF kan een JPEG zo bevatten; een doorzichtige PNG zou eerst ontleed
     * moeten worden. Zonder GD geen logo op de pdf, wel de naam van de zaak.
     *
     * @return array{data:string, width:int, height:int}|null
     */
    public static function pdfLogo(): ?array
    {
        $id = self::logoId();

        if (0 === $id || ! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) {
            return null;
        }

        $raw = @file_get_contents((string) get_attached_file($id));
        $source = false !== $raw ? @imagecreatefromstring($raw) : false;

        if (false === $source) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, 800 / max(1, $width));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 255, 255, 255));
        imagealphablending($canvas, true);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        ob_start();
        // Hoge kwaliteit: bij minder wordt de witte achtergrond rond een logo
        // net niet wit, en dan staat er een grijs kader om het logo.
        imagejpeg($canvas, null, 96);
        $jpeg = (string) ob_get_clean();

        return '' !== $jpeg ? ['data' => $jpeg, 'width' => $newWidth, 'height' => $newHeight] : null;
    }

    /** "#abc" wordt "#aabbcc", zodat de rest maar met een vorm rekening hoeft te houden. */
    private static function longHex(string $hex): string
    {
        $hex = ltrim(strtolower($hex), '#');

        if (3 === strlen($hex)) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }

        return '#' . $hex;
    }

    /** @return array{0:float,1:float,2:float} */
    private static function rgb(string $hex): array
    {
        $hex = ltrim(self::longHex($hex), '#');

        return [
            hexdec(substr($hex, 0, 2)) / 255,
            hexdec(substr($hex, 2, 2)) / 255,
            hexdec(substr($hex, 4, 2)) / 255,
        ];
    }
}
