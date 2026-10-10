<?php

declare(strict_types=1);

namespace SmoothEntree\Admin;

use SmoothEntree\Install\Migrator;
use SmoothEntree\Jobs\Scheduler;
use SmoothEntree\Payments\Mollie\MollieConnect;
use SmoothEntree\Payments\Stripe\StripeConnect;
use SmoothEntree\Support\Http;
use SmoothEntree\Support\Settings;

/**
 * Een probleem, idee of vraag rechtstreeks naar ons sturen.
 *
 * Er gaat alleen iets weg als iemand hier zelf op de knop drukt, en het
 * scherm laat vooraf precies zien wat er meegaat. De technische gegevens
 * staan standaard uit: aanvinken is een keuze, geen vinkje dat je moet
 * vinden om het uit te zetten. Er gaat nooit iets mee over gasten,
 * bestellingen, sleutels of wachtwoorden.
 *
 * De technische gegevens zijn bewust Engels en niet vertaald. Ze zijn voor
 * ons, en "PHP 8.2" leest in elke taal hetzelfde; een melding uit een
 * Japanse site moet net zo goed te lezen zijn als een uit een Nederlandse.
 *
 * Lukt het versturen niet, dan blijft het bericht een uur bewaard voor deze
 * gebruiker en staat het bij terugkomst weer in het formulier: wie net een
 * lang verhaal heeft getikt over wat er misging, moet dat niet kwijt zijn
 * omdat ook nog de verbinding hapert.
 */
final class FeedbackScreen
{
    public const SLUG = 'smoothentree-feedback';

    private const ENDPOINT = 'https://smoothentree.com/connect/feedback';
    private const DRAFT = 'smoothentree_feedback_draft_';
    private const MAX_MESSAGE = 5000;
    private const MAX_DETAILS = 19000;
    private const KINDS = ['problem', 'idea', 'question'];

    public function register(): void
    {
        add_filter('admin_footer_text', [$this, 'footerText']);
    }

    /**
     * Onderaan elk scherm van de plugin een link hierheen, op de plek waar
     * WordPress anders "Bedankt voor het maken met WordPress" zet.
     */
    public function footerText(mixed $text): mixed
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if (null === $screen || (! str_contains((string) $screen->id, 'smoothentree') && \SmoothEntree\Events\PostType::POST_TYPE !== $screen->post_type)) {
            return $text;
        }

