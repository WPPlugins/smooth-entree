<?php

declare(strict_types=1);

namespace SmoothEntree\Tickets;

use SmoothEntree\Events\EventTable;
use SmoothEntree\Mail\Branding;
use SmoothEntree\Mail\Renderer;
use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Orders\TicketRepository;
use SmoothEntree\Pdf\PdfWriter;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Settings;

/**
 * De kaartjes van een bestelling als pdf: een A4 per kaartje, om te printen
 * of te bewaren.
 *
 * Voor wie zijn kaartje liever op papier meeneemt, en voor een vereniging
 * waar niet elk lid de mail op zijn telefoon opent. Aan de deur werkt het net
 * als de mail: de scanner leest dezelfde QR.
 *
 * Het kaartje staat bovenaan de pagina in een kader, zodat het na printen
 * ook uitgeknipt in een portemonnee past.
 */
final class TicketPdf
{
    private const MARGIN = 48.0;
    private const GREY = [0.42, 0.42, 0.42];
    private const INK = [0.11, 0.11, 0.11];
    private const LINE = [0.82, 0.82, 0.80];

    public function __construct(
        private readonly OrderRepository $orders = new OrderRepository(),
        private readonly TicketRepository $tickets = new TicketRepository(),
        private readonly Renderer $renderer = new Renderer(),
    ) {
    }

    /** De pdf van een bestelling, of null als er geen geldig kaartje in zit. */
    public function forOrder(int $orderId): ?string
    {
        $order = $this->orders->find($orderId);

        if (null === $order) {
            return null;
        }

        $rows = array_values(
            array_filter(
                $this->tickets->forOrder($orderId),
                static fn (array $t): bool => in_array((string) $t['status'], ['valid', 'used'], true)
            )
        );

        if (! $rows) {
            return null;
        }

        $eventId = (int) $order['event_id'];
        $event = EventTable::find($eventId) ?? [];
        $types = (new TicketTypeRepository())->findMany(array_map(static fn (array $t): int => (int) $t['ticket_type_id'], $rows));

        $tickets = array_map(
            static fn (array $t): array => [
                'code' => (string) $t['code'],
                'attendee' => (string) ($t['attendee_name'] ?? ''),
                'type' => (string) ($types[(int) $t['ticket_type_id']]['name'] ?? ''),
                'seat' => Seats::label($t),
            ],
            $rows
        );

        return $this->renderer->inLocale(
            (string) $order['locale'],
            fn (): string => $this->render(
                [
                    'event_title' => (string) get_the_title($eventId),
                    'start' => Clock::utcToLocal((string) ($event['start_utc'] ?? '')),
                    'doors' => Clock::utcToLocal((string) ($event['doors_utc'] ?? '')),
                    'note' => (string) get_post_meta($eventId, '_smoothentree_mail_note', true),
                    'order_number' => (string) $order['number'],
                    'buyer' => (string) $order['buyer_name'],
                    'tickets' => $tickets,
                ]
            )
        );
    }

    /**
     * Een voorbeeld met verzonnen gegevens, voor het instellingenscherm.
     * De QR-codes zijn echt, maar horen bij geen enkel bestaand kaartje.
     */
    public function sample(): string
    {
        return $this->render(
            [
                'event_title' => __('Sample event', 'smooth-entree'),
                'start' => new \DateTimeImmutable('+2 weeks 20:30', wp_timezone()),
                'doors' => new \DateTimeImmutable('+2 weeks 20:00', wp_timezone()),
                'note' => '',
                'order_number' => '2026-000123',
                'buyer' => __('Sample Guest', 'smooth-entree'),
                'tickets' => [
                    ['code' => 'SAMPLE0001', 'attendee' => '', 'type' => __('Admission', 'smooth-entree')],
                    ['code' => 'SAMPLE0002', 'attendee' => '', 'type' => __('Admission', 'smooth-entree')],
                ],
            ]
        );
    }

