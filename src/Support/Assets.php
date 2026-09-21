<?php

declare(strict_types=1);

namespace SmoothEntree\Support;

/**
 * Het versienummer achter een stijl- of scriptbestand.
 *
 * Waarom dit bestaat: zonder versie bewaart de browser van de gast het bestand
 * en blijft hij na een update van de plugin het oude gebruiken, soms weken.
 * Met de pluginversie erachter haalt hij het na elke release een keer opnieuw
 * op, en verder nooit.
 *
 * Tijdens het ontwikkelen verandert die versie juist niet terwijl de bestanden
 * wel veranderen. Daarom komt er met WP_DEBUG aan het wijzigingsmoment van het
 * bestand achter. Dat scheelt een hoop verwarring bij het aanpassen van de
 * stijl op een testsite, en kost in productie niets: daar staat WP_DEBUG uit.
 */
final class Assets
{
    public static function version(string $relativePath): string
    {
        $version = defined('SmoothEntree\VERSION') ? \SmoothEntree\VERSION : '0';

        if (! defined('WP_DEBUG') || ! WP_DEBUG) {
            return $version;
        }

        $file = SMOOTHENTREE_DIR . ltrim($relativePath, '/');
        $stamp = file_exists($file) ? (int) filemtime($file) : 0;

        return $stamp > 0 ? $version . '.' . $stamp : $version;
    }

    public static function url(string $relativePath): string
    {
        return SMOOTHENTREE_URL . ltrim($relativePath, '/');
    }
}
