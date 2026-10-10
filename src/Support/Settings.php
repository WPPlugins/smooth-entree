<?php

declare(strict_types=1);

namespace SmoothEntree\Support;

/**
 * Alle instellingen in een optie. Een array is hier prettiger dan losse
 * opties: een autoloaded array kost een query, twintig losse opties kosten
 * twintig regels in wp_options en evenveel kans op verweesde rommel.
 *
 * Gateway-sleutels staan bewust in een aparte optie die niet autoloaded is.
 */
final class Settings
{
    public const OPTION = 'smoothentree_settings';
    public const OPTION_GATEWAYS = 'smoothentree_gateways';
    public const OPTION_PAGES = 'smoothentree_pages';

    /** @var array<string, mixed>|null */
    private static ?array $cache = null;

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            // Zaak
            'venue_name' => '',
            'venue_country' => 'NL',
            'currency' => 'EUR',

            // Basispad van een evenement-URL. Bij het activeren komt hier het
            // woord in de taal van de site te staan, bij het overzetten het pad
            // van de oude plugin, zodat bestaande links en zoekresultaten
            // blijven werken. Leeg betekent PostType::SLUG_BASE; een leeg
            // archiefpad volgt het pad van een los evenement.
            'event_slug' => '',
            'archive_slug' => '',

            // Verkoop
            'reservation_minutes' => 20,
            'default_vat_rate' => 9.0,
            'overbooking_policy' => 'accept_and_flag', // accept_and_flag | auto_refund
            'service_fee_cents' => 0,                  // servicekosten die de zaak zelf houdt
            'service_fee_label' => '',                 // leeg: de vertaling van "Service fee"
            'platform_fee_to_guest' => true,           // servicekosten van Smooth Entree op de bon van de gast
            'terms_url' => '',

            // Mail
            'mail_transport' => 'wpmail',              // wpmail | smtp | postmark | resend
            'mail_from_name' => '',
            'mail_from_email' => '',
            'mail_reply_to' => '',
            'mail_bcc' => '',

            // Ticketmail en pdf-kaartje in de eigen huisstijl (Mail\Branding)
            'mail_logo_id' => 0,
            'mail_accent' => '',
            'mail_intro' => '',
            'mail_footer' => '',
            'pdf_attach' => false,
            'send_reminder' => false,
            'reminder_hours_before' => 24,

            // Scannen
            'scan_allow_unknown_signed' => true,       // gekocht na de laatste sync
            'scan_wipe_hours_after' => 24,

            // Privacy
            'retention_months' => 12,
            'delete_data_on_uninstall' => false,

            // Platform (zie docs/05-verdienmodel-en-providers.md)
            'partner_code' => '',                      // Pay. stats.object
            'platform_fee_cents' => 0,                 // alleen met Connect/OAuth
            'track_fee_owed' => true,
        ];
    }

    /** @return array<string, mixed> */
    public static function all(): array
    {
        if (null === self::$cache) {
            $stored = get_option(self::OPTION, []);
            self::$cache = array_merge(self::defaults(), is_array($stored) ? $stored : []);
        }

        return self::$cache;
    }

    public static function get(string $key, mixed $fallback = null): mixed
    {
        $all = self::all();

        return $all[$key] ?? $fallback ?? (self::defaults()[$key] ?? null);
    }

    public static function int(string $key): int
    {
        return (int) self::get($key);
    }

    public static function bool(string $key): bool
    {
        return (bool) self::get($key);
    }

    public static function string(string $key): string
    {
        return (string) self::get($key);
    }

    public static function float(string $key): float
    {
        return (float) self::get($key);
    }

    /**
     * De naam van de servicekosten van de zaak. Zolang de zaak zelf niets
     * invult, volgt hij de taal van de site in plaats van dat er voor altijd
     * het woord staat uit de taal waarin de plugin ooit geactiveerd werd.
     */
    public static function serviceFeeLabel(): string
    {
        $label = trim(self::string('service_fee_label'));

        return '' !== $label ? $label : __('Service fee', 'smooth-entree');
    }

    /** @param array<string, mixed> $values */
    public static function update(array $values): void
    {
        $merged = array_merge(self::all(), $values);
        update_option(self::OPTION, $merged, true);
        self::$cache = $merged;
    }

    public static function flush(): void
    {
        self::$cache = null;
    }

    /**
     * Sleutels van een gateway. Versleuteld met de auth-salt van de site: dat
     * houdt ze uit een gestolen database-dump zolang wp-config.php niet ook
     * gelekt is. Meer kan een plugin zonder eigen sleutelbeheer niet doen.
     *
     * @return array<string, string>
     */
    public static function gateway(string $gatewayId): array
    {
        $all = get_option(self::OPTION_GATEWAYS, []);
        $raw = is_array($all) && isset($all[$gatewayId]) ? $all[$gatewayId] : [];

        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $key => $value) {
            $out[(string) $key] = is_string($value) ? self::decrypt($value) : '';
        }

        return $out;
    }

    /** @param array<string, string> $credentials */
    public static function saveGateway(string $gatewayId, array $credentials): void
    {
        $all = get_option(self::OPTION_GATEWAYS, []);
        if (! is_array($all)) {
            $all = [];
        }

        $encrypted = [];
        foreach ($credentials as $key => $value) {
            $encrypted[(string) $key] = self::encrypt((string) $value);
        }

        $all[$gatewayId] = $encrypted;
        update_option(self::OPTION_GATEWAYS, $all, false);
    }

    /** @return array<string, int> */
    public static function pages(): array
    {
        $pages = get_option(self::OPTION_PAGES, []);

        return is_array($pages) ? array_map('intval', $pages) : [];
    }

    public static function pageId(string $key): int
    {
        return self::pages()[$key] ?? 0;
    }

    private static function key(): string
    {
        return hash('sha256', function_exists('wp_salt') ? wp_salt('auth') : 'smoothentree-dev-salt', true);
    }

    private static function encrypt(string $plain): string
    {
        if ('' === $plain || ! function_exists('openssl_encrypt')) {
            return $plain;
        }

        $iv = random_bytes(16);
        $cipher = openssl_encrypt($plain, 'aes-256-cbc', self::key(), OPENSSL_RAW_DATA, $iv);

        if (false === $cipher) {
            return $plain;
        }

        return 'enc:' . base64_encode($iv . $cipher);
    }

    private static function decrypt(string $stored): string
    {
        if (! str_starts_with($stored, 'enc:') || ! function_exists('openssl_decrypt')) {
            return $stored;
        }

        $raw = base64_decode(substr($stored, 4), true);
        if (false === $raw || strlen($raw) <= 16) {
            return '';
        }

        $plain = openssl_decrypt(
            substr($raw, 16),
            'aes-256-cbc',
            self::key(),
            OPENSSL_RAW_DATA,
            substr($raw, 0, 16)
        );

        return false === $plain ? '' : $plain;
    }
}
