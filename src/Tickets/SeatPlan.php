<?php

declare(strict_types=1);

namespace SmoothEntree\Tickets;

/**
 * De zaalindeling van een evenement: rijen met genummerde stoelen.
 *
 * Bewaard als JSON in een postmeta, net als de rest van wat de uitbater op het
 * evenementscherm invult. Een rij heeft een naam (A, B, 12), een aantal
 * stoelen, het eerste nummer, en een kaartsoort: daarmee is de rij een
 * prijsvak. Daarnaast per rij de gangpaden (na welk stoelnummer), de stoelen
 * die niet verkocht worden (techniek, pers) en de rolstoelplekken.
 *
 * De volgorde van de rijen is de volgorde in de zaal: de eerste rij zit het
 * dichtst bij het podium. Een vak (zaal, balkon) is optioneel; zonder vak is
 * het gewoon een zaal met rijen.
 *
 * Een stoel heet intern "vak|rij|nummer". Dat is de sleutel in de tabel met
 * bezette stoelen, en dus de reden dat er geen | in een naam mag.
 */
final class SeatPlan
{
    public const META = '_smoothentree_seatplan';

    /** Grenzen, zodat een tikfout geen zaal van een miljoen stoelen oplevert. */
    public const MAX_ROWS = 100;
    public const MAX_SEATS_PER_ROW = 120;

    /**
     * De indeling van een evenement, of null als het geen genummerde plaatsen
     * heeft.
     *
     * @return array{rows: array<int, array<string, mixed>>}|null
     */
    public static function forEvent(int $eventId): ?array
    {
        $raw = get_post_meta($eventId, self::META, true);

        if (! is_string($raw) || '' === $raw) {
            return null;
        }

        $plan = self::normalize(json_decode($raw, true));

        return $plan['rows'] ? $plan : null;
    }

    /** @param array{rows: array<int, array<string, mixed>>} $plan */
    public static function store(int $eventId, array $plan): void
    {
        $plan = self::normalize($plan);

        if (! $plan['rows']) {
            delete_post_meta($eventId, self::META);

            return;
        }

        // wp_slash: update_post_meta haalt de backslashes er weer af, en die
        // horen bij de JSON als een naam een aanhalingsteken bevat.
        update_post_meta($eventId, self::META, wp_slash((string) wp_json_encode($plan)));
    }

    /**
     * Maakt van wat er binnenkomt (formulier, JSON, een bewaarde indeling)
     * altijd dezelfde vorm, met alles binnen de grenzen.
     *
     * @param mixed $raw
     * @return array{rows: array<int, array{section:string, label:string, seats:int, start:int, reverse:bool, type:int, aisles:array<int,int>, blocked:array<int,int>, wheelchair:array<int,int>}>}
     */
    public static function normalize($raw): array
    {
        $rows = [];
        $seen = [];

        foreach (is_array($raw) && isset($raw['rows']) && is_array($raw['rows']) ? $raw['rows'] : [] as $row) {
            if (! is_array($row) || count($rows) >= self::MAX_ROWS) {
                continue;
            }

            $label = self::cleanName((string) ($row['label'] ?? ''), 10);
            $seats = max(0, min(self::MAX_SEATS_PER_ROW, (int) ($row['seats'] ?? 0)));

            if ('' === $label || 0 === $seats) {
                continue;
            }

            $section = self::cleanName((string) ($row['section'] ?? ''), 40);

            // Twee keer rij A in hetzelfde vak zou twee keer stoel A7 geven.
            $id = $section . '|' . $label;
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;

            $start = max(0, min(9999, (int) ($row['start'] ?? 1)));
            $numbers = range($start, $start + $seats - 1);
            $inRow = static fn ($list): array => array_values(array_intersect($numbers, self::numbers($list)));

            $rows[] = [
                'section' => $section,
                'label' => $label,
                'seats' => $seats,
                'start' => $start,
                'reverse' => ! empty($row['reverse']),
                'type' => max(0, (int) ($row['type'] ?? 0)),
                // Een gangpad na de laatste stoel is geen gangpad.
                'aisles' => array_values(array_diff($inRow($row['aisles'] ?? []), [$start + $seats - 1])),
                'blocked' => $inRow($row['blocked'] ?? []),
                'wheelchair' => array_values(array_diff($inRow($row['wheelchair'] ?? []), $inRow($row['blocked'] ?? []))),
            ];
        }

        return ['rows' => $rows];
    }

