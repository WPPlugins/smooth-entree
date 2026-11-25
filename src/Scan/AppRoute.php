<?php

declare(strict_types=1);

namespace SmoothEntree\Scan;

use SmoothEntree\Cache\NoCache;
use SmoothEntree\Frontend\TemplateLoader;

/**
 * De deurscanner als eigen route, buiten het thema om.
 *
 * Waarom niet gewoon een pagina: een pagina sleept Divi, cookiebanners,
 * lettertypen van elders en drie analytics-scripts mee. Dat wil je niet in een
 * app die offline moet werken op een telefoon met een half streepje bereik.
 *
 * De route serveert vier dingen:
 *   /smoothentree/scan/               de app
 *   /smoothentree/scan/manifest.json  het PWA-manifest (installeerbaar op het beginscherm)
 *   /smoothentree/scan/sw.js          de service worker
 *   /smoothentree/scan/config.json    waar de API staat, voor de eigen app (docs/18)
 */
final class AppRoute
{
    public const QUERY_VAR = 'smoothentree_scan';
    public const PATH = 'smoothentree/scan';

    /**
     * Ophogen zodra de regels hieronder wijzigen. Dat dwingt een eenmalige
     * flush af op sites waar de plugin al draait; zonder dat geeft de scanner
     * een 404 tot iemand toevallig de permalinks opslaat.
     */
    private const RULES_VERSION = 2;
    private const OPTION_VERSION = 'smoothentree_rewrite_version';

    public function register(): void
    {
        add_action('init', [$this, 'addRewrite']);
        add_filter('query_vars', [$this, 'addQueryVar']);
        add_action('template_redirect', [$this, 'maybeRender'], 0);

        // Laat in init, zodat alle regels (ook die van het post type) er staan
        // voordat we ze wegschrijven.
        add_action('init', [$this, 'flushIfStale'], 99);
    }

    public function addRewrite(): void
    {
        add_rewrite_rule('^' . self::PATH . '/?$', 'index.php?' . self::QUERY_VAR . '=app', 'top');
        add_rewrite_rule('^' . self::PATH . '/manifest\.json$', 'index.php?' . self::QUERY_VAR . '=manifest', 'top');
        add_rewrite_rule('^' . self::PATH . '/sw\.js$', 'index.php?' . self::QUERY_VAR . '=sw', 'top');
        add_rewrite_rule('^' . self::PATH . '/config\.json$', 'index.php?' . self::QUERY_VAR . '=config', 'top');
    }

    /**
     * Rewrite-regels wegschrijven als dat nog niet gebeurd is.
     *
     * De activatiehook doet dit ook, maar die draait niet bij een update via
     * wp-admin en niet als de plugin via WP-CLI of een deploy geactiveerd is
     * terwijl deze klasse nog niet bestond. Een versienummer in een optie is
     * de goedkoopste manier om dat een keer goed te doen: hierna kost het per
     * pageload een gelezen optie en verder niets.
     */
    public function flushIfStale(): void
    {
        if ((int) get_option(self::OPTION_VERSION, 0) === self::RULES_VERSION) {
            return;
        }

        flush_rewrite_rules(false);
        update_option(self::OPTION_VERSION, self::RULES_VERSION, true);
    }

    /** @param array<int, string> $vars */
    public function addQueryVar(array $vars): array
    {
        $vars[] = self::QUERY_VAR;

        return $vars;
    }

    public function maybeRender(): void
    {
        $what = get_query_var(self::QUERY_VAR);

        if ('' === $what || false === $what) {
            return;
        }

        NoCache::disable();

        match ((string) $what) {
            'manifest' => $this->renderManifest(),
            'sw' => $this->renderServiceWorker(),
            'config' => $this->renderConfig(),
            default => $this->renderApp(),
        };

        exit;
    }

    private function renderApp(): void
    {
        status_header(200);
        header('Content-Type: text/html; charset=utf-8');

        // De stijl en het script staan in eigen bestanden en gaan hier de
        // gewone weg van WordPress in. De adressen en de teksten komen er via
        // wp_localize_script bij, zodat het scriptbestand in elke taal
        // hetzelfde is.
        $version = self::version();

        wp_enqueue_style('smoothentree-scan', SMOOTHENTREE_URL . 'assets/scan.css', [], $version);
        wp_enqueue_script('smoothentree-scan', SMOOTHENTREE_URL . 'assets/scan.js', [], $version, true);
        wp_localize_script(
            'smoothentree-scan',
            'SMOOTHENTREE_SCAN',
            [
                'api' => rest_url(RestController::NAMESPACE),
                'sw' => self::swUrl(),
                'jsqr' => SMOOTHENTREE_URL . 'assets/vendor/jsqr.js',
                't' => self::scannerTexts(),
            ]
        );

        TemplateLoader::render(
            'scan/app.php',
            [
                'manifest_url' => home_url('/' . self::PATH . '/manifest.json'),
                'icon_url' => SMOOTHENTREE_URL . 'assets/scan-icon-180.png',
                'venue_name' => (string) get_bloginfo('name'),
            ]
        );
    }

    private static function version(): string
    {
        return defined('SmoothEntree\VERSION') ? \SmoothEntree\VERSION : 'dev';
    }

