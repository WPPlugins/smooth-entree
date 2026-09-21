<?php

declare(strict_types=1);

namespace SmoothEntree\Admin;

use SmoothEntree\Install\Activator;
use SmoothEntree\Payments\GatewayRegistry;
use SmoothEntree\Support\Settings;

/**
 * Meldingen bovenaan het beheerscherm.
 *
 * Terughoudend gebruikt: alleen als er iets is dat kaartverkoop in de weg
 * staat. Een plugin die elke week om een review vraagt is een plugin die
 * mensen deactiveren.
 */
final class Notices
{
    public function register(): void
    {
        add_action('admin_notices', [$this, 'render']);
        add_action('admin_init', [$this, 'maybeDismiss']);
    }

    public function render(): void
    {
        if (! current_user_can(Menu::CAPABILITY)) {
            return;
        }

        $this->renderDatabaseError();
        $this->renderInstallNotices();
        $this->renderSetupNotice();
    }

    /**
     * De tabellen konden niet gemaakt worden. Dat hoort iemand te weten
     * voordat de eerste gast een kaartje probeert te kopen, dus deze melding
     * is niet weg te klikken: hij verdwijnt vanzelf zodra het wel lukt, en de
     * plugin probeert het bij elk bezoek aan het beheerscherm opnieuw.
     */
    private function renderDatabaseError(): void
    {
        $error = \SmoothEntree\Install\Migrator::lastError();

        if ('' === $error) {
            return;
        }

        printf(
            '<div class="notice notice-error"><p><strong>%s</strong> %s</p><p><code>%s</code></p></div>',
            esc_html__('Smooth Entree could not create its database tables.', 'smooth-entree'),
            esc_html__('Ticket sales will not work until this is solved. The plugin tries again on every visit to the admin. If it keeps failing, send this message to your hosting provider:', 'smooth-entree'),
            esc_html($error)
        );
    }

    /** Meldingen die bij de activatie zijn vastgesteld, zoals een ontbrekende InnoDB. */
    private function renderInstallNotices(): void
    {
        $notices = get_option(Activator::OPTION_NOTICES, []);

        if (! is_array($notices) || ! $notices) {
            return;
        }

        foreach ($notices as $notice) {
            printf('<div class="notice notice-warning"><p>%s</p></div>', esc_html((string) $notice));
        }

        delete_option(Activator::OPTION_NOTICES);
    }

    /**
     * Zolang er geen betaalmethode is, kan de site alleen gratis reserveringen
     * aannemen. Dat is precies het soort ding dat je pas ontdekt als de eerste
     * gast wil betalen.
     */
    private function renderSetupNotice(): void
    {
        if (get_option('smoothentree_setup_dismissed')) {
            return;
        }

        if (GatewayRegistry::availableForCheckout()) {
            return;
        }

        /*
         * Op het eigen dashboard staat het lijstje "Zo begin je" al, en daar
         * staat dit er met zoveel woorden in. Twee keer hetzelfde vragen op
         * een scherm is een keer te veel; op alle andere schermen blijft deze
         * melding gewoon staan.
         */
        $page = isset($_GET['page']) ? sanitize_key((string) wp_unslash($_GET['page'])) : ''; // phpcs:ignore WordPress.Security.NonceVerification
        if (Menu::SLUG === $page && ! FirstSteps::isHidden()) {
            return;
        }

        // Niet meteen zeuren: pas nadat iemand een evenement heeft aangemaakt.
        $hasEvents = (bool) get_posts(
            [
                'post_type' => \SmoothEntree\Events\PostType::POST_TYPE,
                'numberposts' => 1,
                'fields' => 'ids',
                'post_status' => 'any',
            ]
        );

        if (! $hasEvents) {
            return;
        }

        printf(
            '<div class="notice notice-info is-dismissible"><p>%s <a href="%s">%s</a> &middot; <a href="%s">%s</a></p></div>',
            esc_html__('No payment method is set up yet, so guests can only make free reservations.', 'smooth-entree'),
            esc_url(Menu::url('smoothentree-settings', ['tab' => 'betalen'])),
            esc_html__('Set up now', 'smooth-entree'),
            esc_url(add_query_arg('smoothentree_dismiss', 'setup')),
            esc_html__('later', 'smooth-entree')
        );
    }

    public function maybeDismiss(): void
    {
        if (! isset($_GET['smoothentree_dismiss']) || ! current_user_can(Menu::CAPABILITY)) {
            return;
        }

        if ('setup' === sanitize_key((string) wp_unslash($_GET['smoothentree_dismiss']))) {
            update_option('smoothentree_setup_dismissed', 1, false);
        }
    }
}
