<?php

declare(strict_types=1);

namespace SmoothEntree\Tickets;

use SmoothEntree\Support\Settings;

/**
 * Bewaarde zaalindelingen, om niet voor elke voorstelling de zaal opnieuw in
 * te tikken.
 *
 * Een indeling hoort bij de zaal en niet bij een evenement, dus de
 * kaartsoorten staan er bij naam in, met hun prijs, en niet met hun nummer.
 * Bij het gebruiken zoeken we per vak de kaartsoort met dezelfde naam op het
 * evenement; is die er niet, dan maken we hem aan met de bewaarde prijs.
 *
 * Een optie in plaats van een eigen tabel: een zaal heeft er een paar, niet
 * duizenden.
 */
final class SeatLayouts
{
    public const OPTION = 'smoothentree_seat_layouts';

    /** @return array<string, array{name:string, zones:array<int, array{name:string, price_cents:int, vat_rate:float}>, rows:array<int, array<string, mixed>>}> */
    public static function all(): array
    {
        $all = get_option(self::OPTION, []);

        return is_array($all) ? $all : [];
    }

    /** @return array<string, string> sleutel => naam */
    public static function names(): array
    {
        $out = [];
        foreach (self::all() as $key => $layout) {
            $out[$key] = (string) ($layout['name'] ?? $key);
        }

        asort($out, SORT_NATURAL | SORT_FLAG_CASE);

        return $out;
    }

    /**
     * Bewaart de indeling van een evenement onder een naam. Bestaat die naam
     * al, dan wordt hij overschreven: dat is "bijwerken".
     *
     * @param array{rows: array<int, array<string, mixed>>} $plan
     */
    public static function saveFromEvent(string $name, int $eventId, array $plan): void
    {
        $name = mb_substr(sanitize_text_field($name), 0, 80);
        $key = sanitize_key(sanitize_title($name));

        if ('' === $name || '' === $key) {
            return;
        }

        $types = [];
        foreach ((new TicketTypeRepository())->forEvent($eventId) as $type) {
            $types[(int) $type['id']] = $type;
        }

        $zones = [];
        $zoneIndex = [];
        $rows = [];

        foreach ($plan['rows'] as $row) {
            $typeId = (int) $row['type'];

            if (! isset($zoneIndex[$typeId]) && isset($types[$typeId])) {
                $zoneIndex[$typeId] = count($zones);
                $zones[] = [
                    'name' => (string) $types[$typeId]['name'],
                    'price_cents' => (int) $types[$typeId]['price_cents'],
                    'vat_rate' => (float) $types[$typeId]['vat_rate'],
                ];
            }

            $row['type'] = $zoneIndex[$typeId] ?? -1;
            $rows[] = $row;
        }

        $all = self::all();
        $all[$key] = ['name' => $name, 'zones' => $zones, 'rows' => $rows];

        update_option(self::OPTION, $all, false);
    }

    public static function delete(string $key): void
    {
        $all = self::all();
        unset($all[$key]);

        update_option(self::OPTION, $all, false);
    }

    /**
     * Zet een bewaarde indeling op een evenement en geeft de indeling terug,
     * met de kaartsoorten van dit evenement. Null als hij niet bestaat.
     *
     * @return array{rows: array<int, array<string, mixed>>}|null
     */
    public static function planFor(string $key, int $eventId): ?array
    {
        $layout = self::all()[$key] ?? null;

        if (! is_array($layout)) {
            return null;
        }

        $repository = new TicketTypeRepository();
        $byName = [];
        foreach ($repository->forEvent($eventId) as $type) {
            $byName[mb_strtolower((string) $type['name'])] = (int) $type['id'];
        }

        $zoneToType = [];
        foreach ((array) ($layout['zones'] ?? []) as $index => $zone) {
            $name = (string) ($zone['name'] ?? '');

            if ('' === $name) {
                continue;
            }

            $existing = $byName[mb_strtolower($name)] ?? 0;

            if (0 === $existing) {
                $existing = $repository->create(
                    [
                        'event_id' => $eventId,
                        'name' => $name,
                        'price_cents' => max(0, (int) ($zone['price_cents'] ?? 0)),
                        'vat_rate' => (float) ($zone['vat_rate'] ?? 9.0),
                        'currency' => Settings::string('currency'),
                        'sort_order' => (int) $index,
                    ]
                );
                $byName[mb_strtolower($name)] = $existing;
            }

            $zoneToType[(int) $index] = $existing;
        }

        $rows = [];
        foreach ((array) ($layout['rows'] ?? []) as $row) {
            if (! is_array($row)) {
                continue;
            }

            $row['type'] = $zoneToType[(int) ($row['type'] ?? -1)] ?? 0;
            $rows[] = $row;
        }

        return SeatPlan::normalize(['rows' => $rows]);
    }
}
