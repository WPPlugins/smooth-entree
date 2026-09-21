<?php

declare(strict_types=1);

namespace SmoothEntree\Payments;

use SmoothEntree\Cache\NoCache;
use SmoothEntree\Support\Clock;

/**
 * Het adres waar providers hun meldingen kwijt kunnen.
 *
 * Bewust een query-var op de gewone front controller (site.nl/?smoothentree-gateway=paynl)
 * en niet alleen de REST-API. Op sites met een beveiligingsplugin is /wp-json/
 * geregeld dichtgezet of achter een firewall gezet, en dan komt de melding
 * nooit aan. De REST-route bestaat wel, als alias.
 *
 * Wat hier gebeurt is met opzet weinig: melding loggen, id eruit halen,
 * status bij de provider ophalen, order bijwerken, antwoorden. Alles wat tijd
 * kost (mail) gaat naar de wachtrij. Pay. wacht standaard vijf seconden en
 * Mollie ongeveer vijftien; daar moet je ruim binnen blijven.
 */
final class WebhookEndpoint
{
    public const QUERY_VAR = 'smoothentree-gateway';

    public function __construct(
        private readonly PaymentSync $sync = new PaymentSync(),
        private readonly PaymentRepository $payments = new PaymentRepository(),
    ) {
    }

    public function register(): void
    {
        add_action('init', [$this, 'maybeHandle'], 1);
        add_action('rest_api_init', [$this, 'registerRestAlias']);
    }

    public static function url(string $gatewayId): string
    {
        return add_query_arg(self::QUERY_VAR, $gatewayId, home_url('/'));
    }

    public static function restUrl(string $gatewayId): string
    {
        return rest_url('smoothentree/v1/webhook/' . $gatewayId);
    }

    public function maybeHandle(): void
    {
        $gatewayId = isset($_GET[self::QUERY_VAR])
            ? sanitize_key((string) wp_unslash($_GET[self::QUERY_VAR]))
            : '';

        if ('' === $gatewayId) {
            return;
        }

        if (! defined('SMOOTHENTREE_DOING_WEBHOOK')) {
            define('SMOOTHENTREE_DOING_WEBHOOK', true);
        }

        NoCache::disable();

        $response = $this->handle(
            $gatewayId,
            $this->cleanArray($_GET),
            $this->cleanArray($_POST),
            (string) file_get_contents('php://input'),
            $this->requestHeaders()
        );

        // Een provider die JSON verwacht krijgt het via wp_send_json(); de
        // rest is een kort woord als platte tekst.
        if (str_contains($response['content_type'], 'json')) {
            wp_send_json(json_decode($response['body'], true), $response['status']);
        }

        status_header($response['status']);
        header('Content-Type: ' . $response['content_type']);
        echo esc_html($response['body']);
        exit;
    }

    public function registerRestAlias(): void
    {
        register_rest_route(
            'smoothentree/v1',
            '/webhook/(?P<gateway>[a-z0-9_-]+)',
            [
                'methods' => ['GET', 'POST'],
                'permission_callback' => '__return_true',
                'callback' => function (\WP_REST_Request $request) {
                    if (! defined('SMOOTHENTREE_DOING_WEBHOOK')) {
                        define('SMOOTHENTREE_DOING_WEBHOOK', true);
                    }

                    $response = $this->handle(
                        sanitize_key((string) $request->get_param('gateway')),
                        $this->cleanArray($request->get_query_params()),
                        $this->cleanArray((array) $request->get_body_params()),
                        (string) $request->get_body(),
                        array_change_key_case($request->get_headers(), CASE_LOWER)
                    );

                    return new \WP_REST_Response(
                        $response['body'],
                        $response['status'],
                        ['Content-Type' => $response['content_type']]
                    );
                },
            ]
        );
    }

