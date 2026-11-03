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

    /** Zo ver vooruit kun je zelf datums aanklikken. */
    public const PICK_MONTHS = 12;

    public const RULE_META = '_smoothentree_series_rule';
    public const SKIP_META = '_smoothentree_series_skip';

    /**
     * Wat een reeks kan zijn.
     *
     *   weekly, biweekly        elke week, om de week
     *   monthly-1 .. monthly-4  elke eerste tot vierde weekdag van de maand
     *   monthly-last            elke laatste weekdag van de maand
     *   manual                  alleen de aangeklikte datums, niets aanvullen
     *   none                    de reeks is gestopt; wat er staat blijft staan
     */
    public const RULES = ['weekly', 'biweekly', 'monthly-1', 'monthly-2', 'monthly-3', 'monthly-4', 'monthly-last', 'manual', 'none'];

    /**
     * Maakt of verlengt een wekelijkse reeks vanaf een bestaand evenement.
     * Voor WP-CLI en de proeven; het evenementscherm gebruikt apply().
     *
     * @param array{weeks?:int, interval_weeks?:int} $options
     * @return array<int, int> aangemaakte post-ID's
     */
    public function createWeekly(int $templatePostId, array $options = []): array
    {
        $rule = 2 === (int) ($options['interval_weeks'] ?? 1) ? 'biweekly' : 'weekly';
        $weeks = max(1, (int) ($options['weeks'] ?? self::HORIZON_WEEKS));
        $start = self::localStart($templatePostId);

        if (null === $start) {
            return [];
        }

        $until = Clock::now()->setTimezone(Clock::siteTimezone())->modify(sprintf('+%d weeks', $weeks));

        return $this->apply($templatePostId, $rule, self::datesFor($rule, $start, $until), []);
    }

    /**
     * Wat het evenementscherm opslaat: de regel, de aangeklikte datums, en de
     * datums die de regel voorstelde maar die iemand wegklikte.
     *
     * Alleen de aangeklikte datums worden gemaakt. Eerder maakte elke keer
     * opslaan de hele reeks opnieuw aan tot de horizon, en kwam een avond die
     * je had weggegooid (kerstavond, de zaal verhuurd) gewoon terug.
     *
     * @param array<int, string> $dates Y-m-d, plaatselijke tijd
     * @param array<int, string> $skip  Y-m-d, plaatselijke tijd
     * @return array<int, int> aangemaakte post-ID's
     */
    public function apply(int $postId, string $rule, array $dates, array $skip): array
    {
        $rule = in_array($rule, self::RULES, true) ? $rule : 'none';
        $dates = self::cleanDates($dates);
        $skip = self::cleanDates($skip);

        $seriesId = (string) get_post_meta($postId, '_smoothentree_series_id', true);

        if ('' === $seriesId) {
            // Nog geen reeks, en niets om er een van te maken.
            if ('none' === $rule || ('manual' === $rule && [] === $dates)) {
                return [];
            }

            $seriesId = Uuid::v4();
            update_post_meta($postId, '_smoothentree_series_id', $seriesId);
            (new EventTable())->syncFromPost($postId);
        }

        // De regel en de overgeslagen datums horen bij de hele reeks. De
        // dagelijkse taak leest ze van de laatste avond, dus ze staan op elke.
        foreach ($this->postsInSeries($seriesId, $postId) as $id) {
            update_post_meta($id, self::RULE_META, $rule);
            update_post_meta($id, self::SKIP_META, implode(',', $skip));
        }

        return $this->createOccurrences($postId, $seriesId, $dates);
    }

    /**
     * Vult alle bestaande reeksen aan tot de horizon, volgens hun regel.
     * Draait dagelijks, zodat de agenda altijd een kwartaal vooruit staat
     * zonder dat iemand daaraan hoeft te denken.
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

        $until = Clock::now()->setTimezone(Clock::siteTimezone())->modify(sprintf('+%d weeks', self::HORIZON_WEEKS));
        $created = 0;

        foreach (is_array($seriesIds) ? $seriesIds : [] as $seriesId) {
            $last = $this->lastInSeries($seriesId);

            if (null === $last) {
                continue;
            }

            $lastId = (int) $last['post_id'];

            // Reeksen van voor 0.3.0 hebben geen regel: die waren wekelijks.
            $rule = (string) get_post_meta($lastId, self::RULE_META, true);
            $rule = '' === $rule ? 'weekly' : $rule;

            if (in_array($rule, ['manual', 'none'], true)) {
                continue;
            }

            $start = self::localStart($lastId);

            if (null === $start) {
                continue;
            }

            $skip = self::cleanDates(explode(',', (string) get_post_meta($lastId, self::SKIP_META, true)));
            $dates = array_values(array_diff(self::datesFor($rule, $start, $until), $skip));

            $created += count($this->createOccurrences($lastId, $seriesId, $dates));
        }

        return $created;
    }

    /**
     * De datums die een regel voorstelt na $start, tot en met $until, als
     * Y-m-d in plaatselijke tijd.
     *
     * Weken tellen in plaatselijke tijd, niet in UTC. Een cafe met elke
     * zondag om vier uur muziek programmeert een seizoen vooruit, en eind
     * oktober gaat de klok een uur terug. Telde je de weken bij de UTC-tijd
     * op, dan bleef die staan en verschoof de plaatselijke tijd mee: vanaf de
     * laatste zondag van oktober stond de hele winter op drie uur. PHP houdt
     * bij het optellen van weken op een tijd met tijdzone de kloktijd vast.
     *
     * @return array<int, string>
     */
    public static function datesFor(string $rule, \DateTimeImmutable $start, \DateTimeImmutable $until): array
    {
        $tz = Clock::siteTimezone();
        $start = $start->setTimezone($tz);
        $until = $until->setTimezone($tz);
        $dates = [];

        if ('weekly' === $rule || 'biweekly' === $rule) {
            $step = 'weekly' === $rule ? 1 : 2;
            $cursor = $start;

            for ($i = 0; $i < 120; $i++) {
                $cursor = $cursor->modify(sprintf('+%d weeks', $step));

                if ($cursor > $until) {
                    break;
                }

                $dates[] = $cursor->format('Y-m-d');
            }

            return $dates;
        }

        if (1 !== preg_match('/^monthly-(1|2|3|4|last)$/', $rule, $match)) {
            return [];
        }

        $weekday = (int) $start->format('N');
        $year = (int) $start->format('Y');
        $month = (int) $start->format('n');

        for ($i = 0; $i < 36; $i++) {
            ++$month;
            if ($month > 12) {
                $month = 1;
                ++$year;
            }

            $day = self::nthWeekday($year, $month, $weekday, $match[1]);
            $candidate = new \DateTimeImmutable(sprintf('%04d-%02d-%02d %s', $year, $month, $day, $start->format('H:i')), $tz);

            if ($candidate > $until) {
                break;
            }

            $dates[] = $candidate->format('Y-m-d');
        }

        return $dates;
    }

    /**
     * De dag van de maand van de zoveelste weekdag (1 = maandag), of van de
     * laatste.
     *
     * @param '1'|'2'|'3'|'4'|'last' $which
     */
    public static function nthWeekday(int $year, int $month, int $weekday, string $which): int
    {
        $first = new \DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month), new \DateTimeZone('UTC'));
        $day = 1 + (($weekday - (int) $first->format('N') + 7) % 7);

        if ('last' === $which) {
            $days = (int) $first->format('t');

            while ($day + 7 <= $days) {
                $day += 7;
            }

            return $day;
        }

        return $day + 7 * (max(1, min(4, (int) $which)) - 1);
    }

    /**
     * Welke maandregels bij deze datum horen: de hoeveelste weekdag het is,
     * en of het ook de laatste van de maand is. De tweede donderdag van een
     * maand met vier donderdagen is beide niet; de 29e is altijd de laatste.
     *
     * @return array<int, string>
     */
    public static function monthlyRulesFor(\DateTimeImmutable $start): array
    {
        $day = (int) $start->format('j');
        $nth = intdiv($day - 1, 7) + 1;
        $rules = [];

        if ($nth <= 4) {
            $rules[] = 'monthly-' . $nth;
        }

        if ($day + 7 > (int) $start->format('t')) {
            $rules[] = 'monthly-last';
        }

        return $rules;
    }

    /** De aanvang van een avond in plaatselijke tijd, of null. */
    public static function localStart(int $postId): ?\DateTimeImmutable
    {
        $start = Clock::localToUtc((string) get_post_meta($postId, '_smoothentree_start', true));

        return null === $start ? null : $start->setTimezone(Clock::siteTimezone());
    }

    /**
     * Alleen echte datums, elk een keer, op volgorde.
     *
     * @param array<int|string, mixed> $dates
     * @return array<int, string>
     */
    public static function cleanDates(array $dates): array
    {
        $clean = [];

        foreach ($dates as $date) {
            $date = trim((string) $date);

            if (1 === preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                $clean[$date] = true;
            }
        }

        $clean = array_keys($clean);
        sort($clean);

        return $clean;
    }

    /**
     * De datums (plaatselijk) waarop deze reeks al een avond heeft.
     *
     * @return array<int, string>
     */
    public function existingDatesFor(string $seriesId): array
    {
        $dates = [];

        foreach ($this->existingStartsFor($seriesId) as $startUtc) {
            $local = Clock::utcToLocal($startUtc);

            if (null !== $local) {
                $dates[] = $local->format('Y-m-d');
            }
        }

        return $dates;
    }

    /**
     * Maakt een avond op elke datum die nog niet in de reeks staat, op de
     * kloktijd van het sjabloon. Datums in het verleden of verder dan
     * PICK_MONTHS vooruit slaan we over.
     *
     * @param array<int, string> $dates
     * @return array<int, int>
     */
    private function createOccurrences(int $templatePostId, string $seriesId, array $dates): array
    {
        $template = get_post($templatePostId);
        $start = self::localStart($templatePostId);

        if (! $template instanceof \WP_Post || null === $start || ! $dates) {
            return [];
        }

        $durationMinutes = null;
        $end = Clock::localToUtc((string) get_post_meta($templatePostId, '_smoothentree_end', true));
        if (null !== $end) {
            $durationMinutes = (int) round(($end->getTimestamp() - $start->getTimestamp()) / 60);
        }

        $ticketTypes = (new TicketTypeRepository())->forEvent($templatePostId);
        $existing = $this->existingDatesFor($seriesId);
        $tz = Clock::siteTimezone();
        $utc = new \DateTimeZone('UTC');
        $now = Clock::now();
        $limit = $now->modify(sprintf('+%d months', self::PICK_MONTHS));
        $created = [];

        foreach (self::cleanDates($dates) as $date) {
            if (in_array($date, $existing, true)) {
                continue;
            }

            $moment = (new \DateTimeImmutable($date . ' ' . $start->format('H:i'), $tz))->setTimezone($utc);

            if ($moment < $now || $moment > $limit) {
                continue;
            }

            $created[] = $this->createOccurrence($template, $seriesId, $moment, $durationMinutes, $ticketTypes);
            $existing[] = $date;
        }

        return array_values(array_filter($created));
    }

    /**
     * De avonden van een reeks, plus de avond die nu wordt opgeslagen (die
     * staat er misschien nog niet in de tabel).
     *
     * @return array<int, int>
     */
    private function postsInSeries(string $seriesId, int $postId): array
    {
        global $wpdb;

        /** @var array<int, string>|null $ids */
        $ids = $wpdb->get_col(
            $wpdb->prepare('SELECT post_id FROM %i WHERE series_id = %s', Db::table('events'), $seriesId)
        );

        $ids = array_map('intval', is_array($ids) ? $ids : []);
        $ids[] = $postId;

        return array_values(array_unique($ids));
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

        foreach ([self::RULE_META, self::SKIP_META] as $key) {
            $value = (string) get_post_meta($template->ID, $key, true);
            if ('' !== $value) {
                update_post_meta($postId, $key, $value);
            }
        }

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
        $typeMap = [];
        foreach ($ticketTypes as $type) {
            $typeMap[(int) $type['id']] = $repository->create(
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

        // Elke avond van de reeks dezelfde zaal, met lege stoelen.
        \SmoothEntree\Tickets\SeatPlan::copy($template->ID, $postId, $typeMap);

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
