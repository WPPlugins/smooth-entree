<?php

declare(strict_types=1);

namespace SmoothEntree\Events;

use SmoothEntree\Jobs\Scheduler;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;

/**
 * Een avond verschuift: gasten met een kaartje laten weten.
 *
 * Afgelasten had al een mail, uitstellen en verzetten niet. Een gast die
 * niets hoort staat dan op de oude datum voor een dichte deur, of mist de
 * nieuwe. Het kaartje blijft geldig, want het hoort bij de avond en niet bij
 * de datum; de mail zegt dat (Mail\ChangedMessage).
 *
 * Wat telt als verschuiving:
 *   - de status gaat naar uitgesteld;
 *   - de aanvang verandert terwijl de avond gepland staat;
 *   - een uitgestelde avond staat weer gepland, ook op de oude datum.
 * Iets anders aanpassen (de tekst, de band, de prijs) stuurt niets.
 */
final class DateChange
{
    public const MESSAGE_META = '_smoothentree_change_message';

    /**
     * Wat er veranderde, of null als er niets te melden valt.
     *
     * @return 'postponed'|'moved'|null
     */
    public static function detect(string $oldStart, string $oldStatus, string $newStart, string $newStatus): ?string
    {
        $oldStatus = '' !== $oldStatus ? $oldStatus : 'scheduled';
        $newStatus = '' !== $newStatus ? $newStatus : 'scheduled';

        if ('postponed' === $newStatus && 'postponed' !== $oldStatus) {
            return 'postponed';
        }

        if ('scheduled' !== $newStatus) {
            return null;
        }

        if ('postponed' === $oldStatus) {
            return 'moved';
        }

        if ('' !== $oldStart && '' !== $newStart && $oldStart !== $newStart) {
            return 'moved';
        }

        return null;
    }

    /**
     * De bestellingen met nog een geldig kaartje en een adres om naar te
     * schrijven.
     *
     * @return array<int, int>
     */
    public static function guestOrders(int $eventId): array
    {
        global $wpdb;

        /** @var array<int, string>|null $ids */
        $ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT o.id
                   FROM %i o
                   INNER JOIN %i t ON t.order_id = o.id
                  WHERE o.event_id = %d
                    AND t.status = 'valid'
                    AND o.buyer_email <> ''
                    AND o.buyer_email NOT LIKE %s
                  ORDER BY o.id",
                Db::table('orders'),
                Db::table('tickets'),
                $eventId,
                '%@anon.invalid'
            )
        );

        return array_map('intval', is_array($ids) ? $ids : []);
    }

    /**
     * Zet een mail klaar voor elke gast. Geeft het aantal terug.
     *
     * De boodschap van de zaak komt bij de avond te staan en gaat zo in elke
     * mail mee. Het moment van de wijziging gaat mee in de taak, zodat een
     * taak die twee keer draait geen tweede mail stuurt (zie
     * Handlers::sendChanged).
     */
    public static function notify(int $eventId, string $message = ''): int
    {
        if ('' === trim($message)) {
            delete_post_meta($eventId, self::MESSAGE_META);
        } else {
            update_post_meta($eventId, self::MESSAGE_META, $message);
        }

        $since = Clock::sql();
        $orders = self::guestOrders($eventId);

        foreach ($orders as $orderId) {
            Scheduler::enqueue('smoothentree_send_changed', ['order_id' => $orderId, 'since' => $since]);
        }

        return count($orders);
    }
}
