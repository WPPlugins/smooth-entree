<?php
/**
 * Plugin Name:       Smooth Entree
 * Plugin URI:        https://smoothentree.com
 * Description:       Events and ticket sales for venues with live music. Calendar, iDEAL checkout, a QR ticket by email and scanning at the door.
 * Version:           0.4.3
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            H4IT
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       smooth-entree
 * Domain Path:       /languages
 *
 * De naam staat vast sinds 6 september 2026. Hernoemen kan nog met
 * bin/rename.mjs, maar alleen zolang er nergens een tabel in productie staat;
 * daarna is er een migratie nodig die de tabellen omdoopt.
 *
 * @package SmoothEntree
 */

declare(strict_types=1);

namespace SmoothEntree;

if (! defined('ABSPATH')) {
    exit;
}

const VERSION = '0.4.3';

/*
 * Draait er al een kopie van deze plugin, dan hier stoppen.
 *
 * Twee kopieën in wp-content/plugins is zeldzaam maar het gebeurt: een
 * handmatig geuploade map naast een installatie uit de plugincatalogus, of een
 * map die bij een migratie is blijven staan. Zonder deze controle geeft dat een
 * fatal error op de eerste functie die twee keer gedeclareerd wordt, en dan
 * ligt de hele site plat in plaats van alleen de kaartverkoop.
 */
if (defined('SMOOTHENTREE_FILE')) {
    add_action(
        'admin_notices',
        static function (): void {
            if (! current_user_can('activate_plugins')) {
                return;
            }

            printf(
                '<div class="notice notice-error"><p><strong>%s</strong><br>%s<br><code>%s</code><br><code>%s</code></p></div>',
                esc_html__('Smooth Entree is installed twice.', 'smooth-entree'),
                esc_html__('A copy is already running; this second one does nothing. Delete one of these folders:', 'smooth-entree'),
                esc_html((string) SMOOTHENTREE_FILE),
                esc_html(__FILE__)
            );
        }
    );

    return;
}

define('SMOOTHENTREE_FILE', __FILE__);
define('SMOOTHENTREE_DIR', plugin_dir_path(__FILE__));
define('SMOOTHENTREE_URL', plugin_dir_url(__FILE__));
define('SMOOTHENTREE_BASENAME', plugin_basename(__FILE__));

/**
 * Minimum-eisen controleren voordat er iets geladen wordt. Een fatal error op
 * een cafesite die op zondagmiddag kaartjes verkoopt is het ergste wat er is,
 * dus liever een nette melding en verder niets doen.
 */
function requirements_met(): bool
{
    static $met = null;

    if (null !== $met) {
        return $met;
    }

    $problems = [];

    if (version_compare(PHP_VERSION, '8.1', '<')) {
        /* translators: %s: PHP version of the server */
        $problems[] = sprintf(__('Smooth Entree needs PHP 8.1 or higher; this server runs %s.', 'smooth-entree'), PHP_VERSION);
    }

    if (! file_exists(SMOOTHENTREE_DIR . 'vendor/autoload.php')) {
        $problems[] = __('The vendor/ folder is missing. Run "composer install" or use the zip from the release.', 'smooth-entree');
    }

    if ($problems) {
        add_action(
            'admin_notices',
            static function () use ($problems): void {
                if (! current_user_can('activate_plugins')) {
                    return;
                }
                echo '<div class="notice notice-error"><p><strong>' . esc_html__('Smooth Entree cannot start.', 'smooth-entree') . '</strong></p><ul style="list-style:disc;padding-left:20px">';
                foreach ($problems as $problem) {
                    echo '<li>' . esc_html($problem) . '</li>';
                }
                echo '</ul></div>';
            }
        );
        $met = false;

        return false;
    }

    $met = true;

    return true;
}

if (! requirements_met()) {
    return;
}

require_once SMOOTHENTREE_DIR . 'vendor/autoload.php';

// Meegeleverde bibliotheken staan onder de eigen namespace van de plugin, zodat
// een tweede plugin met dezelfde bibliotheek in een andere versie geen fatal
// error geeft. Strauss zet ze daar neer en maakt deze autoloader; hij wordt
// apart ingeladen omdat composer hem niet kent voordat Strauss gedraaid heeft.
if (file_exists(SMOOTHENTREE_DIR . 'vendor-prefixed/autoload.php')) {
    require_once SMOOTHENTREE_DIR . 'vendor-prefixed/autoload.php';
}

register_activation_hook(__FILE__, [Install\Activator::class, 'activate']);
register_deactivation_hook(__FILE__, [Install\Activator::class, 'deactivate']);

// De plugin start op plugins_loaded zodat andere plugins (cache, SMTP, WPML)
// hun filters al geregistreerd hebben en wij ons daaraan kunnen aanpassen.
add_action(
    'plugins_loaded',
    static function (): void {
        Plugin::instance()->boot();
    },
    5
);
