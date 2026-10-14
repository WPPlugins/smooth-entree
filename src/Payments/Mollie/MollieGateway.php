<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Mollie;

use SmoothEntree\Payments\Contracts\Capabilities;
use SmoothEntree\Payments\Contracts\Gateway;
use SmoothEntree\Payments\Contracts\PaymentRequest;
use SmoothEntree\Payments\Contracts\PaymentResult;
use SmoothEntree\Payments\Contracts\PaymentSnapshot;
use SmoothEntree\Payments\Contracts\PaymentState;
use SmoothEntree\Payments\Contracts\PricedPlatformFee;
use SmoothEntree\Payments\Contracts\RefundRequest;
use SmoothEntree\Payments\Contracts\RefundResult;
use SmoothEntree\Payments\Contracts\WebhookRequest;
use SmoothEntree\Support\Http;
use SmoothEntree\Support\Money;
use SmoothEntree\Support\Settings;

/**
 * Mollie. De tweede adapter, en degene die bewijst dat het contract klopt.
 *
 * Twee dingen die Mollie anders doet dan Pay.:
 *
 * 1. De webhook bevat alleen een id, verder niets. Dat is geen beperking maar
 *    een ontwerpkeuze van Mollie, en precies de goede: je moet de status wel
 *    bij de bron ophalen, dus een vervalste webhook levert niets op.
 * 2. Mollie ondersteunt de Idempotency-Key-header officieel. Sturen we bij een
 *    herhaalde poging dezelfde sleutel, dan krijgen we dezelfde betaling terug
 *    in plaats van een tweede.
 *
 * applicationFee werkt alleen met een OAuth-toegangstoken van een Connect-app,
 * niet met een gewone API-sleutel. Zonder OAuth wordt het veld overgeslagen.
 *
 * De koppeling zelf (tokens, verversen, fee) zit in MollieConnect. Hier
 * wordt alleen gevraagd om een geldig token. Er is bewust geen weg met een
 * losse API-sleutel: zonder koppeling geen application fee, en zonder fee
 * geen Smooth Entree. Met een OAuth-token moet er een profileId mee (een
 * organisatie kan meerdere websites hebben) en is testmodus een vlag op het
 * verzoek in plaats van een aparte sleutel.
 */
final class MollieGateway implements Gateway, PricedPlatformFee
{
    private const BASE = 'https://api.mollie.com/v2';

    /** Mollie rekent minimaal 0,01 en houdt 0,35 plus 6% vrij voor kosten. */
    private const FEE_MIN_CENTS = 1;
    private const FEE_RESERVE_CENTS = 35;

    public function id(): string
    {
        return 'mollie';
    }

    public function label(): string
    {
        return 'Mollie';
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(
            refunds: true,
            partialRefunds: true,
            platformFee: MollieConnect::isConnected(),
            redirects: true,
            webhooks: true,
            methods: ['ideal', 'bancontact', 'creditcard', 'paypal', 'applepay'],
            paymentTtlMinutes: 15,
        );
    }

    public function isConfigured(): bool
    {
        // Geen netwerk hier: dit wordt bij elk beheerscherm gevraagd.
        return MollieConnect::isConnected();
    }

