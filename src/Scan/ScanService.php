<?php

declare(strict_types=1);

namespace SmoothEntree\Scan;

use SmoothEntree\Orders\TicketRepository;
use SmoothEntree\Orders\TicketStatus;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;
use SmoothEntree\Support\Hmac;
use SmoothEntree\Tickets\Codes;

/**
 * Scans verwerken die van de deurapparaten binnenkomen.
 *
 * Het lastige geval is twee telefoons die allebei offline staan en dezelfde
 * gast scannen. Dat kun je niet voorkomen: zonder verbinding weet de ene
 * telefoon niet wat de andere net deed. Je kunt het wel zichtbaar maken.
 * Daarom: de scan die het eerst de site bereikt, zet het kaartje op gebruikt.
 * Liet een tweede telefoon de gast ook binnen (dat stuurt hij mee als
 * "admitted"), dan is dat een conflict. De telefoon krijgt het terug met de
 * naam van de gast, en hoe laat en op welk toestel die al binnen was; het
 * beheer toont ze per evenement bij de gastenlijst (zie conflicts()).
 *
 * client_scan_id maakt de synchronisatie idempotent: hetzelfde pakketje twee
 * keer versturen, wat bij een haperende verbinding gebeurt, verandert niets.
 */
final class ScanService
{
    public const OK = 'ok';
    public const DUPLICATE = 'duplicate';
    public const INVALID = 'invalid';
    public const UNSIGNED = 'unsigned';
    public const CANCELLED = 'cancelled';
    public const WRONG_EVENT = 'wrong_event';
    public const NOT_PAID = 'not_paid';

    // Versie 3 van de API (de hoofdscanner, docs/17). Bij deze drie gebeurde
    // er niets: geen scan in het logboek, het kaartje blijft zoals het was.
    /** De hoofdscanner heeft deze hulpscanner nog niet gezien. */
    public const NOT_ACKNOWLEDGED = 'not_acknowledged';
    /** De hoofdscanner heeft geen verbinding, of nog scans in zijn wachtrij. */
    public const MAIN_UNREACHABLE = 'main_unreachable';
    /** Goedgekeurd namens een hulpscanner door een toestel dat toen geen hoofdscanner was. */
    public const NOT_MAIN = 'not_main';

    public function __construct(
        private readonly TicketRepository $tickets = new TicketRepository(),
    ) {
    }

    /**
     * Een batch scans verwerken.
     *
     * @param array<int, array{client_scan_id:string, code:string, scanned_at:string, offline?:bool, admitted?:?bool}> $scans
     * @return array<int, array{client_scan_id:string, result:string, ticket:?array<string,mixed>, message:string, conflict:bool}>
     */
    public function processBatch(array $scans, array $device, int $eventId): array
    {
        $results = [];

        foreach ($scans as $scan) {
            $results[] = $this->processOne($scan, $device, $eventId);
        }

        return $results;
    }

