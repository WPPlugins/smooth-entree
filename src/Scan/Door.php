<?php

declare(strict_types=1);

namespace SmoothEntree\Scan;

use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;

/**
 * De hoofdscanner en de hulpscanners van een avond (docs/17-hoofdtoestel.md).
 *
 * Per avond mag één toestel ook zonder verbinding scannen: de hoofdscanner.
 * Elk ander toestel is hulpscanner en vraagt het bij elke scan aan de site.
 * De site laat een hulpscanner alleen toe als de hoofdscanner hem erkend heeft
 * en zelf bereikbaar is: een hartslag van minder dan zes seconden oud, zonder
 * scans die nog wachten. Zo laat een hulpscanner nooit iemand binnen die de
 * hoofdscanner zonder verbinding net ook binnenliet.
 *
 * Het volgnummer (main_seq) hoogt op bij elke wissel. Daaraan ziet een oude
 * hoofdscanner die terugkomt dat hij hulpscanner is geworden, en daarmee is
 * de site scheidsrechter als twee toestellen tegelijk overnemen: de eerste
 * melding met het huidige nummer wint (een voorwaardelijke UPDATE).
 *
 * Alleen toestellen die versie 3 van de API spreken, doen hieraan mee (zie
 * RestController::speaksRoles()). Een oudere app beslist zelf, zoals in 0.4.4.
 */
final class Door
{
    /** Zo oud mag de laatste hartslag zijn om bereikbaar te heten. */
    public const REACHABLE_SECONDS = 6;

    /** Zo lang wacht een overdracht op de bevestiging van het oude toestel. */
    public const HANDOVER_SECONDS = 10;

    /** Een toestel dat zo lang niets liet horen, hoort niet meer bij vanavond. */
    public const ACTIVE_HOURS = 12;

    /**
     * Deed een hulpscanner in deze tijd iets, dan geeft de hoofdscanner elke
     * twee seconden een hartslag; anders om de tien.
     */
    public const BUSY_MINUTES = 15;

    /**
     * De toestand van de deur van een avond. Bestaat hij nog niet, dan nu,
     * met een eigen sleutel voor de deurtoestellen.
     *
     * @return array{event_id:int, main_device_id:int, main_seq:int, main_since:?string, door_key:string, door_key_id:int}
     */
    public function state(int $eventId): array
    {
        global $wpdb;

        $row = $this->row($eventId);

        if (null === $row) {
            $wpdb->query(
                $wpdb->prepare(
                    'INSERT IGNORE INTO %i (event_id, main_seq, door_key, door_key_id, updated_at) VALUES (%d, 0, %s, 1, %s)',
                    Db::table('scan_doors'),
                    $eventId,
                    self::newKey(),
                    Clock::sql()
                )
            );

            $row = $this->row($eventId);
        }

        return [
            'event_id' => $eventId,
            'main_device_id' => (int) ($row['main_device_id'] ?? 0),
            'main_seq' => (int) ($row['main_seq'] ?? 0),
            'main_since' => isset($row['main_since']) ? (string) $row['main_since'] : null,
            'door_key' => (string) ($row['door_key'] ?? ''),
            'door_key_id' => (int) ($row['door_key_id'] ?? 1),
        ];
    }