    /**
     * Stoelnummers uit wat iemand intikt: "1, 3-5 8" wordt [1, 3, 4, 5, 8].
     * Een lijst getallen mag ook.
     *
     * @param mixed $value
     * @return array<int, int>
     */
    public static function numbers($value): array
    {
        if (is_array($value)) {
            $value = implode(',', array_map(static fn ($v): string => is_scalar($v) ? (string) $v : '', $value));
        }

        $out = [];

        foreach (preg_split('/[\s,;]+/', (string) $value) ?: [] as $part) {
            if (preg_match('/^(\d{1,4})\s*-\s*(\d{1,4})$/', $part, $m)) {
                $from = (int) $m[1];
                $to = (int) $m[2];

                if ($from > $to) {
                    [$from, $to] = [$to, $from];
                }

                // Een bereik van meer dan een rij is een tikfout.
                if ($to - $from > self::MAX_SEATS_PER_ROW) {
                    continue;
                }

                foreach (range($from, $to) as $n) {
                    $out[$n] = $n;
                }
            } elseif (preg_match('/^\d{1,4}$/', $part)) {
                $out[(int) $part] = (int) $part;
            }
        }

        ksort($out);

        return array_values($out);
    }

    /** Een lijst nummers terug als tekst, met reeksen ingekort: "1-3, 7". */
    public static function numbersToText(array $numbers): string
    {
        sort($numbers);
        $parts = [];
        $runStart = null;
        $previous = null;

        foreach ($numbers as $n) {
            $n = (int) $n;

            if (null !== $previous && $n === $previous + 1) {
                $previous = $n;
                continue;
            }

            if (null !== $runStart) {
                $parts[] = $runStart === $previous ? (string) $runStart : $runStart . '-' . $previous;
            }

            $runStart = $n;
            $previous = $n;
        }

        if (null !== $runStart) {
            $parts[] = $runStart === $previous ? (string) $runStart : $runStart . '-' . $previous;
        }

        return implode(', ', $parts);
    }

    public static function key(string $section, string $row, int $number): string
    {
        return $section . '|' . $row . '|' . $number;
    }

    /**
     * Alle stoelen, rij voor rij, van links naar rechts zoals de zaal ze ziet
     * vanaf het podium bekeken.
     *
     * @param array{rows: array<int, array<string, mixed>>} $plan
     * @return array<string, array{key:string, section:string, row:string, number:int, type:int, blocked:bool, wheelchair:bool, row_index:int, pos:int, block:int}>
     */
    public static function seats(array $plan): array
    {
        $out = [];

        foreach ($plan['rows'] as $rowIndex => $row) {
            $block = 0;

            for ($pos = 0; $pos < $row['seats']; $pos++) {
                $number = $row['reverse'] ? $row['start'] + $row['seats'] - 1 - $pos : $row['start'] + $pos;
                $key = self::key($row['section'], $row['label'], $number);

                $out[$key] = [
                    'key' => $key,
                    'section' => $row['section'],
                    'row' => $row['label'],
                    'number' => $number,
                    'type' => (int) $row['type'],
                    'blocked' => in_array($number, $row['blocked'], true),
                    'wheelchair' => in_array($number, $row['wheelchair'], true),
                    'row_index' => (int) $rowIndex,
                    'pos' => $pos,
                    // Stoelen tussen twee gangpaden horen bij hetzelfde blok;
                    // een groep wordt niet over een gangpad heen verdeeld.
                    'block' => $block,
                ];

                if (in_array($number, $row['aisles'], true)) {
                    ++$block;
                }
            }
        }

        return $out;
    }

