<?php

declare(strict_types=1);

namespace SmoothEntree\Payments;

use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Orders\OrderService;
use SmoothEntree\Orders\OrderStatus;
use SmoothEntree\Payments\Contracts\PaymentRequest;
use SmoothEntree\Payments\Contracts\PaymentState;
use SmoothEntree\Support\Settings;
use SmoothEntree\Support\Uuid;

/**
 * De brug tussen een order en een provider.
 *
 * Twee taken:
 *
 *   start()  een betaling aanmaken en de gast een betaal-URL geven
 *   sync()   de status bij de provider ophalen en de order bijwerken
 *
 * sync() is het enige pad waarlangs een order betaald raakt. Zowel de webhook
 * als de bedankt-pagina als de opruimtaak roepen hem aan. Daardoor is er maar
 * een plek waar dit fout kan gaan, en die plek is idempotent.
 */
final class PaymentSync
{
    public function __construct(
        private readonly PaymentRepository $payments = new PaymentRepository(),
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly OrderService $orderService = new OrderService(),
    ) {
    }

    /**
     * Start (of hervat) een betaling voor deze order.
     *
     * $allowInternal alleen aanzetten vanuit het beheerscherm, WP-CLI of de
     * deurscanner: daarmee kan "aan de deur betaald" gekozen worden, en dat
     * mag een bezoeker vanzelfsprekend niet zelf.
     *
     * @return array{ok:bool, checkout_url:string, payment_id:int, error:string, unavailable?:bool}
     */
    public function start(int $orderId, ?string $preferredGateway = null, bool $allowInternal = false): array
    {
        $order = $this->orders->find($orderId);

        if (null === $order) {
            return $this->startError(__('Order not found.', 'smooth-entree'));
        }

        if (OrderStatus::PENDING !== $order['status']) {
            return $this->startError(__('This order can no longer be paid.', 'smooth-entree'));
        }

        // Loopt er al een betaling? Dan die hergebruiken. Twee betalingen voor
        // een order betekent dat er twee keer afgeschreven kan worden.
        $open = $this->payments->openForOrder($orderId);
        if (null !== $open && '' !== (string) $open['checkout_url']) {
            return [
                'ok' => true,
                'checkout_url' => (string) $open['checkout_url'],
                'payment_id' => (int) $open['id'],
                'error' => '',
            ];
        }

        $gateway = GatewayRegistry::forOrder((int) $order['total_cents'], $preferredGateway, $allowInternal);

        if (null === $gateway) {
            return $this->startError(__('No payment method has been set up.', 'smooth-entree'));
        }

        $attempt = $this->payments->nextAttempt($orderId);
        $idempotencyKey = $this->idempotencyKey((string) $order['uuid'], $attempt);

        // De rij eerst aanmaken. Gaat het daarna mis bij de provider, dan
        // hebben we in elk geval vastgelegd dat we het geprobeerd hebben en
        // met welke sleutel.
        $paymentId = $this->payments->insert(
            [
                'order_id' => $orderId,
                'gateway' => $gateway->id(),
                'status' => PaymentState::CREATED,
                'amount_cents' => (int) $order['total_cents'],
                'currency' => (string) $order['currency'],
                'platform_fee_cents' => $this->platformFeeFor($order),
                'attempt' => $attempt,
                'idempotency_key' => $idempotencyKey,
            ]
        );

        $result = $gateway->createPayment($this->buildRequest($order, $idempotencyKey));

        if (! $result->ok) {
            $this->payments->update($paymentId, ['status' => PaymentState::FAILED, 'raw_json' => $result->errorMessage]);

            return $this->startError($result->errorMessage, $result->unavailable);
        }

        $this->payments->update(
            $paymentId,
            [
                'gateway_payment_id' => $result->gatewayPaymentId,
                'checkout_url' => $result->checkoutUrl,
                'status' => $result->state,
                'method' => $result->method,
                'raw_json' => (string) wp_json_encode($result->raw),
            ]
        );

        $this->orders->update($orderId, ['gateway' => $gateway->id()]);

        // Gratis en deurverkoop zijn meteen rond; die hoeven niet langs een
        // betaalpagina.
        if (PaymentState::PAID === $result->state) {
            $this->orderService->markPaid($orderId, $gateway->id());
        }

        return [
            'ok' => true,
            'checkout_url' => $result->checkoutUrl,
            'payment_id' => $paymentId,
            'error' => '',
        ];
    }

