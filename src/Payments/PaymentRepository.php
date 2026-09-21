<?php

declare(strict_types=1);

namespace SmoothEntree\Payments;

use SmoothEntree\Payments\Contracts\PaymentState;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;

final class PaymentRepository
{
    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE id = %d', Db::table('payments'), $id),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function findByGatewayId(string $gateway, string $gatewayPaymentId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE gateway = %s AND gateway_payment_id = %s',
                Db::table('payments'),
                $gateway,
                $gatewayPaymentId
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * De laatste poging op deze order. Een gast die terugkomt en opnieuw op
     * betalen drukt hoort dezelfde betaling te hergebruiken, niet een tweede
     * te starten.
     *
     * @return array<string, mixed>|null
     */
    public function latestForOrder(int $orderId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE order_id = %d ORDER BY id DESC LIMIT 1',
                Db::table('payments'),
                $orderId
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    public function openForOrder(int $orderId): ?array
    {
        $latest = $this->latestForOrder($orderId);

        if (null === $latest) {
            return null;
        }

        return PaymentState::isOpen((string) $latest['status']) ? $latest : null;
    }

    /** @return array<int, array<string, mixed>> */
    public function forOrder(int $orderId): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE order_id = %d ORDER BY id ASC',
                Db::table('payments'),
                $orderId
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /** @param array<string, mixed> $data */
    public function insert(array $data): int
    {
        global $wpdb;

        $now = Clock::sql();
        $wpdb->insert(
            Db::table('payments'),
            array_merge(['created_at' => $now, 'updated_at' => $now], $data)
        );

        return (int) $wpdb->insert_id;
    }

    /** @param array<string, mixed> $data */
    public function update(int $id, array $data): void
    {
        global $wpdb;

        $data['updated_at'] = Clock::sql();
        $wpdb->update(Db::table('payments'), $data, ['id' => $id]);
    }

    public function nextAttempt(int $orderId): int
    {
        global $wpdb;

        return 1 + (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COALESCE(MAX(attempt), 0) FROM %i WHERE order_id = %d',
                Db::table('payments'),
                $orderId
            )
        );
    }

    /**
     * Betalingen die nog kunnen veranderen. De sync-taak loopt deze langs,
     * zodat een gemiste webhook geen order laat hangen.
     *
     * @return array<int, array<string, mixed>>
     */
    public function stillOpen(int $limit = 25): array
    {
        global $wpdb;

        $placeholders = implode(',', array_fill(0, 3, '%s'));

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i' . "
                  WHERE status IN ({$placeholders})
                    AND gateway_payment_id IS NOT NULL
                    AND gateway NOT IN ('free','manual')
                  ORDER BY updated_at ASC
                  LIMIT %d",
                Db::table('payments'),
                PaymentState::CREATED,
                PaymentState::OPEN,
                PaymentState::PENDING,
                $limit
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * Dedupe van webhookmeldingen. Geeft false als deze melding al eerder
     * binnenkwam.
     */
    public function claimEvent(string $gateway, string $eventKey, string $payload): bool
    {
        global $wpdb;

        $result = $wpdb->query(
            $wpdb->prepare(
                'INSERT IGNORE INTO %i
                    (gateway, event_key, received_at, payload)
                 VALUES (%s, %s, %s, %s)',
                Db::table('gateway_events'),
                $gateway,
                $eventKey,
                Clock::sql(),
                $payload
            )
        );

        return (int) $result > 0;
    }

    public function finishEvent(string $gateway, string $eventKey, string $result, string $error = ''): void
    {
        global $wpdb;

        // Bij een fout de rij weghalen, zodat een herhaling van de provider
        // opnieuw verwerkt mag worden. Anders zou een tijdelijke storing de
        // melding voorgoed blokkeren.
        if ('error' === $result) {
            $wpdb->delete(Db::table('gateway_events'), ['gateway' => $gateway, 'event_key' => $eventKey]);

            $wpdb->insert(
                Db::table('gateway_events'),
                [
                    'gateway' => $gateway,
                    'event_key' => $eventKey . ':err:' . substr(md5((string) microtime(true)), 0, 8),
                    'received_at' => Clock::sql(),
                    'processed_at' => Clock::sql(),
                    'result' => 'error',
                    'error' => $error,
                ]
            );

            return;
        }

        $wpdb->update(
            Db::table('gateway_events'),
            ['processed_at' => Clock::sql(), 'result' => $result, 'error' => '' !== $error ? $error : null],
            ['gateway' => $gateway, 'event_key' => $eventKey]
        );
    }

    /**
     * Betalingen die binnenkwamen op een bestelling die al dicht was.
     *
     * Dit is geld dat de zaak heeft ontvangen zonder dat er een kaartje
     * tegenover staat. Het gebeurt als een beheerder een bestelling annuleert
     * terwijl de gast op de betaalpagina staat, of als een iDEAL-betaling heel
     * laat alsnog doorkomt op iets wat met de hand is afgesloten.
     *
     * Bewust een query en geen vlag: een vlag kun je vergeten te zetten, deze
     * lijst klopt altijd.
     *
     * @return array<int, array<string, mixed>>
     */
    public function paidOnClosedOrders(int $limit = 20): array
    {
        global $wpdb;

        $payments = Db::table('payments');
        $orders = Db::table('orders');

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                /*
                 * Alleen echt geld. Een gratis reservering krijgt intern ook
                 * een betaalrij, van nul euro, en die staat op betaald zodra
                 * de plek vastligt. Gaat zo'n reservering later niet door, dan
                 * telde hij hier mee en riep het dashboard in het rood dat er
                 * geld was binnengekomen zonder kaartje. Nul euro is geen geld,
                 * en een melding die vaak vals is leest niemand meer.
                 */
                "SELECT p.*, o.number, o.status AS order_status, o.buyer_name, o.buyer_email
                   FROM %i p
                   INNER JOIN %i o ON o.id = p.order_id
                  WHERE p.status = %s
                    AND p.amount_cents > 0
                    AND o.status IN ('cancelled', 'expired')
                  ORDER BY p.updated_at DESC
                  LIMIT %d",
                $payments,
                $orders,
                PaymentState::PAID,
                $limit
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /** @return array<int, array<string, mixed>> */
    public function recentEvents(int $limit = 50): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i ORDER BY id DESC LIMIT %d',
                Db::table('gateway_events'),
                $limit
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }
}
