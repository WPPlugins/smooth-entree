<?php

declare(strict_types=1);

namespace SmoothEntree\Events;

use SmoothEntree\Support\Assets;
use SmoothEntree\Tickets\SeatLayouts;
use SmoothEntree\Tickets\SeatPlan;
use SmoothEntree\Tickets\Seats;
use SmoothEntree\Tickets\TicketTypeRepository;

/**
 * Het blok "Genummerde plaatsen" op het evenementscherm.
 *
 * Een tabel met rijen: naam, aantal stoelen, eerste nummer, kaartsoort, en
 * per rij de gangpaden, de stoelen die niet verkocht worden en de
 * rolstoelplekken. Daaronder tekent het script de zaal zoals de gast hem ziet;
 * een klik op een stoel zet hem op "niet te koop" of "rolstoelplek". Zonder
 * script werkt de tabel gewoon.
 *
 * Opslaan draait na het opslaan van de kaartsoorten (MetaBoxes, prioriteit
 * 10) en voor de spiegeltabel (EventTable, prioriteit 20).
 */
final class SeatPlanBox
{
    /** Waarom de vorige indeling niet is opgeslagen; een keer getoond. */
    private const ERROR_META = '_smoothentree_seatplan_error';

    public function register(): void
    {
        add_action('add_meta_boxes', [$this, 'addBox']);
        add_action('save_post_' . PostType::POST_TYPE, [$this, 'save'], 15, 2);
        add_action('admin_enqueue_scripts', [$this, 'enqueue']);
        add_action('before_delete_post', [$this, 'forget']);
    }

    public function addBox(): void
    {
        add_meta_box(
            'smoothentree-seats',
            __('Numbered seats', 'smooth-entree'),
            [$this, 'render'],
            PostType::POST_TYPE,
            'normal',
            'default'
        );
    }

    public function enqueue(string $hook): void
    {
        if (! in_array($hook, ['post.php', 'post-new.php'], true) || PostType::POST_TYPE !== get_post_type()) {
            return;
        }

        // De stoelen zien er in het voorbeeld uit zoals op de site.
        wp_enqueue_style(
            'smoothentree-seatmap',
            Assets::url('assets/front.css'),
            [],
            Assets::version('assets/front.css')
        );

        wp_enqueue_script(
            'smoothentree-seatplan',
            Assets::url('assets/seatplan.js'),
            [],
            Assets::version('assets/seatplan.js'),
            true
        );

        wp_localize_script(
            'smoothentree-seatplan',
            'smoothentreeSeatplan',
            [
                'stage' => __('Stage', 'smooth-entree'),
                'row' => __('Row', 'smooth-entree'),
                'addRow' => __('Add a row', 'smooth-entree'),
                'sold' => __('sold', 'smooth-entree'),
                'blocked' => __('not for sale', 'smooth-entree'),
                'wheelchair' => __('wheelchair space', 'smooth-entree'),
                /* translators: %d: number of seats */
                'total' => __('Seats for sale: %d', 'smooth-entree'),
                'empty' => __('Add a row to see the seating plan.', 'smooth-entree'),
                'hint' => __('Click a seat to set it to not for sale, then wheelchair space, then back.', 'smooth-entree'),
            ]
        );
    }

    public function forget(int $postId): void
    {
        if (PostType::POST_TYPE === get_post_type($postId)) {
            Seats::forgetEvent($postId);
        }
    }

