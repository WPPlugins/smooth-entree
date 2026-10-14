<?php

declare(strict_types=1);

namespace SmoothEntree\Payments\Contracts;

/**
 * Wat elke betaalprovider moet kunnen. Alles wat providerspecifiek is (het
 * webhookformaat, de statuswoorden, het antwoord dat de provider verwacht,
 * of een refund direct of pas via een webhook bevestigd wordt) zit achter dit
 * contract. Alles daarbuiten (toestandsmachine, voorraad, mail, idempotentie)
 * bestaat maar een keer.
 *
 * Daardoor is een provider erbij inderdaad klein werk: een StatusMap, een
 * createPayment, een fetchPayment, een refund en het juiste antwoord op de
 * webhook.
 */
interface Gateway
{
    /** Vaste sleutel, ook in de database: paynl, mollie, stripe, free, manual. */
    public function id(): string;

    /** Naam voor in het beheerscherm. */
    public function label(): string;

    public function capabilities(): Capabilities;

    /**
     * De servicevergoeding per betaald kaartje die deze provider kan
     * afsplitsen, in centen. Nul als hij dat niet kan of niet gekoppeld is.
     * Staat los van de kosten die de zaak zelf rekent.
     *
     * Hangt het bedrag af van de kaartprijs, dan implementeert de provider
     * ook PricedPlatformFee, en is dit het bedrag voor het goedkoopste
     * kaartje. Zo blijft een gateway van een add-on die alleen deze methode
     * kent gewoon werken.
     */
    public function platformFeeCents(): int;

    /** Zijn de sleutels ingevuld en bruikbaar? */
    public function isConfigured(): bool;

    public function createPayment(PaymentRequest $request): PaymentResult;

    public function fetchPayment(string $gatewayPaymentId): PaymentSnapshot;

    public function refund(RefundRequest $request): RefundResult;

    public function fetchRefund(string $gatewayRefundId, string $gatewayPaymentId = ''): RefundResult;

    /**
     * Haalt uit een binnenkomend verzoek de identificatie van de betaling. Meer
     * niet: de status wordt daarna bij de provider opgehaald.
     *
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     */
    public function parseWebhook(array $get, array $post, string $rawBody, array $headers): WebhookRequest;

    /**
     * Het antwoord dat deze provider wil zien. Pay. verwacht een body die met
     * "TRUE|" begint, Mollie en Stripe een lege 200.
     *
     * @return array{status:int, body:string, content_type:string}
     */
    public function webhookResponse(bool $ok, string $note = ''): array;

    /**
     * Velden voor het instellingenscherm.
     *
     * @return array<string, array{label:string, type:string, help?:string, required?:bool}>
     */
    public function settingsFields(): array;
}
