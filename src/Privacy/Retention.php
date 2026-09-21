<?php

declare(strict_types=1);

namespace SmoothEntree\Privacy;

use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;

/**
 * Persoonsgegevens opruimen zonder de boekhouding te slopen.
 *
 * De spanning: de AVG zegt niet langer bewaren dan nodig, de fiscale
 * bewaarplicht zegt zeven jaar voor de administratie. Dat is op te lossen door
 * onderscheid te maken: bedragen, btw en statussen blijven, namen en
 * e-mailadressen verdwijnen.
 *
 * Het e-mailadres wordt gehasht in plaats van gewist, zodat een gast die later
 * inzage of verwijdering vraagt nog te vinden is via dezelfde hash.
 */
final class Retention
{
    public function register(): void
    {
        add_filter('wp_privacy_personal_data_exporters', [$this, 'registerExporter']);
        add_filter('wp_privacy_personal_data_erasers', [$this, 'registerEraser']);
    }

    /**
     * Anonimiseert bestellingen van evenementen die langer dan N maanden
     * geleden waren.
     */
    public function anonymizeOlderThan(int $months, int $batch = 200): int
    {
        global $wpdb;

        $orders = Db::table('orders');
        $events = Db::table('events');
        $tickets = Db::table('tickets');
        $cutoff = Clock::sql(Clock::now()->modify(sprintf('-%d months', $months)));

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT o.id, o.buyer_email
                   FROM {$orders} o
                   INNER JOIN {$events} e ON e.post_id = o.event_id
                  WHERE e.start_utc < %s
                    AND o.buyer_email NOT LIKE %s
                  LIMIT %d",
                $cutoff,
                '%@anon.invalid',
                $batch
            ),
            ARRAY_A
        );

        $count = 0;

        foreach (is_array($rows) ? $rows : [] as $row) {
            $orderId = (int) $row['id'];

            $wpdb->update(
                $orders,
                [
                    'buyer_name' => __('removed', 'smooth-entree'),
                    'buyer_email' => $this->hashEmail((string) $row['buyer_email']),
                    'buyer_phone' => null,
                    'buyer_company' => null,
                    'buyer_vat_number' => null,
                    'admin_note' => null,
                    'updated_at' => Clock::sql(),
                ],
                ['id' => $orderId]
            );

            $wpdb->update(
                $tickets,
                ['attendee_name' => null, 'answers_json' => null, 'updated_at' => Clock::sql()],
                ['order_id' => $orderId]
            );

            $count++;
        }

        // Ruwe webhookpayloads bevatten soms adresgegevens van de gast en zijn
        // na verwerking nergens meer voor nodig.
        $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i
                    SET payload = NULL
                  WHERE received_at < %s AND payload IS NOT NULL',
                Db::table('gateway_events'),
                Clock::sql(Clock::now()->modify('-3 months'))
            )
        );

        return $count;
    }

    /** @param array<string, mixed> $exporters */
    public function registerExporter(array $exporters): array
    {
        $exporters['smoothentree'] = [
            'exporter_friendly_name' => __('Ticket sales', 'smooth-entree'),
            'callback' => [$this, 'exportForEmail'],
        ];

        return $exporters;
    }

    /** @param array<string, mixed> $erasers */
    public function registerEraser(array $erasers): array
    {
        $erasers['smoothentree'] = [
            'eraser_friendly_name' => __('Ticket sales', 'smooth-entree'),
            'callback' => [$this, 'eraseForEmail'],
        ];

        return $erasers;
    }

    /** @return array{data: array<int, array<string, mixed>>, done: bool} */
    public function exportForEmail(string $email, int $page = 1): array
    {
        global $wpdb;

        $perPage = 50;
        $offset = ($page - 1) * $perPage;

        /** @var array<int, array<string, mixed>>|null $orders */
        $orders = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE buyer_email = %s ORDER BY id ASC LIMIT %d OFFSET %d',
                Db::table('orders'),
                $email,
                $perPage,
                $offset
            ),
            ARRAY_A
        );

        $orders = is_array($orders) ? $orders : [];
        $data = [];

        foreach ($orders as $order) {
            $data[] = [
                'group_id' => 'smoothentree_orders',
                'group_label' => __('Ticket sales orders', 'smooth-entree'),
                'item_id' => 'order-' . $order['id'],
                'data' => [
                    ['name' => __('Order number', 'smooth-entree'), 'value' => (string) $order['number']],
                    ['name' => __('Event', 'smooth-entree'), 'value' => (string) get_the_title((int) $order['event_id'])],
                    ['name' => __('Name', 'smooth-entree'), 'value' => (string) $order['buyer_name']],
                    ['name' => __('Email', 'smooth-entree'), 'value' => (string) $order['buyer_email']],
                    ['name' => __('Phone', 'smooth-entree'), 'value' => (string) ($order['buyer_phone'] ?? '')],
                    ['name' => __('Amount', 'smooth-entree'), 'value' => number_format((int) $order['total_cents'] / 100, 2, ',', '.')],
                    ['name' => __('Status', 'smooth-entree'), 'value' => (string) $order['status']],
                    ['name' => __('Date', 'smooth-entree'), 'value' => (string) $order['created_at']],
                ],
            ];
        }

        return ['data' => $data, 'done' => count($orders) < $perPage];
    }

    /** @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool} */
    public function eraseForEmail(string $email, int $page = 1): array
    {
        global $wpdb;

        $orders = Db::table('orders');

        /** @var array<int, int>|null $ids */
        $ids = $wpdb->get_col(
            $wpdb->prepare("SELECT id FROM {$orders} WHERE buyer_email = %s LIMIT 100", $email)
        );

        $ids = is_array($ids) ? array_map('intval', $ids) : [];

        if (! $ids) {
            return ['items_removed' => false, 'items_retained' => false, 'messages' => [], 'done' => true];
        }

        foreach ($ids as $orderId) {
            $wpdb->update(
                $orders,
                [
                    'buyer_name' => __('removed', 'smooth-entree'),
                    'buyer_email' => $this->hashEmail($email),
                    'buyer_phone' => null,
                    'updated_at' => Clock::sql(),
                ],
                ['id' => $orderId]
            );

            $wpdb->update(
                Db::table('tickets'),
                ['attendee_name' => null, 'answers_json' => null, 'updated_at' => Clock::sql()],
                ['order_id' => $orderId]
            );
        }

        return [
            'items_removed' => true,
            'items_retained' => true,
            'messages' => [
                __('Name, email address and phone number have been removed. Amounts and VAT are kept because of the legal tax retention obligation.', 'smooth-entree'),
            ],
            'done' => count($ids) < 100,
        ];
    }

    private function hashEmail(string $email): string
    {
        return substr(hash('sha256', strtolower($email)), 0, 32) . '@anon.invalid';
    }
}
