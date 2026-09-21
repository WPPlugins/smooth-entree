<?php

declare(strict_types=1);

namespace SmoothEntree\Admin;

use SmoothEntree\Import\ImportReport;
use SmoothEntree\Import\SourceDetector;
use SmoothEntree\Import\TecImporter;

/**
 * Overzetten vanaf een andere ticketplugin.
 *
 * Dit scherm is het verkoopargument. Een cafe met twee jaar agenda, Google-
 * posities en gedeelde links stapt niet over voor een goedkopere plugin; het
 * stapt over als het overzetten in tien minuten klaar is en er niets kapot
 * gaat.
 *
 * Daarom staat droogloop voorop: eerst zien wat er gebeurt, dan pas doen.
 */
final class ImportScreen
{
    public function render(): void
    {
        echo '<div class="wrap smoothentree-admin">';
        echo '<h1>' . esc_html__('Import', 'smooth-entree') . '</h1>';
        Menu::renderNotice();

        $sources = SourceDetector::withData();

        if (! $sources) {
            echo '<p>' . esc_html__('There is no other events or ticketing plugin with data on this site.', 'smooth-entree') . '</p>';
            echo '</div>';

            return;
        }

        echo '<p>' . esc_html__('Found on this site:', 'smooth-entree') . '</p>';

        echo '<table class="widefat striped"><thead><tr>';
        echo '<th>' . esc_html__('Plugin', 'smooth-entree') . '</th>';
        echo '<th>' . esc_html__('Events', 'smooth-entree') . '</th>';
        echo '<th>' . esc_html__('Orders', 'smooth-entree') . '</th>';
        echo '<th>' . esc_html__('Attendees', 'smooth-entree') . '</th>';
        echo '<th>' . esc_html__('Import', 'smooth-entree') . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($sources as $source) {
            printf(
                '<tr><td><strong>%s</strong></td><td>%d</td><td>%d</td><td>%d</td><td>%s</td></tr>',
                esc_html($source['label']),
                (int) $source['events'],
                (int) $source['orders'],
                (int) $source['attendees'],
                null !== $source['importer']
                    ? esc_html__('yes', 'smooth-entree')
                    : esc_html__('not yet', 'smooth-entree')
            );
        }

        echo '</tbody></table>';

        $this->renderTecPanel();
        $this->renderResult();

        echo '</div>';
    }

    private function renderTecPanel(): void
    {
        $tec = null;
        foreach (SourceDetector::withData() as $source) {
            if ('tec' === $source['id']) {
                $tec = $source;
            }
        }

        if (null === $tec) {
            return;
        }

        echo '<h2>' . esc_html__('The Events Calendar and Event Tickets', 'smooth-entree') . '</h2>';

        echo '<div class="smoothentree-panel">';
        echo '<p>' . esc_html__('Events are converted in place: the same page stays, with the same address, the same image and the same SEO fields. The base path of the URL is kept too, so /event/name/ stays /event/name/. You do not need to share anything again and no search results are lost.', 'smooth-entree') . '</p>';

        echo '<p><strong>' . esc_html__('Deactivate The Events Calendar once you are done.', 'smooth-entree') . '</strong> '
            . esc_html__('As long as it is active, two plugins claim the same web address, and the event pages return a 404.', 'smooth-entree') . '</p>';
        echo '<p>' . esc_html__('Orders and attendees are copied as history: paid, without a payment method. That way the revenue statistics continue and an old guest can still be found at the door.', 'smooth-entree') . '</p>';
        echo '<p>' . esc_html__('Sold through WooCommerce? That comes along too. With Event Tickets Plus a ticket is a WooCommerce product and the order is a WooCommerce order; both are read. Other products in your shop are left alone.', 'smooth-entree') . '</p>';

        echo '<p><strong>' . esc_html__('Make a database backup first.', 'smooth-entree') . '</strong> '
            . esc_html__('Converting events cannot be undone with a button.', 'smooth-entree') . '</p>';

        foreach (
            [
                'import_events' => __('Events', 'smooth-entree'),
                'import_ticket_types' => __('Ticket types', 'smooth-entree'),
                'import_orders' => __('Orders and attendees', 'smooth-entree'),
            ] as $task => $label
        ) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="smoothentree-inline-form">';
            Menu::printFormFields($task);
            printf('<strong>%s</strong> ', esc_html($label));
            printf(
                '<button class="button" name="dry_run" value="1">%s</button> ',
                esc_html__('Dry run', 'smooth-entree')
            );
            printf(
                '<button class="button button-primary" name="dry_run" value="0" data-smoothentree-confirm="%s">%s</button>',
                esc_attr__('Are you sure? Make a backup first.', 'smooth-entree'),
                esc_html__('Import', 'smooth-entree')
            );
            echo '</form>';
        }

        echo '</div>';
    }

    private function renderResult(): void
    {
        $report = get_transient('smoothentree_import_report');

        if (! is_array($report)) {
            return;
        }

        delete_transient('smoothentree_import_report');

        echo '<h2>' . esc_html__('Result', 'smooth-entree') . '</h2>';
        echo '<div class="smoothentree-panel">';

        if (! empty($report['dry_run'])) {
            echo '<p><strong>' . esc_html__('This was a dry run. Nothing was changed.', 'smooth-entree') . '</strong></p>';
        }

        echo '<ul class="smoothentree-list">';
        foreach ((array) ($report['counts'] ?? []) as $key => $value) {
            printf('<li>%s: <strong>%d</strong></li>', esc_html(ImportReport::label((string) $key)), (int) $value);
        }
        echo '</ul>';

        foreach ((array) ($report['samples'] ?? []) as $sample) {
            echo '<p class="smoothentree-muted"><code>' . esc_html((string) wp_json_encode($sample)) . '</code></p>';
        }

        foreach ((array) ($report['warnings'] ?? []) as $warning) {
            echo '<p class="smoothentree-muted">' . esc_html((string) $warning) . '</p>';
        }

        foreach ((array) ($report['errors'] ?? []) as $error) {
            echo '<p class="smoothentree-error">' . esc_html((string) $error) . '</p>';
        }

        echo '</div>';
    }

    public function handle(string $task): string
    {
        $dryRun = ! isset($_POST['dry_run'])
            || '1' === sanitize_text_field((string) wp_unslash($_POST['dry_run']));
        $importer = new TecImporter();

        $report = match ($task) {
            'import_events' => $importer->importEvents(['dry_run' => $dryRun, 'limit' => 500]),
            'import_ticket_types' => $importer->importTicketTypes(['dry_run' => $dryRun]),
            'import_orders' => $importer->importOrders(['dry_run' => $dryRun, 'limit' => 500]),
            default => null,
        };

        if (! $report instanceof ImportReport) {
            return Menu::url('smoothentree-import');
        }

        set_transient(
            'smoothentree_import_report',
            [
                'dry_run' => $report->dryRun,
                'counts' => $report->counts,
                'warnings' => $report->warnings,
                'errors' => $report->errors,
                'samples' => $report->samples,
            ],
            5 * MINUTE_IN_SECONDS
        );

        return Menu::notice(
            'smoothentree-import',
            $report->dryRun
                ? __('Dry run done. Below is what would happen.', 'smooth-entree')
                : __('Import done.', 'smooth-entree'),
            $report->errors ? 'error' : 'success'
        );
    }
}
