<?php

declare(strict_types=1);

namespace SmoothEntree\Admin;

use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Orders\OrderStatus;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;
use SmoothEntree\Support\Money;
use SmoothEntree\Tickets\Codes;

/**
 * CSV eruit halen.
 *
 * Drie soorten, want er zijn drie mensen die iets willen:
 *
 *   btw       de boekhouder, die per tarief de omzet van een periode wil
 *   orders    jijzelf, om te zien wat er verkocht is
 *   gasten    de bardienst, als de deurscanner het niet doet en er een
 *             papieren lijst moet komen
 *
 * Puntkomma als scheidingsteken en een BOM vooraan, want anders opent Excel op
 * een Nederlandse Windows het bestand als een kolom met alles erin. Dat is geen
 * schoonheidsprijs maar het scheelt de helft van de supportvragen.
 */
final class Export
{
    public const TYPES = ['vat', 'orders', 'attendees'];

    public function register(): void
    {
        add_action('admin_post_smoothentree_export', [$this, 'download']);
    }

    public function download(): void
    {
        if (! current_user_can(Menu::CAPABILITY)) {
            wp_die(esc_html__('You do not have access to this.', 'smooth-entree'));
        }

        check_admin_referer('smoothentree_export');

        $type = isset($_GET['type']) ? sanitize_key((string) wp_unslash($_GET['type'])) : 'orders';
        $type = in_array($type, self::TYPES, true) ? $type : 'orders';

        $from = $this->date('from', '-12 months');
        $to = $this->date('to', 'now');
        $eventId = isset($_GET['event_id']) ? (int) $_GET['event_id'] : 0;

        [$name, $rows] = match ($type) {
            'vat' => [__('vat', 'smooth-entree'), $this->vatRows($from, $to)],
            'attendees' => [__('guests', 'smooth-entree'), $this->attendeeRows($eventId)],
            default => [__('orders', 'smooth-entree'), $this->orderRows($from, $to, $eventId)],
        };

        $this->send(
            sprintf(
                '%s-%s-%s.csv',
                sanitize_title((string) get_bloginfo('name')),
                sanitize_title($name),
                gmdate('Y-m-d')
            ),
            $this->filterRows($rows, $type, $eventId)
        );
    }

    /**
     * Extra kolommen zonder de kern te wijzigen. De filter krijgt de hele tabel
     * inclusief de kopregel: wie er een kolom bij zet, zet hem ook in de kop,
     * anders staat de boekhouder naar een naamloze kolom te kijken.
     *
     * @param array<int, array<int, string>> $rows
     * @return array<int, array<int, string>>
     */
    private function filterRows(array $rows, string $type, int $eventId): array
    {
        $filtered = apply_filters('smoothentree_export_rows', $rows, $type, $eventId);

        if (! is_array($filtered)) {
            return $rows;
        }

        $clean = [];

        foreach ($filtered as $row) {
            if (! is_array($row)) {
                continue;
            }

            // fputcsv struikelt over een array of een object in een cel.
            $clean[] = array_map(
                static fn ($cell): string => is_scalar($cell) ? (string) $cell : '',
                array_values($row)
            );
        }

        return [] !== $clean ? $clean : $rows;
    }