    /**
     * Dit toestel liet van zich horen bij deze avond. Bewaart ook welke
     * scanner het is (de kop X-Smoothentree-Client) en welke versie van de
     * API hij spreekt, zodat de beheerder ziet wat er aan de deur staat.
     */
    public function touch(int $eventId, int $deviceId, string $client, int $apiVersion): void
    {
        global $wpdb;

        $table = Db::table('scan_door_devices');
        $now = Clock::sql();

        $inserted = (int) $wpdb->query(
            $wpdb->prepare(
                'INSERT IGNORE INTO %i (event_id, device_id, client, api_version, first_seen_at, last_seen_at) VALUES (%d, %d, %s, %d, %s, %s)',
                $table,
                $eventId,
                $deviceId,
                $client,
                $apiVersion,
                $now,
                $now
            )
        );

        if ($inserted > 0) {
            return;
        }

        /*
         * Een hulpscanner die een kwartier niets liet horen, moet opnieuw
         * erkend worden. Zo weet de hoofdscanner altijd dat hij terug is,
         * voordat hij één scan mag doen; anders zou de hoofdscanner, die hem
         * niet meer in zijn lijst heeft, intussen zelf beslissen zonder de
         * site te vragen. Eerst deze kolom: MySQL rekent de toewijzingen van
         * links naar rechts, en moet hier de oude last_seen_at zien.
         */
        $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i
                    SET acknowledged_seq = CASE WHEN last_seen_at < %s THEN 0 ELSE acknowledged_seq END,
                        last_seen_at = %s, api_version = %d, client = %s
                  WHERE event_id = %d AND device_id = %d',
                $table,
                Clock::sql(Clock::now()->modify(sprintf('-%d minutes', self::BUSY_MINUTES))),
                $now,
                $apiVersion,
                $client,
                $eventId,
                $deviceId
            )
        );
    }

    /**
     * Is er voor deze avond nog geen hoofdscanner, dan wordt dit toestel het
     * (Herjan, 25-11-2026: vanzelf het eerste toestel dat de avond opent).
     * Twee toestellen die tegelijk beginnen: de voorwaardelijke UPDATE laat er
     * één winnen.
     *
     * @return bool of dit toestel nu de hoofdscanner is
     */
    public function ensureMain(int $eventId, int $deviceId): bool
    {
        global $wpdb;

        $state = $this->state($eventId);

        if ($state['main_device_id'] > 0) {
            return $state['main_device_id'] === $deviceId;
        }

        $seq = $state['main_seq'] + 1;
        $now = Clock::sql();

        $won = (int) $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET main_device_id = %d, main_seq = %d, main_since = %s, updated_at = %s
                  WHERE event_id = %d AND main_device_id IS NULL AND main_seq = %d',
                Db::table('scan_doors'),
                $deviceId,
                $seq,
                $now,
                $now,
                $eventId,
                $state['main_seq']
            )
        );

        if ($won > 0) {
            $this->log($eventId, 'first', $seq, $deviceId, null, true, $now);

            return true;
        }

        return $this->isMain($eventId, $deviceId);
    }

    public function isMain(int $eventId, int $deviceId): bool
    {
        return $this->state($eventId)['main_device_id'] === $deviceId;
    }

    /**
     * De hoofdscanner zoals een ander toestel hem moet zien.
     *
     * @return array{device_id:int, name:string, last_seen_at:?string, reachable:bool}|null
     */
    public function mainInfo(int $eventId): ?array
    {
        $state = $this->state($eventId);

        if ($state['main_device_id'] <= 0) {
            return null;
        }

        $row = $this->deviceRow($eventId, $state['main_device_id']);

        return [
            'device_id' => $state['main_device_id'],
            'name' => $this->name($state['main_device_id']),
            'last_seen_at' => null !== $row ? (string) ($row['heartbeat_at'] ?? $row['last_seen_at']) : null,
            'reachable' => $this->reachable($eventId),
        ];
    }

    /**
     * Bereikbaar: een hartslag van minder dan zes seconden oud en niets meer
     * in de wachtrij. Dat tweede telt: komt de hoofdscanner terug na een tijd
     * zonder verbinding, dan mogen de hulpscanners pas weer als hij zijn scans
     * van die tijd heeft afgeleverd.
     */
    public function reachable(int $eventId): bool
    {
        $state = $this->state($eventId);

        if ($state['main_device_id'] <= 0) {
            return false;
        }

        $row = $this->deviceRow($eventId, $state['main_device_id']);

        if (null === $row || empty($row['heartbeat_at']) || (int) $row['outbox'] > 0) {
            return false;
        }

        $beat = strtotime((string) $row['heartbeat_at'] . ' UTC');

        return false !== $beat && Clock::now()->getTimestamp() - $beat < self::REACHABLE_SECONDS;
    }

    /** Heeft de hoofdscanner van nu (dit volgnummer) dit toestel erkend? */
    public function acknowledged(int $eventId, int $deviceId): bool
    {
        $state = $this->state($eventId);

        if ($state['main_device_id'] === $deviceId) {
            return true;
        }

        $row = $this->deviceRow($eventId, $deviceId);

        return null !== $row && $state['main_seq'] > 0 && (int) $row['acknowledged_seq'] === $state['main_seq'];
    }

    /**
     * De hoofdscanner meldt zich: hoeveel scans er bij hem nog wachten.
     */
    public function heartbeat(int $eventId, int $deviceId, int $outbox): void
    {
        global $wpdb;

        $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET heartbeat_at = %s, outbox = %d WHERE event_id = %d AND device_id = %d',
                Db::table('scan_door_devices'),
                Clock::sql(),
                max(0, $outbox),
                $eventId,
                $deviceId
            )
        );
    }

    /**
     * De hoofdscanner erkent deze hulpscanners, bij het huidige volgnummer.
     * Na een wissel erkent de nieuwe hoofdscanner ze opnieuw.
     *
     * @param array<int, int> $deviceIds
     */
    public function acknowledge(int $eventId, array $deviceIds, ?string $at = null): int
    {
        global $wpdb;

        $state = $this->state($eventId);
        $done = 0;

        foreach (array_unique(array_map('intval', $deviceIds)) as $deviceId) {
            if ($deviceId <= 0 || $deviceId === $state['main_device_id']) {
                continue;
            }

            $done += (int) $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET acknowledged_seq = %d, acknowledged_at = %s WHERE event_id = %d AND device_id = %d',
                    Db::table('scan_door_devices'),
                    $state['main_seq'],
                    $at ?? Clock::sql(),
                    $eventId,
                    $deviceId
                )
            );
        }

        return $done;
    }

    /**
     * De toestellen van vanavond: wie er de afgelopen twaalf uur bij deze
     * avond van zich liet horen, en niet ingetrokken is.
     *
     * @return array<int, array{id:int, name:string, client:string, api_version:int, role:string, acknowledged:bool, last_seen_at:string}>
     */
    public function devices(int $eventId): array
    {
        global $wpdb;

        $state = $this->state($eventId);

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT dd.device_id, dd.client, dd.api_version, dd.acknowledged_seq, dd.last_seen_at, d.name
                   FROM %i dd
                   JOIN %i d ON d.id = dd.device_id
                  WHERE dd.event_id = %d AND d.revoked_at IS NULL AND d.name <> %s
                    AND (dd.last_seen_at >= %s OR dd.device_id = %d)
                  ORDER BY dd.first_seen_at ASC, dd.device_id ASC',
                Db::table('scan_door_devices'),
                Db::table('scan_devices'),
                $eventId,
                Devices::INTERNAL_NAME,
                Clock::sql(Clock::now()->modify(sprintf('-%d hours', self::ACTIVE_HOURS))),
                $state['main_device_id']
            ),
            ARRAY_A
        );

        $devices = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $id = (int) $row['device_id'];
            $main = $id === $state['main_device_id'];

            $devices[] = [
                'id' => $id,
                'name' => (string) $row['name'],
                'client' => (string) $row['client'],
                'api_version' => (int) $row['api_version'],
                'role' => $main ? 'main' : 'helper',
                'acknowledged' => $main || ($state['main_seq'] > 0 && (int) $row['acknowledged_seq'] === $state['main_seq']),
                'last_seen_at' => (string) $row['last_seen_at'],
            ];
        }

        return $devices;
    }

    /**
     * De hulpscanners van nu, voor in de hartslag van de hoofdscanner: wie
     * het afgelopen kwartier van zich liet horen. Zolang er zo een is, vraagt
     * de hoofdscanner bij elke scan eerst de site. Alleen toestellen die
     * versie 3 spreken: een oudere app vraagt niets en hoeft dus ook niet
     * erkend te worden.
     *
     * active: de laatste twee minuten gezien. Alleen voor wat de hoofdscanner
     * toont ("Telefoon kassa scant mee"); een telefoon die net dicht ging,
     * hoort daar niet bij, maar mag na een kwartier stilte pas weer scannen
     * na een nieuwe erkenning (zie touch()).
     *
     * @return array<int, array{device_id:int, name:string, client:string, acknowledged:bool, active:bool, last_seen_at:string}>
     */
    public function helpers(int $eventId): array
    {
        $now = Clock::now()->getTimestamp();
        $helpers = [];

        foreach ($this->devices($eventId) as $device) {
            if ('helper' !== $device['role'] || $device['api_version'] < 3) {
                continue;
            }

            $seen = strtotime($device['last_seen_at'] . ' UTC');

            if (false === $seen || $now - $seen > self::BUSY_MINUTES * MINUTE_IN_SECONDS) {
                continue;
            }

            $helpers[] = [
                'device_id' => $device['id'],
                'name' => $device['name'],
                'client' => $device['client'],
                'acknowledged' => $device['acknowledged'],
                'active' => $now - $seen <= 2 * MINUTE_IN_SECONDS,
                'last_seen_at' => $device['last_seen_at'],
            ];
        }

        return $helpers;
    }

    /** Hoe vaak de hoofdscanner zich moet melden, in seconden. */
    public function heartbeatSeconds(int $eventId): int
    {
        return [] !== $this->helpers($eventId) ? 2 : 10;
    }

    /**
     * Dit toestel wil hoofdscanner worden (menu "Hoofdscanner worden").
     *
     * Is de hoofdscanner bereikbaar, dan zet de site een overdracht klaar die
     * hij bij zijn volgende hartslag bevestigt, nadat hij zijn wachtrij heeft
     * afgeleverd. Anders zegt de site dat hij onbereikbaar is: dan volgt op het
     * toestel de waarschuwing en daarna takeover().
     *
     * @return array<string, mixed>
     */
    public function requestHandover(int $eventId, int $deviceId): array
    {
        global $wpdb;

        if ($this->ensureMain($eventId, $deviceId)) {
            return ['status' => 'done', 'main_seq' => $this->state($eventId)['main_seq']];
        }

        $state = $this->state($eventId);

        if (! $this->reachable($eventId)) {
            return ['status' => 'unreachable', 'main_seq' => $state['main_seq'], 'main' => $this->mainInfo($eventId)];
        }

        // Een eerdere aanvraag die nog openstaat, telt niet meer.
        $wpdb->query(
            $wpdb->prepare(
                "UPDATE %i SET kind = 'expired' WHERE event_id = %d AND kind = 'pending'",
                Db::table('scan_main_log'),
                $eventId
            )
        );

        $id = $this->log($eventId, 'pending', $state['main_seq'], $deviceId, $state['main_device_id'], false, Clock::sql());

        return ['status' => 'pending', 'handover_id' => $id, 'main_seq' => $state['main_seq']];
    }

    /**
     * Hoe staat de overdracht ervoor? Alleen voor het toestel dat hem vroeg.
     *
     * @return array<string, mixed>
     */
    public function handoverStatus(int $handoverId, int $deviceId): array
    {
        global $wpdb;

        $row = $this->logRow($handoverId);

        if (null === $row || (int) $row['device_id'] !== $deviceId) {
            return ['status' => 'unknown'];
        }

        $eventId = (int) $row['event_id'];

        if ('handover' === $row['kind']) {
            return ['status' => 'done', 'main_seq' => (int) $row['seq']];
        }

        if ('pending' === $row['kind'] && ! $this->expired((string) $row['created_at'])) {
            return ['status' => 'pending', 'main_seq' => $this->state($eventId)['main_seq']];
        }

        if ('pending' === $row['kind']) {
            $wpdb->update(Db::table('scan_main_log'), ['kind' => 'expired'], ['id' => $handoverId]);
        }

        return ['status' => 'timeout', 'main_seq' => $this->state($eventId)['main_seq'], 'main' => $this->mainInfo($eventId)];
    }

    /**
     * Een klaargezette overdracht voor deze hoofdscanner, die hij bij de
     * volgende hartslag ziet.
     *
     * @return array{id:int, to_device_id:int, to_name:string}|null
     */
    public function pendingHandover(int $eventId, int $mainId): ?array
    {
        global $wpdb;

        $state = $this->state($eventId);

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE event_id = %d AND kind = 'pending' AND previous_device_id = %d AND seq = %d ORDER BY id DESC LIMIT 1",
                Db::table('scan_main_log'),
                $eventId,
                $mainId,
                $state['main_seq']
            ),
            ARRAY_A
        );

        if (! is_array($row) || $this->expired((string) $row['created_at'])) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'to_device_id' => (int) $row['device_id'],
            'to_name' => $this->name((int) $row['device_id']),
        ];
    }

    /**
     * Het oude toestel bevestigt de overdracht, nadat het zijn wachtrij heeft
     * afgeleverd. Pas nu is het nieuwe toestel hoofdscanner, met het volgende
     * nummer.
     */
    public function confirmHandover(int $eventId, int $mainId, int $handoverId): bool
    {
        global $wpdb;

        $row = $this->logRow($handoverId);
        $state = $this->state($eventId);

        if (
            null === $row
            || 'pending' !== $row['kind']
            || (int) $row['event_id'] !== $eventId
            || (int) $row['previous_device_id'] !== $mainId
            || (int) $row['seq'] !== $state['main_seq']
            || $state['main_device_id'] !== $mainId
            // Wat ruimer dan de tien seconden van het nieuwe toestel: een
            // bevestiging die net onderweg was, hoort nog te tellen. Het
            // nieuwe toestel vraagt daarna nog een keer.
            || $this->expired((string) $row['created_at'], self::HANDOVER_SECONDS + 5)
        ) {
            return false;
        }

        $seq = $state['main_seq'] + 1;
        $to = (int) $row['device_id'];
        $now = Clock::sql();

        $won = (int) $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET main_device_id = %d, main_seq = %d, main_since = %s, updated_at = %s
                  WHERE event_id = %d AND main_device_id = %d AND main_seq = %d',
                Db::table('scan_doors'),
                $to,
                $seq,
                $now,
                $now,
                $eventId,
                $mainId,
                $state['main_seq']
            )
        );

        if ($won <= 0) {
            return false;
        }

        $wpdb->update(
            Db::table('scan_main_log'),
            ['kind' => 'handover', 'seq' => $seq, 'confirmed' => 1, 'taken_at' => $now],
            ['id' => $handoverId]
        );

        return true;
    }

    /**
     * Overnemen zonder bevestiging, na de waarschuwing op het toestel. Ook
     * achteraf, als het zonder internet gebeurde ($takenAt is dan het moment
     * van overnemen).
     *
     * De site is scheidsrechter: kent dit toestel het huidige volgnummer, dan
     * wint het en krijgt het het volgende. Een melding op een oud nummer is een
     * late overname: die wordt vastgelegd, en het toestel hoort wie de
     * hoofdscanner is.
     *
     * @return array<string, mixed>
     */
    public function takeover(int $eventId, int $deviceId, int $knownSeq, string $takenAt, bool $confirmed): array
    {
        global $wpdb;

        $state = $this->state($eventId);

        if ($state['main_device_id'] === $deviceId) {
            return ['status' => 'main', 'main_seq' => $state['main_seq'], 'main' => $this->mainInfo($eventId)];
        }

        $previous = $state['main_device_id'] > 0 ? $state['main_device_id'] : null;

        if ($knownSeq === $state['main_seq']) {
            $seq = $state['main_seq'] + 1;
            $now = Clock::sql();

            $won = (int) $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET main_device_id = %d, main_seq = %d, main_since = %s, updated_at = %s
                      WHERE event_id = %d AND main_seq = %d',
                    Db::table('scan_doors'),
                    $deviceId,
                    $seq,
                    $now,
                    $now,
                    $eventId,
                    $state['main_seq']
                )
            );

            if ($won > 0) {
                $this->log($eventId, 'takeover', $seq, $deviceId, $previous, $confirmed, $takenAt);

                return ['status' => 'main', 'main_seq' => $seq, 'main' => $this->mainInfo($eventId)];
            }

            $state = $this->state($eventId);
        }

        $this->log($eventId, 'late', $knownSeq, $deviceId, $previous, $confirmed, $takenAt);

        return ['status' => 'late', 'main_seq' => $state['main_seq'], 'main' => $this->mainInfo($eventId)];
    }

    /**
     * De beheerder maakt in wp-admin een ander toestel hoofdscanner. Het oude
     * toestel hoort het bij zijn eerste contact, aan het hogere nummer.
     */
    public function assign(int $eventId, int $deviceId): bool
    {
        global $wpdb;

        $state = $this->state($eventId);

        if ($state['main_device_id'] === $deviceId) {
            return true;
        }

        $seq = $state['main_seq'] + 1;
        $now = Clock::sql();

        $won = (int) $wpdb->query(
            $wpdb->prepare(
                'UPDATE %i SET main_device_id = %d, main_seq = %d, main_since = %s, updated_at = %s
                  WHERE event_id = %d AND main_seq = %d',
                Db::table('scan_doors'),
                $deviceId,
                $seq,
                $now,
                $now,
                $eventId,
                $state['main_seq']
            )
        );

        if ($won <= 0) {
            return false;
        }

        $this->log($eventId, 'admin', $seq, $deviceId, $state['main_device_id'] > 0 ? $state['main_device_id'] : null, false, $now);

        return true;
    }

    /**
     * Een toestel is ingetrokken. Was het ergens hoofdscanner, dan is die plek
     * vrij: het eerstvolgende toestel dat zich meldt, neemt hem in. En de
     * sleutel van de deurtoestellen van die avonden wordt vernieuwd, zodat een
     * kwijtgeraakte telefoon het verkeer aan de deur niet meer kan lezen.
     */
    public function deviceRevoked(int $deviceId): void
    {
        global $wpdb;

        $now = Clock::sql();

        /** @var array<int, array<string, mixed>>|null $mains */
        $mains = $wpdb->get_results(
            $wpdb->prepare('SELECT event_id, main_seq FROM %i WHERE main_device_id = %d', Db::table('scan_doors'), $deviceId),
            ARRAY_A
        );

        foreach (is_array($mains) ? $mains : [] as $row) {
            $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET main_device_id = NULL, updated_at = %s WHERE event_id = %d AND main_device_id = %d',
                    Db::table('scan_doors'),
                    $now,
                    (int) $row['event_id'],
                    $deviceId
                )
            );

            $this->log((int) $row['event_id'], 'released', (int) $row['main_seq'], $deviceId, null, false, $now);
        }

        $events = $wpdb->get_col(
            $wpdb->prepare('SELECT event_id FROM %i WHERE device_id = %d', Db::table('scan_door_devices'), $deviceId)
        );

        foreach (is_array($events) ? $events : [] as $eventId) {
            $wpdb->query(
                $wpdb->prepare(
                    'UPDATE %i SET door_key = %s, door_key_id = door_key_id + 1, updated_at = %s WHERE event_id = %d',
                    Db::table('scan_doors'),
                    self::newKey(),
                    $now,
                    (int) $eventId
                )
            );
        }
    }

    /**
     * Was dit toestel op dat moment hoofdscanner van deze avond? Voor scans
     * die de hoofdscanner in de app namens een hulpscanner goedkeurde
     * (approved_for_device): die tellen alleen als hij toen hoofdscanner was.
     */
    public function wasMainAt(int $eventId, int $deviceId, string $at): bool
    {
        global $wpdb;

        if ($this->isMain($eventId, $deviceId)) {
            return true;
        }

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT kind, device_id, taken_at FROM %i
                  WHERE event_id = %d AND kind IN ('first', 'handover', 'takeover', 'admin', 'released')
                  ORDER BY seq ASC, id ASC",
                Db::table('scan_main_log'),
                $eventId
            ),
            ARRAY_A
        );

        $current = 0;
        $from = '';

        foreach (is_array($rows) ? $rows : [] as $row) {
            $until = (string) $row['taken_at'];

            if ($current === $deviceId && $from <= $at && $at < $until) {
                return true;
            }

            $current = 'released' === $row['kind'] ? 0 : (int) $row['device_id'];
            $from = $until;
        }

        return false;
    }

    /**
     * Wie wanneer hoofdscanner werd, en de pogingen die te laat kwamen. Voor
     * de beheerder: zo is achteraf te zien dat iemand bewust het risico op
     * dubbel binnen nam.
     *
     * @return array<int, array{kind:string, seq:int, device:string, previous:string, confirmed:bool, taken_at:string}>
     */
    public function history(int $eventId): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT * FROM %i WHERE event_id = %d AND kind NOT IN ('pending', 'expired') ORDER BY id ASC",
                Db::table('scan_main_log'),
                $eventId
            ),
            ARRAY_A
        );

        $history = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            $history[] = [
                'kind' => (string) $row['kind'],
                'seq' => (int) $row['seq'],
                'device' => $this->name((int) $row['device_id']),
                'previous' => null !== $row['previous_device_id'] ? $this->name((int) $row['previous_device_id']) : '',
                'confirmed' => (bool) $row['confirmed'],
                'taken_at' => (string) $row['taken_at'],
            ];
        }

        return $history;
    }

    /**
     * De avonden waar de afgelopen anderhalve dag aan de deur gescand werd,
     * nieuwste eerst. Voor de lijst met deurtelefoons in wp-admin.
     *
     * @return array<int, int>
     */
    public function recentEvents(): array
    {
        global $wpdb;

        $ids = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT event_id FROM %i WHERE last_seen_at >= %s GROUP BY event_id ORDER BY MAX(last_seen_at) DESC',
                Db::table('scan_door_devices'),
                Clock::sql(Clock::now()->modify('-36 hours'))
            )
        );

        return array_map('intval', is_array($ids) ? $ids : []);
    }

    /** @return array<string, mixed>|null */
    private function row(int $eventId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE event_id = %d', Db::table('scan_doors'), $eventId),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function deviceRow(int $eventId, int $deviceId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE event_id = %d AND device_id = %d',
                Db::table('scan_door_devices'),
                $eventId,
                $deviceId
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function logRow(int $id): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE id = %d', Db::table('scan_main_log'), $id),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    private function log(int $eventId, string $kind, int $seq, int $deviceId, ?int $previous, bool $confirmed, string $takenAt): int
    {
        global $wpdb;

        $wpdb->insert(
            Db::table('scan_main_log'),
            [
                'event_id' => $eventId,
                'kind' => $kind,
                'seq' => $seq,
                'device_id' => $deviceId,
                'previous_device_id' => $previous,
                'confirmed' => $confirmed ? 1 : 0,
                'taken_at' => $takenAt,
                'created_at' => Clock::sql(),
            ]
        );

        return (int) $wpdb->insert_id;
    }

    private function expired(string $createdAt, int $seconds = self::HANDOVER_SECONDS): bool
    {
        $at = strtotime($createdAt . ' UTC');

        return false === $at || Clock::now()->getTimestamp() - $at >= $seconds;
    }

    /** @var array<int, string> */
    private array $names = [];

    private function name(int $deviceId): string
    {
        if (! isset($this->names[$deviceId])) {
            global $wpdb;

            $this->names[$deviceId] = (string) $wpdb->get_var(
                $wpdb->prepare('SELECT name FROM %i WHERE id = %d', Db::table('scan_devices'), $deviceId)
            );
        }

        return $this->names[$deviceId];
    }

    /**
     * 32 willekeurige bytes, base64. Niet afgeleid van het sitegeheim: wie de
     * sleutel van één avond kent, kan daarmee geen kaartjes namaken.
     */
    private static function newKey(): string
    {
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- een sleutel als tekst, geen verhulde code.
        return base64_encode(random_bytes(32));
    }
}
