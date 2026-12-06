<?php

declare(strict_types=1);

namespace SmoothEntree\Admin;

use SmoothEntree\Mail\Branding;
use SmoothEntree\Mail\Mailer;
use SmoothEntree\Mail\TicketsMessage;
use SmoothEntree\Payments\GatewayRegistry;
use SmoothEntree\Payments\Connect\ProviderConnect;
use SmoothEntree\Payments\Mollie\MollieConnect;
use SmoothEntree\Payments\Stripe\StripeConnect;
use SmoothEntree\Payments\WebhookEndpoint;
use SmoothEntree\Support\Money;
use SmoothEntree\Support\Settings;
use SmoothEntree\Tax\VatRates;
use SmoothEntree\Tickets\TicketPdf;

/**
 * Instellingen, in vier tabbladen zodat het eerste scherm niet afschrikt.
 */
final class SettingsScreen
{
    private const TABS = ['algemeen', 'betalen', 'mail', 'ticketmail', 'privacy'];

    public function render(): void
    {
        $tab = isset($_GET['tab']) ? sanitize_key((string) wp_unslash($_GET['tab'])) : 'algemeen';
        $tab = in_array($tab, self::TABS, true) ? $tab : 'algemeen';

        echo '<div class="wrap smoothentree-admin">';
        echo '<h1>' . esc_html__('Settings', 'smooth-entree') . '</h1>';
        Menu::renderNotice();

        echo '<h2 class="nav-tab-wrapper">';
        foreach (
            [
                'algemeen' => __('General', 'smooth-entree'),
                'betalen' => __('Payments', 'smooth-entree'),
                'mail' => __('Email', 'smooth-entree'),
                'ticketmail' => __('Ticket email', 'smooth-entree'),
                'privacy' => __('Privacy', 'smooth-entree'),
            ] as $slug => $label
        ) {
            printf(
                '<a class="nav-tab%s" href="%s">%s</a>',
                $tab === $slug ? ' nav-tab-active' : '',
                esc_url(Menu::url('smoothentree-settings', ['tab' => $slug])),
                esc_html($label)
            );
        }
        echo '</h2>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        Menu::printFormFields('settings_' . $tab);
        match ($tab) {
            'betalen' => $this->renderPayments(),
            'mail' => $this->renderMail(),
            'ticketmail' => $this->renderTicketMail(),
            'privacy' => $this->renderPrivacy(),
            default => $this->renderGeneral(),
        };

        submit_button(__('Save', 'smooth-entree'));
        echo '</form>';

        // Buiten het formulier: een eigen formulier voor de proefmail, en
        // formulieren in elkaar mogen niet.
        if ('ticketmail' === $tab) {
            $this->renderTicketMailPreview();
        }

        echo '</div>';
    }