    /**
     * admitted: liet de telefoon de gast binnen? Zo ja, en zegt de server
     * iets anders dan ok, dan is het een conflict. Ontbreekt het (een oudere
     * scanner, of een deurverkoop die de server zelf beslist), dan nooit.
     *
     * @param array{client_scan_id:string, code:string, scanned_at:string, offline?:bool, admitted?:?bool} $scan
     * @return array{client_scan_id:string, result:string, ticket:?array<string,mixed>, message:string, conflict:bool}
     */
    public function processOne(array $scan, array $device, int $eventId): array
    {
        $clientScanId = (string) ($scan['client_scan_id'] ?? '');
        $payload = (string) ($scan['code'] ?? '');
        $admitted = isset($scan['admitted']) ? (bool) $scan['admitted'] : null;

        if ('' === $clientScanId || ! $this->looksLikeScanId($clientScanId)) {
            return $this->result($clientScanId, self::INVALID, null, __('Invalid scan ID.', 'smooth-entree'));
        }

        // Al eerder ontvangen? Dan het eerdere antwoord teruggeven, zodat een
        // dubbele sync geen dubbele melding oplevert. Ook het conflict: ging
        // het antwoord de eerste keer onderweg verloren, dan moet de telefoon
        // het de tweede keer alsnog horen.
        $existing = $this->findScan($clientScanId);
        if (null !== $existing) {
            $ticket = null !== $existing['ticket_id'] ? $this->tickets->find((int) $existing['ticket_id']) : null;

            /*
             * De hoofdscanner vroeg de site (versie 3), kreeg op tijd geen
             * antwoord en besliste zelf. Liet hij de gast binnen terwijl de
             * site al iets anders zei, dan hoort dat nu alsnog een conflict te
             * worden.
             */
            if (true === $admitted && 1 !== (int) ($existing['admitted'] ?? 0)) {
                global $wpdb;
                $wpdb->update(Db::table('scans'), ['admitted' => 1], ['id' => (int) $existing['id']]);
                $existing['admitted'] = 1;
            }

            return $this->result(
                $clientScanId,
                (string) $existing['result'],
                $ticket,
                __('This scan was already processed.', 'smooth-entree'),
                isset($existing['admitted']) ? (bool) $existing['admitted'] : null
            );
        }

        [$rawCode, $signature] = Hmac::split($payload);
        $code = Codes::normalize($rawCode);

        // Zonder geldige handtekening niet eens in de database kijken. Dit is
        // ook precies wat de scanner offline al doet.
        if ('' !== $signature && ! Hmac::verify($code, $signature)) {
            $this->record($clientScanId, null, $code, $device, $scan, self::UNSIGNED, $eventId);

            return $this->result($clientScanId, self::UNSIGNED, null, __('This QR code does not belong to this venue.', 'smooth-entree'), $admitted);
        }

        $ticket = $this->tickets->findByCode($code);

        if (null === $ticket) {
            $this->record($clientScanId, null, $code, $device, $scan, self::INVALID, $eventId);

            return $this->result($clientScanId, self::INVALID, null, __('Unknown ticket.', 'smooth-entree'), $admitted);
        }

        if ((int) $ticket['event_id'] !== $eventId) {
            $this->record($clientScanId, (int) $ticket['id'], $code, $device, $scan, self::WRONG_EVENT, $eventId);

            return $this->result(
                $clientScanId,
                self::WRONG_EVENT,
                $ticket,
                sprintf(
                    /* translators: %s: name of the event the ticket does belong to */
                    __('This ticket is for %s.', 'smooth-entree'),
                    // Platte tekst: de melding gaat naar een scherm, niet in HTML.
                    html_entity_decode(wp_strip_all_tags((string) get_the_title((int) $ticket['event_id'])), ENT_QUOTES | ENT_HTML5, 'UTF-8')
                ),
                $admitted
            );
        }

        $status = (string) $ticket['status'];

        if (TicketStatus::PENDING === $status) {
            $this->record($clientScanId, (int) $ticket['id'], $code, $device, $scan, self::NOT_PAID, $eventId);

            return $this->result($clientScanId, self::NOT_PAID, $ticket, __('Not paid yet.', 'smooth-entree'), $admitted);
        }

        if (in_array($status, [TicketStatus::CANCELLED, TicketStatus::REFUNDED, TicketStatus::VOID], true)) {
            $this->record($clientScanId, (int) $ticket['id'], $code, $device, $scan, self::CANCELLED, $eventId);

            return $this->result(
                $clientScanId,
                self::CANCELLED,
                $ticket,
                TicketStatus::REFUNDED === $status
                    ? __('This ticket has been refunded.', 'smooth-entree')
                    : __('This ticket has been cancelled.', 'smooth-entree'),
                $admitted
            );
        }

        if (TicketStatus::USED === $status) {
            $this->record($clientScanId, (int) $ticket['id'], $code, $device, $scan, self::DUPLICATE, $eventId);

            $when = Clock::utcToLocal((string) $ticket['checked_in_at']);

            return $this->result(
                $clientScanId,
                self::DUPLICATE,
                $ticket,
                null !== $when
                    ? sprintf(
                        /* translators: %s: time */
                        __('Already scanned at %s.', 'smooth-entree'),
                        wp_date('H:i', $when->getTimestamp())
                    )
                    : __('Already scanned.', 'smooth-entree'),
                $admitted
            );
        }

        // Geldig: binnenlaten. De update is voorwaardelijk op de status, zodat
        // twee apparaten die tegelijk syncen niet allebei "ok" krijgen.
        $claimed = $this->claim((int) $ticket['id'], (int) $device['id'], (string) ($scan['scanned_at'] ?? Clock::sql()));

        if (! $claimed) {
            $this->record($clientScanId, (int) $ticket['id'], $code, $device, $scan, self::DUPLICATE, $eventId);

            return $this->result(
                $clientScanId,
                self::DUPLICATE,
                $this->tickets->find((int) $ticket['id']),
                __('Another device was just a moment earlier.', 'smooth-entree'),
                $admitted
            );
        }

        $this->record($clientScanId, (int) $ticket['id'], $code, $device, $scan, self::OK, $eventId);

        return $this->result($clientScanId, self::OK, $this->tickets->find((int) $ticket['id']), '', $admitted);
    }

