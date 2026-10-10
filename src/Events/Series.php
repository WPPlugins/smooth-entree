<?php

declare(strict_types=1);

namespace SmoothEntree\Events;

use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;
use SmoothEntree\Support\Uuid;
use SmoothEntree\Tickets\TicketTypeRepository;

/**
 * Terugkerende avonden: elke zondag live muziek, elke eerste donderdag open
 * podium.
 *
 * Bewust losse posts en geen virtuele herhalingen. Een virtuele reeks is
 * elegant tot iemand van een van de avonden een andere titel, een andere band
 * of een andere prijs wil, en dat wil iedereen binnen twee weken. Losse posts
 * betekenen ook dat elk optreden zijn eigen pagina met eigen SEO heeft, wat
 * voor een cafe met wekelijkse muziek het halve verkoopverhaal is.
 *
 * De reeks loopt tot een horizon vooruit; een dagelijkse taak vult aan.
 */
final class Series
{
    public const HORIZON_WEEKS = 12;

    /**
     * Maakt of verlengt een wekelijkse reeks vanaf een bestaand evenement.
     *
     * @param array{weekday?:int, time?:string, weeks?:int, interval_weeks?:int} $options
     * @return array<int, int> aangemaakte post-ID's
     */
    public function createWeekly(int $templatePostId, array $options = []): array
    {
        $template = get_post($templatePostId);

        if (! $template instanceof \WP_Post || PostType::POST_TYPE !== $template->post_type) {
            return [];
        }

        $seriesId = (string) get_post_meta($templatePostId, '_smoothentree_series_id', true);

        if ('' === $seriesId) {
            $seriesId = Uuid::v4();
            update_post_meta($templatePostId, '_smoothentree_series_id', $seriesId);
            (new EventTable())->syncFromPost($templatePostId);
        }

        $weeks = max(1, (int) ($options['weeks'] ?? self::HORIZON_WEEKS));
        $intervalWeeks = max(1, (int) ($options['interval_weeks'] ?? 1));

        return $this->fill($seriesId, $templatePostId, $weeks, $intervalWeeks);
    }