    /**
     * De pdf als tijdelijk bestand, om als bijlage mee te sturen. Het bestand
     * heeft een willekeurige naam: de tijdelijke map kan gedeeld zijn met
     * andere sites op dezelfde server, en een voorspelbare naam zou daar een
     * kaartje van iemand anders kunnen overschrijven. De naam die de gast ziet
     * gaat apart mee, als sleutel in de lijst bijlagen. De mailer ruimt het
     * bestand na versturen op.
     *
     * @return array<string, string>|null bestandsnaam => pad
     */
    public function attachment(int $orderId): ?array
    {
        $pdf = $this->forOrder($orderId);

        return null !== $pdf ? self::writeTemp($pdf, (string) ($this->orders->find($orderId)['number'] ?? $orderId)) : null;
    }

    /** @return array<string, string>|null bestandsnaam => pad */
    public static function writeTemp(string $pdf, string $orderNumber): ?array
    {
        if (! function_exists('wp_tempnam')) {
            require_once ABSPATH . 'wp-admin/includes/file.php';
        }

        $path = wp_tempnam('smoothentree-tickets.pdf');

        if ('' === $path || false === file_put_contents($path, $pdf)) {
            return null;
        }

        return [self::filename($orderNumber) => $path];
    }

    /**
     * De pdf naar de browser sturen en stoppen. Zelfde aanpak als het
     * agendabestand in IcsRoute: via php://output, niet met echo, want het is
     * geen HTML die ontsnapt moet worden maar een bestand.
     */
    public static function send(string $pdf, string $filename): never
    {
        status_header(200);
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="' . sanitize_file_name($filename) . '"');
        header('Content-Length: ' . strlen($pdf));
        header('X-Robots-Tag: noindex, nofollow');
        nocache_headers();

        $out = fopen('php://output', 'w');

        if (false !== $out) {
            // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output is de uitvoer naar de browser en geen bestand op de schijf.
            fwrite($out, $pdf);
            fclose($out);
            // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        }

        exit;
    }

    public static function filename(string $orderNumber): string
    {
        return sanitize_file_name(
            sprintf(
                /* translators: %s: order number. Becomes a file name, so keep it short. */
                __('tickets-%s', 'smooth-entree'),
                $orderNumber
            ) . '.pdf'
        );
    }

    /**
     * @param array{event_title:string, start:?\DateTimeImmutable, doors:?\DateTimeImmutable, note:string, order_number:string, buyer:string, tickets:array<int, array{code:string, attendee:string, type:string}>} $d
     */
    private function render(array $d): string
    {
        $pdf = new PdfWriter();
        $accent = Branding::accentRgb();
        $logo = Branding::pdfLogo();
        $venue = (string) Settings::get('venue_name', get_bloginfo('name'));
        $count = count($d['tickets']);

        $left = self::MARGIN;
        $width = PdfWriter::A4_WIDTH - 2 * self::MARGIN;
        $inner = $width - 2 * 28;

        foreach (array_values($d['tickets']) as $index => $ticket) {
            $page = $pdf->addPage();

            // Een smalle streep in de eigen kleur bovenaan de pagina.
            $pdf->rect($page, 0, 0, PdfWriter::A4_WIDTH, 8, $accent);

            $top = self::MARGIN;
            $y = $top + 28;

            // Kop: logo of naam van de zaak links, het volgnummer rechts.
            $logoDrawn = false;
            if (null !== $logo) {
                $scale = min(170 / $logo['width'], 56 / $logo['height']);
                $logoDrawn = $pdf->jpeg($page, $logo['data'], $left + 28, $y, $logo['width'] * $scale, $logo['height'] * $scale);
                $headerBottom = $y + $logo['height'] * $scale;
            }
            if (! $logoDrawn) {
                $pdf->text($page, $left + 28, $y + 12, $venue, 13, 'bold', self::GREY);
                $headerBottom = $y + 16;
            }

            $pdf->text(
                $page,
                $left + $width - 28,
                $y + 12,
                sprintf(
                    /* translators: 1: number of this ticket, 2: total number */
                    __('Ticket %1$d of %2$d', 'smooth-entree'),
                    $index + 1,
                    $count
                ),
                10,
                'regular',
                self::GREY,
                'right'
            );

            $y = $headerBottom + 34;

            // De avond.
            $y = $pdf->paragraph($page, $left + 28, $y, $inner, $d['event_title'], 24, 'bold', self::INK, 'left', 1.2);

            if ($d['start'] instanceof \DateTimeImmutable) {
                $y += 2;
                $pdf->text(
                    $page,
                    $left + 28,
                    $y,
                    wp_date('l j F Y', $d['start']->getTimestamp()) . ', ' . wp_date('H:i', $d['start']->getTimestamp()),
                    14,
                    'regular',
                    self::INK
                );
                $y += 20;
            }

            if ($d['doors'] instanceof \DateTimeImmutable) {
                $pdf->text(
                    $page,
                    $left + 28,
                    $y,
                    /* translators: %s: time the doors open */
                    sprintf(__('Doors open at %s.', 'smooth-entree'), wp_date('H:i', $d['doors']->getTimestamp())),
                    11,
                    'regular',
                    self::GREY
                );
                $y += 18;
            }

            // De stoel, groot: daar zoekt de zaalwacht naar.
            if ('' !== ($ticket['seat'] ?? '')) {
                $y += 8;
                $pdf->text($page, $left + 28, $y, (string) $ticket['seat'], 16, 'bold', self::INK);
                $y += 12;
            }

            // Soort kaartje en naam, als die er zijn.
            $who = trim($ticket['type'] . ('' !== $ticket['attendee'] ? ', ' . $ticket['attendee'] : ''));
            if ('' !== $who) {
                $y += 6;
                $pdf->text($page, $left + 28, $y, $who, 13, 'bold', self::INK);
                $y += 10;
            }

            // De QR, groot en in het midden.
            $qrSize = 210.0;
            $y += 24;
            $matrix = QrCode::matrix($ticket['code']);
            if (null !== $matrix) {
                $pdf->qr($page, $matrix, $left + ($width - $qrSize) / 2, $y, $qrSize);
            }
            $y += $qrSize + 34;

            $pdf->text($page, $left + $width / 2, $y, Codes::forDisplay($ticket['code']), 20, 'mono', self::INK, 'center', 2);
            $y += 20;
            $pdf->text($page, $left + $width / 2, $y, __('QR code not working? Give this code at the door.', 'smooth-entree'), 10, 'regular', self::GREY, 'center');
            $y += 26;

            // Het kader om het kaartje, gestippeld: hier kan de schaar langs.
            $pdf->roundedBorder($page, $left, $top, $width, $y - $top, 10, self::LINE, 1.2, true);

            // Onder het kaartje.
            $y += 30;
            $y = $pdf->paragraph($page, $left, $y, $width, __('Show this ticket at the door, printed or on your phone.', 'smooth-entree'), 11, 'regular', self::INK);

            if ('' !== trim($d['note'])) {
                $y = $pdf->paragraph($page, $left, $y + 4, $width, $d['note'], 11, 'regular', self::INK);
            }

            $y = $pdf->paragraph(
                $page,
                $left,
                $y + 4,
                $width,
                sprintf(
                    /* translators: 1: order number, 2: name of the buyer */
                    __('Order %1$s, %2$s', 'smooth-entree'),
                    $d['order_number'],
                    $d['buyer']
                ),
                10,
                'regular',
                self::GREY
            );

            if ('' !== Branding::footer()) {
                $pdf->paragraph($page, $left, $y + 10, $width, Branding::footer(), 10, 'regular', self::GREY);
            }
        }

        return $pdf->output();
    }
}
