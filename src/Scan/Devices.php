<?php

declare(strict_types=1);

namespace SmoothEntree\Scan;

use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;
use SmoothEntree\Support\Uuid;

/**
 * Apparaten die aan de deur mogen scannen.
 *
 * Elk apparaat krijgt een eigen token. Van dat token bewaren we alleen de
 * hash, precies zoals bij een wachtwoord: raakt de database op straat, dan
 * kan niemand er een scanner mee opzetten.
 *
 * Waarom geen gewone WordPress-login op de telefoon van de bardienst: dan
 * staat er een beheerderswachtwoord op een toestel dat rondslingert, en
 * intrekken kan niet per toestel.
 */
final class Devices
{
    public const TOKEN_BYTES = 24;

    /**
     * De naam van het toestel waaronder het beheerscherm zelf binnenlaat.
     *
     * Met opzet niet vertaald: hij dient om de rij terug te vinden, en een
     * beheerder die zijn taal omzet moet niet ineens een tweede toestel
     * krijgen.
     */
    public const INTERNAL_NAME = 'smoothentree:beheerscherm';

    /**
     * @return array{id:int, token:string} het token is hierna niet meer op te
     *         vragen; toon het meteen als QR
     */
    public function create(string $name, ?int $eventScope = null): array
    {
        global $wpdb;

        $token = Uuid::token(self::TOKEN_BYTES);

        $wpdb->insert(
            Db::table('scan_devices'),
            [
                'name' => $name,
                'token_hash' => $this->hash($token),
                'event_scope' => $eventScope,
                'created_by' => get_current_user_id(),
                'created_at' => Clock::sql(),
            ]
        );

        return ['id' => (int) $wpdb->insert_id, 'token' => $token];
    }

    /**
     * Het toestel waaronder het beheerscherm zelf gasten binnenlaat.
     *
     * Een deurverkoop die meteen binnen mag hoort in dezelfde lijst te staan
     * als de rest van de scans, anders klopt de teller aan de deur niet met de
     * cijfers achteraf. Het token wordt weggegooid: hier meldt zich nooit een
     * telefoon mee aan.
     */
    public function internalId(): int
    {
        global $wpdb;

        $table = Db::table('scan_devices');

        $id = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$table} WHERE name = %s AND revoked_at IS NULL LIMIT 1",
                self::INTERNAL_NAME
            )
        );

        return $id > 0 ? $id : $this->create(self::INTERNAL_NAME)['id'];
    }

    /**
     * Hoeveel toestellen er tegelijk aangemeld mogen zijn. Nul is onbeperkt,
     * en dat is wat de gratis versie doet. De filter bestaat zodat een add-on
     * er een grens aan kan stellen zonder dat de kern daar iets van hoeft te
     * weten.
     */
    public static function limit(): int
    {
        return max(0, (int) apply_filters('smoothentree_max_scan_devices', 0));
    }

    public function activeCount(): int
    {
        global $wpdb;

        $table = Db::table('scan_devices');

        // Het beheerscherm is geen telefoon aan de deur en telt dus niet mee.
        return (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT COUNT(*) FROM {$table} WHERE revoked_at IS NULL AND name <> %s",
                self::INTERNAL_NAME
            )
        );
    }

    public function atLimit(): bool
    {
        $limit = self::limit();

        return $limit > 0 && $this->activeCount() >= $limit;
    }

    /** @return array<string, mixed>|null */
    public function authenticate(string $token): ?array
    {
        global $wpdb;

        if ('' === $token) {
            return null;
        }

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE token_hash = %s AND revoked_at IS NULL',
                Db::table('scan_devices'),
                $this->hash($token)
            ),
            ARRAY_A
        );

        if (! is_array($row)) {
            return null;
        }

        // Bijhouden wanneer een apparaat voor het laatst van zich liet horen,
        // zodat de beheerder oude toestellen kan opruimen.
        $wpdb->update(
            Db::table('scan_devices'),
            ['last_seen_at' => Clock::sql()],
            ['id' => (int) $row['id']]
        );

        return $row;
    }

    public function revoke(int $deviceId): void
    {
        global $wpdb;

        $wpdb->update(
            Db::table('scan_devices'),
            ['revoked_at' => Clock::sql()],
            ['id' => $deviceId]
        );

        // Was het ergens hoofdscanner, dan komt die plek vrij, en de sleutel
        // van de deurtoestellen van die avonden wordt vernieuwd.
        (new Door())->deviceRevoked($deviceId);
    }

    /**
     * Een aangemeld toestel, niet ingetrokken.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $deviceId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE id = %d AND revoked_at IS NULL', Db::table('scan_devices'), $deviceId),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /** @return array<int, array<string, mixed>> */
    public function all(bool $includeRevoked = false): array
    {
        global $wpdb;

        // Het interne toestel hoort niet in de lijst met aangemelde
        // telefoons: daar heeft niemand iets aan te doen.
        $sql = 'SELECT * FROM %i WHERE name <> %s';

        if (! $includeRevoked) {
            $sql .= ' AND revoked_at IS NULL';
        }

        $sql .= ' ORDER BY id DESC';

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is hierboven uit vaste tekst gezet; alles wat varieert gaat als plaatshouder mee.
            $wpdb->prepare($sql, Db::table('scan_devices'), self::INTERNAL_NAME),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    /**
     * Hoeveel andere telefoons de afgelopen twaalf uur bij dit evenement van
     * zich lieten horen. Dat zijn de deurtelefoons van vanavond; een toestel
     * dat al weken in een la ligt telt niet mee.
     */
    public function othersActive(int $deviceId, int $eventId): int
    {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i
                  WHERE revoked_at IS NULL AND name <> %s AND id <> %d
                    AND (event_scope IS NULL OR event_scope = 0 OR event_scope = %d)
                    AND last_seen_at >= %s',
                Db::table('scan_devices'),
                self::INTERNAL_NAME,
                $deviceId,
                $eventId,
                Clock::sql(Clock::now()->modify('-12 hours'))
            )
        );
    }

    /** Mag dit apparaat bij dit evenement? */
    public function mayScan(array $device, int $eventId): bool
    {
        $scope = $device['event_scope'] ?? null;

        return null === $scope || 0 === (int) $scope || (int) $scope === $eventId;
    }

    /** De URL die je met de telefoon scant om het apparaat aan te melden. */
    public function enrollmentUrl(string $token): string
    {
        return add_query_arg('t', $token, home_url('/smoothentree/scan/'));
    }

    private function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
