<?php

declare(strict_types=1);

namespace SmoothEntree\Events;

use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Settings;

/**
 * Een avond in de agenda van de gast.
 *
 * Waarom: een kaartje van zes euro is snel gekocht en net zo snel vergeten.
 * Wie het in zijn telefoonagenda zet komt ook echt, en dat scheelt lege stoelen
 * op een zondagmiddag.
 *
 * Een los .ics-bestand en geen abonnement: dit is de avond waarvoor de gast een
 * kaartje heeft, niet de hele agenda van het cafe. Een feed van alle avonden
 * kan later, maar die hoort dan op de agendapagina en niet bij een bestelling.
 */
final class IcsRoute
{
    public const QUERY_VAR = 'smoothentree-ics';

    private const RULES_VERSION = 2;
    private const OPTION_VERSION = 'smoothentree_ics_rewrite_version';

    public function register(): void
    {
        add_action('init', [$this, 'addRewrite']);
        add_filter('query_vars', [$this, 'addQueryVar']);
        add_action('template_redirect', [$this, 'maybeRender'], 0);
        add_action('init', [$this, 'flushIfStale'], 99);
    }

    public function addRewrite(): void
    {
        add_rewrite_rule('^smoothentree/agenda/([0-9]+)\.ics$', 'index.php?' . self::QUERY_VAR . '=$matches[1]', 'top');
        add_rewrite_rule('^smoothentree/agenda\.ics$', 'index.php?' . self::QUERY_VAR . '=alles', 'top');
    }

    public function flushIfStale(): void
    {
        if ((int) get_option(self::OPTION_VERSION, 0) === self::RULES_VERSION) {
            return;
        }

        flush_rewrite_rules(false);
        update_option(self::OPTION_VERSION, self::RULES_VERSION, true);
    }

    /** @param array<int, string> $vars */
    public function addQueryVar(array $vars): array
    {
        $vars[] = self::QUERY_VAR;

        return $vars;
    }

    /** Het adres van het agendabestand voor deze avond. */
    public static function url(int $eventId): string
    {
        return home_url('/smoothentree/agenda/' . $eventId . '.ics');
    }

    /** Het adres van de hele agenda, om op te abonneren. */
    public static function feedUrl(): string
    {
        return home_url('/smoothentree/agenda.ics');
    }

    /**
     * De hele agenda in een bestand, om op te abonneren.
     *
     * Een vaste sleutel per avond zorgt dat een agenda die dit elke dag
     * ophaalt wijzigingen bijwerkt in plaats van dubbele afspraken maakt, en
     * dat een afgelaste avond op geannuleerd komt te staan.
     */
    public static function feed(int $limit = 60): string
    {
        $route = new self();
        $blokken = [];

        foreach (EventQuery::upcoming(['limit' => $limit]) as $event) {
            $eventId = (int) $event['post_id'];
            $start = Clock::utcToLocal((string) $event['start_utc']);

            if (null === $start) {
                continue;
            }

            $end = null !== ($event['end_utc'] ?? null)
                ? Clock::utcToLocal((string) $event['end_utc'])
                : $start->modify('+3 hours');

            $blokken[] = $route->vevent($eventId, $event, $start, $end);
        }

        return $route->wrap(implode("\r\n", $blokken));
    }

    /**
     * Het agendabestand als tekst, of null als er niets te tonen valt.
     *
     * Apart van het afhandelen van het verzoek, zodat het na te rekenen is
     * zonder de server zichzelf te laten aanroepen: in een container is
     * localhost een ander adres dan buiten.
     */
    public static function body(int $eventId): ?string
    {
        $event = EventTable::find($eventId);
        $post = get_post($eventId);

        if (null === $event || null === $post || 'publish' !== $post->post_status) {
            return null;
        }

        $start = Clock::utcToLocal((string) $event['start_utc']);

        if (null === $start) {
            return null;
        }

        $end = null !== ($event['end_utc'] ?? null)
            ? Clock::utcToLocal((string) $event['end_utc'])
            : $start->modify('+3 hours');

        return (new self())->build($eventId, $event, $start, $end);
    }

    public function maybeRender(): void
    {
        $wat = (string) get_query_var(self::QUERY_VAR);

        if ('' === $wat) {
            return;
        }

        if ('alles' === $wat) {
            $this->send(self::feed(), __('calendar', 'smooth-entree'));
        }

        $eventId = (int) $wat;

        if ($eventId <= 0) {
            return;
        }

        $ics = self::body($eventId);

        if (null === $ics) {
            status_header(404);
            exit;
        }

        $this->send($ics, (string) get_the_title($eventId));
    }

    /** Het bestand wegsturen en klaar. */
    private function send(string $ics, string $naam): void
    {
        status_header(200);
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . sanitize_title($naam) . '.ics"');
        // Voor agenda's, niet voor zoekmachines: een crawler die per avond
        // ook het agendabestand ophaalt, belast de server voor niets.
        header('X-Robots-Tag: noindex, nofollow');
        nocache_headers();

        // Een agendabestand is geen HTML: het gaat als download naar buiten,
        // op dezelfde manier als de CSV-export. De tekst erin is per veld al
        // ontsnapt volgens de regels van iCalendar (zie escape()).
        $out = fopen('php://output', 'w');