    public function createPayment(PaymentRequest $request): PaymentResult
    {
        $body = [
            'amount' => [
                'currency' => $request->currency,
                'value' => Money::toDecimal($request->amountCents),
            ],
            'description' => $this->shorten($request->description, 255),
            'redirectUrl' => $request->returnUrl,
            'webhookUrl' => $request->webhookUrl,
            'locale' => $request->localeTag(),
            'metadata' => [
                'order_uuid' => $request->orderUuid,
                'order_number' => $request->orderNumber,
                // Zodat een afrekening bij Smooth Entree laat zien van welke
                // site een fee komt.
                'site' => (string) wp_parse_url(home_url('/'), PHP_URL_HOST),
            ],
        ];

        if ($this->usingOAuth()) {
            $body['profileId'] = MollieConnect::profileId();

            if (MollieConnect::testMode()) {
                $body['testmode'] = true;
            }
        }

        $fee = $this->applicationFee($request);
        if (null !== $fee) {
            $body['applicationFee'] = $fee;
        }

        // Geen token betekent: verversen via smoothentree.com lukte niet. Dat
        // is een storing die overgaat, geen weigering.
        if ('' === $this->accessToken()) {
            return PaymentResult::failure(__('The connection with Mollie is temporarily unavailable.', 'smooth-entree'), true);
        }

        $response = Http::postJson(
            self::BASE . '/payments',
            $body,
            array_merge($this->authHeaders(), ['Idempotency-Key' => $request->idempotencyKey])
        );

        if (! $response['ok']) {
            return PaymentResult::failure($response['error'], PaymentResult::isUnavailableStatus((int) $response['status']));
        }

        $payload = $response['json'];
        $id = (string) ($payload['id'] ?? '');
        $url = (string) ($payload['_links']['checkout']['href'] ?? '');

        if ('' === $id || '' === $url) {
            return PaymentResult::failure(__('Mollie did not return a payment ID or checkout URL.', 'smooth-entree'));
        }

        return PaymentResult::success($id, $url, StatusMap::toState($payload['status'] ?? null), $payload);
    }

    public function fetchPayment(string $gatewayPaymentId): PaymentSnapshot
    {
        $response = Http::getJson(
            self::BASE . '/payments/' . rawurlencode($gatewayPaymentId) . $this->testQuery(),
            $this->authHeaders(),
            $this->inWebhook() ? Http::TIMEOUT_WEBHOOK : Http::TIMEOUT_INTERACTIVE
        );

        if (! $response['ok']) {
            return PaymentSnapshot::error($response['error']);
        }

        $payload = $response['json'];
        $status = isset($payload['status']) ? (string) $payload['status'] : null;

        if (! StatusMap::isKnown($status)) {
            do_action('smoothentree_unknown_gateway_status', $this->id(), $gatewayPaymentId, $status, $payload);
        }

        return new PaymentSnapshot(
            ok: true,
            state: StatusMap::toState($status),
            amountCents: Money::parse((string) ($payload['amount']['value'] ?? '0')),
            refundedCents: Money::parse((string) ($payload['amountRefunded']['value'] ?? '0')),
            method: isset($payload['method']) ? (string) $payload['method'] : null,
            raw: $payload,
        );
    }

    public function refund(RefundRequest $request): RefundResult
    {
        $refund = [
            'amount' => [
                'currency' => $request->currency,
                'value' => Money::toDecimal($request->amountCents),
            ],
            'description' => $this->shorten($request->description, 140),
        ];

        if ($this->usingOAuth() && MollieConnect::testMode()) {
            $refund['testmode'] = true;
        }

        $response = Http::postJson(
            self::BASE . '/payments/' . rawurlencode($request->gatewayPaymentId) . '/refunds',
            $refund,
            array_merge($this->authHeaders(), ['Idempotency-Key' => $request->idempotencyKey])
        );

        if (! $response['ok']) {
            return RefundResult::failure($response['error']);
        }

        $payload = $response['json'];

        return new RefundResult(
            ok: true,
            status: StatusMap::refundStatus((string) ($payload['status'] ?? 'pending')),
            gatewayRefundId: (string) ($payload['id'] ?? ''),
            amountCents: Money::parse((string) ($payload['amount']['value'] ?? '0')),
            raw: $payload,
        );
    }

