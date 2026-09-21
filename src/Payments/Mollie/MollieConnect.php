<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Mollie;

use SmoothEntree\Payments\Connect\ProviderConnect;
use SmoothEntree\Support\Settings;

/**
 * De koppeling met Mollie via smoothentree.com.
 *
 * Wat hier bovenop de gedeelde basis komt: Mollie geeft tokens. Een
 * toegangstoken is een uur geldig; voor elke betaling wordt het zo nodig
 * ververst via het eindpunt, en in dat antwoord lift het feebedrag mee, zodat
 * er nooit een apart verzoek naar huis nodig is. Lukt verversen niet, dan doet
 * het oude token het nog tot het verloopt; de fee mag nooit een verkoop
 * tegenhouden. Een losse API-sleutel is er bewust niet: zonder koppeling geen
 * application fee, en zonder fee geen Smooth Entree.
 */
final class MollieConnect extends ProviderConnect
{
    public const ID = 'mollie';

    /** Oudere aanroepen kennen deze naam; hetzelfde als ID. */
    public const GATEWAY = self::ID;

    private const LOCK = 'smoothentree_connect_refreshing';

    /** Verversen zodra het token binnen deze marge verloopt. */
    private const REFRESH_MARGIN = 300;

    public static function isConnected(): bool
    {
        $s = self::state();

        return '' !== (string) ($s['refresh_token'] ?? '') && '' === (string) ($s['revoked_at'] ?? '');
    }

    public static function profileId(): string
    {
        return (string) (self::state()['profile_id'] ?? '');
    }

    /** Verversen is nodig als er geen token is of het binnen de marge verloopt. */
    public static function needsRefresh(string $accessToken, int $expiresAt, int $now): bool
    {
        return '' === $accessToken || $now >= $expiresAt - self::REFRESH_MARGIN;
    }

    protected static function storeFromPayload(array $payload): array
    {
        if ('' === (string) ($payload['access_token'] ?? '')) {
            return [__('Mollie did not return an access token. Please try again.', 'smooth-entree'), 'error'];
        }

        $profile = self::pickProfile(is_array($payload['profiles'] ?? null) ? $payload['profiles'] : []);
        $organization = is_array($payload['organization'] ?? null) ? $payload['organization'] : [];

        self::store(array_merge([
            'access_token' => (string) $payload['access_token'],
            'refresh_token' => (string) ($payload['refresh_token'] ?? ''),
            'expires_at' => (string) (time() + (int) ($payload['expires_in'] ?? 3600)),
            'client_id' => (string) ($payload['client_id'] ?? ''),
            'connection_id' => (string) ($payload['connection_id'] ?? ''),
            'connection_key' => (string) ($payload['connection_key'] ?? ''),
            'organization_id' => (string) ($organization['id'] ?? ''),
            'organization_name' => (string) ($organization['name'] ?? ''),
            'profile_id' => (string) ($profile['id'] ?? ''),
            'profile_name' => (string) ($profile['name'] ?? ''),
            'profile_status' => (string) ($profile['status'] ?? ''),
            'connected_at' => (string) time(),
            'revoked_at' => '',
            'last_error' => '',
        ], self::rememberFee($payload)));

        if ('' === (string) ($profile['id'] ?? '')) {
            return [__('Connected to Mollie, but this account has no website profile yet. Create one in the Mollie dashboard; until then no payments are possible.', 'smooth-entree'), 'warning'];
        }

        if ('verified' !== (string) ($profile['status'] ?? '')) {
            return [
                sprintf(
                    /* translators: 1: Mollie profile name, 2: status of that profile */
                    __('Connected to Mollie. Note: the profile %1$s has the status "%2$s" and cannot accept payments until Mollie has approved it.', 'smooth-entree'),
                    (string) $profile['name'],
                    (string) $profile['status']
                ),
                'warning',
            ];
        }

        return [
            sprintf(
                /* translators: 1: Mollie organization name, 2: profile name */
                __('Connected to Mollie: %1$s, profile %2$s.', 'smooth-entree'),
                (string) ($organization['name'] ?? ''),
                (string) $profile['name']
            ),
            'success',
        ];
    }

    // ---------------------------------------------------------------- tokens

    /**
     * Een geldig toegangstoken, of een lege string als dat er nu niet is.
     * Ververst zo nodig eerst.
     */
    public static function accessToken(): string
    {
        if (! self::isConnected()) {
            return '';
        }

        $s = self::state();
        $token = (string) ($s['access_token'] ?? '');

        if (! self::needsRefresh($token, (int) ($s['expires_at'] ?? 0), time())) {
            return $token;
        }

        if (self::refresh()) {
            return (string) (self::state()['access_token'] ?? '');
        }

        // Verversen mislukt, maar misschien is het oude token nog net geldig.
        return time() < (int) ($s['expires_at'] ?? 0) ? $token : '';
    }

    /**
     * Ruilt het refresh token om bij het eindpunt. Slaat nieuwe tokens en het
     * feebedrag op. Bij invalid_grant is de koppeling ingetrokken: dat wordt
     * onthouden, zodat het beheerscherm het kan zeggen.
     */
    public static function refresh(): bool
    {
        $s = self::state();

        if ('' === (string) ($s['refresh_token'] ?? '')) {
            return false;
        }

        // Twee betalingen tegelijk hoeven niet allebei te verversen.
        if (get_transient(self::LOCK)) {
            return '' !== (string) ($s['access_token'] ?? '') && time() < (int) ($s['expires_at'] ?? 0);
        }

        set_transient(self::LOCK, '1', 30);
        $r = self::call('refresh', ['refresh_token' => (string) $s['refresh_token']]);
        delete_transient(self::LOCK);

        if ($r['ok'] && '' !== (string) ($r['json']['access_token'] ?? '')) {
            $j = $r['json'];

            self::store(array_merge([
                'access_token' => (string) $j['access_token'],
                'refresh_token' => (string) ($j['refresh_token'] ?? $s['refresh_token']),
                'expires_at' => (string) (time() + (int) ($j['expires_in'] ?? 3600)),
                'last_error' => '',
                'last_refresh_at' => (string) time(),
            ], self::rememberFee($j)));

            return true;
        }

        $error = (string) ($r['json']['error'] ?? '');

        if ('invalid_grant' === $error || 401 === $r['status']) {
            self::store([
                'access_token' => '',
                'revoked_at' => (string) time(),
                'last_error' => (string) ($r['json']['error_description'] ?? $error),
            ]);

            return false;
        }

        // Het eindpunt of Mollie is even niet bereikbaar. Niets weggooien.
        self::store(['last_error' => '' !== $r['error'] ? $r['error'] : __('unknown error', 'smooth-entree')]);

        return false;
    }

    public static function disconnect(): void
    {
        $s = self::state();

        if (self::isConnected()) {
            self::call('revoke', ['refresh_token' => (string) $s['refresh_token']]);
        }

        // Alleen de testmodus blijft staan; de rest gaat weg.
        Settings::saveGateway(self::ID, array_filter([
            'test_mode' => (string) ($s['test_mode'] ?? ''),
        ], static fn (string $v): bool => '' !== $v));
    }

    /**
     * Eén keer per dag verversen, ook zonder verkoop. Zo weet het eindpunt
     * van elke gekoppelde site of de toestemming er nog is, en weet deze site
     * binnen een dag of Mollie haar heeft ingetrokken of de fee is veranderd.
     */
    public static function daily(array $args = []): void
    {
        if (self::isConnected()) {
            self::refresh();
        }
    }

    /** @param array<string, mixed> $args */
    public static function dailyRefresh(array $args = []): void
    {
        self::daily($args);
    }
}
