<?php

declare(strict_types=1);

namespace SmoothEntree\Import;

/**
 * Wat een import gedaan heeft (of zou doen). Elke importer geeft dit terug,
 * ook in droogloopmodus, zodat het beheerscherm en WP-CLI hetzelfde overzicht
 * kunnen tonen.
 */
final class ImportReport
{
    /** @var array<int, string> */
    public array $warnings = [];

    /** @var array<int, string> */
    public array $errors = [];

    /** @var array<string, int> */
    public array $counts = [];

    /** @var array<int, array<string, mixed>> */
    public array $samples = [];

    public function __construct(
        public readonly string $source,
        public readonly bool $dryRun,
    ) {
    }

    public function count(string $key, int $by = 1): void
    {
        $this->counts[$key] = ($this->counts[$key] ?? 0) + $by;
    }

    /**
     * De sleutels hierboven zijn vast, zodat een droogloop en een echte run
     * te vergelijken zijn, ook als de taal van de site tussendoor verandert.
     * De naam die iemand ziet komt pas bij het tonen.
     */
    public static function label(string $key): string
    {
        return match ($key) {
            'events' => __('Events', 'smooth-entree'),
            'events_skipped' => __('Events skipped', 'smooth-entree'),
            'events_converted' => __('Events converted', 'smooth-entree'),
            'events_stock_repaired' => __('Events with repaired stock', 'smooth-entree'),
            'ticket_types' => __('Ticket types', 'smooth-entree'),
            'ticket_types_without_event' => __('Ticket types without an event', 'smooth-entree'),
            'ticket_types_skipped_existing' => __('Ticket types skipped (already present)', 'smooth-entree'),
            'orders' => __('Orders', 'smooth-entree'),
            'orders_imported' => __('Orders imported', 'smooth-entree'),
            'orders_skipped_incomplete' => __('Orders skipped (not completed)', 'smooth-entree'),
            'orders_skipped_existing' => __('Orders skipped (already present)', 'smooth-entree'),
            'orders_without_attendees' => __('Orders without attendees', 'smooth-entree'),
            'tickets' => __('Tickets', 'smooth-entree'),
            default => $key,
        };
    }

    public function warn(string $message): void
    {
        if (! in_array($message, $this->warnings, true)) {
            $this->warnings[] = $message;
        }
    }

    public function fail(string $message): void
    {
        $this->errors[] = $message;
    }

    /** @param array<string, mixed> $row */
    public function sample(array $row): void
    {
        if (count($this->samples) < 5) {
            $this->samples[] = $row;
        }
    }

    public function total(): int
    {
        return array_sum($this->counts);
    }

    public function summary(): string
    {
        if (! $this->counts) {
            return __('Nothing found to import.', 'smooth-entree');
        }

        $parts = [];
        foreach ($this->counts as $key => $value) {
            $parts[] = sprintf('%s: %d', self::label((string) $key), $value);
        }

        return implode(', ', $parts);
    }
}
