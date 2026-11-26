<?php

declare(strict_types=1);

namespace SmoothEntree;

use SmoothEntree\Admin\Menu;
use SmoothEntree\Admin\Notices;
use SmoothEntree\Cache\NoCache;
use SmoothEntree\Cli\Commands;
use SmoothEntree\Events\EventTable;
use SmoothEntree\Events\MetaBoxes;
use SmoothEntree\Events\PostType;
use SmoothEntree\Frontend\Agenda;
use SmoothEntree\Frontend\CheckoutPage;
use SmoothEntree\Frontend\EventTemplate;
use SmoothEntree\Frontend\MyTicketsPage;
use SmoothEntree\Frontend\Rest\RestRoutes;
use SmoothEntree\Frontend\ThankYouPage;
use SmoothEntree\Install\Migrator;
use SmoothEntree\Jobs\Handlers;
use SmoothEntree\Jobs\Scheduler;
use SmoothEntree\Mail\BounceWebhook;
use SmoothEntree\Payments\WebhookEndpoint;
use SmoothEntree\Privacy\Retention;
use SmoothEntree\Refunds\BulkCancelJob;
use SmoothEntree\Scan\AppRoute;
use SmoothEntree\Scan\RestController as ScanRest;

/**
 * De plugin zelf. Geen framework, geen service container met reflectie: een
 * lijst modules die zichzelf op de juiste hooks zetten.
 *
 * Op een site van een cafe draait dit naast Divi, een cachelaag, een
 * beveiligingsplugin en wat er verder nog geinstalleerd is. Hoe minder magie,
 * hoe makkelijker een probleem te vinden is.
 */
final class Plugin
{
    private static ?self $instance = null;

    private bool $booted = false;

    public static function instance(): self
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    public function boot(): void
    {
        if ($this->booted) {
            return;
        }

        $this->booted = true;

        $this->loadTextdomain();

        // Een update van de plugin kan nieuwe tabellen of kolommen nodig
        // hebben. De activatiehook draait niet bij een update via wp-admin,
        // dus dat moet hier gebeuren.
        if (Migrator::needsUpgrade()) {
            Migrator::migrate();
        }

        // Het post type moet op init geregistreerd worden en niet eerder:
        // anders zijn de vertalingen nog niet geladen en staan de labels in
        // het Engels in het beheerscherm.
        add_action('init', [new PostType(), 'register'], 5);

        $modules = [
            new EventTable(),
            // Ook buiten het beheerscherm: het legen van de prullenbak na
            // dertig dagen doet WordPress zelf, via cron.
            new \SmoothEntree\Events\DeleteGuard(),
            new \SmoothEntree\Events\IcsRoute(),
            new MetaBoxes(),
            new \SmoothEntree\Events\SeatPlanBox(),
            new NoCache(),
            new WebhookEndpoint(),
            new BounceWebhook(),
            new ScanRest(),
            new AppRoute(),
            new RestRoutes(),
            new Agenda(),
            new EventTemplate(),
            new CheckoutPage(),
            new ThankYouPage(),
            new MyTicketsPage(),
            new Scheduler(),
            new Handlers(),
            new Retention(),
            new BulkCancelJob(),
        ];

        if (is_admin()) {
            $modules[] = new \SmoothEntree\Events\ListColumns();
            $modules[] = new Menu();
            $modules[] = new \SmoothEntree\Payments\Mollie\MollieConnect();
            $modules[] = new \SmoothEntree\Payments\Stripe\StripeConnect();
            $modules[] = new Notices();
            $modules[] = new \SmoothEntree\Admin\Export();
            $modules[] = new \SmoothEntree\Privacy\PolicyText();
            $modules[] = new \SmoothEntree\Events\Duplicate();
            $modules[] = new \SmoothEntree\Admin\PageStates();
        }

        foreach ($modules as $module) {
            $module->register();
        }

        // Opdrachten voor WP-CLI. Alleen aanwezig als er via de opdrachtregel
        // gewerkt wordt; op een gewone pageload kost dit niets.
        Commands::register();

        do_action('smoothentree_booted', $this);
    }

    /**
     * Vertalingen laden. Sinds WordPress 6.7 hoort dit op init en niet eerder,
     * anders volgt er een _doing_it_wrong-melding in de log.
     *
     * Voor een installatie vanaf wordpress.org is deze aanroep overbodig: die
     * vertalingen laadt WordPress zelf. Hij blijft staan voor de installaties
     * die de zip rechtstreeks krijgen, want dan zitten de .mo-bestanden in de
     * map van de plugin en vindt WordPress ze voor 6.7 niet vanzelf.
     *
     * Daarna de eigen vertaling als vangnet onder het taalpakket: zie
     * I18n\BundledFallback.
     */
    private function loadTextdomain(): void
    {
        add_action(
            'init',
            static function (): void {
                load_plugin_textdomain('smooth-entree', false, dirname(SMOOTHENTREE_BASENAME) . '/languages');
                \SmoothEntree\I18n\BundledFallback::load();
            },
            1
        );
        \SmoothEntree\I18n\BundledFallback::register();
    }
}