        if (false !== $out) {
            // phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output is de uitvoer naar de browser en geen bestand op de schijf.
            fwrite($out, $ics);
            fclose($out);
            // phpcs:enable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fclose
        }

        exit;
    }

    /**
     * @param array<string, mixed> $event
     */
    private function build(int $eventId, array $event, \DateTimeImmutable $start, \DateTimeImmutable $end): string
    {
        return $this->wrap($this->vevent($eventId, $event, $start, $end));
    }

    /** De omslag om een of meer afspraken heen. */
    private function wrap(string $inhoud): string
    {
        $venue = (string) Settings::get('venue_name', get_bloginfo('name'));

        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//' . $this->escape($venue) . '//SmoothEntree//NL',
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:' . $this->escape($venue),
        ];

        // Agenda's willen CRLF, ook op een server die dat verder nergens doet.
        return implode("\r\n", array_map([$this, 'fold'], $lines))
            . "\r\n" . $inhoud . "\r\n"
            . 'END:VCALENDAR' . "\r\n";
    }

    /** @param array<string, mixed> $event */
    private function vevent(int $eventId, array $event, \DateTimeImmutable $start, \DateTimeImmutable $end): string
    {
        $venue = (string) Settings::get('venue_name', get_bloginfo('name'));
        $cancelled = 'cancelled' === ($event['status'] ?? '');

        $lines = [
            'BEGIN:VEVENT',
            // Vast per avond, zodat een tweede download de afspraak bijwerkt in
            // plaats van er een tweede naast te zetten.
            'UID:smoothentree-' . $eventId . '@' . wp_parse_url(home_url(), PHP_URL_HOST),
            'DTSTAMP:' . gmdate('Ymd\THis\Z'),
            'DTSTART:' . $start->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z'),
            'DTEND:' . $end->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z'),
            'SUMMARY:' . $this->escape((string) get_the_title($eventId)),
            'LOCATION:' . $this->escape($venue),
            'URL:' . $this->escape((string) get_permalink($eventId)),
            'DESCRIPTION:' . $this->escape($this->description($eventId, $event)),
            // Een afgelaste avond blijft in de agenda staan maar dan doorgehaald,
            // zodat de gast ziet dat het niet doorgaat in plaats van dat de
            // afspraak stilletjes verdwijnt.
            'STATUS:' . ($cancelled ? 'CANCELLED' : 'CONFIRMED'),
            'END:VEVENT',
        ];

        return implode("\r\n", array_map([$this, 'fold'], $lines));
    }

    /** @param array<string, mixed> $event */
    private function description(int $eventId, array $event): string
    {
        $parts = [];

        $doors = null !== ($event['doors_utc'] ?? null) ? Clock::utcToLocal((string) $event['doors_utc']) : null;

        if (null !== $doors) {
            $parts[] = sprintf(
                /* translators: %s: time the doors open */
                __('Doors open at %s.', 'smooth-entree'),
                wp_date('H:i', $doors->getTimestamp())
            );
        }

        $excerpt = trim(wp_strip_all_tags((string) get_the_excerpt($eventId)));

        if ('' !== $excerpt) {
            $parts[] = $excerpt;
        }

        $parts[] = (string) get_permalink($eventId);

        return implode(' ', $parts);
    }

    /**
     * Tekst zoals RFC 5545 het wil: komma's, puntkomma's en backslashes
     * ontsnappen, en nieuwe regels als \n.
     */
    private function escape(string $value): string
    {
        return str_replace(
            ['\\', ';', ',', "\r\n", "\n"],
            ['\\\\', '\\;', '\\,', '\\n', '\\n'],
            $value
        );
    }

    /**
     * Regels langer dan 75 tekens omvouwen. Outlook is daar streng in en laat
     * anders de rest van het bestand vallen.
     *
     * Tellen in bytes en knippen op letters. De limiet uit RFC 5545 gaat over
     * octetten, maar een cafe heet Cafe Zuidlaren met een accent, en een letter
     * doormidden knippen levert een bestand op dat niet meer te lezen is.
     */
    private function fold(string $line): string
    {
        if (strlen($line) <= 75) {
            return $line;
        }

        $out = '';
        $regel = '';
        $ruimte = 75;

        foreach (self::letters($line) as $letter) {
            if (strlen($regel) + strlen($letter) > $ruimte) {
                $out .= $regel . "\r\n ";
                $regel = '';
                // Een vervolgregel begint met een spatie; die telt mee.
                $ruimte = 74;
            }

            $regel .= $letter;
        }

        return $out . $regel;
    }

    /**
     * Een tekst in losse letters, ook zonder mbstring.
     *
     * WordPress levert zelf een vervanging voor mb_substr en mb_strlen als de
     * extensie ontbreekt, maar niet voor mb_str_split. Op zo'n server zou het
     * agendabestand een fatale fout geven in plaats van een agenda-afspraak,
     * en dat voor een functie die alleen maar netjes wil afbreken.
     *
     * @return array<int, string>
     */
    private static function letters(string $text): array
    {
        if (function_exists('mb_str_split')) {
            return mb_str_split($text);
        }

        $letters = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);

        return false === $letters ? str_split($text) : $letters;
    }
}
