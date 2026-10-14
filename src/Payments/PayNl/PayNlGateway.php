<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\PayNl;

use SmoothEntree\Payments\Contracts\Capabilities;
use SmoothEntree\Payments\Contracts\Gateway;
use SmoothEntree\Payments\Contracts\PaymentRequest;
use SmoothEntree\Payments\Contracts\PaymentResult;
use SmoothEntree\Payments\Contracts\PaymentSnapshot;
use SmoothEntree\Payments\Contracts\PaymentState;
use SmoothEntree\Payments\Contracts\RefundRequest;
use SmoothEntree\Payments\Contracts\RefundResult;
use SmoothEntree\Payments\Contracts\WebhookRequest;
use SmoothEntree\Support\Http;
use SmoothEntree\Support\Settings;

/**
 * Pay. (pay.nl), de eerste adapter.
 *
 * API v2: POST /transactions met basic auth op AT-code plus token, of op
 * SL-code plus secret. Het antwoord bevat id (EX-....), paymentUrl en
 * statusUrl.
 *
 * Twee dingen om te onthouden:
 *
 * 1. De exchange-call wacht standaard 5 seconden op ons antwoord. Daarom staat
 *    de time-out van de statuscontrole binnen een webhook op 3 seconden en
 *    doen we in dat request niets zwaars. De mail gaat naar de wachtrij.
 * 2. Het veld stats.object draagt de partner integration code. Die kost niets
 *    en is nodig om aan te tonen dat een transactie uit deze integratie komt;
 *    zie docs/05-verdienmodel-en-providers.md.
 */
final class PayNlGateway implements Gateway
{
    private const BASE = 'https://rest.pay.nl/v2';

    public function id(): string
    {
        return 'paynl';
    }

    public function label(): string
    {
        return 'Pay.';
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(
            refunds: true,
            partialRefunds: true,
            platformFee: false, // afromen loopt bij Pay. via het platformaccount, niet per transactie
            redirects: true,
            webhooks: true,
            methods: ['ideal', 'bancontact', 'creditcard', 'paypal', 'sofort'],
            paymentTtlMinutes: 30,
        );
    }

    public function isConfigured(): bool
    {
        $credentials = $this->credentials();

        return '' !== $credentials['username']
            && '' !== $credentials['password']
            && '' !== $credentials['service_id'];
    }

    public function createPayment(PaymentRequest $request): PaymentResult
    {
        $credentials = $this->credentials();

        $body = [
            'serviceId' => $credentials['service_id'],
            'amount' => [
                'value' => $request->amountCents,
                'currency' => $request->currency,
            ],
            'returnUrl' => $request->returnUrl,
            'exchangeUrl' => $request->webhookUrl,
            // Pay. kapt de omschrijving af op 32 tekens en toont hem op het
            // bankafschrift van de gast.
            'description' => $this->shorten($request->description, 32),
            // Alleen letters en cijfers, en dat is precies hoe onze
            // ordernummers eruitzien zonder streepje.
            'reference' => $this->reference($request->orderNumber),
            'integration' => [
                'testMode' => (bool) ($credentials['test_mode'] ?? false),
            ],
        ];

        $partnerCode = '' !== $request->partnerCode
            ? $request->partnerCode
            : Settings::string('partner_code');

        if ('' !== $partnerCode) {
            $body['stats'] = ['object' => $partnerCode];
        }

        if ('' !== $request->buyerEmail) {
            $body['customer'] = [
                'email' => $request->buyerEmail,
                'locale' => $request->localeTag(),
            ];
        }

        $response = Http::postJson(self::BASE . '/transactions', $body, $this->authHeaders());

        if (! $response['ok']) {
            return PaymentResult::failure($response['error'], PaymentResult::isUnavailableStatus((int) $response['status']));
        }

        $id = (string) ($response['json']['id'] ?? '');
        $url = (string) ($response['json']['paymentUrl'] ?? '');

        if ('' === $id || '' === $url) {
            return PaymentResult::failure(__('Pay. did not return a transaction ID or payment URL.', 'smooth-entree'));
        }

        return PaymentResult::success($id, $url, PaymentState::OPEN, $response['json']);
    }

