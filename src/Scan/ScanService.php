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
 * gast scannen. Dat kun je niet voorkomen; je kunt het wel zichtbaar maken.
 * Daarom: de vroegste scan wint (op de kloktijd van het apparaat), en de
 * tweede krijgt een conflictmelding terug die op het scherm van de bardienst
 * verschijnt.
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

    public function __construct(
        private readonly TicketRepository $tickets = new TicketRepository(),
    ) {
    }

    /**
     * Een batch scans verwerken.
     *
     * @param array<int, array{client_scan_id:string, code:string, scanned_at:string, offline?:bool}> $scans
     * @return array<int, array{client_scan_id:string, result:string, ticket:?array<string,mixed>, message:string}>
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
     * @param array{client_scan_id:string, code:string, scanned_at:string, offline?:bool} $scan
     * @return array{client_scan_id:string, result:string, ticket:?array<string,mixed>, message:string}
     */
    public function processOne(array $scan, array $device, int $eventId): array
    {
        $clientScanId = (string) ($scan['client_scan_id'] ?? '');
        $payload = (string) ($scan['code'] ?? '');
        $offline = (bool) ($scan['offline'] ?? false);

        if ('' === $clientScanId || ! $this->looksLikeScanId($clientScanId)) {
            return $this->result($clientScanId, self::INVALID, null, __('Invalid scan ID.', 'smooth-entree'));
        }

        // Al eerder ontvangen? Dan het eerdere antwoord teruggeven, zodat een
        // dubbele sync geen dubbele melding oplevert.
        $existing = $this->findScan($clientScanId);
        if (null !== $existing) {
            $ticket = null !== $existing['ticket_id'] ? $this->tickets->find((int) $existing['ticket_id']) : null;

            return $this->result(
                $clientScanId,
                (string) $existing['result'],
                $ticket,
                __('This scan was already processed.', 'smooth-entree')
            );
        }

        [$rawCode, $signature] = Hmac::split($payload);
        $code = Codes::normalize($rawCode);

        // Zonder geldige handtekening niet eens in de database kijken. Dit is
        // ook precies wat de scanner offline al doet.
        if ('' !== $signature && ! Hmac::verify($code, $signature)) {
            $this->record($clientScanId, null, $code, $device, $scan, self::UNSIGNED, $eventId, $offline);

            return $this->result($clientScanId, self::UNSIGNED, null, __('This QR code does not belong to this venue.', 'smooth-entree'));
        }

        $ticket = $this->tickets->findByCode($code);

        if (null === $ticket) {
            $this->record($clientScanId, null, $code, $device, $scan, self::INVALID, $eventId, $offline);

            return $this->result($clientScanId, self::INVALID, null, __('Unknown ticket.', 'smooth-entree'));
        }

        if ((int) $ticket['event_id'] !== $eventId) {
            $this->record($clientScanId, (int) $ticket['id'], $code, $device, $scan, self::WRONG_EVENT, $eventId, $offline);

            return $this->result(
                $clientScanId,
                self::WRONG_EVENT,
                $ticket,
                sprintf(
                    /* translators: %s: name of the event the ticket does belong to */
                    __('This ticket is for %s.', 'smooth-entree'),
                    (string) get_the_title((int) $ticket['event_id'])
                )
            );
        }

        $status = (string) $ticket['status'];

        if (TicketStatus::PENDING === $status) {
            $this->record($clientScanId, (int) $ticket['id'], $code, $device, $scan, self::NOT_PAID, $eventId, $offline);

            return $this->result($clientScanId, self::NOT_PAID, $ticket, __('Not paid yet.', 'smooth-entree'));
        }

        if (in_array($status, [TicketStatus::CANCELLED, TicketStatus::REFUNDED, TicketStatus::VOID], true)) {
            $this->record($clientScanId, (int) $ticket['id'], $code, $device, $scan, self::CANCELLED, $eventId, $offline);

            return $this->result(
                $clientScanId,
                self::CANCELLED,
                $ticket,
                TicketStatus::REFUNDED === $status
                    ? __('This ticket has been refunded.', 'smooth-entree')
                    : __('This ticket has been cancelled.', 'smooth-entree')
            );
        }

        if (TicketStatus::USED === $status) {
            $this->record($clientScanId, (int) $ticket['id'], $code, $device, $scan, self::DUPLICATE, $eventId, $offline);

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
                    : __('Already scanned.', 'smooth-entree')
            );
        }

        // Geldig: binnenlaten. De update is voorwaardelijk op de status, zodat
        // twee apparaten die tegelijk syncen niet allebei "ok" krijgen.
        $claimed = $this->claim((int) $ticket['id'], (int) $device['id'], (string) ($scan['scanned_at'] ?? Clock::sql()));

        if (! $claimed) {
            $this->record($clientScanId, (int) $ticket['id'], $code, $device, $scan, self::DUPLICATE, $eventId, $offline);

            return $this->result(
                $clientScanId,
                self::DUPLICATE,
                $this->tickets->find((int) $ticket['id']),
                __('Another device was just a moment earlier.', 'smooth-entree')
            );
        }

        $this->record($clientScanId, (int) $ticket['id'], $code, $device, $scan, self::OK, $eventId, $offline);

        return $this->result($clientScanId, self::OK, $this->tickets->find((int) $ticket['id']), '');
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
     */
    public function undo(int $ticketId): bool
    {
        global $wpdb;

        $rows = $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i
                    SET status = %s, checked_in_at = NULL, checked_in_device_id = NULL, updated_at = %s
                  WHERE id = %d AND status = %s',
                Db::table('tickets'),
                TicketStatus::VALID,
                Clock::sql(),
                $ticketId,
                TicketStatus::USED
            )
        );

        return (int) $rows > 0;
    }

    /**
     * @param array{client_scan_id:string, code:string, scanned_at:string} $scan
     */
    private function record(
        string $clientScanId,
        ?int $ticketId,
        string $code,
        array $device,
        array $scan,
        string $result,
        int $eventId,
        bool $offline
    ): void {
        global $wpdb;

        $wpdb->query(
            $wpdb->prepare(
                'INSERT IGNORE INTO %i
                    (client_scan_id, ticket_id, code, device_id, event_id, scanned_at, received_at, result, `offline`)
                 VALUES (%s, %s, %s, %d, %d, %s, %s, %s, %d)',
                Db::table('scans'),
                $clientScanId,
                null === $ticketId ? null : (string) $ticketId,
                substr($code, 0, 20),
                (int) $device['id'],
                $eventId,
                $this->sanitizeTimestamp((string) ($scan['scanned_at'] ?? '')),
                Clock::sql(),
                $result,
                $offline ? 1 : 0
            )
        );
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
     * @param array<string, mixed>|null $ticket
     * @return array{client_scan_id:string, result:string, ticket:?array<string,mixed>, message:string}
     */
    private function result(string $clientScanId, string $result, ?array $ticket, string $message): array
    {
        return [
            'client_scan_id' => $clientScanId,
            'result' => $result,
            'ticket' => $ticket,
            'message' => $message,
        ];
    }

    /** Het apparaat verzint zelf een id per scan; dit is de vormcontrole. */
    private function looksLikeScanId(string $value): bool
    {
        return 1 === preg_match('/^[0-9a-fA-F-]{16,40}$/', $value);
    }
}
