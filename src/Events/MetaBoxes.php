<?php

declare(strict_types=1);

namespace SmoothEntree\Events;

use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Money;
use SmoothEntree\Support\Settings;
use SmoothEntree\Tax\VatRates;
use SmoothEntree\Tickets\Inventory;
use SmoothEntree\Tickets\TicketTypeRepository;

/**
 * De velden op het evenementscherm: wanneer, hoeveel plek, en welke kaartjes.
 *
 * Bewust op een scherm en niet verspreid over tabbladen. Iemand die op
 * donderdag de zondagmiddag inplant, wil datum, capaciteit en kaartprijs in
 * een keer kunnen invullen.
 */
final class MetaBoxes
{
    public function register(): void
    {
        add_action('add_meta_boxes', [$this, 'addBoxes']);
        add_action('save_post_' . PostType::POST_TYPE, [$this, 'save'], 10, 2);
        add_action('admin_enqueue_scripts', [$this, 'enqueue']);
    }

    /** De kalender voor herhalen, alleen op het bewerkscherm van een avond. */
    public function enqueue(string $hook): void
    {
        if (! in_array($hook, ['post.php', 'post-new.php'], true) || PostType::POST_TYPE !== get_post_type()) {
            return;
        }

        wp_enqueue_script(
            'smoothentree-repeat',
            \SmoothEntree\Support\Assets::url('assets/repeat.js'),
            [],
            \SmoothEntree\Support\Assets::version('assets/repeat.js'),
            true
        );

        // De link "Add a ticket type" op de evenementpagina komt hier uit met
        // #smoothentree-tickets. De blokeditor springt daar zelf niet heen,
        // want hij zet de vakken pas neer als het scherm al open is.
        wp_add_inline_script(
            'smoothentree-repeat',
            "(() => { if (location.hash !== '#smoothentree-tickets') { return; } let n = 0; const t = setInterval(() => { const box = document.getElementById('smoothentree-tickets'); const ready = box && null !== box.offsetParent; if (ready || ++n > 80) { clearInterval(t); if (ready) { box.scrollIntoView({ block: 'start' }); const field = box.querySelector('input[type=\"text\"]'); if (field) { field.focus({ preventScroll: true }); } } } }, 100); })();"
        );

        $monthly = [];
        foreach (self::repeatLabels('%s') as $rule => $label) {
            if (str_starts_with($rule, 'monthly-')) {
                $monthly[$rule] = $label;
            }
        }

        wp_localize_script(
            'smoothentree-repeat',
            'smoothentreeRepeat',
            [
                'locale' => str_replace('_', '-', get_user_locale()),
                'monthly' => $monthly,
                'thisEvent' => __('this event', 'smooth-entree'),
                'existing' => __('already planned', 'smooth-entree'),
                'added' => __('will be added', 'smooth-entree'),
                'skipped' => __('skipped', 'smooth-entree'),
                'earlier' => __('Earlier', 'smooth-entree'),
                'later' => __('Later', 'smooth-entree'),
                'none' => __('No new events will be added when you save.', 'smooth-entree'),
                /* translators: %d: number of events */
                'count' => __('New events when you save: %d', 'smooth-entree'),
            ]
        );
    }

    public function addBoxes(): void
    {
        add_meta_box(
            'smoothentree-event',
            __('Date and capacity', 'smooth-entree'),
            [$this, 'renderEventBox'],
            PostType::POST_TYPE,
            'normal',
            'high'
        );

        add_meta_box(
            'smoothentree-tickets',
            __('Tickets', 'smooth-entree'),
            [$this, 'renderTicketsBox'],
            PostType::POST_TYPE,
            'normal',
            'high'
        );
    }

