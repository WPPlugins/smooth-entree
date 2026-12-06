<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Connect;

use SmoothEntree\Admin\Menu;
use SmoothEntree\Support\Http;
use SmoothEntree\Support\Settings;

/**
 * Wat een koppeling met een betaalprovider via smoothentree.com gemeen heeft,
 * welke provider het ook is.
 *
 * Een zaak klikt op "Verbinden met ..." en geeft de app van Smooth Entree
 * toestemming op haar eigen account. Het geheim van die app staat alleen op
 * smoothentree.com; deze site ziet het nooit.
 *
 * Hoe wat de provider teruggeeft hier terechtkomt zonder dat iemand onderweg
 * mee kan lezen: bij het starten maakt deze site een sleutelpaar, houdt de
 * geheime helft een kwartier in een transient en stuurt de publieke helft
 * mee. Het eindpunt verzegelt het antwoord voor die sleutel (sealed box) en
 * stuurt het in de terugkeer-URL. Alleen deze site kan het pakket openen.
 *
 * Per provider verschilt wat er in dat pakket zit en wat er daarna te
 * onderhouden valt. Mollie geeft tokens die verlopen; Stripe geeft alleen een
 * accountnummer en laat de rest via het relais lopen. Dat zit in de
 * subklassen.
 */
abstract class ProviderConnect
{
    /** De id van de gateway en van de provider op het eindpunt. */
    public const ID = '';

    /**
     * Het tarief als het eindpunt nog niets heeft gezegd: [vanaf kaartprijs,
     * fee], beide in centen. 10 cent per kaartje onder de 20 euro, 25 cent
     * vanaf 20 euro. Het eindpunt stuurt het echte tarief mee bij elke
     * verversing.
     *
     * @var array<int, array{0:int, 1:int}>
     */
    public const FEE_SCHEDULE_DEFAULT = [[0, 10], [2000, 25]];

    /**
     * Wat het eindpunt ook zegt, hoger dan dit gaat de fee nooit. Een
     * typefout in het beheer of een gekaapt eindpunt kan zo geen vijftig euro
     * per kaartje instellen.
     */
    public const FEE_MAX_CENTS = 100;

    private const ENDPOINT = 'https://smoothentree.com/connect';
    private const TRANSIENT = 'smoothentree_connect_';
    private const TRANSIENT_TTL = 900;

    /** Na zoveel dagen zonder geslaagd contact is de fee-cache verdacht. */
    private const FEE_STALE_DAYS = 14;

    /** Ouder dan dit haalt een betaalde bestelling het tarief eerst op. */
    private const FEE_FRESH_SECONDS = 86400;

    /** Na een mislukte poging zo lang wachten met de volgende. */
    private const FEE_RETRY_SECONDS = 900;
    private const FEE_TRIED = 'smoothentree_fee_tried_';

    /** @var array<string, class-string<ProviderConnect>> */
    private static array $providers = [];

    public function register(): void
    {
        self::$providers[static::ID] = static::class;

        // Elke provider hangt dezelfde twee haken; de eerste die het doet is
        // genoeg, de afhandeling zoekt zelf de provider erbij.
        if (! has_action('admin_init', [self::class, 'handleReturn'])) {
            add_action('admin_init', [self::class, 'handleReturn']);
            add_action('admin_post_smoothentree_connect', [self::class, 'handleAction']);
        }
    }

    // ---------------------------------------------------------------- per provider

    /** Is deze site gekoppeld en is die koppeling niet ingetrokken? */
    abstract public static function isConnected(): bool;

    /**
     * Wat er uit het pakket bewaard moet worden. Geeft de melding voor de
     * beheerder terug, met het type ervan.
     *
     * @param array<string, mixed> $payload
     * @return array{0: string, 1: string}
     */
    abstract protected static function storeFromPayload(array $payload): array;

    /** Verbreekt de koppeling bij het eindpunt en gooit de gegevens weg. */
    abstract public static function disconnect(): void;

    /**
     * Het dagelijkse contact met het eindpunt, ook zonder verkoop: zo weet
     * het register of de toestemming er nog is, en weet deze site of de fee
     * is veranderd.
     *
     * @param array<string, mixed> $args
     */
    abstract public static function daily(array $args = []): void;

    // ---------------------------------------------------------------- stand