    /**
     * De teksten van de scanner, voor in het script.
     *
     * @return array<string, string>
     */
    private static function scannerTexts(): array
    {
        return [
            'ok' => __('Welcome', 'smooth-entree'),
            'duplicate' => __('Already scanned', 'smooth-entree'),
            /* translators: %s: time of the first scan */
            'duplicateAt' => __('Already scanned at %s', 'smooth-entree'),
            'invalid' => __('Unknown ticket', 'smooth-entree'),
            'unsigned' => __('Does not belong to this venue', 'smooth-entree'),
            'cancelled' => __('Cancelled', 'smooth-entree'),
            'wrong_event' => __('Different event', 'smooth-entree'),
            'not_paid' => __('Not paid', 'smooth-entree'),
            'offline' => __('Offline, scans are queued', 'smooth-entree'),
            /* translators: %s: time of the last contact with the website */
            'offlineSince' => __('Offline since %s', 'smooth-entree'),
            /* translators: 1: time, 2: name of the door phone */
            'alreadyInOn' => __('Already let in at %1$s on %2$s', 'smooth-entree'),
            'refunded' => __('This ticket has been refunded.', 'smooth-entree'),
            'ticketCancelled' => __('This ticket has been cancelled.', 'smooth-entree'),
            'synced' => __('Updated', 'smooth-entree'),
            'noCamera' => __('No camera available. Enter the code.', 'smooth-entree'),
            'noDecoder' => __('This browser cannot read QR codes. Enter the code or search by name.', 'smooth-entree'),
            'loadingDecoder' => __('Fetching the QR reader once...', 'smooth-entree'),
            'startingCamera' => __('Starting the camera. Allow access if the phone asks.', 'smooth-entree'),
            'enterCode' => __('Ticket code', 'smooth-entree'),
            'queued' => __('scans waiting for a connection', 'smooth-entree'),
            'queuedOne' => __('1 scan waiting for a connection', 'smooth-entree'),
            'sellOffline' => __('Selling is only possible with a connection.', 'smooth-entree'),
            'sellBusy' => __('Working...', 'smooth-entree'),
            'sellFailed' => __('Sale failed.', 'smooth-entree'),
            /* translators: 1: number of tickets, 2: amount */
            'sellDone' => __('%1$d ticket(s), %2$s', 'smooth-entree'),
            'sellPick' => __('Choose what the guest is buying.', 'smooth-entree'),
            'doorPay' => __('To pay at the door', 'smooth-entree'),
            'cash' => __('Cash', 'smooth-entree'),
            'card' => __('Card', 'smooth-entree'),
            /* translators: %d: number of tickets */
            'doorPayTickets' => __('tickets: %d', 'smooth-entree'),
            'undone' => __('Undone.', 'smooth-entree'),
            'undoFailed' => __('Undo failed.', 'smooth-entree'),
            'noEvent' => __('No event to scan today.', 'smooth-entree'),
        ];
    }

    /**
     * Waar de API van deze site staat, voor de eigen app (wens 1 van de app,
     * docs/18-scanner-api.md). De koppel-QR bevat alleen het adres van de
     * scanner met het token; de app haalt de query eraf, zet er config.json
     * achter en weet dan waar hij moet zijn, zonder WordPress-paden te kennen.
     *
     * Zonder token en zonder iets geheims: de app kan zo vóór het koppelen al
     * zeggen dat een site te oud is.
     */
    private function renderConfig(): void
    {
        header('Cache-Control: no-store, private');

        wp_send_json(
            [
                'api_base' => rest_url(RestController::NAMESPACE),
                'api_version' => RestController::API_VERSION,
                'features' => RestController::FEATURES,
                'min_app_version' => '',
                'venue' => html_entity_decode((string) get_bloginfo('name'), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            ]
        );
    }

    private function renderManifest(): void
    {
        // wp_send_json() zet de koppen, codeert de gegevens en stopt daarna.
        wp_send_json(
            [
                'name' => sprintf(
                    /* translators: %s: venue name */
                    __('Door scan %s', 'smooth-entree'),
                    (string) get_bloginfo('name')
                ),
                'short_name' => __('Door scan', 'smooth-entree'),
                'start_url' => home_url('/' . self::PATH . '/'),
                'scope' => home_url('/' . self::PATH . '/'),
                'display' => 'standalone',
                'orientation' => 'portrait',
                'background_color' => '#111111',
                'theme_color' => '#111111',
                'icons' => [
                    [
                        'src' => SMOOTHENTREE_URL . 'assets/scan-icon-180.png',
                        'sizes' => '180x180',
                        'type' => 'image/png',
                        'purpose' => 'any',
                    ],
                    [
                        'src' => SMOOTHENTREE_URL . 'assets/scan-icon.svg',
                        'sizes' => 'any',
                        'type' => 'image/svg+xml',
                        'purpose' => 'any',
                    ],
                ],
            ]
        );
    }

    /**
     * De service worker cachet alleen de app zelf, nooit API-antwoorden. De
     * kaartjes staan in IndexedDB en worden daar bijgehouden; een gecachet
     * API-antwoord zou een gast kunnen toelaten die net is terugbetaald.
     */
    private function renderServiceWorker(): void
    {
        status_header(200);
        header('Content-Type: application/javascript; charset=utf-8');
        header('Service-Worker-Allowed: /' . self::PATH . '/');

        // Het script zelf staat in templates/scan/sw.php en bevat geen
        // waarden van de server: de versie en de plek van de bestanden leest
        // het uit zijn eigen adres (zie swUrl()).
        TemplateLoader::render('scan/sw.php', []);
    }

    /**
     * Het adres van de service worker, met wat hij moet weten erin. De versie
     * zit in het adres, dus na een update van de plugin is het een nieuw
     * script en ververst de browser hem vanzelf.
     */
    private static function swUrl(): string
    {
        return add_query_arg(
            [
                'ver' => rawurlencode(self::version()),
                'assets' => rawurlencode(SMOOTHENTREE_URL . 'assets/'),
            ],
            home_url('/' . self::PATH . '/sw.js')
        );
    }
}