    /**
     * Hoe de ticketmail en het pdf-kaartje eruitzien: logo, kleur, eigen
     * teksten en of de pdf meegaat.
     */
    private function renderTicketMail(): void
    {
        wp_enqueue_media();

        $logoId = Branding::logoId();
        $logoUrl = $logoId > 0 ? (string) wp_get_attachment_image_url($logoId, 'medium') : '';

        echo '<p>' . esc_html__('Give the ticket email and the PDF ticket your own look. Everything here is optional: without it, the email shows the name of your venue at the top.', 'smooth-entree') . '</p>';

        echo '<table class="form-table"><tbody>';

        printf(
            '<tr><th>%1$s</th><td><input type="hidden" id="smoothentree-logo" name="mail_logo_id" value="%2$s"><img id="smoothentree-logo-preview" src="%3$s" alt=""%4$s style="display:block;max-width:200px;max-height:80px;margin:0 0 8px;"><button type="button" class="button" data-smoothentree-media="smoothentree-logo" data-title="%5$s" data-button="%6$s">%7$s</button> <button type="button" class="button-link" data-smoothentree-media-clear="smoothentree-logo">%8$s</button><p class="description">%9$s</p></td></tr>',
            esc_html__('Logo', 'smooth-entree'),
            esc_attr($logoId > 0 ? (string) $logoId : ''),
            esc_url($logoUrl),
            '' === $logoUrl ? ' hidden' : '',
            esc_attr__('Choose a logo', 'smooth-entree'),
            esc_attr__('Use this logo', 'smooth-entree'),
            esc_html__('Choose logo', 'smooth-entree'),
            esc_html__('Remove', 'smooth-entree'),
            esc_html__('Shown at the top of the email instead of the name of your venue. A wide logo on a white or transparent background works best.', 'smooth-entree')
        );

        printf(
            '<tr><th>%s</th><td><input type="color" name="mail_accent" value="%s"><p class="description">%s</p></td></tr>',
            esc_html__('Colour', 'smooth-entree'),
            esc_attr(Branding::accent()),
            esc_html__('For the button in the email, a line at the top of the email and the stripe on the PDF ticket. The text on the button turns black or white, whichever reads best.', 'smooth-entree')
        );

        printf(
            '<tr><th>%s</th><td><textarea name="mail_intro" rows="3" class="large-text">%s</textarea><p class="description">%s</p></td></tr>',
            esc_html__('Own text at the top', 'smooth-entree'),
            esc_textarea(Settings::string('mail_intro')),
            esc_html__('Below the greeting. For example: Great that you are coming! Dressing up is encouraged. For text that belongs to one event, use the field on that event.', 'smooth-entree')
        );

        printf(
            '<tr><th>%s</th><td><textarea name="mail_footer" rows="3" class="large-text">%s</textarea><p class="description">%s</p></td></tr>',
            esc_html__('Own text at the bottom', 'smooth-entree'),
            esc_textarea(Settings::string('mail_footer')),
            esc_html__('At the bottom of the email and the PDF ticket. For example your address, opening hours or a sponsor.', 'smooth-entree')
        );

        printf(
            '<tr><th>%s</th><td><label><input type="checkbox" name="pdf_attach" value="1"%s> %s</label><p class="description">%s</p></td></tr>',
            esc_html__('PDF ticket', 'smooth-entree'),
            checked(Branding::attachPdf(), true, false),
            esc_html__('Also attach the tickets as a PDF', 'smooth-entree'),
            esc_html__('One page per ticket, to print or save. The QR code works at the door just like the one in the email. An attachment makes the email a little heavier, so leave this off if your guests mostly show their phone.', 'smooth-entree')
        );

        // De herinnering: dezelfde kaartjes nog een keer, vlak voor de avond.
        $hours = Settings::int('reminder_hours_before');
        $choices = '';
        foreach ([3, 6, 24, 48] as $option) {
            $choices .= sprintf(
                '<option value="%d"%s>%s</option>',
                $option,
                selected($hours, $option, false),
                esc_html(
                    sprintf(
                        /* translators: %d: number of hours */
                        _n('%d hour before', '%d hours before', $option, 'smooth-entree'),
                        $option
                    )
                )
            );
        }

        printf(
            '<tr><th>%s</th><td><label><input type="checkbox" name="send_reminder" value="1"%s> %s</label> <select name="reminder_hours_before">%s</select><p class="description">%s</p></td></tr>',
            esc_html__('Reminder', 'smooth-entree'),
            checked(Settings::bool('send_reminder'), true, false),
            esc_html__('Send guests a reminder with their tickets', 'smooth-entree'),
            wp_kses($choices, ['option' => ['value' => true, 'selected' => true]]),
            esc_html__('With the same QR codes, so they have them at hand. Not for guests who ordered in those last hours: they just got their tickets.', 'smooth-entree')
        );

        echo '</tbody></table>';
    }

    /**
     * Het voorbeeld onder het formulier: de mail zoals een gast hem ziet,
     * met de opgeslagen instellingen, plus een proefmail en een proef-pdf.
     */
    private function renderTicketMailPreview(): void
    {
        $email = (string) wp_get_current_user()->user_email;
        $message = (new TicketsMessage())->sample($email);
        $html = $message->html;

        // In een browser bestaat cid: niet; daar komen de plaatjes zelf.
        foreach ($message->inlineImages as $image) {
            $data = @file_get_contents($image['path']);

            if (false !== $data) {
                $type = wp_check_filetype($image['name'])['type'];
                $html = str_replace(
                    'src="cid:' . $image['cid'] . '"',
                    'src="data:' . ($type ? $type : 'image/png') . ';base64,' . base64_encode($data) . '"',
                    $html
                );
            }
        }

        // Het voorbeeld wordt niet verstuurd, dus de tijdelijke bestanden
        // ruimen we hier zelf op.
        foreach (array_merge(array_column($message->inlineImages, 'path'), array_values($message->attachments)) as $path) {
            if (str_starts_with((string) $path, get_temp_dir()) && file_exists((string) $path)) {
                wp_delete_file((string) $path);
            }
        }

        echo '<h2>' . esc_html__('Preview', 'smooth-entree') . '</h2>';
        echo '<p class="smoothentree-muted">' . esc_html__('With the saved settings and made-up details. Save first to see a change here.', 'smooth-entree') . '</p>';

        echo '<div class="smoothentree-inline-form">';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        Menu::printFormFields('settings_testmail');
        printf(
            '<button class="button">%s</button>',
            esc_html(
                sprintf(
                    /* translators: %s: email address */
                    __('Send a test email to %s', 'smooth-entree'),
                    $email
                )
            )
        );
        echo '</form>';

        printf(
            '<a class="button" href="%s" target="_blank" rel="noopener">%s</a>',
            esc_url(wp_nonce_url(admin_url('admin-post.php?action=smoothentree_sample_pdf'), 'smoothentree_sample_pdf')),
            esc_html__('View a sample PDF ticket', 'smooth-entree')
        );
        echo '</div>';

        printf(
            '<iframe class="smoothentree-mail-preview" title="%s" sandbox="" srcdoc="%s"></iframe>',
            esc_attr__('Preview', 'smooth-entree'),
            esc_attr($html)
        );
    }

