<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Free;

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
 * Gratis reserveren. Geen provider, geen redirect: de order is meteen betaald.
 *
 * Dit is geen randgeval maar dagelijkse kost in een cafe: open podium, een
 * gratis avond met aanmelding, of een gastenlijst. Door het als volwaardige
 * gateway te behandelen loopt het door precies dezelfde toestandsmachine,
 * mail en scanner als een betaalde order.
 */
final class FreeGateway implements Gateway
{
    public function id(): string
    {
        return 'free';
    }

    public function label(): string
    {
        return __('Free reservation', 'smooth-entree');
    }

    public function capabilities(): Capabilities
    {
        return new Capabilities(
            refunds: false,
            partialRefunds: false,
            platformFee: false,
            redirects: false,
            webhooks: false,
            methods: [],
            paymentTtlMinutes: 0,
        );
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function createPayment(PaymentRequest $request): PaymentResult
    {
        if ($request->amountCents > 0) {
            return PaymentResult::failure(__('The free gateway cannot process an amount above zero.', 'smooth-entree'));
        }

        return PaymentResult::success(
            'free-' . $request->orderUuid,
            $request->returnUrl,
            PaymentState::PAID,
            ['free' => true]
        );
    }

    public function fetchPayment(string $gatewayPaymentId): PaymentSnapshot
    {
        return new PaymentSnapshot(true, PaymentState::PAID);
    }

    public function refund(RefundRequest $request): RefundResult
    {
        return RefundResult::failure(__('A free reservation cannot be refunded.', 'smooth-entree'));
    }

    public function fetchRefund(string $gatewayRefundId, string $gatewayPaymentId = ''): RefundResult
    {
        return RefundResult::failure(__('Not applicable.', 'smooth-entree'));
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