    public function fetchRefund(string $gatewayRefundId, string $gatewayPaymentId = ''): RefundResult
    {
        if ('' === $gatewayRefundId || '' === $gatewayPaymentId) {
            return RefundResult::failure(__('Mollie needs both the payment ID and the refund ID.', 'smooth-entree'));
        }

        $response = Http::getJson(
            self::BASE . '/payments/' . rawurlencode($gatewayPaymentId) . '/refunds/' . rawurlencode($gatewayRefundId) . $this->testQuery(),
            $this->authHeaders()
        );

        if (! $response['ok']) {
            return RefundResult::failure($response['error']);
        }

        $payload = $response['json'];

        return new RefundResult(
            ok: true,
            status: StatusMap::refundStatus((string) ($payload['status'] ?? 'pending')),
            gatewayRefundId: $gatewayRefundId,
            amountCents: Money::parse((string) ($payload['amount']['value'] ?? '0')),
            raw: $payload,
        );
    }

    public function parseWebhook(array $get, array $post, string $rawBody, array $headers): WebhookRequest
    {
        $id = (string) ($post['id'] ?? $get['id'] ?? '');

        if ('' === $id) {
            $json = json_decode($rawBody, true);
            if (is_array($json) && isset($json['id'])) {
                $id = (string) $json['id'];
            }
        }

        if ('' === $id) {
            return WebhookRequest::invalid('No payment ID in the webhook');
        }

        // Mollie stuurt dezelfde webhook bij elke statuswijziging en heeft geen
        // event-id. De dedupe-sleutel is daarom het id plus het moment waarop
        // wij het ophalen; de echte bescherming zit in de rijvergrendeling en
        // de idempotente toestandsmachine.
        return new WebhookRequest(
            valid: true,
            gatewayPaymentId: $id,
            eventKey: $id . ':' . gmdate('YmdHi'),
        );
    }

    public function webhookResponse(bool $ok, string $note = ''): array
    {
        // Mollie wil alleen een 2xx zien, en snel: blijft het antwoord langer
        // dan ongeveer 15 seconden uit, dan volgt een herhaling.
        return [
            'status' => $ok ? 200 : 500,
            'body' => '',
            'content_type' => 'text/plain; charset=utf-8',
        ];
    }

    /** Geen velden: Mollie werkt alleen via de koppeling, en die heeft een knop. */
    public function settingsFields(): array
    {
        return [];
    }

    /**
     * De platformvergoeding. Alleen als er met een OAuth-token wordt gewerkt
     * en het bedrag binnen de grenzen van Mollie valt; anders wordt het veld
     * weggelaten in plaats van dat de hele betaling faalt.
     *
     * @return array{amount: array{currency:string, value:string}, description:string}|null
     */
    private function applicationFee(PaymentRequest $request): ?array
    {
        if ($request->platformFeeCents <= 0 || ! $this->usingOAuth()) {
            return null;
        }

        $max = $request->amountCents - self::FEE_RESERVE_CENTS
            - (int) ceil($request->amountCents * 0.06);

        $fee = min($request->platformFeeCents, $max);

        if ($fee < self::FEE_MIN_CENTS) {
            return null;
        }

        return [
            'amount' => [
                'currency' => $request->currency,
                'value' => Money::toDecimal($fee),
            ],
            'description' => __('Service fee', 'smooth-entree'),
        ];
    }

    /** Het token voor dit verzoek: een vers OAuth-token, of niets. */
    private function accessToken(): string
    {
        return MollieConnect::accessToken();
    }

    /** OAuth-tokens beginnen met access_; een gewone API-sleutel met live_ of test_. */
    private function usingOAuth(): bool
    {
        return str_starts_with($this->accessToken(), 'access_');
    }

    /** Met een OAuth-token is testmodus een parameter op elk verzoek. */
    private function testQuery(): string
    {
        return $this->usingOAuth() && MollieConnect::testMode() ? '?testmode=true' : '';
    }

    /** @return array<string, string> */
    private function authHeaders(): array
    {
        return [
            'Authorization' => 'Bearer ' . $this->accessToken(),
            'Content-Type' => 'application/json',
        ];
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

    public function platformFeeCents(): int
    {
        return MollieConnect::feeCents(1);
    }

    public function platformFeeForPrice(int $priceCents): int
    {
        return MollieConnect::feeCents($priceCents);
    }
}