    /**
     * Omzet per btw-tarief over een periode. Dit is wat er in de aangifte
     * terechtkomt, dus het telt op uit de orderregels en niet uit de
     * ordertotalen: het tarief staat per regel.
     *
     * @return array<int, array<int, string>>
     */
    private function vatRows(string $from, string $to): array
    {
        global $wpdb;

        $orders = Db::table('orders');
        $lines = Db::table('order_lines');

        /** @var array<int, array<string, mixed>>|null $result */
        $result = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT l.vat_rate,
                        SUM(l.total_cents) AS bruto,
                        SUM(l.vat_cents) AS btw,
                        COUNT(DISTINCT o.id) AS bestellingen,
                        SUM(l.qty) AS aantal
                   FROM %i l
                   INNER JOIN %i o ON o.id = l.order_id
                  WHERE o.status IN ('paid','partially_refunded','refunded')
                    AND o.paid_at >= %s AND o.paid_at < %s
                    AND l.type <> 'platform_fee'
                  GROUP BY l.vat_rate
                  ORDER BY l.vat_rate ASC",
                $lines,
                $orders,
                $from,
                $to
            ),
            ARRAY_A
        );

        // De servicekosten van Smooth Entree zijn geen omzet van de zaak: de
        // gast betaalt ze aan Smooth Entree en ze worden bij de betaling
        // afgesplitst. Ze staan apart, zodat de boekhouder ziet waarom het
        // ordertotaal hoger is dan de omzet.
        $platformFee = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COALESCE(SUM(l.total_cents), 0)
                   FROM %i l
                   INNER JOIN %i o ON o.id = l.order_id
                  WHERE o.status IN ('paid','partially_refunded','refunded')
                    AND o.paid_at >= %s AND o.paid_at < %s
                    AND l.type = 'platform_fee'",
                $lines,
                $orders,
                $from,
                $to
            )
        );

        $rows = [
            [
                __('VAT rate', 'smooth-entree'),
                __('Number of tickets', 'smooth-entree'),
                __('Orders', 'smooth-entree'),
                __('Revenue incl. VAT', 'smooth-entree'),
                __('VAT', 'smooth-entree'),
                __('Revenue excl. VAT', 'smooth-entree'),
            ],
        ];

        $totalGross = 0;
        $totalVat = 0;

        foreach (is_array($result) ? $result : [] as $row) {
            $gross = (int) $row['bruto'];
            $vat = (int) $row['btw'];
            $totalGross += $gross;
            $totalVat += $vat;

            $rows[] = [
                number_format((float) $row['vat_rate'], 2, Money::decimalPoint(), '') . '%',
                (string) (int) $row['aantal'],
                (string) (int) $row['bestellingen'],
                $this->amount($gross),
                $this->amount($vat),
                $this->amount($gross - $vat),
            ];
        }

        // Terugbetalingen apart, want die staan niet in de regels maar op de
        // order, en de boekhouder wil het verschil zien.
        $refunded = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COALESCE(SUM(refunded_cents), 0) FROM {$orders}
                  WHERE paid_at >= %s AND paid_at < %s",
                $from,
                $to
            )
        );

        $rows[] = [];
        $rows[] = [__('Total', 'smooth-entree'), '', '', $this->amount($totalGross), $this->amount($totalVat), $this->amount($totalGross - $totalVat)];
        $rows[] = [__('Refunded', 'smooth-entree'), '', '', '-' . $this->amount($refunded), '', ''];
        $rows[] = [__('Net received', 'smooth-entree'), '', '', $this->amount($totalGross - $refunded), '', ''];

        if ($platformFee > 0) {
            $rows[] = [];
            $rows[] = [__('Smooth Entree service fee, paid by the guest and split off at payment; not revenue of the venue', 'smooth-entree'), '', '', $this->amount($platformFee), '', ''];
        }
        $rows[] = [];
        $rows[] = [
            sprintf(
                /* translators: 1: start date, 2: end date */
                __('Period %1$s to %2$s inclusive, based on the payment date.', 'smooth-entree'),
                self::dayLabel($from),
                self::dayLabel($to, '-1 day')
            ),
        ];

        return $rows;
    }

    /** @return array<int, array<int, string>> */
    private function orderRows(string $from, string $to, int $eventId): array
    {
        global $wpdb;

        $table = Db::table('orders');
        /*
         * Halfopen: vanaf het begin tot voor het einde.
         *
         * De einddatum is de nacht na de gekozen dag. Met BETWEEN telde een
         * bestelling die precies op dat moment betaald werd in twee maanden
         * mee, en dat is precies het soort verschil van zes euro waar een
         * boekhouder een uur naar zoekt.
         */
        $where = 'paid_at >= %s AND paid_at < %s';
        $params = [$from, $to];

        if ($eventId > 0) {
            $where .= ' AND event_id = %d';
            $params[] = $eventId;
        }

        /** @var array<int, array<string, mixed>>|null $result */
        $result = $wpdb->get_results(
            $wpdb->prepare("SELECT * FROM {$table} WHERE {$where} ORDER BY paid_at ASC", ...$params),
            ARRAY_A
        );

        $rows = [
            [
                __('Order number', 'smooth-entree'),
                __('Date', 'smooth-entree'),
                __('Event', 'smooth-entree'),
                __('Name', 'smooth-entree'),
                __('Email', 'smooth-entree'),
                __('Quantity', 'smooth-entree'),
                __('Total', 'smooth-entree'),
                __('VAT', 'smooth-entree'),
                __('Refunded', 'smooth-entree'),
                __('Status', 'smooth-entree'),
                __('Payment method', 'smooth-entree'),
            ],
        ];

        foreach (is_array($result) ? $result : [] as $order) {
            $paid = Clock::utcToLocal((string) $order['paid_at']);

            $count = (int) $wpdb->get_var(
                $wpdb->prepare(
                    'SELECT COUNT(*) FROM %i WHERE order_id = %d',
                    Db::table('tickets'),
                    (int) $order['id']
                )
            );

            $rows[] = [
                (string) $order['number'],
                null !== $paid ? $paid->format('Y-m-d H:i') : '',
                (string) get_the_title((int) $order['event_id']),
                (string) $order['buyer_name'],
                (string) $order['buyer_email'],
                (string) $count,
                $this->amount((int) $order['total_cents']),
                $this->amount((int) $order['vat_cents']),
                $this->amount((int) $order['refunded_cents']),
                OrderStatus::label((string) $order['status']),
                (string) ($order['gateway'] ?? ''),
            ];
        }

        return $rows;
    }

    /**
     * De gastenlijst van een avond. Bedoeld om af te drukken als de deurscan
     * het niet doet; daarom gesorteerd op achternaam-achtig, dat wil zeggen op
     * de naam zoals hij ingevuld is.
     *
     * @return array<int, array<int, string>>
     */
    private function attendeeRows(int $eventId): array
    {
        global $wpdb;

        $tickets = Db::table('tickets');
        $orders = Db::table('orders');

        /** @var array<int, array<string, mixed>>|null $result */
        $result = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT t.*, o.buyer_name, o.buyer_email, o.number
                   FROM %i t
                   INNER JOIN %i o ON o.id = t.order_id
                  WHERE t.event_id = %d AND t.status IN ('valid','used')
                  ORDER BY COALESCE(NULLIF(t.attendee_name, ''), o.buyer_name) ASC",
                $tickets,
                $orders,
                $eventId
            ),
            ARRAY_A
        );

        $rows = [
            [
                __('Name', 'smooth-entree'),
                __('Code', 'smooth-entree'),
                __('Order', 'smooth-entree'),
                __('Email', 'smooth-entree'),
                __('Checked in', 'smooth-entree'),
                // Achteraan, zodat een bestaande koppeling met een
                // spreadsheet blijft kloppen.
                __('Seat', 'smooth-entree'),
            ],
        ];

        foreach (is_array($result) ? $result : [] as $ticket) {
            $checkedIn = Clock::utcToLocal((string) $ticket['checked_in_at']);

            $rows[] = [
                (string) ($ticket['attendee_name'] ?: $ticket['buyer_name']),
                Codes::forDisplay((string) $ticket['code']),
                (string) $ticket['number'],
                (string) $ticket['buyer_email'],
                null !== $checkedIn ? $checkedIn->format('H:i') : '',
                \SmoothEntree\Tickets\Seats::label($ticket),
            ];
        }

        return $rows;
    }

    /** @param array<int, array<int, string>> $rows */
    private function send(string $filename, array $rows): void
    {
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');

        $out = fopen('php://output', 'w');

        if (false === $out) {
            wp_die(esc_html__('Could not create the file.', 'smooth-entree'));
        }

        // Byte order mark: zonder dit maakt Excel van "café" iets anders.
        // php://output is de uitvoer naar de browser en geen bestand op de
        // schijf; WP_Filesystem kan daar niets mee.
        // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        fwrite($out, "\xEF\xBB\xBF");

        foreach ($rows as $row) {
            // Waar de komma het decimaalteken is, verwacht Excel een
            // puntkomma tussen de velden; elders een komma.
            fputcsv($out, $row, ',' === Money::decimalPoint() ? ';' : ',');
        }

        fclose($out);
        // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        exit;
    }

    /**
     * Bedragen met het decimaalteken van de site. Een spreadsheet leest een
     * CSV met de instellingen van de computer, en die volgen bij een
     * boekhouder vrijwel altijd dezelfde taal als de site.
     */
    private function amount(int $cents): string
    {
        return number_format($cents / 100, 2, Money::decimalPoint(), '');
    }

    /**
     * De dag waar een grens bij hoort, in plaatselijke tijd.
     *
     * De grenzen staan als UTC in de query, en de einddatum is de nacht na de
     * gekozen dag. Knip je daar gewoon de eerste tien tekens af, dan klopt het
     * toevallig in Nederland (waar middernacht plaatselijk nog de vorige dag
     * in UTC is) en niet in Ierland of Engeland. Dus terugrekenen naar
     * plaatselijke tijd en dan pas de dag pakken.
     */
    private static function dayLabel(string $sqlUtc, string $shift = ''): string
    {
        $moment = Clock::utcToLocal($sqlUtc);

        if (null === $moment) {
            return substr($sqlUtc, 0, 10);
        }

        if ('' !== $shift) {
            $moment = $moment->modify($shift);
        }

        return $moment->format('Y-m-d');
    }

    private function date(string $key, string $fallback): string
    {
        $raw = isset($_GET[$key]) ? sanitize_text_field((string) wp_unslash($_GET[$key])) : '';

        $moment = '' !== $raw ? Clock::localToUtc($raw . ' 00:00') : null;

        if (null === $moment) {
            $moment = Clock::now()->modify($fallback);
        }

        /*
         * De einddatum telt tot en met die dag, dus er gaat een dag bij. Die
         * dag telt in plaatselijke tijd en niet in UTC: eind oktober duurt een
         * dag vijfentwintig uur en eind maart drieentwintig. Telde je er
         * vierentwintig uur bij, dan viel op de dag van de klokwissel het
         * laatste uur van de avond buiten de export, en dat is voor een cafe
         * net het drukste uur.
         */
        if ('to' === $key) {
            $moment = $moment
                ->setTimezone(Clock::siteTimezone())
                ->modify('+1 day');
        }

        return Clock::sql($moment);
    }

    /** De downloadknoppen, voor op het bestellingenscherm. */
    public static function links(int $eventId = 0): string
    {
        $base = [
            'action' => 'smoothentree_export',
            '_wpnonce' => wp_create_nonce('smoothentree_export'),
        ];

        if ($eventId > 0) {
            $base['event_id'] = $eventId;
        }

        $labels = [
            'vat' => __('VAT per rate', 'smooth-entree'),
            'orders' => __('Orders', 'smooth-entree'),
            'attendees' => __('Guest list (CSV)', 'smooth-entree'),
        ];

        $links = [];

        if ($eventId > 0) {
            $links[] = sprintf(
                '<a class="button" href="%s">%s</a>',
                esc_url(GuestListScreen::url($eventId)),
                esc_html__('Print guest list', 'smooth-entree')
            );
        }

        foreach ($labels as $type => $label) {
            if ('attendees' === $type && 0 === $eventId) {
                continue;
            }

            $links[] = sprintf(
                '<a class="button" href="%s">%s</a>',
                esc_url(add_query_arg(array_merge($base, ['type' => $type]), admin_url('admin-post.php'))),
                esc_html($label)
            );
        }

        return implode(' ', $links);
    }
}