    /**
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     * @param array<string, mixed> $headers
     * @return array{status:int, body:string, content_type:string}
     */
    public function handle(string $gatewayId, array $get, array $post, string $rawBody, array $headers): array
    {
        $gateway = GatewayRegistry::get($gatewayId);

        if (null === $gateway) {
            return ['status' => 404, 'body' => 'unknown gateway', 'content_type' => 'text/plain'];
        }

        $parsed = $gateway->parseWebhook($get, $post, $rawBody, $headers);

        if (! $parsed->valid) {
            $this->logRejected($gatewayId, $parsed->reason, $rawBody);

            return $gateway->webhookResponse(false, $parsed->reason);
        }

        // Een melding zonder betaling die ons aangaat (bijvoorbeeld een
        // Stripe-event over iets anders): netjes bevestigen.
        if ('' === $parsed->gatewayPaymentId) {
            return $gateway->webhookResponse(true, 'genegeerd');
        }

        $payload = '' !== $rawBody ? $rawBody : (string) wp_json_encode(['get' => $get, 'post' => $post]);
        $fresh = $this->payments->claimEvent($gatewayId, $parsed->eventKey, $this->trimPayload($payload));

        if (! $fresh) {
            // Al eerder gezien. De echte bescherming zit in de
            // rijvergrendeling en de toestandsmachine; dit is alleen de snelle
            // weg eruit.
            return $gateway->webhookResponse(true, 'dubbel');
        }

        try {
            $result = $this->sync->sync($gatewayId, $parsed->gatewayPaymentId);
        } catch (\Throwable $e) {
            $this->payments->finishEvent($gatewayId, $parsed->eventKey, 'error', $e->getMessage());

            return $gateway->webhookResponse(false, 'fout');
        }

        if (! $result['ok']) {
            // Status niet kunnen ophalen. De provider mag het opnieuw
            // proberen, en de sync-taak komt er sowieso nog langs.
            $this->payments->finishEvent($gatewayId, $parsed->eventKey, 'error', $result['error']);

            return $gateway->webhookResponse(false, 'not processed yet');
        }

        $this->payments->finishEvent($gatewayId, $parsed->eventKey, $result['result']);

        return $gateway->webhookResponse(true, $result['result']);
    }

    /**
     * @param array<string|int, mixed> $input
     * @return array<string, mixed>
     */
    private function cleanArray(array $input): array
    {
        $out = [];

        foreach ($input as $key => $value) {
            $cleanKey = sanitize_text_field((string) $key);
            $out[$cleanKey] = is_array($value)
                ? $this->cleanArray($value)
                : sanitize_text_field((string) wp_unslash((string) $value));
        }

        return $out;
    }

    /** @return array<string, string> */
    private function requestHeaders(): array
    {
        $headers = [];

        foreach ($_SERVER as $key => $value) {
            if (! is_string($key) || ! str_starts_with($key, 'HTTP_')) {
                continue;
            }
            $name = strtolower(str_replace('_', '-', substr($key, 5)));
            // Koppen komen van de verzender; ook een handtekening is tekst.
            $headers[$name] = is_string($value) ? sanitize_text_field(wp_unslash($value)) : '';
        }

        return $headers;
    }

    private function trimPayload(string $payload): string
    {
        // Wat we bewaren om achteraf te kunnen kijken, gaat eerst door de
        // schoonmaak. De handtekening van de provider is op dit punt al
        // gecontroleerd over de onbewerkte tekst.
        return sanitize_textarea_field(substr($payload, 0, 8000));
    }

    private function logRejected(string $gatewayId, string $reason, string $rawBody): void
    {
        $this->payments->claimEvent(
            $gatewayId,
            'rejected:' . substr(md5($rawBody . $reason . (string) microtime(true)), 0, 24),
            (string) wp_json_encode(['reason' => $reason, 'body' => $this->trimPayload($rawBody)])
        );

        $this->payments->finishEvent(
            $gatewayId,
            'rejected:' . substr(md5($rawBody . $reason . (string) microtime(true)), 0, 24),
            'noop',
            $reason
        );

        do_action('smoothentree_webhook_rejected', $gatewayId, $reason, Clock::sql());
    }
}