    public static function endpoint(): string
    {
        /** @var string $endpoint */
        $endpoint = apply_filters('smoothentree_connect_endpoint', self::ENDPOINT . '/' . static::ID, static::ID);

        return rtrim($endpoint, '/');
    }

    /** @return array<string, string> */
    public static function state(): array
    {
        return Settings::gateway(static::ID);
    }

    /** Ooit gekoppeld, maar de provider kent de koppeling niet meer. */
    public static function isRevoked(): bool
    {
        return '' !== (string) (static::state()['revoked_at'] ?? '');
    }

    public static function testMode(): bool
    {
        return '1' === (string) (static::state()['test_mode'] ?? '');
    }

    /**
     * Kiest deze provider al bij het koppelen tussen test en live? Bij Mollie
     * niet: daar is testmodus een vlag per betaling en mag het vinkje altijd
     * om. Bij Stripe wel, en daar hoort het vinkje dus bij het verbinden en
     * niet meer daarna.
     */
    public static function modeIsChosenAtConnect(): bool
    {
        return false;
    }

    /**
     * Wat een provider verder nog aan het eindpunt meegeeft bij het starten
     * van een koppeling, met de wereld waarin verbonden wordt.
     *
     * @return array<string, string>
     */
    protected static function startParams(bool $test): array
    {
        return [];
    }

    /**
     * De servicevergoeding voor een kaartje van deze prijs, in centen. Nul
     * zonder koppeling: dan is er geen application fee mogelijk en hoort de
     * gast er ook niet voor te betalen. Nul voor een gratis kaartje.
     */
    public static function feeCents(int $priceCents): int
    {
        if ($priceCents <= 0 || ! static::isConnected()) {
            return 0;
        }

        $cents = self::feeFromSchedule(static::feeSchedule(), $priceCents);

        /**
         * Laat een add-on (Pro) de fee uitzetten of aanpassen. Wat terugkomt
         * gaat door dezelfde bovengrens als wat het eindpunt zegt.
         *
         * @param int    $cents
         * @param string $provider
         * @param int    $priceCents de prijs van het kaartje
         */
        $cents = (int) apply_filters('smoothentree_platform_fee_cents', self::capFee($cents), static::ID, $priceCents);

        return self::capFee($cents);
    }

    /**
     * Het tarief zoals het eindpunt het laatst gaf. Leeg zonder koppeling.
     *
     * @return array<int, array{0:int, 1:int}>
     */
    public static function feeSchedule(): array
    {
        if (! static::isConnected()) {
            return [];
        }

        $s = static::state();
        $schedule = json_decode((string) ($s['fee_schedule'] ?? ''), true);

        if (is_array($schedule) && $schedule) {
            return self::cleanSchedule($schedule);
        }

        // Een eindpunt van voor het tarief gaf een bedrag voor elk kaartje.
        if ('' !== (string) ($s['fee_cents'] ?? '')) {
            return [[0, self::capFee((int) $s['fee_cents'])]];
        }

        return self::FEE_SCHEDULE_DEFAULT;
    }

    /** @param array<int, array{0:int, 1:int}> $schedule */
    public static function feeFromSchedule(array $schedule, int $priceCents): int
    {
        $cents = 0;

        foreach ($schedule as [$from, $fee]) {
            if ($priceCents >= $from) {
                $cents = $fee;
            }
        }

        return $priceCents > 0 ? self::capFee($cents) : 0;
    }

    /**
     * Alleen paren van gehele getallen, elk bedrag binnen de bovengrens,
     * oplopend op prijs en altijd met een trede vanaf nul. Wat er van het
     * eindpunt komt, gaat hier doorheen voordat het bewaard wordt.
     *
     * @param array<int|string, mixed> $schedule
     * @return array<int, array{0:int, 1:int}>
     */
    public static function cleanSchedule(array $schedule): array
    {
        $clean = [];

        foreach ($schedule as $step) {
            if (! is_array($step) || ! isset($step[0], $step[1]) || ! is_numeric($step[0]) || ! is_numeric($step[1])) {
                continue;
            }

            $clean[max(0, (int) $step[0])] = self::capFee((int) $step[1]);
        }

        if (! $clean) {
            return self::FEE_SCHEDULE_DEFAULT;
        }

        ksort($clean);

        if (! isset($clean[0])) {
            $clean = [0 => reset($clean)] + $clean;
        }

        $out = [];
        foreach ($clean as $from => $fee) {
            $out[] = [(int) $from, $fee];
        }

        return $out;
    }