    public function fetchPayment(string $gatewayPaymentId): PaymentSnapshot
    {
        $timeout = $this->inWebhook() ? Http::TIMEOUT_WEBHOOK : Http::TIMEOUT_INTERACTIVE;

        $response = Http::getJson(
            self::BASE . '/transactions/' . rawurlencode($gatewayPaymentId),
            $this->authHeaders(),
            $timeout
        );

        if (! $response['ok']) {
            return PaymentSnapshot::error($response['error']);
        }

        $payload = $response['json'];
        $code = StatusMap::extractCode($payload);

        if (! StatusMap::isKnown($code)) {
            $this->logUnknownStatus($gatewayPaymentId, $code, $payload);
        }

        return new PaymentSnapshot(
            ok: true,
            state: StatusMap::toState($code),
            amountCents: (int) ($payload['amount']['value'] ?? 0),
            refundedCents: (int) ($payload['refundedAmount']['value'] ?? $payload['amountRefunded']['value'] ?? 0),
            method: isset($payload['paymentMethod']['id']) ? (string) $payload['paymentMethod']['id'] : null,
            raw: $payload,
        );
    }

    public function refund(RefundRequest $request): RefundResult
    {
        $response = Http::request(
            'PATCH',
            self::BASE . '/transactions/' . rawurlencode($request->gatewayPaymentId) . '/refund',
            $this->authHeaders(),
            [
                'amount' => [
                    'value' => $request->amountCents,
                    'currency' => $request->currency,
                ],
                'description' => $this->shorten($request->description, 32),
            ]
        );

        if (! $response['ok']) {
            return RefundResult::failure($response['error']);
        }

        $payload = $response['json'];

        return new RefundResult(
            ok: true,
            status: StatusMap::refundStatus($payload['status']['code'] ?? 301),
            gatewayRefundId: (string) ($payload['id'] ?? $payload['refundId'] ?? ''),
            amountCents: (int) ($payload['amount']['value'] ?? $request->amountCents),
            raw: $payload,
        );
    }

    public function fetchRefund(string $gatewayRefundId, string $gatewayPaymentId = ''): RefundResult
    {
        if ('' === $gatewayRefundId) {
            return RefundResult::failure(__('No refund ID', 'smooth-entree'));
        }

        $response = Http::getJson(
            self::BASE . '/refunds/' . rawurlencode($gatewayRefundId),
            $this->authHeaders()
        );

        if (! $response['ok']) {
            return RefundResult::failure($response['error']);
        }

        $payload = $response['json'];

        return new RefundResult(
            ok: true,
            status: StatusMap::refundStatus($payload['status']['code'] ?? null),
            gatewayRefundId: $gatewayRefundId,
            amountCents: (int) ($payload['amount']['value'] ?? 0),
            raw: $payload,
        );
    }