    public function renderEventBox(\WP_Post $post): void
    {
        wp_nonce_field('smoothentree_event_' . $post->ID, 'smoothentree_event_nonce');

        $start = (string) get_post_meta($post->ID, '_smoothentree_start', true);
        $end = (string) get_post_meta($post->ID, '_smoothentree_end', true);
        $doors = (string) get_post_meta($post->ID, '_smoothentree_doors', true);
        $capacity = get_post_meta($post->ID, '_smoothentree_capacity', true);
        $status = (string) get_post_meta($post->ID, '_smoothentree_status', true);
        $lineup = (string) get_post_meta($post->ID, '_smoothentree_lineup', true);

        echo '<table class="form-table"><tbody>';

        $this->dateRow('_smoothentree_start', __('Starts', 'smooth-entree'), $start, true);
        $this->dateRow('_smoothentree_end', __('Ends', 'smooth-entree'), $end);
        $this->dateRow('_smoothentree_doors', __('Doors open', 'smooth-entree'), $doors);

        printf(
            '<tr><th><label for="smoothentree_capacity">%s</label></th><td>'
            . '<input type="number" id="smoothentree_capacity" name="_smoothentree_capacity" value="%s" min="0" class="small-text"> '
            . '<p class="description">%s</p></td></tr>',
            esc_html__('Maximum number of guests', 'smooth-entree'),
            esc_attr('' === $capacity ? '' : (string) (int) $capacity),
            esc_html__('Leave empty if there is no maximum. This applies to the whole event, across all ticket types.', 'smooth-entree')
        );

        echo '<tr><th>' . esc_html__('Status', 'smooth-entree') . '</th><td><select name="_smoothentree_status">';
        foreach (PostType::statuses() as $value => $label) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr($value),
                selected($status ?: 'scheduled', $value, false),
                esc_html($label)
            );
        }
        echo '</select><p class="description">'
            . esc_html__('If you set this to cancelled, the event stays visible on the calendar with the notice. Refunds are handled under Orders.', 'smooth-entree')
            . '</p></td></tr>';

        // Wie al een kaartje heeft, moet horen dat de avond verschuift. Alleen
        // te zien als er zulke gasten zijn; een nieuwe avond heeft er geen.
        $guests = 'auto-draft' !== $post->post_status ? count(DateChange::guestOrders((int) $post->ID)) : 0;

        if ($guests > 0) {
            printf(
                '<tr><th>%s</th><td><label><input type="checkbox" name="smoothentree_notify_change" value="1" checked> %s</label>'
                . '<textarea name="smoothentree_change_message" rows="2" class="large-text" style="margin-top:6px" placeholder="%s"></textarea>'
                . '<p class="description">%s</p></td></tr>',
                esc_html__('Guests with a ticket', 'smooth-entree'),
                esc_html(
                    sprintf(
                        /* translators: %d: number of orders */
                        _n(
                            'Email the guest of %d order when you change the start or postpone this event',
                            'Email the guests of %d orders when you change the start or postpone this event',
                            $guests,
                            'smooth-entree'
                        ),
                        $guests
                    )
                ),
                esc_attr__('Message for your guests (optional)', 'smooth-entree'),
                esc_html__('Only sent when the start or the status changes. Their tickets stay valid for the new date. If you cancel the event, they get the cancellation email instead.', 'smooth-entree')
            );
        }

        printf(
            '<tr><th><label for="smoothentree_lineup">%s</label></th><td>'
            . '<input type="text" id="smoothentree_lineup" name="_smoothentree_lineup" value="%s" class="large-text">'
            . '<p class="description">%s</p></td></tr>',
            esc_html__('Who is playing', 'smooth-entree'),
            esc_attr($lineup),
            esc_html__('Shown on the calendar below the title.', 'smooth-entree')
        );

        printf(
            '<tr><th><label for="smoothentree_mail_note">%s</label></th><td>'
            . '<textarea id="smoothentree_mail_note" name="_smoothentree_mail_note" rows="3" class="large-text">%s</textarea>'
            . '<p class="description">%s</p></td></tr>',
            esc_html__('Extra text in the ticket email', 'smooth-entree'),
            esc_textarea((string) get_post_meta($post->ID, '_smoothentree_mail_note', true)),
            esc_html__('For this event only, below the date in the email and on the PDF ticket. For example: dress code, parking, or which entrance to use.', 'smooth-entree')
        );

        echo '</tbody></table>';

        $this->renderSeriesTools($post);
    }

    /**
     * Herhalen: een regel kiezen, en op een kalender zien en aanpassen welke
     * avonden er komen. Zonder JavaScript werkt de keuzelijst alleen, en
     * rekent de server de datums uit.
     */
    private function renderSeriesTools(\WP_Post $post): void
    {
        $seriesId = (string) get_post_meta($post->ID, '_smoothentree_series_id', true);
        $rule = (string) get_post_meta($post->ID, Series::RULE_META, true);

        // Reeksen van voor 0.3.0 hebben geen regel: die waren wekelijks.
        if ('' !== $seriesId && '' === $rule) {
            $rule = 'weekly';
        }

        $rule = 'none' === $rule ? '' : $rule;
        $start = Series::localStart((int) $post->ID);
        $weekday = null !== $start ? wp_date('l', $start->getTimestamp()) : '';

        echo '<hr><h4 style="margin:12px 0 6px">' . esc_html__('Repeat', 'smooth-entree') . '</h4>';

        echo '<p><select name="smoothentree_series_rule" data-smoothentree-repeat-rule>';
        foreach (self::repeatLabels($weekday) as $value => $label) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr($value),
                selected($rule, $value, false),
                esc_html($label)
            );
        }
        echo '</select></p>';

        $config = [
            'existing' => '' !== $seriesId ? (new Series())->existingDatesFor($seriesId) : [],
            'skip' => Series::cleanDates(explode(',', (string) get_post_meta($post->ID, Series::SKIP_META, true))),
            'today' => wp_date('Y-m-d'),
            'pickMonths' => Series::PICK_MONTHS,
            'horizonWeeks' => Series::HORIZON_WEEKS,
            'weekStart' => (int) get_option('start_of_week', 1),
        ];

        printf(
            '<div class="smoothentree-repeat" data-smoothentree-repeat="%s" hidden></div>',
            esc_attr((string) wp_json_encode($config))
        );
        echo '<input type="hidden" name="smoothentree_series_dates" value="">';
        echo '<input type="hidden" name="smoothentree_series_skip" value="' . esc_attr(implode(',', $config['skip'])) . '">';
        echo '<input type="hidden" name="smoothentree_series_js" value="">';

        echo '<p class="description">';
        esc_html_e('Every date becomes its own event with its own page, so you can fill in a different band or price per event. Following the pattern, events are planned a quarter ahead and topped up every day. Click a date to add or skip it; an event that is already planned stays until you move it to the trash.', 'smooth-entree');
        echo '</p>';

        // Een losse avond die lijkt op deze: kopiëren in plaats van alles
        // opnieuw invullen. Pas als er iets te kopiëren valt.
        if ('auto-draft' !== $post->post_status) {
            printf(
                '<p><a href="%s">%s</a></p>',
                esc_url(Duplicate::url((int) $post->ID)),
                esc_html__('Make a copy of this event, for another date', 'smooth-entree')
            );
        }
    }

    /**
     * De keuzes voor herhalen. Met de weekdag in de maandregels als die al
     * bekend is; het script werkt ze bij als de aanvang verandert.
     *
     * @return array<string, string>
     */
    public static function repeatLabels(string $weekday = ''): array
    {
        $weekday = '' !== $weekday ? $weekday : __('weekday', 'smooth-entree');

        return [
            '' => __('Does not repeat', 'smooth-entree'),
            'weekly' => __('Every week', 'smooth-entree'),
            'biweekly' => __('Every two weeks', 'smooth-entree'),
            /* translators: %s: name of a weekday, such as Thursday */
            'monthly-1' => sprintf(__('Every month on the first %s', 'smooth-entree'), $weekday),
            /* translators: %s: name of a weekday, such as Thursday */
            'monthly-2' => sprintf(__('Every month on the second %s', 'smooth-entree'), $weekday),
            /* translators: %s: name of a weekday, such as Thursday */
            'monthly-3' => sprintf(__('Every month on the third %s', 'smooth-entree'), $weekday),
            /* translators: %s: name of a weekday, such as Thursday */
            'monthly-4' => sprintf(__('Every month on the fourth %s', 'smooth-entree'), $weekday),
            /* translators: %s: name of a weekday, such as Thursday */
            'monthly-last' => sprintf(__('Every month on the last %s', 'smooth-entree'), $weekday),
            'manual' => __('Only the dates I click', 'smooth-entree'),
        ];
    }

    public function renderTicketsBox(\WP_Post $post): void
    {
        $types = (new TicketTypeRepository())->forEvent($post->ID);
        $seated = \SmoothEntree\Tickets\SeatPlan::seatedTypes(\SmoothEntree\Tickets\SeatPlan::forEvent((int) $post->ID));
        $country = Settings::string('venue_country');
        $vatChoices = VatRates::choices($country);

        echo '<p class="description">'
            . esc_html__('Leave the price at 0 for a free event that guests still need to reserve for.', 'smooth-entree')
            . '</p>';

        // Wie van een andere plugin komt, is gewend de kaartverkoop zelf op de
        // pagina te zetten. Hier hoeft dat niet, en dat moet ergens staan.
        echo '<p class="description">'
            . esc_html__('Ticket sales appear by themselves on the event page, below the description, as soon as a ticket type has "on the site" ticked. You do not need a shortcode for that.', 'smooth-entree')
            . '</p>';

        echo '<table class="widefat smoothentree-ticket-types"><thead><tr>';
        foreach (
            [
                __('Name', 'smooth-entree'),
                __('Price', 'smooth-entree'),
                __('VAT', 'smooth-entree'),
                __('Quantity', 'smooth-entree'),
                __('On sale until', 'smooth-entree'),
                __('Sold', 'smooth-entree'),
                __('Visible', 'smooth-entree'),
            ] as $heading
        ) {
            echo '<th>' . esc_html($heading) . '</th>';
        }
        echo '</tr></thead><tbody>';

        // Bestaande rijen plus een lege regel om iets toe te voegen.
        $rows = $types;
        $rows[] = ['id' => 0, 'name' => '', 'description' => '', 'price_cents' => 0,
            'vat_rate' => VatRates::cultureRate($country), 'capacity' => null, 'sold' => 0,
            'reserved' => 0, 'visibility' => 'public', 'sales_end' => null];

        foreach ($rows as $index => $type) {
            $id = (int) $type['id'];
            $prefix = sprintf('smoothentree_types[%d]', $index);

            echo '<tr>';

            /*
             * Naam en, eronder, een regel uitleg. Die regel stond al op de
             * evenementpagina onder de naam van het kaartje, maar was nergens
             * in te vullen: "inclusief soep" of "aan de deur een euro duurder"
             * moest je in de titel proppen.
             */
            printf(
                '<td><input type="hidden" name="%1$s[id]" value="%2$d">'
                . '<input type="text" name="%1$s[name]" value="%3$s" class="widefat" placeholder="%4$s">'
                . '<input type="text" name="%1$s[description]" value="%5$s" class="widefat" placeholder="%6$s"'
                . ' style="margin-top:4px;font-size:12px;"></td>',
                esc_attr($prefix),
                (int) $id,
                esc_attr((string) $type['name']),
                esc_attr__('For example: presale', 'smooth-entree'),
                esc_attr((string) ($type['description'] ?? '')),
                esc_attr__('Line below it on the site, optional', 'smooth-entree')
            );

            printf(
                '<td><input type="text" name="%s[price]" value="%s" size="6"></td>',
                esc_attr($prefix),
                esc_attr(number_format((int) $type['price_cents'] / 100, 2, ',', ''))
            );

            printf('<td><select name="%s[vat_rate]">', esc_attr($prefix));
            foreach ($vatChoices as $value => $label) {
                printf(
                    '<option value="%s"%s>%s</option>',
                    esc_attr($value),
                    selected(number_format((float) $type['vat_rate'], 2, '.', ''), $value, false),
                    esc_html($label)
                );
            }
            echo '</select></td>';

            if (in_array($id, $seated, true)) {
                // Bij genummerde plaatsen is het aantal het aantal stoelen;
                // dat zet de zaalindeling hieronder.
                printf(
                    '<td><input type="hidden" name="%s[capacity]" value="%d"><span class="smoothentree-muted">%s</span></td>',
                    esc_attr($prefix),
                    (int) $type['capacity'],
                    /* translators: %d: number of seats in this ticket type. */
                    esc_html(sprintf(_n('%d seat', '%d seats', (int) $type['capacity'], 'smooth-entree'), (int) $type['capacity']))
                );
            } else {
                printf(
                    '<td><input type="number" name="%s[capacity]" value="%s" min="0" size="5" placeholder="%s"></td>',
                    esc_attr($prefix),
                    esc_attr(null === $type['capacity'] ? '' : (string) (int) $type['capacity']),
                    esc_attr__('unlimited', 'smooth-entree')
                );
            }

            /*
             * Tot wanneer dit kaartje online te koop is.
             *
             * Leeg is het gewone geval: dan loopt de verkoop tot de aanvang.
             * Wie de kok op tijd wil kunnen bellen zet er een tijdstip in. Het
             * veld stond al in de database en werd al afgedwongen bij het
             * afrekenen, maar er was geen scherm voor; bij het overzetten van
             * een oude plugin komt er wel een datum uit mee, en dan kon een
             * kaartje onverkoopbaar zijn zonder dat je kon zien waarom.
             */
            $salesEnd = Clock::utcToLocal(
                isset($type['sales_end']) ? (string) $type['sales_end'] : null
            );

            printf(
                '<td><input type="datetime-local" name="%s[sales_end]" value="%s"></td>',
                esc_attr($prefix),
                esc_attr(null === $salesEnd ? '' : $salesEnd->format('Y-m-d\TH:i'))
            );

            if ($id > 0) {
                $available = Inventory::available($post->ID, $id);
                printf(
                    '<td>%d%s</td>',
                    (int) $type['sold'],
                    -1 === $available
                        ? ''
                        : ' <span class="smoothentree-muted">' . sprintf(
                            /* translators: %d: number of tickets available */
                            esc_html__('(%d left)', 'smooth-entree'),
                            (int) $available
                        ) . '</span>'
                );
            } else {
                echo '<td>&mdash;</td>';
            }

            printf(
                '<td><label><input type="checkbox" name="%s[public]" value="1"%s> %s</label></td>',
                esc_attr($prefix),
                checked('public' === ($type['visibility'] ?? 'public'), true, false),
                esc_html__('on the site', 'smooth-entree')
            );

            echo '</tr>';
        }

        echo '</tbody></table>';
        echo '<p class="description">'
            . esc_html__('Untick "on the site" for a guest list: you can still assign the ticket from the admin screen, but it is not on sale.', 'smooth-entree')
            . '</p>';
        echo '<p class="description">'
            . esc_html__('"On sale until" may stay empty: online sales then run until the start. Selling at the door is still possible after that.', 'smooth-entree')
            . '</p>';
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

        // Hoe het was, om straks te zien of de avond verschoof.
        $oldStart = (string) get_post_meta($postId, '_smoothentree_start', true);
        $oldStatus = (string) get_post_meta($postId, '_smoothentree_status', true);

        // De datumvelden komen uit datetime-local en gebruiken een T als
        // scheiding; wij bewaren een spatie.
        foreach (['_smoothentree_start', '_smoothentree_end', '_smoothentree_doors'] as $key) {
            if (! isset($_POST[$key])) {
                continue;
            }

            $value = self::normalizeDate(sanitize_text_field((string) wp_unslash($_POST[$key])));

            if ('' === $value) {
                delete_post_meta($postId, $key);
                continue;
            }

            update_post_meta($postId, $key, $value);
        }

        foreach (['_smoothentree_lineup', '_smoothentree_status'] as $key) {
            if (isset($_POST[$key])) {
                update_post_meta($postId, $key, sanitize_text_field((string) wp_unslash($_POST[$key])));
            }
        }

        // Meerdere regels mogen: sanitize_textarea_field laat de
        // regelafbrekingen staan.
        if (isset($_POST['_smoothentree_mail_note'])) {
            $note = sanitize_textarea_field((string) wp_unslash($_POST['_smoothentree_mail_note']));

            if ('' === trim($note)) {
                delete_post_meta($postId, '_smoothentree_mail_note');
            } else {
                update_post_meta($postId, '_smoothentree_mail_note', $note);
            }
        }

        if (isset($_POST['_smoothentree_capacity'])) {
            $capacity = trim(sanitize_text_field((string) wp_unslash($_POST['_smoothentree_capacity'])));
            if ('' === $capacity) {
                delete_post_meta($postId, '_smoothentree_capacity');
            } else {
                update_post_meta($postId, '_smoothentree_capacity', max(0, (int) $capacity));
            }
        }

        $this->saveTicketTypes($postId);

        // De spiegeltabel bijwerken gebeurt in EventTable via dezelfde hook;
        // die draait op prioriteit 20 en dus na deze.

        // Herhalen. Met JavaScript stuurt de kalender precies de datums die
        // erbij moeten; zonder rekent de server ze uit volgens de regel.
        if (isset($_POST['smoothentree_series_rule'])) {
            $rule = sanitize_key((string) wp_unslash($_POST['smoothentree_series_rule']));
            $skip = Series::cleanDates(explode(',', sanitize_text_field((string) wp_unslash($_POST['smoothentree_series_skip'] ?? ''))));
            $series = new Series();

            if ('' === $rule) {
                $series->apply($postId, 'none', [], []);
            } else {
                if (! empty($_POST['smoothentree_series_js'])) {
                    $dates = Series::cleanDates(explode(',', sanitize_text_field((string) wp_unslash($_POST['smoothentree_series_dates'] ?? ''))));
                } else {
                    $start = Series::localStart($postId);
                    $until = Clock::now()->setTimezone(Clock::siteTimezone())->modify(sprintf('+%d weeks', Series::HORIZON_WEEKS));
                    $dates = null === $start ? [] : array_values(array_diff(Series::datesFor($rule, $start, $until), $skip));
                }

                $series->apply($postId, $rule, $dates, $skip);
            }
        }

        // Verschoof de avond, dan de gasten met een kaartje mailen. Alleen bij
        // een gepubliceerde avond: een concept heeft geen gasten.
        if (! empty($_POST['smoothentree_notify_change']) && 'publish' === $post->post_status) {
            $change = DateChange::detect(
                $oldStart,
                $oldStatus,
                (string) get_post_meta($postId, '_smoothentree_start', true),
                (string) get_post_meta($postId, '_smoothentree_status', true)
            );

            if (null !== $change) {
                DateChange::notify(
                    $postId,
                    isset($_POST['smoothentree_change_message'])
                        ? sanitize_textarea_field((string) wp_unslash($_POST['smoothentree_change_message']))
                        : ''
                );
            }
        }
    }

    private function saveTicketTypes(int $postId): void
    {
        if (! isset($_POST['smoothentree_types']) || ! is_array($_POST['smoothentree_types'])) {
            return;
        }

        $repository = new TicketTypeRepository();
        $country = Settings::string('venue_country');

        // Elke waarde eerst schoon; wat een getal hoort te zijn gaat hieronder
        // nog door een cast, en de omschrijving is een enkele regel tekst.
        foreach (map_deep(wp_unslash($_POST['smoothentree_types']), 'sanitize_text_field') as $row) {
            if (! is_array($row)) {
                continue;
            }

            $id = (int) ($row['id'] ?? 0);
            $name = sanitize_text_field((string) ($row['name'] ?? ''));

            if ('' === $name) {
                continue;
            }

            $capacityRaw = trim((string) ($row['capacity'] ?? ''));

            $salesEndRaw = self::normalizeDate((string) ($row['sales_end'] ?? ''));

            $data = [
                'name' => $name,
                'description' => sanitize_text_field((string) ($row['description'] ?? '')),
                'price_cents' => Money::parse((string) ($row['price'] ?? '0')),
                'vat_rate' => (float) ($row['vat_rate'] ?? VatRates::cultureRate($country)),
                'capacity' => '' === $capacityRaw ? null : max(0, (int) $capacityRaw),
                'visibility' => empty($row['public']) ? 'hidden' : 'public',
                // In de database staat UTC, op het scherm plaatselijke tijd.
                'sales_end' => '' === $salesEndRaw ? null : Clock::sql(Clock::localToUtc($salesEndRaw)),
            ];

            if ($id > 0) {
                $repository->update($id, $data);
                continue;
            }

            $repository->create(array_merge($data, ['event_id' => $postId, 'currency' => Settings::string('currency')]));
        }
    }

    private function dateRow(string $name, string $label, string $value, bool $required = false): void
    {
        // datetime-local praat in het formaat Y-m-d\TH:i, wij bewaren
        // Y-m-d H:i. Een spatie naar een T en terug is de hele vertaling.
        $forInput = '' !== $value ? str_replace(' ', 'T', $value) : '';

        printf(
            '<tr><th><label for="%1$s">%2$s%3$s</label></th><td>'
            . '<input type="datetime-local" id="%1$s" name="%1$s" value="%4$s"%5$s>%6$s</td></tr>',
            esc_attr($name),
            esc_html($label),
            $required ? ' <span class="smoothentree-danger">*</span>' : '',
            esc_attr($forInput),
            $required ? ' required' : '',
            wp_kses_post($this->dateInWords($value))
        );
    }

    /**
     * De opgeslagen datum voluit, onder het veld.
     *
     * Een datumveld in de browser toont de volgorde van de taal van die
     * browser, niet van de site. Iemand met een Engelse Chrome ziet
     * mm/dd/yyyy, en 03/09 is dan 9 maart in plaats van 3 september. Deze
     * regel zegt in gewoon Nederlands wat er nu staat, dus je ziet het meteen
     * als het de verkeerde dag is geworden.
     */
    private function dateInWords(string $value): string
    {
        if ('' === $value) {
            return '';
        }

        $moment = Clock::localToUtc($value);

        if (null === $moment) {
            return '';
        }

        return sprintf(
            '<p class="description">%s</p>',
            esc_html(
                sprintf(
                    /* translators: %s: date and time written out in full */
                    __('That is %s.', 'smooth-entree'),
                    wp_date('l j F Y H:i', $moment->getTimestamp())
                )
            )
        );
    }

    /** Zet wat het datumveld oplevert om naar het opslagformaat. */
    public static function normalizeDate(string $value): string
    {
        $clean = str_replace('T', ' ', trim($value));

        return null !== Clock::localToUtc($clean) ? substr($clean, 0, 16) : '';
    }
}