    public static function capFee(int $cents): int
    {
        return max(0, min(self::FEE_MAX_CENTS, $cents));
    }

    /** De fee-cache is te oud om nog op te vertrouwen; het beheerscherm zegt dat. */
    public static function feeIsStale(): bool
    {
        $checked = (int) (static::state()['fee_checked_at'] ?? 0);

        return static::isConnected() && $checked > 0 && time() - $checked > self::FEE_STALE_DAYS * 86400;
    }

    /**
     * Haalt het tarief eerst op als het ouder is dan een dag. Het dagelijkse
     * contact loopt via de planner van WordPress, en die draait op sommige
     * sites dagen niet (weinig bezoek, een cache voor de hele pagina, een
     * host die de planner tegenhoudt). Een wijziging in het beheer van
     * smoothentree.com kwam daar pas laat aan. Dit haalt het op op de plekken
     * waar het tarief telt: vlak voor een betaalde bestelling en op het
     * instellingenscherm.
     *
     * Lukt het niet, dan blijft het oude tarief gelden, zoals nu. Een nieuwe
     * poging pas na een kwartier, zodat een eindpunt dat even weg is niet
     * elke bestelling ophoudt.
     */
    public static function refreshFeeIfOld(): void
    {
        if (! static::isConnected()) {
            return;
        }

        $checked = (int) (static::state()['fee_checked_at'] ?? 0);

        if (time() - $checked < self::FEE_FRESH_SECONDS) {
            return;
        }

        $tried = self::FEE_TRIED . static::ID;

        if (get_transient($tried)) {
            return;
        }

        set_transient($tried, '1', self::FEE_RETRY_SECONDS);
        static::daily();
    }

    // ---------------------------------------------------------------- koppelen