        return wp_kses(
            sprintf(
                /* translators: %s: link to the feedback screen */
                __('Something not working, or an idea? <a href="%s">Let us know</a>.', 'smooth-entree'),
                esc_url(Menu::url(self::SLUG))
            ),
            ['a' => ['href' => true]]
        );
    }

    public function render(): void
    {
        $draft = $this->takeDraft();
        $kind = in_array($draft['kind'] ?? '', self::KINDS, true) ? (string) $draft['kind'] : 'problem';
        $replyTo = (string) ($draft['reply_to'] ?? wp_get_current_user()->user_email);
        $withDetails = ! empty($draft['details']);

        echo '<div class="wrap smoothentree-admin smoothentree-feedback">';
        echo '<h1>' . esc_html__('Feedback', 'smooth-entree') . '</h1>';
        Menu::renderNotice();

        echo '<p class="smoothentree-feedback__intro">' . esc_html__('Something not working, an idea, or a question? Let us know. Smooth Entree is still young, and every message helps make it better.', 'smooth-entree') . '</p>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="smoothentree-panel">';
        Menu::printFormFields('feedback_send');

        echo '<fieldset class="smoothentree-feedback__kinds"><legend>' . esc_html__('What is it about?', 'smooth-entree') . '</legend>';
        $labels = [
            'problem' => __('Something does not work', 'smooth-entree'),
            'idea' => __('An idea or wish', 'smooth-entree'),
            'question' => __('A question', 'smooth-entree'),
        ];
        foreach ($labels as $value => $label) {
            printf(
                '<label><input type="radio" name="kind" value="%s"%s> %s</label>',
                esc_attr($value),
                checked($kind, $value, false),
                esc_html($label)
            );
        }
        echo '</fieldset>';

        printf(
            '<p><label for="smoothentree-feedback-message"><strong>%s</strong></label><br><textarea id="smoothentree-feedback-message" name="message" rows="8" class="large-text" maxlength="%d" required>%s</textarea></p>',
            esc_html__('Your message', 'smooth-entree'),
            (int) self::MAX_MESSAGE,
            esc_textarea((string) ($draft['message'] ?? ''))
        );

        printf(
            '<p><label for="smoothentree-feedback-email"><strong>%s</strong></label><br><input type="email" id="smoothentree-feedback-email" name="reply_to" class="regular-text" value="%s"><br><span class="smoothentree-muted">%s</span></p>',
            esc_html__('Email address for our reply', 'smooth-entree'),
            esc_attr($replyTo),
            esc_html__('Leave it empty if you do not need a reply.', 'smooth-entree')
        );

        printf(
            '<p><label><input type="checkbox" name="details" value="1"%s> %s</label><br><span class="smoothentree-muted">%s</span></p>',
            checked($withDetails, true, false),
            esc_html__('Add technical details about this site', 'smooth-entree'),
            esc_html__('Recommended for problems: it often saves a round of questions.', 'smooth-entree')
        );

        echo '<details class="smoothentree-feedback__details"><summary>' . esc_html__('Show what is sent', 'smooth-entree') . '</summary>';
        echo '<p>' . esc_html__('Sent to smoothentree.com: your message, the email address above and the address of this site. With the box ticked, also the details below. Never anything about your guests or orders, and no keys or passwords.', 'smooth-entree') . '</p>';
        printf('<pre>%s</pre>', esc_html($this->details()));
        echo '</details>';

        echo '<p><button class="button button-primary">' . esc_html__('Send to Smooth Entree', 'smooth-entree') . '</button></p>';
        echo '</form>';

        echo '<p class="smoothentree-muted">' . wp_kses(
            sprintf(
                /* translators: %s: address of the support forum */
                __('Prefer to ask in public? Use the <a href="%s">support forum on wordpress.org</a>.', 'smooth-entree'),
                esc_url('https://wordpress.org/support/plugin/smooth-entree/')
            ),
            ['a' => ['href' => true]]
        ) . '</p>';

        echo '</div>';
    }

    public function handle(string $task): string
    {
        if ('feedback_send' !== $task) {
            return Menu::url(self::SLUG);
        }

        // Nonce en rechten zijn gecontroleerd in Menu::handlePost().
        // phpcs:disable WordPress.Security.NonceVerification.Missing
        $kind = isset($_POST['kind']) ? sanitize_key((string) wp_unslash($_POST['kind'])) : '';
        $message = isset($_POST['message']) ? sanitize_textarea_field((string) wp_unslash($_POST['message'])) : '';
        $replyTo = isset($_POST['reply_to']) ? sanitize_email((string) wp_unslash($_POST['reply_to'])) : '';
        $rawReplyTo = isset($_POST['reply_to']) ? sanitize_text_field((string) wp_unslash($_POST['reply_to'])) : '';
        $withDetails = ! empty($_POST['details']);
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $kind = in_array($kind, self::KINDS, true) ? $kind : 'problem';
        $draft = ['kind' => $kind, 'message' => $message, 'reply_to' => $rawReplyTo, 'details' => $withDetails];

        if ('' === trim($message)) {
            return $this->back($draft, __('Write a message first.', 'smooth-entree'));
        }

        if (mb_strlen($message) > self::MAX_MESSAGE) {
            return $this->back(
                $draft,
                /* translators: %d: maximum number of characters */
                sprintf(__('The message is too long; the maximum is %d characters.', 'smooth-entree'), self::MAX_MESSAGE)
            );
        }

        if ('' !== $rawReplyTo && ! is_email($replyTo)) {
            return $this->back($draft, __('That email address does not look right.', 'smooth-entree'));
        }

        /** @var string $endpoint */
        $endpoint = apply_filters('smoothentree_feedback_endpoint', self::ENDPOINT);

        $response = Http::request(
            'POST',
            $endpoint,
            ['Content-Type' => 'application/x-www-form-urlencoded'],
            http_build_query(
                [
                    'kind' => $kind,
                    'message' => $message,
                    'reply_to' => $replyTo,
                    'site' => home_url('/'),
                    'locale' => get_user_locale(),
                    'version' => \SmoothEntree\VERSION,
                    'details' => $withDetails ? $this->details() : '',
                ],
                '',
                '&'
            ),
            Http::TIMEOUT_INTERACTIVE
        );

        if (429 === $response['status']) {
            return $this->back($draft, __('Too many messages in a short time. Please try again in an hour.', 'smooth-entree'));
        }

        if (! $response['ok'] || true !== ($response['json']['ok'] ?? null)) {
            return $this->back(
                $draft,
                sprintf(
                    /* translators: %s: email address */
                    __('smoothentree.com could not be reached, so nothing was sent. Your message is still below: try again later, or email it to %s.', 'smooth-entree'),
                    'info@smoothentree.com'
                )
            );
        }

        return Menu::notice(
            self::SLUG,
            '' !== $replyTo
                ? __('Thank you, your message has been sent. We will reply by email.', 'smooth-entree')
                : __('Thank you, your message has been sent.', 'smooth-entree')
        );
    }

    /**
     * Wat er over deze site meegaat als het vakje aan staat. Een regel per
     * onderwerp, zodat het in een mail meteen leesbaar is.
     */
    public function details(): string
    {
        global $wpdb;

        $theme = wp_get_theme();
        $cron = Scheduler::cronHealth();

        $lines = [
            'Smooth Entree' => \SmoothEntree\VERSION,
            'WordPress' => get_bloginfo('version') . (is_multisite() ? ' (multisite)' : ''),
            'PHP' => PHP_VERSION,
            'Database' => method_exists($wpdb, 'db_server_info') ? (string) $wpdb->db_server_info() : (string) $wpdb->db_version(),
            'Site language' => get_locale(),
            'Time zone' => wp_timezone_string(),
            'Theme' => $theme->get('Name') . ' ' . $theme->get('Version') . (wp_is_block_theme() ? ' (block theme)' : ''),
            'Permalinks' => '' !== (string) get_option('permalink_structure') ? (string) get_option('permalink_structure') : 'plain',
            'Background tasks' => $this->cronLine($cron),
            'Email sending' => Settings::string('mail_transport'),
            'Payments' => $this->paymentsLine(),
        ];

        $dbError = Migrator::lastError();
        if ('' !== $dbError) {
            $lines['Database problem'] = $dbError;
        }

        $lines['Other active plugins'] = $this->pluginsLine();

        $text = '';
        foreach ($lines as $label => $value) {
            $text .= $label . ': ' . $value . "\n";
        }

        return mb_substr(rtrim($text), 0, self::MAX_DETAILS);
    }

    /** @param array{action_scheduler: bool, wp_cron_disabled: bool, last_run: int, stale: bool} $cron */
    private function cronLine(array $cron): string
    {
        $parts = [$cron['action_scheduler'] ? 'Action Scheduler' : 'WP-Cron'];

        if ($cron['wp_cron_disabled']) {
            $parts[] = 'DISABLE_WP_CRON';
        }

        $parts[] = $cron['last_run'] > 0
            ? 'last run ' . (int) round((time() - $cron['last_run']) / 60) . ' min ago'
            : 'never run';

        return implode(', ', $parts);
    }

    private function paymentsLine(): string
    {
        $parts = [];

        foreach ([MollieConnect::class => 'Mollie', StripeConnect::class => 'Stripe'] as $connect => $label) {
            if ($connect::isRevoked()) {
                $parts[] = $label . ' (revoked)';
            } elseif ($connect::isConnected()) {
                $parts[] = $label . ($connect::testMode() ? ' (test)' : ' (live)');
            }
        }

        return $parts ? implode(', ', $parts) : 'none connected';
    }

    private function pluginsLine(): string
    {
        if (! function_exists('get_plugins')) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }

        $all = get_plugins();
        $names = [];

        foreach ((array) get_option('active_plugins', []) as $file) {
            $file = (string) $file;

            if (! isset($all[$file]) || SMOOTHENTREE_BASENAME === $file) {
                continue;
            }

            $names[] = $all[$file]['Name'] . ' ' . $all[$file]['Version'];
        }

        return $names ? implode(', ', $names) : 'none';
    }

    /**
     * Terug naar het formulier met een foutmelding, en het bericht bewaard
     * zodat het er weer in staat.
     *
     * @param array<string, mixed> $draft
     */
    private function back(array $draft, string $message): string
    {
        set_transient(self::DRAFT . get_current_user_id(), $draft, HOUR_IN_SECONDS);

        return Menu::notice(self::SLUG, $message, 'error');
    }

    /** @return array<string, mixed> */
    private function takeDraft(): array
    {
        $key = self::DRAFT . get_current_user_id();
        $draft = get_transient($key);

        if (! is_array($draft)) {
            return [];
        }

        delete_transient($key);

        return $draft;
    }
}
