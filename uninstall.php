<?php
/**
 * Opruimen bij het verwijderen van de plugin.
 *
 * Standaard blijft alles staan. Een plugin verwijderen is niet hetzelfde als
 * je omzetgeschiedenis weggooien, en de fiscale bewaarplicht van zeven jaar
 * kent geen uitzondering voor "ik had een andere plugin gevonden".
 *
 * Alleen als iemand in de instellingen uitdrukkelijk heeft aangevinkt dat de
 * gegevens weg mogen, gaan de tabellen eraan.
 *
 * @package SmoothEntree
 */

declare(strict_types=1);

if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

$smoothentree_settings = get_option('smoothentree_settings', []);

if (! is_array($smoothentree_settings) || empty($smoothentree_settings['delete_data_on_uninstall'])) {
    return;
}

require_once __DIR__ . '/vendor/autoload.php';

if (class_exists(\SmoothEntree\Install\Migrator::class)) {
    \SmoothEntree\Install\Migrator::dropAll();
}

foreach (
    [
        'smoothentree_settings',
        'smoothentree_gateways',
        'smoothentree_pages',
        'smoothentree_secret',
        'smoothentree_db_version',
        'smoothentree_activated_at',
        'smoothentree_install_notices',
        'smoothentree_cron_last_run',
        'smoothentree_sweep_last',
        'smoothentree_setup_dismissed',
        'smoothentree_selftest_result',
        'smoothentree_seat_layouts',
    ] as $smoothentree_option
) {
    delete_option($smoothentree_option);
}

/*
 * En wat er per beheerder is onthouden: of hij het lijstje "Zo begin je" heeft
 * weggeklikt. Dat is een gebruikersinstelling en staat dus niet bij de opties.
 */
if (class_exists(\SmoothEntree\Admin\FirstSteps::class)) {
    delete_metadata('user', 0, \SmoothEntree\Admin\FirstSteps::hiddenMetaKey(), '', true);
}

/*
 * En de opties met een naam per avond: de stand van een afgelasting die aan de
 * gang was staat in smoothentree_bulk_cancel_<avond>. Die kun je niet bij naam
 * opnoemen, dus die gaan op patroon.
 */
global $wpdb;

$wpdb->query(
    $wpdb->prepare(
        "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
        $wpdb->esc_like('smoothentree_bulk_cancel_') . '%'
    )
);

// De evenementen zelf zijn gewone posts; die laten we staan, zodat de agenda
// niet ineens leeg is als iemand de plugin per ongeluk verwijdert.