    /**
     * De URL waar de knop "Verbinden met ..." heen wijst. Met $signup gaat de
     * zaak eerst naar het aanmeldscherm van de provider en daarna meteen door
     * naar de toestemming.
     */
    public static function startUrl(bool $signup = false, bool $test = false): string
    {
        $nonce = wp_generate_password(20, false);
        $keypair = sodium_crypto_box_keypair();

        set_transient(self::TRANSIENT . $nonce, base64_encode($keypair), self::TRANSIENT_TTL); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- codering van een sleutel, geen verhulde code

        $params = array_merge([
            'site' => home_url('/'),
            'return' => Menu::url('smoothentree-settings', ['tab' => 'betalen', 'smoothentree_connect_nonce' => $nonce]),
            'key' => self::base64url(sodium_crypto_box_publickey($keypair)),
            'locale' => self::providerLocale(),
        ], static::startParams($test));

        if ($signup) {
            $params['signup'] = '1';
        }

        return static::endpoint() . '/start?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /** De knoppen in het beheerscherm: admin-post.php?action=smoothentree_connect&provider=...&do=start|signup|disconnect. */
    public static function actionUrl(string $do): string
    {
        return wp_nonce_url(
            admin_url('admin-post.php?action=smoothentree_connect&provider=' . rawurlencode(static::ID) . '&do=' . rawurlencode($do)),
            'smoothentree_connect_' . static::ID
        );
    }

    public static function handleAction(): void
    {
        if (! current_user_can(Menu::CAPABILITY)) {
            wp_die(esc_html__('You do not have access to this.', 'smooth-entree'));
        }

        $provider = isset($_GET['provider']) ? sanitize_key((string) wp_unslash($_GET['provider'])) : '';
        $class = self::$providers[$provider] ?? null;

        if (null === $class) {
            wp_die(esc_html__('Unknown payment provider.', 'smooth-entree'));
        }

        check_admin_referer('smoothentree_connect_' . $provider);

        $do = isset($_GET['do']) ? sanitize_key((string) wp_unslash($_GET['do'])) : '';

        if ('disconnect' === $do) {
            $class::disconnect();
            wp_safe_redirect(Menu::notice('smoothentree-settings', __('The connection has been removed.', 'smooth-entree'), 'success', ['tab' => 'betalen']));
            exit;
        }

        if (! function_exists('sodium_crypto_box_keypair')) {
            wp_safe_redirect(Menu::notice('smoothentree-settings', __('This server is missing the sodium extension for PHP, and without it the connection cannot be made securely. Ask your hosting provider for sodium; every mainstream host has it.', 'smooth-entree'), 'error', ['tab' => 'betalen']));
            exit;
        }

        // De wereld zit in de knop en niet in een vinkje dat eerst opgeslagen
        // moet worden: wie op een link klikt verliest een aangevinkt vakje, en
        // dan verbind je live terwijl je dacht te testen.
        // Geen wp_safe_redirect: dat laat alleen de eigen host door, en we
        // moeten juist naar smoothentree.com.
        wp_redirect($class::startUrl('signup' === $do, 'test' === $do)); // phpcs:ignore WordPress.Security.SafeRedirect
        exit;
    }

    /**
     * De terugkeer. Het eindpunt stuurt de beheerder terug naar het
     * instellingenscherm met het verzegelde pakket in de URL; hier gaat het
     * open en bewaart de provider wat hij nodig heeft. Daarna meteen door
     * naar een schoon adres, zodat een refresh niet nog een keer probeert te
     * koppelen.
     */
    public static function handleReturn(): void
    {
        // Geen WordPress-nonce: deze omleiding komt van de provider via ons
        // eindpunt en kan er dus geen dragen. De bescherming zit elders: alleen
        // wie de knop heeft ingedrukt heeft de transient met de geheime
        // sleutel, en zonder die sleutel gaat het pakket niet open. Een
        // vervalste URL levert hooguit een foutmelding op en verandert niets.
        // phpcs:disable WordPress.Security.NonceVerification.Recommended
        if (! isset($_GET['smoothentree_connect']) || ! current_user_can(Menu::CAPABILITY)) {
            return;
        }

        $result = sanitize_key((string) wp_unslash($_GET['smoothentree_connect']));
        $provider = isset($_GET['provider']) ? sanitize_key((string) wp_unslash($_GET['provider'])) : '';
        $nonce = isset($_GET['smoothentree_connect_nonce']) ? sanitize_key((string) wp_unslash($_GET['smoothentree_connect_nonce'])) : '';
        $class = self::$providers[$provider] ?? null;

        if (null === $class) {
            return;
        }

        $keypair = '' !== $nonce ? base64_decode((string) get_transient(self::TRANSIENT . $nonce), true) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- de sleutel uit de transient
        delete_transient(self::TRANSIENT . $nonce);

        $back = static function (string $message, string $type): never {
            wp_safe_redirect(Menu::notice('smoothentree-settings', $message, $type, ['tab' => 'betalen']));
            exit;
        };

        if ('error' === $result) {
            $reason = isset($_GET['reason']) ? sanitize_key((string) wp_unslash($_GET['reason'])) : '';
            $back(
                'access_denied' === $reason
                    ? __('The connection was declined. Nothing has changed.', 'smooth-entree')
                    /* translators: %s: error code from the provider */
                    : sprintf(__('The connection did not succeed (%s). Please try again.', 'smooth-entree'), $reason),
                'error'
            );
        }

        if (false === $keypair || '' === $keypair) {
            $back(__('The connection has expired or does not belong to this site. Start again with the button.', 'smooth-entree'), 'error');
        }

        // Het pakket is base64url en wordt hieronder ontcijferd en gecontroleerd; sanitize_text_field zou het slopen.
        // Het pakket is base64 en bevat geen tekens die hier sneuvelen.
        $verzegeld = isset($_GET['payload'])
            ? sanitize_text_field((string) wp_unslash($_GET['payload']))
            : '';
        $payload = $class::openPayload($verzegeld, $keypair); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        // phpcs:enable WordPress.Security.NonceVerification.Recommended

        if (null === $payload) {
            $back(__('The package from smoothentree.com could not be opened. Start again with the button.', 'smooth-entree'), 'error');
        }

        if (self::hostOf((string) ($payload['site'] ?? '')) !== self::hostOf(home_url('/'))) {
            $back(__('This package belongs to a different site.', 'smooth-entree'), 'error');
        }

        [$message, $type] = $class::storeFromPayload($payload);
        $back($message, $type);
    }

    /**
     * Opent het verzegelde pakket. Geeft null bij alles wat niet klopt: de
     * reden doet er voor de beheerder niet toe, hij begint gewoon opnieuw.
     *
     * @return array<string, mixed>|null
     */
    public static function openPayload(string $sealed, string $keypair): ?array
    {
        $bytes = base64_decode(strtr($sealed, '-_', '+/'), true); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- base64url van een sealed box

        if (false === $bytes || '' === $bytes || SODIUM_CRYPTO_BOX_KEYPAIRBYTES !== strlen($keypair)) {
            return null;
        }

        try {
            $open = sodium_crypto_box_seal_open($bytes, $keypair);
        } catch (\SodiumException) {
            return null;
        }

        if (false === $open) {
            return null;
        }

        $data = json_decode($open, true);

        if (! is_array($data) || static::ID !== ($data['provider'] ?? '')) {
            return null;
        }

        return $data;
    }

    /**
     * Het profiel waar de betalingen op komen. Het eerste dat door de
     * provider is goedgekeurd; is dat er niet, dan het eerste, zodat de
     * beheerder in elk geval ziet welk profiel er is en waarom het nog niet
     * werkt.
     *
     * @param array<int, array<string, mixed>> $profiles
     * @return array<string, mixed>
     */
    public static function pickProfile(array $profiles): array
    {
        foreach ($profiles as $profile) {
            if (is_array($profile) && 'verified' === ($profile['status'] ?? '')) {
                return $profile;
            }
        }

        $first = $profiles[0] ?? [];

        return is_array($first) ? $first : [];
    }

    // ---------------------------------------------------------------- hulpjes

    /**
     * Een verzoek aan het eindpunt met de koppelsleutel van deze site erbij.
     * Form-encoded, want zo leest het eindpunt zijn velden.
     *
     * @param array<string, string> $fields
     * @return array{ok: bool, status: int, json: array<string, mixed>, error: string}
     */
    protected static function call(string $route, array $fields, int $timeout = Http::TIMEOUT_INTERACTIVE): array
    {
        $s = static::state();

        $response = Http::request(
            'POST',
            static::endpoint() . '/' . $route,
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(array_merge([
                'connection_id' => (string) ($s['connection_id'] ?? ''),
                'connection_key' => (string) ($s['connection_key'] ?? ''),
                'site' => home_url('/'),
            ], $fields), '', '&'),
            $timeout
        );

        return [
            'ok' => $response['ok'],
            'status' => $response['status'],
            'json' => $response['json'],
            'error' => '' !== $response['error'] ? $response['error'] : (string) ($response['json']['error_description'] ?? $response['json']['error'] ?? ''),
        ];
    }

    /** Wat het eindpunt over de fee zegt, onthouden met de bovengrens erop. */
    protected static function rememberFee(array $json): array
    {
        if (! isset($json['fee_cents'])) {
            return [];
        }

        // Het tarief per kaartprijs, sinds 0.3.0. Stuurt het eindpunt het
        // niet mee, dan geldt het ene bedrag weer voor elk kaartje.
        $schedule = isset($json['fee_schedule']) && is_array($json['fee_schedule']) && $json['fee_schedule']
            ? (string) wp_json_encode(self::cleanSchedule($json['fee_schedule']))
            : '';

        return [
            'fee_cents' => (string) self::capFee((int) $json['fee_cents']),
            'fee_schedule' => $schedule,
            'fee_checked_at' => (string) time(),
        ];
    }

    /** @param array<string, string> $values */
    protected static function store(array $values): void
    {
        Settings::saveGateway(static::ID, array_merge(static::state(), $values));
    }

    protected static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '='); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- base64url van een publieke sleutel
    }

    protected static function hostOf(string $url): string
    {
        return strtolower((string) wp_parse_url($url, PHP_URL_HOST));
    }

    /** De taal van het inlogscherm bij de provider, als xx_XX. */
    private static function providerLocale(): string
    {
        $locale = str_replace('-', '_', get_user_locale());

        return preg_match('/^[a-z]{2}_[A-Z]{2}$/', $locale) ? $locale : match (substr($locale, 0, 2)) {
            'nl' => 'nl_NL',
            'fr' => 'fr_FR',
            'de' => 'de_DE',
            'es' => 'es_ES',
            'it' => 'it_IT',
            default => 'en_US',
        };
    }
}
