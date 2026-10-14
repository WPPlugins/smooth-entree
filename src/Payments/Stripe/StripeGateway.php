<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Stripe;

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

/**
 * Stripe, voor verkoop buiten Europa en voor creditcards.
 *
 * Gebruikt Checkout Sessions: een gehoste betaalpagina, net als bij Mollie.
 * Dat scheelt PCI-gedoe en houdt de plugin uit het kaartverkeer.
 *
 * Alle verkeer met Stripe loopt via het relais op smoothentree.com. Dat is
 * geen keuze uit gemak: een application fee kan bij Stripe alleen het
 * platform zetten, met zijn eigen geheime sleutel en een Stripe-Account-
 * koptekst, en die sleutel hoort niet op de site van een zaak. Deze site
 * bewaart daarom niets geheims van Stripe; alleen het accountnummer en de
 * koppelsleutel van het relais.
 *
 * Webhooks komen bij het platform binnen, niet hier. De status wordt
 * opgehaald op de bedankt-pagina en elke vijf minuten door de sync-taak;
 * dat is hetzelfde vangnet dat er voor elke provider al was.
 */
final class StripeGateway implements Gateway, PricedPlatformFee
{
    public function id(): string
    {
        return 'stripe';
    }

    public function label(): string
    {
        return 'Stripe';
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(
            refunds: true,
            partialRefunds: true,
            platformFee: StripeConnect::isConnected(),
            redirects: true,
            webhooks: false,
            methods: ['card', 'ideal', 'bancontact', 'sepa_debit'],
            paymentTtlMinutes: 30,
        );
    }

    public function isConfigured(): bool
    {
        // Geen netwerk hier: dit wordt bij elk beheerscherm gevraagd.
        return StripeConnect::isConnected();
    }

    public function createPayment(PaymentRequest $request): PaymentResult
    {
        $r = StripeConnect::relay('session', [
            'amount_cents' => (string) $request->amountCents,
            'currency' => $request->currency,
            'description' => $request->description,
            'success_url' => $request->returnUrl,
            'cancel_url' => $request->returnUrl,
            'order_uuid' => $request->orderUuid,
            'order_number' => $request->orderNumber,
            'email' => $request->buyerEmail,
            'locale' => $this->stripeLocale($request->languageCode()),
            'fee_cents' => (string) $request->platformFeeCents,
            'idempotency_key' => $request->idempotencyKey,
        ]);

        if (! $r['ok']) {
            return PaymentResult::failure($r['error'], PaymentResult::isUnavailableStatus((int) ($r['status'] ?? 0)));
        }

        $payload = $r['json'];
        $id = (string) ($payload['id'] ?? '');
        $url = (string) ($payload['url'] ?? '');

        if ('' === $id || '' === $url) {
            return PaymentResult::failure(__('Stripe did not return a session ID or payment URL.', 'smooth-entree'));
        }

        return PaymentResult::success($id, $url, PaymentState::OPEN, $payload);
    }

    public function fetchPayment(string $gatewayPaymentId): PaymentSnapshot
    {
        $r = StripeConnect::relay(
            'payment',
            ['session_id' => $gatewayPaymentId],
            $this->inWebhook() ? Http::TIMEOUT_WEBHOOK : Http::TIMEOUT_INTERACTIVE
        );

        if (! $r['ok']) {
            return PaymentSnapshot::error($r['error']);
        }

        $payload = $r['json'];
        $state = StatusMap::fromSession(
            (string) ($payload['status'] ?? ''),
            (string) ($payload['payment_status'] ?? '')
        );

        $intent = is_array($payload['payment_intent'] ?? null) ? $payload['payment_intent'] : [];
        $refunded = (int) ($payload['refunded_cents'] ?? 0);
        $amount = (int) ($payload['amount_total'] ?? 0);

        if ($refunded > 0) {
            $state = $refunded >= $amount ? PaymentState::REFUNDED : PaymentState::PARTIALLY_REFUNDED;
        }

        return new PaymentSnapshot(
            ok: true,
            state: $state,
            amountCents: $amount,
            refundedCents: $refunded,
            method: isset($intent['payment_method_types'][0]) ? (string) $intent['payment_method_types'][0] : null,
            raw: $payload,
        );
    }

    public function refund(RefundRequest $request): RefundResult
    {
        $r = StripeConnect::relay('refund', [
            'session_id' => $request->gatewayPaymentId,
            'amount_cents' => (string) $request->amountCents,
            'description' => $request->description,
            'idempotency_key' => $request->idempotencyKey,
        ]);

        if (! $r['ok']) {
            return RefundResult::failure($r['error']);
        }

        $payload = $r['json'];

        return new RefundResult(
            ok: true,
            status: StatusMap::refundStatus((string) ($payload['status'] ?? 'pending')),
            gatewayRefundId: (string) ($payload['id'] ?? ''),
            amountCents: (int) ($payload['amount'] ?? $request->amountCents),
            raw: $payload,
        );
    }

    public function fetchRefund(string $gatewayRefundId, string $gatewayPaymentId = ''): RefundResult
    {
        $r = StripeConnect::relay('refund-status', ['refund_id' => $gatewayRefundId]);

        if (! $r['ok']) {
            return RefundResult::failure($r['error']);
        }

        $payload = $r['json'];

        return new RefundResult(
            ok: true,
            status: StatusMap::refundStatus((string) ($payload['status'] ?? 'pending')),
            gatewayRefundId: $gatewayRefundId,
            amountCents: (int) ($payload['amount'] ?? 0),
            raw: $payload,
        );
    }

    /**
     * Webhooks van Stripe komen bij het platform binnen, niet bij de zaak.
     * Komt hier toch iets aan, dan is dat hooguit een aanleiding om de status
     * op te halen; de body wordt nooit geloofd.
     */
    public function parseWebhook(array $get, array $post, string $rawBody, array $headers): WebhookRequest
    {
        $event = json_decode($rawBody, true);

        if (! is_array($event) || ! isset($event['id'], $event['type'])) {
            return WebhookRequest::invalid('Not a valid Stripe event');
        }

        $object = $event['data']['object'] ?? [];
        $sessionId = is_array($object) && str_starts_with((string) ($object['object'] ?? ''), 'checkout.session')
            ? (string) ($object['id'] ?? '')
            : '';

        return new WebhookRequest(true, $sessionId, (string) $event['id']);
    }

    public function webhookResponse(bool $ok, string $note = ''): array
    {
        return [
            'status' => $ok ? 200 : 400,
            'body' => $ok ? '{"received":true}' : (string) wp_json_encode(['error' => $note]),
            'content_type' => 'application/json',
        ];
    }

    /** Geen velden: Stripe werkt alleen via de koppeling, en die heeft een knop. */
    public function settingsFields(): array
    {
        return [];
    }

    /** Stripe kent alleen de taal, niet het land. */
    private function stripeLocale(string $languageCode): string
    {
        $known = ['nl', 'en', 'de', 'fr', 'es', 'it', 'pt', 'da', 'sv', 'pl'];

        return in_array($languageCode, $known, true) ? $languageCode : 'auto';
    }

    private function inWebhook(): bool
    {
        return isset($_GET['smoothentree-gateway']) || (defined('SMOOTHENTREE_DOING_WEBHOOK') && SMOOTHENTREE_DOING_WEBHOOK);
    }

    public function platformFeeCents(): int
    {
        return StripeConnect::feeCents(1);
    }

    public function platformFeeForPrice(int $priceCents): int
    {
        return StripeConnect::feeCents($priceCents);
    }
}
