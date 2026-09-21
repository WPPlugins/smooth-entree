<?php

declare(strict_types=1);

namespace SmoothEntree\Events;

use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;

/**
 * De spiegeltabel naast het custom post type.
 *
 * Waarom niet gewoon postmeta: een agenda die op datum sorteert en filtert
 * wordt met meta_query een join-orgie, en de capaciteitsteller op
 * evenementniveau moet atomair op te hogen zijn. Beide kan postmeta niet.
 *
 * De tabel is volledig afgeleid: hij is met rebuildAll() opnieuw te maken uit
 * de posts. Dat is bewust, zodat een fout hier nooit gegevensverlies is.
 */
final class EventTable
{
    public function register(): void
    {
        add_action('save_post_' . PostType::POST_TYPE, [$this, 'syncFromPost'], 20, 1);
        add_action('deleted_post', [$this, 'removeForPost'], 10, 2);
        add_action('trashed_post', [$this, 'onTrashed'], 10, 1);
        add_action('untrashed_post', [$this, 'syncFromPost'], 10, 1);
    }

    public function syncFromPost(int $postId): void
    {
        if (wp_is_post_revision($postId) || wp_is_post_autosave($postId)) {
            return;
        }

        if (PostType::POST_TYPE !== get_post_type($postId)) {
            return;
        }

        $start = Clock::localToUtc((string) get_post_meta($postId, '_smoothentree_start', true));

        // Zonder begintijd is er niets te agenderen. De rij blijft dan weg,
        // en de beheerder ziet in het metabox-scherm dat de datum ontbreekt.
        if (null === $start) {
            $this->removeForPost($postId);

            return;
        }

        $end = Clock::localToUtc((string) get_post_meta($postId, '_smoothentree_end', true));
        $doors = Clock::localToUtc((string) get_post_meta($postId, '_smoothentree_doors', true));
        $capacityMeta = get_post_meta($postId, '_smoothentree_capacity', true);
        $status = (string) get_post_meta($postId, '_smoothentree_status', true);
        $seriesId = (string) get_post_meta($postId, '_smoothentree_series_id', true);

        $this->upsert(
            $postId,
            [
                'start_utc' => Clock::sql($start),
                'end_utc' => null === $end ? null : Clock::sql($end),
                'doors_utc' => null === $doors ? null : Clock::sql($doors),
                'timezone' => Clock::siteTimezone()->getName(),
                'series_id' => '' === $seriesId ? null : $seriesId,
                'status' => array_key_exists($status, PostType::statuses()) ? $status : 'scheduled',
                'capacity' => ('' === $capacityMeta || null === $capacityMeta) ? null : (int) $capacityMeta,
            ]
        );
    }

    /**
     * Werkt de afgeleide velden bij zonder de tellers aan te raken. De tellers
     * horen alleen bij Inventory: als deze functie ze zou overschrijven, kan
     * een beheerder die tijdens de verkoop op Bijwerken klikt de voorraad
     * terugzetten.
     *
     * @param array<string, mixed> $data
     */
    public function upsert(int $postId, array $data): void
    {
        global $wpdb;

        $table = Db::table('events');
        $now = Clock::sql();

        $exists = (int) $wpdb->get_var(
            $wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE post_id = %d", $postId)
        );

        $data['updated_at'] = $now;

        if ($exists > 0) {
            $wpdb->update($table, $data, ['post_id' => $postId]);

            return;
        }

        $wpdb->insert(
            $table,
            array_merge(
                $data,
                [
                    'post_id' => $postId,
                    'sold' => 0,
                    'reserved' => 0,
                ]
            )
        );
    }

    public function onTrashed(int $postId): void
    {
        if (PostType::POST_TYPE !== get_post_type($postId)) {
            return;
        }

        // Bij prullenbak alleen uit de agenda halen, niet verwijderen: de
        // orders die eraan hangen moeten leesbaar blijven.
        global $wpdb;
        $wpdb->update(
            Db::table('events'),
            ['status' => 'cancelled', 'updated_at' => Clock::sql()],
            ['post_id' => $postId]
        );
    }

    public function removeForPost(int $postId, ?\WP_Post $post = null): void
    {
        global $wpdb;

        if (null !== $post && PostType::POST_TYPE !== $post->post_type) {
            return;
        }

        $wpdb->delete(Db::table('events'), ['post_id' => $postId]);
    }

    /** @return array<string, mixed>|null */
    public static function find(int $postId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare('SELECT * FROM %i WHERE post_id = %d', Db::table('events'), $postId),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * Bouwt de hele tabel opnieuw op uit de posts, en telt daarna de tellers
     * opnieuw uit de kaartjes. Knop in het healthscherm.
     */
    public static function rebuildAll(): int
    {
        $ids = get_posts(
            [
                'post_type' => PostType::POST_TYPE,
                'post_status' => ['publish', 'draft', 'private', 'future', 'pending'],
                'numberposts' => -1,
                'fields' => 'ids',
            ]
        );

        $table = new self();
        foreach ($ids as $id) {
            $table->syncFromPost((int) $id);
        }

        // Tellers hertellen: sold uit betaalde kaartjes, reserved uit
        // openstaande reserveringen. Zit in Inventory, want daar hoort alles
        // wat met voorraad te maken heeft.
        \SmoothEntree\Tickets\Inventory::recount();

        return count($ids);
    }
}