    /**
     * Vult alle bestaande reeksen aan tot de horizon. Draait dagelijks, zodat
     * de agenda altijd een kwartaal vooruit staat zonder dat iemand daaraan
     * hoeft te denken.
     */
    public function extendAll(): int
    {
        global $wpdb;

        /** @var array<int, string>|null $seriesIds */
        $seriesIds = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT series_id FROM %i WHERE series_id IS NOT NULL AND series_id <> ''",
                Db::table('events')
            )
        );

        $created = 0;

        foreach (is_array($seriesIds) ? $seriesIds : [] as $seriesId) {
            $last = $this->lastInSeries($seriesId);

            if (null === $last) {
                continue;
            }

            $created += count($this->fill($seriesId, (int) $last['post_id'], self::HORIZON_WEEKS, 1));
        }

        return $created;
    }

    /**
     * @return array<int, int>
     */
    private function fill(string $seriesId, int $templatePostId, int $weeks, int $intervalWeeks): array
    {
        $template = get_post($templatePostId);

        if (! $template instanceof \WP_Post) {
            return [];
        }

        $startMeta = (string) get_post_meta($templatePostId, '_smoothentree_start', true);
        $start = Clock::localToUtc($startMeta);

        if (null === $start) {
            return [];
        }

        $endMeta = (string) get_post_meta($templatePostId, '_smoothentree_end', true);
        $durationMinutes = null;
        $end = Clock::localToUtc($endMeta);
        if (null !== $end) {
            $durationMinutes = (int) round(($end->getTimestamp() - $start->getTimestamp()) / 60);
        }

        $ticketTypes = (new TicketTypeRepository())->forEvent($templatePostId);
        $existing = $this->existingStartsFor($seriesId);
        $horizon = Clock::now()->modify(sprintf('+%d weeks', $weeks));
        $created = [];

        /*
         * Weken optellen in plaatselijke tijd, niet in UTC.
         *
         * Een cafe met elke zondag om vier uur muziek programmeert een seizoen
         * vooruit, en eind oktober gaat de klok een uur terug. Telde je de
         * weken bij de UTC-tijd op, dan bleef die staan en verschoof de
         * plaatselijke tijd mee: vanaf de laatste zondag van oktober stond de
         * hele winter op drie uur. Dat merkt niemand tot de eerste gast een uur
         * te laat binnenkomt, of een uur te vroeg voor een dichte deur staat.
         *
         * PHP houdt bij het optellen van weken op een tijd met tijdzone de
         * kloktijd vast en verzet de offset. Precies wat je wilt: het blijft
         * vier uur 's middags, ook als dat een uur later in UTC valt.
         */
        $cursor = $start->setTimezone(Clock::siteTimezone());
        $utc = new \DateTimeZone('UTC');

        while (true) {
            $cursor = $cursor->modify(sprintf('+%d weeks', $intervalWeeks));
            $moment = $cursor->setTimezone($utc);

            if ($moment > $horizon) {
                break;
            }

            if ($moment < Clock::now()) {
                continue;
            }

            $key = Clock::sql($moment);
            if (in_array($key, $existing, true)) {
                continue;
            }

            $created[] = $this->createOccurrence(
                $template,
                $seriesId,
                $moment,
                $durationMinutes,
                $ticketTypes
            );
            $existing[] = $key;
        }

        return array_values(array_filter($created));
    }

    /**
     * @param array<int, array<string, mixed>> $ticketTypes
     */
    private function createOccurrence(
        \WP_Post $template,
        string $seriesId,
        \DateTimeImmutable $startUtc,
        ?int $durationMinutes,
        array $ticketTypes
    ): int {
        $local = $startUtc->setTimezone(Clock::siteTimezone());

        $postId = (int) wp_insert_post(
            [
                'post_type' => PostType::POST_TYPE,
                'post_status' => 'publish',
                'post_title' => $template->post_title,
                'post_content' => $template->post_content,
                'post_excerpt' => $template->post_excerpt,
                'post_author' => $template->post_author,
            ]
        );

        if ($postId <= 0) {
            return 0;
        }

        update_post_meta($postId, '_smoothentree_start', $local->format('Y-m-d H:i'));

        if (null !== $durationMinutes) {
            update_post_meta(
                $postId,
                '_smoothentree_end',
                $local->modify(sprintf('+%d minutes', $durationMinutes))->format('Y-m-d H:i')
            );
        }

        update_post_meta($postId, '_smoothentree_series_id', $seriesId);
        update_post_meta($postId, '_smoothentree_status', 'scheduled');

        $capacity = get_post_meta($template->ID, '_smoothentree_capacity', true);
        if ('' !== $capacity) {
            update_post_meta($postId, '_smoothentree_capacity', (int) $capacity);
        }

        // Elke week dezelfde avond, dus ook dezelfde aanwijzing in de mail
        // (welke ingang, wat aan te trekken).
        $mailNote = (string) get_post_meta($template->ID, '_smoothentree_mail_note', true);
        if ('' !== $mailNote) {
            update_post_meta($postId, '_smoothentree_mail_note', $mailNote);
        }

        $thumbnail = get_post_thumbnail_id($template->ID);
        if ($thumbnail) {
            set_post_thumbnail($postId, $thumbnail);
        }

        $terms = wp_get_object_terms($template->ID, PostType::TAXONOMY, ['fields' => 'ids']);
        if (! is_wp_error($terms) && $terms) {
            wp_set_object_terms($postId, $terms, PostType::TAXONOMY, false);
        }

        $repository = new TicketTypeRepository();
        foreach ($ticketTypes as $type) {
            $repository->create(
                [
                    'event_id' => $postId,
                    'name' => (string) $type['name'],
                    'description' => $type['description'],
                    'price_cents' => (int) $type['price_cents'],
                    'currency' => (string) $type['currency'],
                    'vat_rate' => (float) $type['vat_rate'],
                    'capacity' => null === $type['capacity'] ? null : (int) $type['capacity'],
                    'min_per_order' => (int) $type['min_per_order'],
                    'max_per_order' => (int) $type['max_per_order'],
                    'visibility' => (string) $type['visibility'],
                    'fields_json' => $type['fields_json'],
                    'sort_order' => (int) $type['sort_order'],
                ]
            );
        }

        (new EventTable())->syncFromPost($postId);

        return $postId;
    }

    /** @return array<int, string> */
    private function existingStartsFor(string $seriesId): array
    {
        global $wpdb;

        /** @var array<int, string>|null $starts */
        $starts = $wpdb->get_col(
            $wpdb->prepare(
                'SELECT start_utc FROM %i WHERE series_id = %s',
                Db::table('events'),
                $seriesId
            )
        );

        return is_array($starts) ? $starts : [];
    }

    /** @return array<string, mixed>|null */
    private function lastInSeries(string $seriesId): ?array
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE series_id = %s ORDER BY start_utc DESC LIMIT 1',
                Db::table('events'),
                $seriesId
            ),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }
}