    /**
     * Haalt de status op bij de provider en werkt de order bij.
     *
     * Dit is met opzet het enige pad. De body van een webhook wordt nooit
     * geloofd; er wordt altijd bij de bron nagevraagd. Een vervalste melding
     * kost ons daardoor hoogstens een API-verzoek.
     *
     * @return array{ok:bool, result:string, state:string, error:string}
     */
    public function sync(string $gatewayId, string $gatewayPaymentId): array
    {
        $gateway = GatewayRegistry::get($gatewayId);

        if (null === $gateway) {
            return ['ok' => false, 'result' => 'noop', 'state' => '', 'error' => 'Unknown gateway'];
        }

        $payment = $this->payments->findByGatewayId($gatewayId, $gatewayPaymentId);

        if (null === $payment) {
            // Een melding over een betaling die wij niet kennen. Kan een oude
            // installatie zijn of een testtransactie. Bevestigen en klaar,
            // anders blijft de provider het herhalen.
            return ['ok' => true, 'result' => 'noop', 'state' => '', 'error' => 'Unknown payment'];
        }

        $snapshot = $gateway->fetchPayment($gatewayPaymentId);

        if (! $snapshot->ok) {
            return ['ok' => false, 'result' => 'error', 'state' => '', 'error' => $snapshot->errorMessage];
        }

        $state = $snapshot->state;

        // Een deelrefund komt bij sommige providers alleen als bedrag terug,
        // niet als aparte status.
        if (PaymentState::PAID === $state && $snapshot->refundedCents > 0) {
            $state = $snapshot->isFullyRefunded()
                ? PaymentState::REFUNDED
                : PaymentState::PARTIALLY_REFUNDED;
        }

        $this->payments->update(
            (int) $payment['id'],
            [
                'status' => $state,
                'method' => $snapshot->method ?? $payment['method'],
                'raw_json' => (string) wp_json_encode($snapshot->raw),
            ]
        );

        $orderStatus = PaymentState::toOrderStatus($state);

        if (null === $orderStatus) {
            return ['ok' => true, 'result' => 'noop', 'state' => $state, 'error' => ''];
        }

        $extra = [];
        if ($snapshot->refundedCents > 0) {
            $extra['refunded_cents'] = $snapshot->refundedCents;
        }

        $result = $this->orderService->transition((int) $payment['order_id'], $orderStatus, $extra);

        return ['ok' => true, 'result' => $result, 'state' => $state, 'error' => ''];
    }

    /**
     * Alle openstaande betalingen langslopen. Draait elke vijf minuten en is
     * het vangnet voor webhooks die nooit aankomen, bijvoorbeeld omdat een
     * beveiligingsplugin ze blokkeert.
     */
    public function syncOpenPayments(int $limit = 25): int
    {
        $synced = 0;

        foreach ($this->payments->stillOpen($limit) as $payment) {
            $this->sync((string) $payment['gateway'], (string) $payment['gateway_payment_id']);
            $synced++;
        }

        return $synced;
    }

    /**
     * De sleutel is per poging uniek en per order stabiel: probeert de gast
     * het nog een keer binnen dezelfde poging, dan geeft de provider dezelfde
     * betaling terug in plaats van een tweede aan te maken.
     */
    private function idempotencyKey(string $orderUuid, int $attempt): string
    {
        if (1 === $attempt) {
            return $orderUuid;
        }

        // Zelfde vorm als een uuid, want de kolom is CHAR(36).
        return substr($orderUuid, 0, 24) . substr(sprintf('%012d', crc32($orderUuid . ':' . $attempt)), 0, 12);
    }