    /** De proef-pdf, via admin-post.php. */
    public static function downloadSamplePdf(): void
    {
        if (! current_user_can(Menu::CAPABILITY)) {
            wp_die(esc_html__('You do not have access to this.', 'smooth-entree'));
        }

        check_admin_referer('smoothentree_sample_pdf');

        TicketPdf::send((new TicketPdf())->sample(), TicketPdf::filename('2026-000123'));
    }

    private function renderGeneral(): void
    {
        $country = Settings::string('venue_country');

        echo '<table class="form-table"><tbody>';

        $this->textRow('venue_name', __('Venue name', 'smooth-entree'), Settings::string('venue_name'));

        echo '<tr><th>' . esc_html__('Country', 'smooth-entree') . '</th><td><select name="venue_country">';
        foreach (array_keys(VatRates::table()) as $code) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr($code),
                selected($country, $code, false),
                esc_html(VatRates::name($code))
            );
        }
        echo '</select><p class="description">'
            . esc_html__('Determines the VAT rates. Admission to an event is taxed in the country where the event takes place, so the guest\'s country does not matter.', 'smooth-entree')
            . '</p></td></tr>';

        $this->numberRow(
            'reservation_minutes',
            __('Reservation valid for (minutes)', 'smooth-entree'),
            Settings::int('reservation_minutes'),
            __('Tickets are held for this long during payment. Twenty minutes is plenty for most payment methods.', 'smooth-entree')
        );

        $this->moneyRow(
            'service_fee_cents',
            __('Service fee per ticket', 'smooth-entree'),
            Settings::int('service_fee_cents'),
            __('Added to the ticket price and goes to the venue\'s account. Leave at zero if you do not want to charge anything.', 'smooth-entree')
        );

        $this->textRow('service_fee_label', __('Name of that fee', 'smooth-entree'), Settings::string('service_fee_label'));
        $this->textRow('terms_url', __('Link to the terms and conditions', 'smooth-entree'), Settings::string('terms_url'));

        echo '<tr><th>' . esc_html__('Late payment', 'smooth-entree') . '</th><td>';
        foreach (
            [
                'accept_and_flag' => __('Admit anyway and flag it (recommended for a bar or cafe)', 'smooth-entree'),
                'auto_refund' => __('Refund automatically if there is no room left', 'smooth-entree'),
            ] as $value => $label
        ) {
            printf(
                '<label class="smoothentree-check"><input type="radio" name="overbooking_policy" value="%s"%s> %s</label>',
                esc_attr($value),
                checked(Settings::string('overbooking_policy'), $value, false),
                esc_html($label)
            );
        }
        echo '<p class="description">'
            . esc_html__('A payment can still come in after the reservation time. One extra guest is usually less trouble than sending money back.', 'smooth-entree')
            . '</p></td></tr>';

        echo '</tbody></table>';
    }

    private function renderPayments(): void
    {
        echo '<p>' . esc_html__('The payment goes straight from the guest to the venue\'s account. No intermediate account is involved.', 'smooth-entree') . '</p>';

        // De provider die in dit land het meest gebruikt wordt staat bovenaan
        // en krijgt een label. Wie er al een heeft, ziet aan "ingesteld" dat
        // hij klaar is; wie nog moet kiezen, hoeft niet te vergelijken.
        $country = Settings::string('venue_country');
        $countryName = VatRates::name($country);
        $recommended = GatewayRegistry::recommended($country);

        echo '<p class="smoothentree-muted">' . esc_html(
            sprintf(
                /* translators: %s: country name */
                __('The provider most used in %s is listed first. One is enough.', 'smooth-entree'),
                $countryName
            )
        ) . '</p>';

        foreach (Menu::attention() as $issue) {
            printf('<div class="notice notice-warning inline"><p>%s</p></div>', esc_html($issue));
        }

        // Twee koppelingen tegelijk mag, maar er kan er maar een de betaling
        // doen. Zonder keuze is dat de eerste die werkt, en dan zou een zaak
        // die net Stripe koppelde nog steeds bij Mollie uitkomen.
        $available = GatewayRegistry::availableForCheckout();

        if (count($available) > 1) {
            $current = (string) Settings::get('default_gateway', '');

            echo '<table class="form-table"><tbody><tr><th>' . esc_html__('Which provider do you use?', 'smooth-entree') . '</th><td><select name="default_gateway">';
            printf('<option value="">%s</option>', esc_html__('The first one that works', 'smooth-entree'));

            foreach ($available as $gatewayId => $option) {
                printf(
                    '<option value="%s"%s>%s</option>',
                    esc_attr($gatewayId),
                    selected($current, $gatewayId, false),
                    esc_html($option->label())
                );
            }

            echo '</select><p class="description">'
                . esc_html__('One is enough. If you want to switch, choose the other one here; the connection with the first stays in place.', 'smooth-entree')
                . '</p></td></tr></tbody></table>';
        }

        echo '<table class="form-table"><tbody><tr><th>' . esc_html__('Smooth Entree service fee', 'smooth-entree') . '</th><td>';

        // Het tarief zelf, zodat de zaak niet hoeft te raden wat er bij elk
        // kaartje afgaat. Zonder koppeling is er nog geen tarief. Is het ouder
        // dan een dag, dan eerst ophalen, zodat hier staat wat er nu geldt.
        \SmoothEntree\Payments\PlatformFee::refreshIfOld();
        $tariff = \SmoothEntree\Payments\PlatformFee::describe();
        if ('' !== $tariff) {
            echo '<p><strong>' . esc_html($tariff) . '</strong> '
                . esc_html__('Free tickets and reservations have no service fee.', 'smooth-entree') . '</p>';
        }

        printf(
            '<label><input type="checkbox" name="platform_fee_to_guest" value="1"%s> %s</label><br><span class="description">%s</span>',
            checked(Settings::bool('platform_fee_to_guest'), true, false),
            esc_html__('Pass on to the guest', 'smooth-entree'),
            esc_html__('On: the fee appears as a separate line on the receipt and is added to the ticket price. Off: the guest sees nothing of it and the venue carries it. This is separate from the transaction costs your payment provider charges.', 'smooth-entree')
        );
        echo '</td></tr></tbody></table>';

        foreach (GatewayRegistry::all() as $id => $gateway) {
            $fields = $gateway->settingsFields();

            // Mollie en Stripe hebben geen velden maar wel een paneel; interne
            // gateways (gratis, handmatig) hebben niets in te stellen.
            $connect = self::CONNECT[$id] ?? null;

            if (! $fields && null === $connect) {
                continue;
            }

            $stored = Settings::gateway($id);

            $labels = '';

            if ($gateway->isConfigured()) {
                $labels .= ' <span class="smoothentree-tag is-good">' . esc_html__('configured', 'smooth-entree') . '</span>';
            }

            if (null !== $recommended && $recommended->id() === $id) {
                $labels .= ' <span class="smoothentree-tag">' . esc_html(
                    sprintf(
                        /* translators: %s: country name */
                        __('recommended for %s', 'smooth-entree'),
                        $countryName
                    )
                ) . '</span>';
            }

            printf('<h2>%s%s</h2>', esc_html($gateway->label()), wp_kses_post($labels));

            if (null !== $connect) {
                $this->renderConnect($connect, $gateway->label());
            }

            if (! $fields) {
                // Stripe hoeft dit niet: de plugin haalt de stand van een
                // betaling zelf op via het relais, dus er valt bij de provider
                // niets in te stellen.
                if ($gateway->capabilities()->webhooks) {
                    printf(
                        '<p class="smoothentree-muted">%s<br><code>%s</code></p>',
                        esc_html__('Set this address at the provider as the webhook URL:', 'smooth-entree'),
                        esc_html(WebhookEndpoint::url($id))
                    );
                }

                continue;
            }

            echo '<table class="form-table"><tbody>';

            foreach ($fields as $key => $field) {
                $name = sprintf('gateway[%s][%s]', $id, $key);
                $value = (string) ($stored[$key] ?? '');

                echo '<tr><th>' . esc_html($field['label']) . '</th><td>';

                if ('checkbox' === $field['type']) {
                    printf(
                        '<label><input type="checkbox" name="%s" value="1"%s> %s</label>',
                        esc_attr($name),
                        checked('' !== $value && '0' !== $value, true, false),
                        esc_html($field['label'])
                    );
                } else {
                    printf(
                        '<input type="%s" name="%s" value="%s" class="regular-text" autocomplete="off">',
                        esc_attr('password' === $field['type'] ? 'password' : 'text'),
                        esc_attr($name),
                        esc_attr('password' === $field['type'] && '' !== $value ? '' : $value)
                    );

                    if ('password' === $field['type'] && '' !== $value) {
                        echo ' <span class="smoothentree-muted">' . esc_html__('(filled in, leave empty to keep)', 'smooth-entree') . '</span>';
                    }
                }

                if (! empty($field['help'])) {
                    echo '<p class="description">' . esc_html($field['help']) . '</p>';
                }

                echo '</td></tr>';
            }

            echo '</tbody></table>';

            printf(
                '<p class="smoothentree-muted">%s<br><code>%s</code></p>',
                esc_html__('Set this address at the provider as the exchange or webhook URL:', 'smooth-entree'),
                esc_html(WebhookEndpoint::url($id))
            );
        }

        echo '<h2>' . esc_html__('Platform', 'smooth-entree') . '</h2>';
        echo '<table class="form-table"><tbody>';
        $this->textRow(
            'partner_code',
            __('Partner code', 'smooth-entree'),
            Settings::string('partner_code'),
            __('Sent to Pay. as stats.object, so transactions can be linked to this integration.', 'smooth-entree')
        );
        echo '</tbody></table>';
    }

    /**
     * De koppeling met Mollie: verbinden, wat er verbonden is, ontkoppelen.
     * De knoppen zijn links naar admin-post.php met een eigen nonce, want we
     * zitten hier al in het formulier van de instellingen en een formulier in
     * een formulier bestaat niet.
     */
    /** @var array<string, class-string<ProviderConnect>> */
    private const CONNECT = [
        MollieConnect::ID => MollieConnect::class,
        StripeConnect::ID => StripeConnect::class,
    ];

    /** @param class-string<ProviderConnect> $connect */
    /**
     * Waar hoort het vinkje "Testmodus"? Bij Mollie bij de koppeling: daar mag
     * het altijd om. Bij Stripe juist ervoor, want daar zit de koppeling in
     * een van twee gescheiden werelden en ligt de keuze bij het verbinden.
     *
     * @param class-string<\SmoothEntree\Payments\Connect\ProviderConnect> $connect
     */
    private static function showsTestCheckbox(string $connect): bool
    {
        return $connect::isConnected() && ! $connect::modeIsChosenAtConnect();
    }

    /** @param class-string<\SmoothEntree\Payments\Connect\ProviderConnect> $connect */
    private function renderTestMode(string $connect, string $description): void
    {
        printf(
            '<p><label><input type="checkbox" name="%s" value="1"%s> %s</label><br><span class="description">%s</span></p>',
            esc_attr($connect::ID . '_test_mode'),
            checked($connect::testMode(), true, false),
            esc_html__('Test mode', 'smooth-entree'),
            esc_html($description)
        );
    }

    private function renderConnect(string $connect, string $label): void
    {
        $s = $connect::state();

        echo '<div class="smoothentree-connect">';

        if ($connect::isConnected()) {
            printf(
                '<p><strong>%s</strong> %s</p>',
                /* translators: %s: payment provider name */
                esc_html(sprintf(__('Connected to %s.', 'smooth-entree'), $label)),
                esc_html(
                    sprintf(
                        /* translators: 1: Mollie organization name, 2: profile name */
                        __('Account %1$s, profile %2$s.', 'smooth-entree'),
                        (string) ($s['organization_name'] ?? ''),
                        (string) ($s['profile_name'] ?? '')
                    )
                )
            );

            if ('verified' !== (string) ($s['profile_status'] ?? '')) {
                printf(
                    '<p class="smoothentree-warning">%s</p>',
                    esc_html(
                        sprintf(
                            /* translators: %s: status of the Mollie profile */
                            __('This account has the status "%s" at the provider and cannot accept payments until it has been approved.', 'smooth-entree'),
                            (string) ($s['profile_status'] ?? '')
                        )
                    )
                );
            }

            if ($connect::feeIsStale()) {
                echo '<p class="smoothentree-warning">' . esc_html__('This site has not been in contact with smoothentree.com for two weeks. Payments continue as normal.', 'smooth-entree') . '</p>';
            }

            if (self::showsTestCheckbox($connect)) {
                $this->renderTestMode($connect, __('Payments go to the provider\'s test environment and no money is transferred. Turn this off for real sales.', 'smooth-entree'));
            } elseif ($connect::testMode()) {
                echo '<p class="smoothentree-warning">' . esc_html__('This is a test connection: no money is transferred. Disconnect and connect again with test mode off as soon as you want to sell for real.', 'smooth-entree') . '</p>';
            }

            printf(
                '<p><a class="button" href="%s" data-smoothentree-confirm="%s">%s</a></p>',
                esc_url($connect::actionUrl('disconnect')),
                esc_attr__('Disconnect? Payments in progress will still be handled; new ones are not possible until you connect again.', 'smooth-entree'),
                esc_html__('Disconnect', 'smooth-entree')
            );
        } else {
            if ($connect::isRevoked()) {
                echo '<p class="smoothentree-warning">' . esc_html__('The connection was revoked by the provider. Connect again.', 'smooth-entree') . '</p>';
            }

            /* translators: %s: payment provider name */
            echo '<p>' . esc_html(sprintf(__('Connect your own %s account in one click. The money from ticket sales goes straight to that account.', 'smooth-entree'), $label)) . '</p>';
            echo '<p class="smoothentree-muted">' . esc_html__('On the provider\'s screen, choose the account of your own venue.', 'smooth-entree') . '</p>';

            // Bij een provider waar test en live twee gescheiden werelden zijn
            // hoort de keuze in de knop te zitten. Een vinkje dat je eerst moet
            // opslaan raak je kwijt zodra je op de knop ernaast klikt, en dan
            // verbind je live terwijl je dacht te testen.
            if ($connect::modeIsChosenAtConnect()) {
                printf(
                    '<p class="smoothentree-muted">%s<br><a href="%s">%s</a></p>',
                    esc_html__('You can also try it out first. No money is transferred then, and you connect again later for real sales.', 'smooth-entree'),
                    esc_url($connect::actionUrl('test')),
                    /* translators: %s: payment provider name */
                    esc_html(sprintf(__('Connect with a %s test account', 'smooth-entree'), $label))
                );
            }

            printf(
                '<p><a class="button button-primary" href="%s">%s</a> <a class="button" href="%s">%s</a></p>',
                esc_url($connect::actionUrl('start')),
                /* translators: %s: payment provider name */
                esc_html(sprintf(__('Connect with %s', 'smooth-entree'), $label)),
                esc_url($connect::actionUrl('signup')),
                /* translators: %s: payment provider name */
                esc_html(sprintf(__('No %s account yet? Create one and connect', 'smooth-entree'), $label))
            );
            echo '<p class="smoothentree-muted">' . esc_html__('Without a connection, guests can only make free reservations.', 'smooth-entree') . '</p>';

            echo '<p class="smoothentree-muted">' . esc_html__('Smooth Entree may receive a fee from the provider for an account created through this button. That does not change what you or your guests pay.', 'smooth-entree') . '</p>';
        }

        echo '</div>';
    }

    private function renderMail(): void
    {
        echo '<table class="form-table"><tbody>';

        echo '<tr><th>' . esc_html__('Sending method', 'smooth-entree') . '</th><td><select name="mail_transport">';
        foreach (Mailer::transports() as $id => $transport) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr($id),
                selected(Settings::string('mail_transport'), $id, false),
                esc_html($transport->label())
            );
        }
        echo '</select><p class="description">'
            . esc_html__('An email service with an API also works when the hosting blocks SMTP, and shows whether an email arrived.', 'smooth-entree')
            . '</p></td></tr>';

        $this->textRow('mail_from_name', __('Sender name', 'smooth-entree'), Settings::string('mail_from_name'));
        $this->textRow(
            'mail_from_email',
            __('Sender address', 'smooth-entree'),
            Settings::string('mail_from_email'),
            __('Must be on your own domain. A gmail address is rejected by Gmail and Outlook.', 'smooth-entree')
        );
        $this->textRow('mail_reply_to', __('Reply-to address', 'smooth-entree'), Settings::string('mail_reply_to'));
        $this->textRow('mail_bcc', __('Bcc to', 'smooth-entree'), Settings::string('mail_bcc'));

        echo '</tbody></table>';

        foreach (Mailer::transports() as $id => $transport) {
            $fields = $transport->settingsFields();

            if (! $fields) {
                continue;
            }

            $stored = Settings::gateway('mail_' . $id);

            printf('<h2>%s</h2><table class="form-table"><tbody>', esc_html($transport->label()));

            foreach ($fields as $key => $field) {
                $value = (string) ($stored[$key] ?? '');
                printf(
                    '<tr><th>%s</th><td><input type="%s" name="mail_credentials[%s][%s]" value="%s" class="regular-text" autocomplete="off">%s</td></tr>',
                    esc_html($field['label']),
                    esc_attr('password' === $field['type'] ? 'password' : 'text'),
                    esc_attr($id),
                    esc_attr($key),
                    esc_attr('password' === $field['type'] && '' !== $value ? '' : $value),
                    ! empty($field['help']) ? '<p class="description">' . esc_html($field['help']) . '</p>' : ''
                );
            }

            echo '</tbody></table>';
        }
    }

    private function renderPrivacy(): void
    {
        echo '<table class="form-table"><tbody>';

        $this->numberRow(
            'retention_months',
            __('Keep data for (months after the event)', 'smooth-entree'),
            Settings::int('retention_months'),
            __('After that, name, email address and phone number are erased. Amounts and VAT are kept because of the legal retention obligation.', 'smooth-entree')
        );

        printf(
            '<tr><th>%s</th><td><label class="smoothentree-check"><input type="checkbox" name="delete_data_on_uninstall" value="1"%s> %s</label><p class="description">%s</p></td></tr>',
            esc_html__('When the plugin is deleted', 'smooth-entree'),
            checked(Settings::bool('delete_data_on_uninstall'), true, false),
            esc_html__('Erase all orders and tickets', 'smooth-entree'),
            esc_html__('Off by default. Deleting the plugin should not erase your sales history.', 'smooth-entree')
        );

        echo '</tbody></table>';
    }

    public function handle(string $task): string
    {
        if ('settings_testmail' === $task) {
            $email = (string) wp_get_current_user()->user_email;
            $logId = (new Mailer())->send((new TicketsMessage())->sample($email));
            $sent = $logId > 0 && 'failed' !== (string) (new Mailer())->logStatus($logId);

            return Menu::notice(
                'smoothentree-settings',
                $sent
                    /* translators: %s: email address */
                    ? sprintf(__('Test email sent to %s.', 'smooth-entree'), $email)
                    : __('The test email could not be sent. Check the sending method on the Email tab.', 'smooth-entree'),
                $sent ? 'success' : 'error',
                ['tab' => 'ticketmail']
            );
        }

        $tab = substr($task, strlen('settings_'));

        $values = [];

        if ('ticketmail' === $tab) {
            $logo = isset($_POST['mail_logo_id']) ? absint(wp_unslash($_POST['mail_logo_id'])) : 0;
            $accent = isset($_POST['mail_accent']) ? sanitize_hex_color((string) wp_unslash($_POST['mail_accent'])) : '';

            $values['mail_logo_id'] = $logo > 0 && wp_attachment_is_image($logo) ? $logo : 0;
            $values['mail_accent'] = is_string($accent) ? $accent : '';
            $values['mail_intro'] = isset($_POST['mail_intro']) ? sanitize_textarea_field((string) wp_unslash($_POST['mail_intro'])) : '';
            $values['mail_footer'] = isset($_POST['mail_footer']) ? sanitize_textarea_field((string) wp_unslash($_POST['mail_footer'])) : '';
            $values['pdf_attach'] = ! empty($_POST['pdf_attach']);
            $values['send_reminder'] = ! empty($_POST['send_reminder']);

            $hours = isset($_POST['reminder_hours_before']) ? absint(wp_unslash($_POST['reminder_hours_before'])) : 24;
            $values['reminder_hours_before'] = in_array($hours, [3, 6, 24, 48], true) ? $hours : 24;
        }

        foreach (
            [
                'venue_name', 'venue_country', 'service_fee_label', 'terms_url',
                'overbooking_policy', 'mail_transport', 'mail_from_name',
                'mail_from_email', 'mail_reply_to', 'mail_bcc', 'partner_code',
            ] as $key
        ) {
            if (isset($_POST[$key])) {
                $values[$key] = sanitize_text_field((string) wp_unslash($_POST[$key]));
            }
        }

        foreach (['reservation_minutes', 'retention_months'] as $key) {
            if (isset($_POST[$key])) {
                $values[$key] = max(0, (int) $_POST[$key]);
            }
        }

        if (isset($_POST['service_fee_cents'])) {
            $values['service_fee_cents'] = Money::parse(
                sanitize_text_field((string) wp_unslash($_POST['service_fee_cents']))
            );
        }

        if ('privacy' === $tab) {
            $values['delete_data_on_uninstall'] = ! empty($_POST['delete_data_on_uninstall']);
        }

        if ('betalen' === $tab) {
            $values['platform_fee_to_guest'] = ! empty($_POST['platform_fee_to_guest']);
        }

        if ('betalen' === $tab && isset($_POST['default_gateway'])) {
            $gekozen = sanitize_key((string) wp_unslash($_POST['default_gateway']));
            $values['default_gateway'] = isset(GatewayRegistry::availableForCheckout()[$gekozen]) ? $gekozen : '';
        }

        // De testmodus hoort bij de koppeling en niet bij een sleutelveld, dus
        // die wordt hier apart opgeslagen. Alleen waar het vinkje ook echt op
        // het scherm stond: anders zou een scherm zonder vinkje de keuze
        // wissen.
        if ('betalen' === $tab) {
            foreach (self::CONNECT as $id => $connect) {
                if (self::showsTestCheckbox($connect)) {
                    Settings::saveGateway($id, array_merge($connect::state(), ['test_mode' => empty($_POST[$id . '_test_mode']) ? '0' : '1']));
                }
            }
        }

        if ($values) {
            Settings::update($values);
        }

        $this->saveCredentials('gateway', static fn (string $id): string => $id);
        $this->saveCredentials('mail_credentials', static fn (string $id): string => 'mail_' . $id);

        return Menu::notice('smoothentree-settings', __('Saved.', 'smooth-entree'), 'success', ['tab' => $tab]);
    }

    /**
     * Sleutels opslaan zonder ze te wissen als het veld leeg blijft: een
     * wachtwoordveld toont de bestaande waarde niet, dus leeg betekent
     * "ongewijzigd" en niet "verwijderen".
     */
    private function saveCredentials(string $field, callable $prefix): void
    {
        if (! isset($_POST[$field]) || ! is_array($_POST[$field])) {
            return;
        }

        // map_deep maakt elke waarde in de lijst schoon voordat er iets mee
        // gebeurt; de sleutels gaan hieronder nog door sanitize_key().
        foreach (map_deep(wp_unslash($_POST[$field]), 'sanitize_text_field') as $id => $values) {
            if (! is_array($values)) {
                continue;
            }

            $key = $prefix(sanitize_key((string) $id));
            $existing = Settings::gateway($key);
            $merged = $existing;

            foreach ($values as $name => $value) {
                $name = sanitize_key((string) $name);
                $value = sanitize_text_field((string) $value);

                if ('' === $value && ! empty($existing[$name])) {
                    continue;
                }

                $merged[$name] = $value;
            }

            Settings::saveGateway($key, $merged);
        }
    }

    private function textRow(string $name, string $label, string $value, string $help = ''): void
    {
        printf(
            '<tr><th>%s</th><td><input type="text" name="%s" value="%s" class="regular-text">%s</td></tr>',
            esc_html($label),
            esc_attr($name),
            esc_attr($value),
            '' !== $help ? '<p class="description">' . esc_html($help) . '</p>' : ''
        );
    }

    private function numberRow(string $name, string $label, int $value, string $help = ''): void
    {
        printf(
            '<tr><th>%s</th><td><input type="number" name="%s" value="%d" class="small-text" min="0">%s</td></tr>',
            esc_html($label),
            esc_attr($name),
            (int) $value,
            '' !== $help ? '<p class="description">' . esc_html($help) . '</p>' : ''
        );
    }

    private function moneyRow(string $name, string $label, int $cents, string $help = ''): void
    {
        printf(
            '<tr><th>%s</th><td><input type="text" name="%s" value="%s" class="small-text">%s</td></tr>',
            esc_html($label),
            esc_attr($name),
            esc_attr(number_format($cents / 100, 2, ',', '')),
            '' !== $help ? '<p class="description">' . esc_html($help) . '</p>' : ''
        );
    }
}