    /**
     * Hoeveel stoelen er per kaartsoort te koop zijn. Geblokkeerde stoelen
     * tellen niet mee, rolstoelplekken wel: die zijn te koop, alleen niet
     * automatisch.
     *
     * @param array{rows: array<int, array<string, mixed>>} $plan
     * @return array<int, int>
     */
    public static function capacityByType(array $plan): array
    {
        $out = [];

        foreach (self::seats($plan) as $seat) {
            if ($seat['blocked'] || $seat['type'] <= 0) {
                continue;
            }

            $out[$seat['type']] = ($out[$seat['type']] ?? 0) + 1;
        }

        return $out;
    }

    /**
     * De kaartsoorten waar een stoel bij hoort.
     *
     * @param array{rows: array<int, array<string, mixed>>}|null $plan
     * @return array<int, int>
     */
    public static function seatedTypes(?array $plan): array
    {
        if (null === $plan) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn (array $row): int => (int) $row['type'],
            $plan['rows']
        ))));
    }

    /**
     * De indeling zoals de plattegrond hem tekent: rijen met stoelen en
     * gangpaden, zonder iets over wie er zit.
     *
     * @param array{rows: array<int, array<string, mixed>>} $plan
     * @return array<int, array{section:string, label:string, seats:array<int, array{key:string, n:int, type:int, wheelchair:bool, aisle:bool}>}>
     */
    public static function forDisplay(array $plan): array
    {
        $rows = [];

        foreach (self::seats($plan) as $seat) {
            if ($seat['blocked']) {
                // Een geblokkeerde stoel staat er wel, als lege plek: anders
                // schuift de rest van de rij op en klopt de plattegrond niet
                // meer met de zaal.
                $rows[$seat['row_index']]['seats'][] = ['key' => '', 'n' => $seat['number'], 'type' => 0, 'wheelchair' => false, 'aisle' => false];
            } else {
                $rows[$seat['row_index']]['seats'][] = [
                    'key' => $seat['key'],
                    'n' => $seat['number'],
                    'type' => $seat['type'],
                    'wheelchair' => $seat['wheelchair'],
                    'aisle' => false,
                ];
            }

            $rows[$seat['row_index']]['section'] = $seat['section'];
            $rows[$seat['row_index']]['label'] = $seat['row'];

            $row = $plan['rows'][$seat['row_index']];
            if (in_array($seat['number'], $row['aisles'], true)) {
                $last = count($rows[$seat['row_index']]['seats']) - 1;
                $rows[$seat['row_index']]['seats'][$last]['aisle'] = true;
            }
        }

        return array_values($rows);
    }

    /**
     * Zet bij elke kaartsoort met stoelen het aantal op het aantal stoelen.
     * Zo blijft de gewone voorraadcontrole kloppen: een vak met 40 stoelen
     * heeft 40 kaartjes.
     *
     * @param array{rows: array<int, array<string, mixed>>} $plan
     */
    public static function syncCapacity(int $eventId, array $plan): void
    {
        $repository = new TicketTypeRepository();
        $counts = self::capacityByType($plan);

        foreach ($repository->forEvent($eventId) as $type) {
            $id = (int) $type['id'];

            if (isset($counts[$id]) && (int) ($type['capacity'] ?? -1) !== $counts[$id]) {
                $repository->update($id, ['capacity' => $counts[$id]]);
            }
        }
    }

    /**
     * Neemt de indeling mee naar een kopie van het evenement. De kaartsoorten
     * van de kopie hebben nieuwe nummers; $typeMap zegt welke welke is.
     *
     * @param array<int, int> $typeMap oud id => nieuw id
     */
    public static function copy(int $fromEventId, int $toEventId, array $typeMap): void
    {
        $plan = self::forEvent($fromEventId);

        if (null === $plan) {
            return;
        }

        foreach ($plan['rows'] as $i => $row) {
            $plan['rows'][$i]['type'] = $typeMap[(int) $row['type']] ?? 0;
        }

        self::store($toEventId, $plan);
    }

    /**
     * Haalt het scheidingsteken van de sleutel en alles wat geen naam is uit
     * een rij- of vaknaam.
     */
    private static function cleanName(string $value, int $max): string
    {
        $value = trim(str_replace('|', ' ', sanitize_text_field($value)));

        return mb_substr($value, 0, $max);
    }
}