    public function parseWebhook(array $get, array $post, string $rawBody, array $headers): WebhookRequest
    {
        // Pay. kent verschillende exchange-formaten. Alle varianten leveren
        // uiteindelijk een transactie-id; welke sleutel dat is verschilt.
        $candidates = [
            $post['object'] ?? null,
            $post['order_id'] ?? null,
            $post['orderId'] ?? null,
            $post['transactionId'] ?? null,
            $get['order_id'] ?? null,
            $get['orderId'] ?? null,
            $get['object'] ?? null,
        ];

        $json = json_decode($rawBody, true);
        if (is_array($json)) {
            $candidates[] = $json['object']['orderId'] ?? null;
            $candidates[] = $json['object']['id'] ?? null;
            $candidates[] = $json['orderId'] ?? null;
            $candidates[] = $json['id'] ?? null;
        }

        $transactionId = '';
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && '' !== trim($candidate)) {
                $transactionId = trim($candidate);
                break;
            }
        }

        if ('' === $transactionId) {
            return WebhookRequest::invalid('No transaction ID in the exchange call');
        }

        // Pay. heeft geen event-id, dus de dedupe-sleutel is het transactie-id
        // plus de gemelde actie. Bij herhaling van dezelfde melding is dat
        // dezelfde sleutel, bij een nieuwe status een andere.
        $action = (string) (
            $post['action']
            ?? $get['action']
            ?? (is_array($json) ? ($json['action'] ?? ($json['object']['action'] ?? '')) : '')
            ?? ''
        );

        return new WebhookRequest(
            valid: true,
            gatewayPaymentId: $transactionId,
            eventKey: $transactionId . ':' . ('' !== $action ? $action : 'exchange'),
        );
    }

    public function webhookResponse(bool $ok, string $note = ''): array
    {
        // Pay. accepteert twee antwoordvormen. De klassieke exchange verwacht
        // een body die met TRUE begint; JSON-exchanges verwachten
        // {"result": true}. Wij sturen de klassieke vorm, want die wordt door
        // beide varianten geaccepteerd en is niet gevoelig voor een
        // content-type dat onderweg verandert.
        return [
            'status' => 200,
            'body' => ($ok ? 'TRUE' : 'FALSE') . '|' . ('' !== $note ? $note : 'smoothentree'),
            'content_type' => 'text/plain; charset=utf-8',
        ];
    }

    public function settingsFields(): array
    {
        return [
            'username' => [
                'label' => __('AT code or SL code', 'smooth-entree'),
                'type' => 'text',
                'required' => true,
                'help' => __('Found in the Pay. admin panel under Settings, for example AT-1234-5678.', 'smooth-entree'),
            ],
            'password' => [
                'label' => __('API token or secret', 'smooth-entree'),
                'type' => 'password',
                'required' => true,
                'help' => __('The token that belongs to the code above.', 'smooth-entree'),
            ],
            'service_id' => [
                'label' => __('Service ID', 'smooth-entree'),
                'type' => 'text',
                'required' => true,
                'help' => __('The sales location, for example SL-1234-5678.', 'smooth-entree'),
            ],
            'test_mode' => [
                'label' => __('Test mode', 'smooth-entree'),
                'type' => 'checkbox',
                'help' => __('No real money. Turn this off before you go live.', 'smooth-entree'),
            ],
        ];
    }

    /** @return array{username:string, password:string, service_id:string, test_mode:bool} */
    private function credentials(): array
    {
        $stored = Settings::gateway($this->id());

        return [
            'username' => (string) ($stored['username'] ?? ''),
            'password' => (string) ($stored['password'] ?? ''),
            'service_id' => (string) ($stored['service_id'] ?? ''),
            'test_mode' => ! empty($stored['test_mode']),
        ];
    }

    /** @return array<string, string> */
    private function authHeaders(): array
    {
        $credentials = $this->credentials();

        return [
            'Authorization' => Http::basicAuth($credentials['username'], $credentials['password']),
            'Content-Type' => 'application/json',
        ];
    }

    private function reference(string $orderNumber): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9]/', '', $orderNumber), 0, 64);
    }

    private function shorten(string $text, int $max): string
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags($text)));

        return function_exists('mb_substr') ? mb_substr($clean, 0, $max) : substr($clean, 0, $max);
    }

    private function inWebhook(): bool
    {
        return isset($_GET['smoothentree-gateway']) || (defined('SMOOTHENTREE_DOING_WEBHOOK') && SMOOTHENTREE_DOING_WEBHOOK);
    }

    /** @param array<string, mixed> $payload */
    private function logUnknownStatus(string $paymentId, int|string|null $code, array $payload): void
    {
        do_action(
            'smoothentree_unknown_gateway_status',
            $this->id(),
            $paymentId,
            $code,
            $payload
        );

        if (defined('WP_DEBUG') && WP_DEBUG) {
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- alleen met WP_DEBUG aan; een onbekende statuscode wil je kunnen terugvinden.
            error_log(
                sprintf(
                    '[smoothentree] unknown Pay. status code %s for transaction %s',
                    (string) $code,
                    $paymentId
                )
            );
        }
    }

    /** Deze provider kan geen servicevergoeding afsplitsen. */
    public function platformFeeCents(): int
    {
        return 0;
    }
}
