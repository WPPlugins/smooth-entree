<?php

declare(strict_types=1);

namespace SmoothEntree\Tickets;

use SmoothEntree\Support\Hmac;

/**
 * De QR op het kaartje.
 *
 * Inhoud is bewust geen URL maar "CODE.HANDTEKENING". Een URL zou betekenen
 * dat de scanner internet nodig heeft om er iets mee te kunnen; met een
 * ondertekende code kan de deurscanner offline vaststellen dat de QR uit deze
 * zaal komt.
 *
 * Twee uitvoerformaten, en dat is geen luxe:
 *
 *   SVG  voor op een webpagina. Zuiver PHP, dus werkt op elke server, en
 *        blijft scherp als iemand op zijn telefoon inzoomt.
 *   PNG  voor in de mail. Vereist GD of Imagick. SVG in een mail heeft geen
 *        zin: Gmail verwijdert het en Outlook toont het niet.
 *
 * Heeft een server geen van beide extensies, dan komt er geen QR in de mail.
 * Dat is te overleven, want de code staat er ook als tekst en er is een link
 * naar de kaartjespagina, maar het hoort wel zichtbaar te zijn. Vandaar
 * hasPngSupport(), die op het controlescherm wordt nagekeken.
 */
final class QrCode
{
    public static function payloadFor(string $ticketCode): string
    {
        return Hmac::payload($ticketCode);
    }

    public static function hasPngSupport(): bool
    {
        return extension_loaded('gd') || extension_loaded('imagick');
    }

    /** SVG-markup voor op een webpagina. */
    public static function svg(string $ticketCode, int $scale = 6): ?string
    {
        return self::render($ticketCode, 'svg', $scale);
    }

    /**
     * Data-URI om zo in een img-tag te zetten.
     *
     * PNG als het kan, want dat is hier veruit het kleinst: ongeveer 800 bytes
     * tegen 18 kB voor dezelfde code als SVG. Bij zes kaartjes op een pagina
     * scheelt dat meer dan honderd kilobyte op een telefoon aan de deur.
     * Zonder GD of Imagick valt het terug op SVG, dat altijd werkt.
     */
    public static function dataUri(string $ticketCode, int $scale = 8): ?string
    {
        $png = self::png($ticketCode, $scale);

        if (null !== $png) {
            return 'data:image/png;base64,' . base64_encode($png);
        }

        $svg = self::svg($ticketCode, $scale);

        return null === $svg ? null : 'data:image/svg+xml;base64,' . base64_encode($svg);
    }

    /** PNG-bytes, of null als deze server geen afbeeldingen kan maken. */
    public static function png(string $ticketCode, int $scale = 6): ?string
    {
        if (extension_loaded('gd')) {
            return self::render($ticketCode, 'png', $scale);
        }

        if (extension_loaded('imagick')) {
            return self::render($ticketCode, 'imagick', $scale);
        }

        return null;
    }

    /**
     * Schrijft de PNG naar een tijdelijk bestand, voor gebruik als ingesloten
     * afbeelding in een mail. Mailer ruimt het bestand na verzending op.
     */
    public static function toTempFile(string $ticketCode, int $scale = 6): ?string
    {
        $png = self::png($ticketCode, $scale);

        if (null === $png) {
            return null;
        }

        $path = trailingslashit(get_temp_dir()) . 'smoothentree-qr-' . $ticketCode . '.png';

        return false === file_put_contents($path, $png) ? null : $path;
    }

    /**
     * De vakjes van de QR, zonder witte rand: true is donker. Voor het
     * pdf-kaartje, dat ze zelf tekent en daarom geen GD of Imagick nodig
     * heeft.
     *
     * @return array<int, array<int, bool>>|null
     */
    public static function matrix(string $ticketCode): ?array
    {
        foreach (['SmoothEntree\Vendor\chillerlan\QRCode\\', 'chillerlan\QRCode\\'] as $namespace) {
            $qrClass = $namespace . 'QRCode';
            $optionsClass = $namespace . 'QROptions';

            if (! class_exists($qrClass) || ! class_exists($optionsClass)) {
                continue;
            }

            try {
                $options = new $optionsClass(['eccLevel' => 1, 'addQuietzone' => false]);
                $matrix = (new $qrClass($options))->addByteSegment(self::payloadFor($ticketCode))->getQRMatrix()->getMatrix(true);

                return is_array($matrix) && $matrix ? $matrix : null;
            } catch (\Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * De bibliotheek kiest het uitvoerformaat op outputType. Dat veld wint van
     * outputInterface, ook als je die laatste zet; dat kostte een half uur
     * uitzoeken en staat daarom hier.
     */
    private static function render(string $ticketCode, string $outputType, int $scale): ?string
    {
        $payload = self::payloadFor($ticketCode);

        // De geprefixte kopie eerst. Dat is niet alleen een voorkeur: in de
        // uitgeleverde zip staat de onbewerkte kopie er niet meer, terwijl de
        // autoloader van composer er nog naar verwijst. Eerst naar de
        // onbewerkte naam vragen levert dan bij elke QR een waarschuwing over
        // een bestand dat niet bestaat.
        foreach (['SmoothEntree\Vendor\chillerlan\QRCode\\', 'chillerlan\QRCode\\'] as $namespace) {
            $qrClass = $namespace . 'QRCode';
            $optionsClass = $namespace . 'QROptions';

            if (! class_exists($qrClass) || ! class_exists($optionsClass)) {
                continue;
            }

            try {
                $options = new $optionsClass(
                    [
                        'outputType' => $outputType,
                        'outputBase64' => false,
                        'scale' => $scale,
                        // Niveau M leest nog steeds van een vies telefoonscherm
                        // in een half donkere zaal.
                        'eccLevel' => 1,
                        'quietzoneSize' => 3,
                    ]
                );

                $result = (new $qrClass($options))->render($payload);

                return is_string($result) && '' !== $result ? $result : null;
            } catch (\Throwable $e) {
                if (defined('WP_DEBUG') && WP_DEBUG) {
                    // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- alleen met WP_DEBUG aan, en dit is de enige plek waar dit stil zou misgaan.
                    error_log('[smoothentree] creating QR code failed: ' . $e->getMessage());
                }

                return null;
            }
        }

        return null;
    }
}