    public function render(\WP_Post $post): void
    {
        $plan = SeatPlan::forEvent((int) $post->ID) ?? ['rows' => []];
        $types = (new TicketTypeRepository())->forEvent((int) $post->ID);
        $taken = array_keys(Seats::taken((int) $post->ID));

        $error = (string) get_post_meta($post->ID, self::ERROR_META, true);
        if ('' !== $error) {
            delete_post_meta($post->ID, self::ERROR_META);
            echo '<div class="notice notice-error inline"><p>' . esc_html($error) . '</p></div>';
        }

        echo '<p class="description">';
        esc_html_e('For a theatre or concert hall with numbered rows. Each row belongs to a ticket type, which sets its price. Guests pick their seats on a seating plan, or get the best seats next to each other. Leave this empty for an event where people walk in.', 'smooth-entree');
        echo '</p>';

        $typeOptions = ['0' => __('Choose a ticket type', 'smooth-entree')];
        foreach ($types as $type) {
            $typeOptions[(string) (int) $type['id']] = (string) $type['name'];
        }

        if (! $types) {
            echo '<p><em>' . esc_html__('First add a ticket type above and save. Then you can link rows to it.', 'smooth-entree') . '</em></p>';
        }

        printf(
            '<div class="smoothentree-seatplan" data-smoothentree-seatplan="%s">',
            esc_attr((string) wp_json_encode(['taken' => $taken, 'types' => $typeOptions]))
        );

        echo '<div class="smoothentree-seatplan__scroll"><table class="widefat smoothentree-seatrows"><thead><tr>';
        foreach (
            [
                __('Section', 'smooth-entree'),
                __('Row', 'smooth-entree'),
                __('Seats', 'smooth-entree'),
                __('First number', 'smooth-entree'),
                __('Ticket type', 'smooth-entree'),
                __('Aisle after seat', 'smooth-entree'),
                __('Not for sale', 'smooth-entree'),
                __('Wheelchair spaces', 'smooth-entree'),
                __('Remove', 'smooth-entree'),
            ] as $heading
        ) {
            echo '<th>' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody data-smoothentree-seatrows>';

        $rows = $plan['rows'];
        // Een lege rij om toe te voegen, voor wie zonder script werkt.
        $rows[] = ['section' => '', 'label' => '', 'seats' => '', 'start' => 1, 'reverse' => false, 'type' => 0, 'aisles' => [], 'blocked' => [], 'wheelchair' => []];

        foreach ($rows as $index => $row) {
            $this->renderRow((int) $index, $row, $typeOptions);
        }

        echo '</tbody></table></div>';

        // Het sjabloon voor een nieuwe rij, voor het script.
        echo '<template data-smoothentree-seatrow-template>';
        $this->renderRow(-1, ['section' => '', 'label' => '', 'seats' => '', 'start' => 1, 'reverse' => false, 'type' => 0, 'aisles' => [], 'blocked' => [], 'wheelchair' => []], $typeOptions);
        echo '</template>';

        echo '<p class="smoothentree-seatplan__help description">';
        esc_html_e('Put the row closest to the stage first. Seat numbers can be a list or a range, for example 1, 2 or 11-14. "Right to left" numbers the row from the other side, as seen from the stage.', 'smooth-entree');
        echo '</p>';

        // Snel een hele zaal: rij A tot en met H, 14 stoelen.
        echo '<fieldset class="smoothentree-seatgen"><legend>' . esc_html__('Add several rows at once', 'smooth-entree') . '</legend>';
        printf(
            '<label>%s <input type="text" name="smoothentree_seatgen[from]" size="3" placeholder="A"></label> '
            . '<label>%s <input type="text" name="smoothentree_seatgen[to]" size="3" placeholder="H"></label> '
            . '<label>%s <input type="number" name="smoothentree_seatgen[seats]" min="1" max="%d" class="small-text" placeholder="14"></label> '
            . '<label>%s <input type="text" name="smoothentree_seatgen[section]" size="10"></label> ',
            esc_html__('Rows from', 'smooth-entree'),
            esc_html__('to', 'smooth-entree'),
            esc_html__('with seats per row', 'smooth-entree'),
            (int) SeatPlan::MAX_SEATS_PER_ROW,
            esc_html__('in section (optional)', 'smooth-entree')
        );
        echo '<label>' . esc_html__('Ticket type', 'smooth-entree') . ' <select name="smoothentree_seatgen[type]">';
        foreach ($typeOptions as $value => $label) {
            printf('<option value="%s">%s</option>', esc_attr((string) $value), esc_html($label));
        }
        echo '</select></label> ';
        echo '<button type="button" class="button" data-smoothentree-seatgen>' . esc_html__('Add these rows', 'smooth-entree') . '</button>';
        echo '<p class="description">' . esc_html__('Letters (A to H) or numbers (1 to 12). Without JavaScript the rows are added when you save.', 'smooth-entree') . '</p>';
        echo '</fieldset>';

        echo '<div class="smoothentree-seatpreview" data-smoothentree-seatpreview hidden></div>';

        $this->renderLayouts($plan);

        echo '</div>';
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, string> $typeOptions
     */
    private function renderRow(int $index, array $row, array $typeOptions): void
    {
        $prefix = $index < 0 ? 'smoothentree_seats[rows][__i__]' : sprintf('smoothentree_seats[rows][%d]', $index);

        echo '<tr data-smoothentree-seatrow>';
        printf('<td><input type="text" name="%s[section]" value="%s" size="8" maxlength="40" data-f="section"></td>', esc_attr($prefix), esc_attr((string) $row['section']));
        printf('<td><input type="text" name="%s[label]" value="%s" size="3" maxlength="10" data-f="label"></td>', esc_attr($prefix), esc_attr((string) $row['label']));
        printf('<td><input type="number" name="%s[seats]" value="%s" min="1" max="%d" class="small-text" data-f="seats"></td>', esc_attr($prefix), esc_attr((string) $row['seats']), (int) SeatPlan::MAX_SEATS_PER_ROW);
        printf(
            '<td><input type="number" name="%1$s[start]" value="%2$d" min="0" class="small-text" data-f="start">'
            . '<label class="smoothentree-seatrows__reverse"><input type="checkbox" name="%1$s[reverse]" value="1"%3$s data-f="reverse"> %4$s</label></td>',
            esc_attr($prefix),
            (int) $row['start'],
            checked(! empty($row['reverse']), true, false),
            esc_html__('right to left', 'smooth-entree')
        );

        printf('<td><select name="%s[type]" data-f="type">', esc_attr($prefix));
        foreach ($typeOptions as $value => $label) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr((string) $value),
                selected((string) (int) $row['type'], (string) $value, false),
                esc_html($label)
            );
        }
        echo '</select></td>';

        foreach (['aisles', 'blocked', 'wheelchair'] as $field) {
            printf(
                '<td><input type="text" name="%s[%s]" value="%s" size="8" data-f="%s"></td>',
                esc_attr($prefix),
                esc_attr($field),
                esc_attr(SeatPlan::numbersToText((array) $row[$field])),
                esc_attr($field)
            );
        }

        printf('<td><input type="checkbox" name="%s[remove]" value="1" data-f="remove" aria-label="%s"></td>', esc_attr($prefix), esc_attr__('Remove this row', 'smooth-entree'));
        echo '</tr>';
    }