    /** @param array<string, mixed> $order */
    private function buildRequest(array $order, string $idempotencyKey): PaymentRequest
    {
        $eventTitle = get_the_title((int) $order['event_id']);

        return new PaymentRequest(
            orderId: (int) $order['id'],
            orderUuid: (string) $order['uuid'],
            orderNumber: (string) $order['number'],
            amountCents: (int) $order['total_cents'],
            currency: (string) $order['currency'],
            description: sprintf(
                /* translators: 1: venue name, 2: event name */
                __('%1$s - %2$s', 'smooth-entree'),
                (string) Settings::get('venue_name', get_bloginfo('name')),
                is_string($eventTitle) ? $eventTitle : ''
            ),
            returnUrl: $this->returnUrl($order),
            webhookUrl: WebhookEndpoint::url((string) ($order['gateway'] ?? 'paynl')),
            idempotencyKey: $idempotencyKey,
            locale: (string) $order['locale'],
            lines: [],
            buyerEmail: (string) $order['buyer_email'],
            buyerName: (string) $order['buyer_name'],
            platformFeeCents: $this->platformFeeFor($order),
            partnerCode: Settings::string('partner_code'),
        );
    }

    /** @param array<string, mixed> $order */
    private function returnUrl(array $order): string
    {
        return self::thankYouUrl($order);
    }

    /**
     * De bedankt-pagina van een bestelling: daar komt de gast terug na het
     * betalen, en daar kan hij een betaling opnieuw beginnen.
     *
     * @param array<string, mixed> $order
     */
    public static function thankYouUrl(array $order): string
    {
        $pageId = Settings::pageId('thankyou');
        $base = $pageId > 0 ? (string) get_permalink($pageId) : home_url('/');

        return add_query_arg(
            [
                'order' => (string) $order['uuid'],
                't' => (string) $order['access_token'],
            ],
            $base
        );
    }

    /**
     * De application fee: precies het bedrag dat de gast als servicekosten
     * op de bon heeft betaald, niet meer. Zit er geen zo'n regel op de order
     * (geen koppeling, of een oude order), dan valt dit terug op de oude
     * instelling per kaartje, die standaard nul is.
     *
     * @param array<string, mixed> $order
     */
    private function platformFeeFor(array $order): int
    {
        $sum = 0;

        foreach ($this->orders->lines((int) $order['id']) as $line) {
            if ('platform_fee' === (string) ($line['type'] ?? '')) {
                $sum += (int) $line['total_cents'];
            }
        }

        if ($sum > 0) {
            return $sum;
        }

        // Geen regel op de bon, maar wel doorbetalen: dat is de zaak die de
        // vergoeding voor eigen rekening neemt. Het bedrag komt dan van de
        // provider die deze order doet, per betaald kaartje naar zijn prijs,
        // net zoals het bij het afrekenen berekend zou zijn.
        if (! Settings::bool('platform_fee_to_guest')) {
            $gateway = GatewayRegistry::get((string) ($order['gateway'] ?? ''));

            if (null !== $gateway && $gateway->capabilities()->platformFee) {
                $fee = 0;

                foreach ($this->orders->lines((int) $order['id']) as $line) {
                    if ('ticket' === (string) ($line['type'] ?? '')) {
                        $fee += (int) $line['qty'] * PlatformFee::perTicket($gateway, (int) $line['unit_price_cents']);
                    }
                }

                return $fee;
            }
        }

        $perTicket = Settings::int('platform_fee_cents');

        if ($perTicket <= 0) {
            return 0;
        }

        return $perTicket * (int) array_sum($this->orders->quantities((int) $order['id']));
    }

    /**
     * @param bool $unavailable de betaaldienst was onbereikbaar, niet weigerachtig
     * @return array{ok:bool, checkout_url:string, payment_id:int, error:string, unavailable:bool}
     */
    private function startError(string $message, bool $unavailable = false): array
    {
        return ['ok' => false, 'checkout_url' => '', 'payment_id' => 0, 'error' => $message, 'unavailable' => $unavailable];
    }
}
