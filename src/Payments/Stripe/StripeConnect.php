<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Stripe;

use SmoothEntree\Payments\Connect\ProviderConnect;
use SmoothEntree\Support\Settings;

/**
 * De koppeling met Stripe via smoothentree.com.
 *
 * Anders dan bij Mollie krijgt deze site geen token. Stripe geeft het
 * platform alleen het accountnummer van de zaak; alles wat er daarna namens
 * de zaak gebeurt gaat met de sleutel van het platform, en die staat op
 * smoothentree.com. Betalingen lopen daarom via het relais daar (zie
 * StripeRelay). Hier staat alleen wat er bij het koppelen bewaard wordt, het
 * dagelijkse contact en het ontkoppelen.
 */
final class StripeConnect extends ProviderConnect
{
    public const ID = 'stripe';

    public static function isConnected(): bool
    {
        $s = self::state();

        return '' !== (string) ($s['account_id'] ?? '') && '' === (string) ($s['revoked_at'] ?? '');
    }

    public static function accountId(): string
    {
        return (string) (self::state()['account_id'] ?? '');
    }

    /** Kan dit account al incasseren, of wacht Stripe nog op gegevens? */
    public static function chargesEnabled(): bool
    {
        return 'verified' === (string) (self::state()['profile_status'] ?? '');
    }

    /**
     * Test en live zijn bij Stripe twee gescheiden werelden: een testkoppeling
     * bestaat alleen in de testomgeving en een echte alleen daarbuiten. Zolang
     * er een koppeling is telt dus die, en niet het vinkje; het vinkje kiest
     * alleen waarmee de volgende koppeling begint.
     */
    public static function testMode(): bool
    {
        $s = self::state();

        if ('' !== (string) ($s['account_id'] ?? '')) {
            return '1' !== (string) ($s['livemode'] ?? '1');
        }

        return parent::testMode();
    }

    public static function modeIsChosenAtConnect(): bool
    {
        return true;
    }

    /** @return array<string, string> */
    protected static function startParams(bool $test): array
    {
        return ['mode' => $test ? 'test' : 'live'];
    }

    protected static function storeFromPayload(array $payload): array
    {
        $organization = is_array($payload['organization'] ?? null) ? $payload['organization'] : [];
        $profile = self::pickProfile(is_array($payload['profiles'] ?? null) ? $payload['profiles'] : []);

        self::store(array_merge([
            'account_id' => (string) ($payload['account_id'] ?? ''),
            'livemode' => ! empty($payload['livemode']) ? '1' : '0',
            // Zodat de rest van de plugin, en de beheerder, hetzelfde zien.
            'test_mode' => ! empty($payload['livemode']) ? '0' : '1',
            'country' => (string) ($payload['country'] ?? ''),
            'currency' => (string) ($payload['currency'] ?? ''),
            'client_id' => (string) ($payload['client_id'] ?? ''),
            'connection_id' => (string) ($payload['connection_id'] ?? ''),
            'connection_key' => (string) ($payload['connection_key'] ?? ''),
            'organization_id' => (string) ($organization['id'] ?? ''),
            'organization_name' => (string) ($organization['name'] ?? ''),
            'profile_id' => (string) ($profile['id'] ?? ''),
            'profile_name' => (string) ($profile['name'] ?? ''),
            'profile_status' => (string) ($profile['status'] ?? ''),
            'connected_at' => (string) time(),
            'last_contact_at' => (string) time(),
            'revoked_at' => '',
            'last_error' => '',
        ], self::rememberFee($payload)));

        if ('' === self::accountId()) {
            return [__('Stripe did not return an account ID. Please try again.', 'smooth-entree'), 'error'];
        }

        if (! self::chargesEnabled()) {
            return [
                sprintf(
                    /* translators: %s: Stripe account name */
                    __('Connected to Stripe: %s. Note: Stripe has not yet enabled this account to accept payments; finish the onboarding in the Stripe dashboard.', 'smooth-entree'),
                    (string) ($organization['name'] ?? '')
                ),
                'warning',
            ];
        }

        return [
            sprintf(
                /* translators: %s: Stripe account name */
                __('Connected to Stripe: %s.', 'smooth-entree'),
                (string) ($organization['name'] ?? '')
            ),
            'success',
        ];
    }

    public static function disconnect(): void
    {
        // De keuze test of live blijft staan, zodat de volgende koppeling er
        // weer mee begint; de rest gaat weg.
        $test = self::testMode();

        if (self::isConnected()) {
            self::call('revoke', ['account_id' => self::accountId(), 'mode' => $test ? 'test' : 'live']);
        }

        Settings::saveGateway(self::ID, ['test_mode' => $test ? '1' : '0']);
    }

    /**
     * Elke dag even melden dat we er nog zijn. Het eindpunt zegt terug of de
     * koppeling nog staat en welke fee er geldt.
     */
    public static function daily(array $args = []): void
    {
        if (! self::isConnected()) {
            return;
        }

        $r = self::call('status', []);

        if ($r['ok']) {
            self::store(array_merge(['last_contact_at' => (string) time(), 'last_error' => ''], self::rememberFee($r['json'])));

            if ('revoked' === (string) ($r['json']['connection'] ?? '')) {
                self::store(['revoked_at' => (string) time(), 'last_error' => __('The connection has been revoked.', 'smooth-entree')]);
            }

            return;
        }

        self::store(['last_error' => $r['error']]);
    }

    /**
     * Voor het relais: een bewerking namens dit account. Geeft het antwoord
     * van Stripe door zoals het is, plus onze eigen foutmelding als het
     * relais zelf niet meewerkte.
     *
     * @param array<string, string> $fields
     * @return array{ok: bool, status: int, json: array<string, mixed>, error: string}
     */
    public static function relay(string $operation, array $fields, int $timeout = \SmoothEntree\Support\Http::TIMEOUT_INTERACTIVE): array
    {
        $r = self::call('relay/' . $operation, array_merge(['mode' => self::testMode() ? 'test' : 'live'], $fields), $timeout);

        // Een geslaagd relaisantwoord vertelt ons ook meteen of de koppeling
        // nog staat; dat scheelt wachten op het dagelijkse contact.
        if ($r['ok']) {
            self::store(array_merge(['last_contact_at' => (string) time()], self::rememberFee($r['json'])));
        } elseif ('revoked' === (string) ($r['json']['connection'] ?? '')) {
            self::store(['revoked_at' => (string) time(), 'last_error' => $r['error']]);
        }

        return $r;
    }
}