    /** @param array{rows: array<int, array<string, mixed>>} $plan */
    private function renderLayouts(array $plan): void
    {
        $names = SeatLayouts::names();

        echo '<details class="smoothentree-seatlayouts"' . ($names && ! $plan['rows'] ? ' open' : '') . '><summary>' . esc_html__('Saved layouts', 'smooth-entree') . '</summary>';
        echo '<p class="description">' . esc_html__('Save this hall once and use it again for the next performance. Ticket types are matched by name; a missing one is added with the saved price.', 'smooth-entree') . '</p>';

        if ($names) {
            echo '<p><label>' . esc_html__('Use a saved layout', 'smooth-entree') . ' <select name="smoothentree_seatlayout_use"><option value="">&mdash;</option>';
            foreach ($names as $key => $name) {
                printf('<option value="%s">%s</option>', esc_attr($key), esc_html($name));
            }
            echo '</select></label> <span class="description">' . esc_html__('Replaces the rows above when you save.', 'smooth-entree') . '</span></p>';

            echo '<p><label>' . esc_html__('Delete a saved layout', 'smooth-entree') . ' <select name="smoothentree_seatlayout_delete"><option value="">&mdash;</option>';
            foreach ($names as $key => $name) {
                printf('<option value="%s">%s</option>', esc_attr($key), esc_html($name));
            }
            echo '</select></label></p>';
        }

        if ($plan['rows']) {
            printf(
                '<p><label>%s <input type="text" name="smoothentree_seatlayout_save" size="24" placeholder="%s"></label> <span class="description">%s</span></p>',
                esc_html__('Save these rows as a layout named', 'smooth-entree'),
                esc_attr__('For example: Main hall', 'smooth-entree'),
                esc_html__('A layout with the same name is updated.', 'smooth-entree')
            );
        }

        echo '</details>';
    }