    /**
     * Zet het kaartje op gebruikt, maar alleen als het nog geldig is. De
     * WHERE-voorwaarde is wat twee apparaten uit elkaar houdt.
     */
    private function claim(int $ticketId, int $deviceId, string $scannedAt): bool
    {
        global $wpdb;

        $rows = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i
                    SET status = %s, checked_in_at = %s, checked_in_device_id = %d, updated_at = %s
                  WHERE id = %d AND status = %s',
                Db::table('tickets'),
                TicketStatus::USED,
                $this->sanitizeTimestamp($scannedAt),
                $deviceId,
                Clock::sql(),
                $ticketId,
                TicketStatus::VALID
            )
        );

        return (int) $rows > 0;
    }

    /**
     * Een scan ongedaan maken. Gebeurt aan de deur regelmatig: iemand scant de
     * verkeerde QR of de gast blijkt toch niet naar binnen te kunnen.
     *
     * Met een toestel erbij alleen als dat toestel de gast ook binnenliet.
     * Anders draait de telefoon die bij een conflict verloor de binnenkomst
     * van de andere deur terug, en staat de gast weer als niet binnen.
     */
    public function undo(int $ticketId, ?int $deviceId = null): bool
    {
        global $wpdb;

        if (null === $deviceId) {
            $sql = $wpdb->prepare(
                'UPDATE %i
                    SET status = %s, checked_in_at = NULL, checked_in_device_id = NULL, updated_at = %s
                  WHERE id = %d AND status = %s',
                Db::table('tickets'),
                TicketStatus::VALID,
                Clock::sql(),
                $ticketId,
                TicketStatus::USED
            );
        } else {
            $sql = $wpdb->prepare(
                'UPDATE %i
                    SET status = %s, checked_in_at = NULL, checked_in_device_id = NULL, updated_at = %s
                  WHERE id = %d AND status = %s AND checked_in_device_id = %d',
                Db::table('tickets'),
                TicketStatus::VALID,
                Clock::sql(),
                $ticketId,
                TicketStatus::USED,
                $deviceId
            );
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql komt hierboven uit prepare().
        $rows = $wpdb->query($sql);

        return (int) $rows > 0;
    }

    /**
     * Twee keer binnengelaten: scans waarbij een telefoon de gast binnenliet
     * terwijl de server iets anders zegt. Meestal was het kaartje al gebruikt
     * op een ander toestel dat ook offline stond; soms was het intussen
     * terugbetaald. Dit is wat de deur na een avond met een haperende
     * verbinding moet weten, en wat de gastenlijst laat zien.
     *
     * @return array<int, array{name:string, code:string, result:string, device:string, scanned_at:string, offline:bool, first_device:string, first_at:?string, order_id:int, status:string}>
     */
    public function conflicts(int $eventId): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT s.code, s.device_id, s.scanned_at, s.result, s.`offline`,
                        t.attendee_name, t.order_id, t.checked_in_at, t.checked_in_device_id, t.status
                   FROM %i s
                   LEFT JOIN %i t ON t.id = s.ticket_id
                  WHERE s.event_id = %d AND s.admitted = 1 AND s.result <> %s
                  ORDER BY s.scanned_at ASC, s.id ASC',
                Db::table('scans'),
                Db::table('tickets'),
                $eventId,
                self::OK
            ),
            ARRAY_A
        );

        $conflicts = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $firstDevice = (int) ($row['checked_in_device_id'] ?? 0);

            $conflicts[] = [
                'name' => null !== $row['order_id'] ? $this->nameFor($row) : '',
                'code' => (string) $row['code'],
                'result' => (string) $row['result'],
                'device' => $this->deviceName((int) $row['device_id']),
                'scanned_at' => (string) $row['scanned_at'],
                'offline' => (bool) $row['offline'],
                'first_device' => $firstDevice > 0 ? $this->deviceName($firstDevice) : '',
                'first_at' => null !== $row['checked_in_at'] ? (string) $row['checked_in_at'] : null,
                'order_id' => (int) ($row['order_id'] ?? 0),
                'status' => (string) ($row['status'] ?? ''),
            ];
        }

        return $conflicts;
    }

    /**
     * Per evenement hoeveel conflicten er de afgelopen dagen binnenkwamen,
     * voor de melding op het dashboard.
     *
     * @return array<int, int> evenement-id => aantal
     */
    public function recentConflicts(int $days = 7): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT event_id, COUNT(*) AS aantal
                   FROM %i
                  WHERE admitted = 1 AND result <> %s AND received_at >= %s AND event_id IS NOT NULL
                  GROUP BY event_id',
                Db::table('scans'),
                self::OK,
                Clock::sql(Clock::now()->modify(sprintf('-%d days', $days)))
            ),
            ARRAY_A
        );

        $counts = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $counts[(int) $row['event_id']] = (int) $row['aantal'];
        }

        return $counts;
    }

    /**
     * @param array{client_scan_id:string, code:string, scanned_at:string, offline?:bool, admitted?:?bool} $scan
     */
    private function record(
        string $clientScanId,
        ?int $ticketId,
        string $code,
        array $device,
        array $scan,
        string $result,
        int $eventId
    ): void {
        global $wpdb;

        // NULL als de telefoon het niet zei: prepare() maakt van null een lege
        // tekst, en die wordt in MySQL een 0. Daarom als vaste tekst erin.
        $admitted = isset($scan['admitted']) ? ((bool) $scan['admitted'] ? '1' : '0') : 'NULL';

        $wpdb->query(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- $admitted is hierboven vast gezet op 1, 0 of NULL.
                "INSERT IGNORE INTO %i
                    (client_scan_id, ticket_id, code, device_id, event_id, scanned_at, received_at, result, `offline`, admitted)
                 VALUES (%s, %s, %s, %d, %d, %s, %s, %s, %d, {$admitted})",
                Db::table('scans'),
                $clientScanId,
                null === $ticketId ? null : (string) $ticketId,
                substr($code, 0, 20),
                (int) $device['id'],
                $eventId,
                $this->sanitizeTimestamp((string) ($scan['scanned_at'] ?? '')),
                Clock::sql(),
                $result,
                ! empty($scan['offline']) ? 1 : 0
            )
        );
    }

    /**
     * Wat de deur van een kaartje hoort te zien: naam, stoel, en wanneer en op
     * welk toestel het al gebruikt is. Geen antwoorden op vragen bij de
     * bestelling en geen e-mailadres: een telefoon die op de bar blijft liggen
     * is geen adressenbestand.
     *
     * @param array<string, mixed> $ticket
     * @return array{id:int, code:string, status:string, event_id:int, name:string, seat:string, checked_in_at:?string, checked_in_device:string}
     */
    private function forDoor(array $ticket): array
    {
        $deviceId = (int) ($ticket['checked_in_device_id'] ?? 0);

        return [
            'id' => (int) $ticket['id'],
            'code' => (string) $ticket['code'],
            'status' => (string) $ticket['status'],
            'event_id' => (int) $ticket['event_id'],
            'name' => $this->nameFor($ticket),
            'seat' => \SmoothEntree\Tickets\Seats::label($ticket),
            'checked_in_at' => isset($ticket['checked_in_at']) ? (string) $ticket['checked_in_at'] : null,
            'checked_in_device' => $deviceId > 0 ? $this->deviceName($deviceId) : '',
        ];
    }

    /**
     * De naam op het kaartje, anders die van de koper.
     *
     * @param array<string, mixed> $ticket
     */
    private function nameFor(array $ticket): string
    {
        $name = trim((string) ($ticket['attendee_name'] ?? ''));

        if ('' !== $name || empty($ticket['order_id'])) {
            return $name;
        }

        global $wpdb;

        return (string) $wpdb->get_var(
            $wpdb->prepare('SELECT buyer_name FROM %i WHERE id = %d', Db::table('orders'), (int) $ticket['order_id'])
        );
    }

    /** @var array<int, string> */
    private array $deviceNames = [];

    private function deviceName(int $deviceId): string
    {
        if (! isset($this->deviceNames[$deviceId])) {
            global $wpdb;

            $name = (string) $wpdb->get_var(
                $wpdb->prepare('SELECT name FROM %i WHERE id = %d', Db::table('scan_devices'), $deviceId)
            );

            // Het interne toestel heeft een technische naam; aan de deur en in
            // het beheer is dat gewoon het beheerscherm.
            $this->deviceNames[$deviceId] = Devices::INTERNAL_NAME === $name
                ? __('the admin screen', 'smooth-entree')
                : $name;
        }

        return $this->deviceNames[$deviceId];
    }

    /** @return array<string, mixed>|null */
    private function findScan(string $clientScanId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE client_scan_id = %s',
                Db::table('scans'),
                $clientScanId
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * De kloktijd van een telefoon kan verkeerd staan. Een tijd die meer dan
     * een dag afwijkt wordt vervangen door de servertijd, zodat een scheve
     * klok de volgorde niet omdraait.
     */
    private function sanitizeTimestamp(string $value): string
    {
        if ('' === $value) {
            return Clock::sql();
        }

        $stamp = strtotime($value . ' UTC');

        if (false === $stamp || abs(time() - $stamp) > DAY_IN_SECONDS) {
            return Clock::sql();
        }

        return gmdate('Y-m-d H:i:s', $stamp);
    }

    /**
     * conflict: de telefoon liet de gast binnen, maar de server zegt iets
     * anders dan ok. Dat is wat de telefoon na het synchroniseren in beeld
     * brengt.
     *
     * @param array<string, mixed>|null $ticket
     * @return array{client_scan_id:string, result:string, ticket:?array<string,mixed>, message:string, conflict:bool}
     */
    private function result(string $clientScanId, string $result, ?array $ticket, string $message, ?bool $admitted = null): array
    {
        return [
            'client_scan_id' => $clientScanId,
            'result' => $result,
            'ticket' => null !== $ticket ? $this->forDoor($ticket) : null,
            'message' => $message,
            'conflict' => true === $admitted && self::OK !== $result,
        ];
    }

    /** Het apparaat verzint zelf een id per scan; dit is de vormcontrole. */
    private function looksLikeScanId(string $value): bool
    {
        return 1 === preg_match('/^[0-9a-fA-F-]{16,40}$/', $value);
    }
}
