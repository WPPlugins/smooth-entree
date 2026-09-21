<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Manual;

use SmoothEntree\Payments\Contracts\Capabilities;
use SmoothEntree\Payments\Contracts\Gateway;
use SmoothEntree\Payments\Contracts\PaymentRequest;
use SmoothEntree\Payments\Contracts\PaymentResult;
use SmoothEntree\Payments\Contracts\PaymentSnapshot;
use SmoothEntree\Payments\Contracts\PaymentState;
use SmoothEntree\Payments\Contracts\RefundRequest;
use SmoothEntree\Payments\Contracts\RefundResult;
use SmoothEntree\Payments\Contracts\WebhookRequest;

/**
 * Aan de deur betaald: contant of met de pin van de zaak.
 *
 * Alleen te kiezen vanuit het beheerscherm en vanuit de scanner ("gast zonder
 * kaartje"), nooit vanaf de website. Het geld is al binnen; deze gateway legt
 * alleen vast dat het zo gegaan is, zodat de omzet in het overzicht klopt en
 * de gast een kaartje met een code krijgt.
 */
final class ManualGateway implements Gateway
{
    public function id(): string
    {
        return 'manual';
    }

    public function label(): string
    {
        return __('At the door (cash or card)', 'smooth-entree');
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(
            refunds: true,        // administratief: het geld gaat met de hand terug
            partialRefunds: true,
            platformFee: false,
            redirects: false,
            webhooks: false,
            methods: ['cash', 'pin'],
            paymentTtlMinutes: 0,
        );
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function createPayment(PaymentRequest $request): PaymentResult
    {
        return PaymentResult::success(
            'manual-' . $request->orderUuid,
            $request->returnUrl,
            PaymentState::PAID,
            ['manual' => true],
            'cash'
        );
    }

    public function fetchPayment(string $gatewayPaymentId): PaymentSnapshot
    {
        return new PaymentSnapshot(true, PaymentState::PAID);
    }

    /**
     * Er is geen provider die dit uitvoert. De refund wordt meteen als
     * afgehandeld vastgelegd, met de aantekening dat het geld met de hand
     * terug moet.
     */
    public function refund(RefundRequest $request): RefundResult
    {
        return new RefundResult(
            ok: true,
            status: RefundResult::REFUNDED,
            gatewayRefundId: 'manual-' . $request->idempotencyKey,
            amountCents: $request->amountCents,
            raw: ['manual' => true],
        );
    }

    public function fetchRefund(string $gatewayRefundId, string $gatewayPaymentId = ''): RefundResult
    {
        return new RefundResult(true, RefundResult::REFUNDED, $gatewayRefundId);
    }

    public function parseWebhook(array $get, array $post, string $rawBody, array $headers): WebhookRequest
    {
        return WebhookRequest::invalid('This gateway does not receive webhooks.');
    }

    public function webhookResponse(bool $ok, string $note = ''): array
    {
        return ['status' => 404, 'body' => '', 'content_type' => 'text/plain'];
    }

    public function settingsFields(): array
    {
        return [];
    }

    /** Deze provider kan geen servicevergoeding afsplitsen. */
    public function platformFeeCents(): int
    {
        return 0;
    }
}