    public function save(int $postId, \WP_Post $post): void
    {
        if (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE) {
            return;
        }

        if (! isset($_POST['smoothentree_event_nonce'])
            || ! wp_verify_nonce(sanitize_text_field((string) wp_unslash($_POST['smoothentree_event_nonce'])), 'smoothentree_event_' . $postId)) {
            return;
        }

        if (! current_user_can('edit_post', $postId)) {
            return;
        }

        if (! empty($_POST['smoothentree_seatlayout_delete']) && current_user_can('manage_options')) {
            SeatLayouts::delete(sanitize_key((string) wp_unslash($_POST['smoothentree_seatlayout_delete'])));
        }

        $use = isset($_POST['smoothentree_seatlayout_use']) ? sanitize_key((string) wp_unslash($_POST['smoothentree_seatlayout_use'])) : '';

        if ('' !== $use) {
            $plan = SeatLayouts::planFor($use, $postId);
        } elseif (isset($_POST['smoothentree_seats']) && is_array($_POST['smoothentree_seats'])) {
            $plan = $this->planFromForm(
                map_deep(wp_unslash($_POST['smoothentree_seats']), 'sanitize_text_field'),
                isset($_POST['smoothentree_seatgen']) && is_array($_POST['smoothentree_seatgen'])
                    ? map_deep(wp_unslash($_POST['smoothentree_seatgen']), 'sanitize_text_field')
                    : []
            );
        } else {
            return;
        }

        if (null === $plan) {
            return;
        }

        $conflicts = self::conflicts($postId, $plan);

        if ($conflicts) {
            update_post_meta(
                $postId,
                self::ERROR_META,
                sprintf(
                    /* translators: %s: list of seats, such as "Row A, seat 3" */
                    __('The seating plan was not saved: these seats are sold, so they must stay for sale in the same ticket type: %s', 'smooth-entree'),
                    implode('; ', array_slice($conflicts, 0, 10))
                )
            );

            return;
        }

        SeatPlan::store($postId, $plan);
        SeatPlan::syncCapacity($postId, $plan);

        $saveAs = isset($_POST['smoothentree_seatlayout_save']) ? sanitize_text_field((string) wp_unslash($_POST['smoothentree_seatlayout_save'])) : '';
        if ('' !== $saveAs && $plan['rows'] && current_user_can('manage_options')) {
            SeatLayouts::saveFromEvent($saveAs, $postId, $plan);
        }
    }

    /**
     * De rijen uit het formulier, plus wat de snelknop "meerdere rijen" nog
     * moet toevoegen als er geen script draaide.
     *
     * @param mixed $form
     * @param mixed $generator
     * @return array{rows: array<int, array<string, mixed>>}
     */
    private function planFromForm($form, $generator): array
    {
        $rows = [];

        foreach (is_array($form) && is_array($form['rows'] ?? null) ? $form['rows'] : [] as $key => $row) {
            if ('__i__' === (string) $key || ! is_array($row) || ! empty($row['remove'])) {
                continue;
            }

            $rows[] = $row;
        }

        foreach (self::generate(is_array($generator) ? $generator : []) as $row) {
            $rows[] = $row;
        }

        return SeatPlan::normalize(['rows' => $rows]);
    }

    /**
     * Rij A tot en met H, of 1 tot en met 12.
     *
     * @param array<string, mixed> $gen
     * @return array<int, array<string, mixed>>
     */
    public static function generate(array $gen): array
    {
        $from = strtoupper(trim((string) ($gen['from'] ?? '')));
        $to = strtoupper(trim((string) ($gen['to'] ?? '')));
        $seats = (int) ($gen['seats'] ?? 0);

        if ('' === $from || '' === $to || $seats <= 0) {
            return [];
        }

        if (ctype_digit($from) && ctype_digit($to)) {
            $labels = array_map('strval', range((int) $from, (int) $to));
        } elseif (1 === strlen($from) && 1 === strlen($to) && ctype_alpha($from . $to)) {
            $labels = range($from, $to);
        } else {
            return [];
        }

        $rows = [];
        foreach (array_slice($labels, 0, SeatPlan::MAX_ROWS) as $label) {
            $rows[] = [
                'section' => (string) ($gen['section'] ?? ''),
                'label' => (string) $label,
                'seats' => $seats,
                'start' => 1,
                'type' => (int) ($gen['type'] ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * Verkochte of vastgezette stoelen die met de nieuwe indeling zouden
     * verdwijnen, niet meer te koop zouden zijn, of bij een andere kaartsoort
     * zouden horen dan het kaartje dat erop zit.
     *
     * @param array{rows: array<int, array<string, mixed>>} $plan
     * @return array<int, string> leesbare namen van die stoelen
     */
    public static function conflicts(int $eventId, array $plan): array
    {
        $taken = Seats::taken($eventId);

        if (! $taken) {
            return [];
        }

        $seats = SeatPlan::seats($plan);
        $tickets = new \SmoothEntree\Orders\TicketRepository();
        $out = [];

        foreach ($taken as $key => $ticketId) {
            $seat = $seats[$key] ?? null;
            $ticket = $tickets->find($ticketId);

            if (null !== $seat && ! $seat['blocked'] && null !== $ticket && (int) $ticket['ticket_type_id'] === $seat['type']) {
                continue;
            }

            $out[] = null !== $ticket ? Seats::label($ticket) : $key;
        }

        return $out;
    }
}
