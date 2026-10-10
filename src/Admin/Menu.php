<?php

declare(strict_types=1);

namespace SmoothEntree\Admin;

use SmoothEntree\Payments\GatewayRegistry;
use SmoothEntree\Payments\Mollie\MollieConnect;
use SmoothEntree\Payments\Stripe\StripeConnect;

use SmoothEntree\Events\PostType;
use SmoothEntree\Support\Assets;

/**
 * Het beheermenu.
 *
 * Volgorde is niet willekeurig: bovenaan staat waar een cafehouder dagelijks
 * is (vandaag, bestellingen), onderaan wat je een keer instelt.
 */
final class Menu
{
    public const CAPABILITY = 'edit_others_posts';
    public const SLUG = 'smoothentree';

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addPages']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue']);
        add_action('admin_post_smoothentree_action', [$this, 'handlePost']);
        add_action('admin_post_smoothentree_sample_pdf', [SettingsScreen::class, 'downloadSamplePdf']);
        add_action('admin_post_smoothentree_order_pdf', [OrdersScreen::class, 'downloadPdf']);
        (new FeedbackScreen())->register();
    }

    public function addPages(): void
    {
        $attention = count(self::attention());

        add_menu_page(
            __('Ticket sales', 'smooth-entree'),
            __('Ticket sales', 'smooth-entree') . self::bubble($attention),
            self::CAPABILITY,
            self::SLUG,
            [new Dashboard(), 'render'],
            'dashicons-tickets-alt',
            26
        );

        $pages = [
            // Geen callback: het eerste submenu-item wijst naar dezelfde
            // pagina als het hoofdmenu. Zet je er wel een callback bij, dan
            // hangt WordPress er een tweede aan dezelfde hook en wordt het hele
            // scherm twee keer getekend, meldingen en al.
            [self::SLUG, __('Today', 'smooth-entree'), ''],
            ['smoothentree-orders', __('Orders', 'smooth-entree'), [new OrdersScreen(), 'render']],
            ['smoothentree-devices', __('Door scanners', 'smooth-entree'), [new DevicesScreen(), 'render']],
            ['smoothentree-settings', __('Settings', 'smooth-entree') . self::bubble($attention), [new SettingsScreen(), 'render']],
            ['smoothentree-import', __('Import', 'smooth-entree'), [new ImportScreen(), 'render']],
            ['smoothentree-health', __('Health', 'smooth-entree'), [new HealthScreen(), 'render']],
            [FeedbackScreen::SLUG, __('Feedback', 'smooth-entree'), [new FeedbackScreen(), 'render']],
        ];

        foreach ($pages as [$slug, $title, $callback]) {
            add_submenu_page(self::SLUG, wp_strip_all_tags($title), $title, self::CAPABILITY, $slug, $callback);
        }

        // De gastenlijst staat niet in het menu: je komt er vanaf de
        // bestellingen van een avond, en anders heeft hij geen betekenis.
        add_submenu_page(
            '',
            __('Guest list', 'smooth-entree'),
            __('Guest list', 'smooth-entree'),
            self::CAPABILITY,
            GuestListScreen::SLUG,
            [new GuestListScreen(), 'render']
        );

        // Het post type hangt onder dit menu (show_in_menu => 'smoothentree'), maar
        // WordPress zet het achteraan; dat is precies goed.
        remove_submenu_page(self::SLUG, self::SLUG . '#duplicate');
    }

    /**
     * Wat er aan de betaalkant niet in orde is, als korte zinnen. Leeg is
     * goed. Dit staat als bolletje bij het menu, net als bij een update, en
     * het tabblad Betalen zegt wat er precies aan de hand is.
     *
     * Geen netwerk hier: dit draait bij elk beheerscherm.
     *
     * @return array<int, string>
     */
    public static function attention(): array
    {
        $issues = [];

        foreach ([MollieConnect::class => 'Mollie', StripeConnect::class => 'Stripe'] as $connect => $label) {
            if ($connect::isRevoked()) {
                /* translators: %s: payment provider name */
                $issues[] = sprintf(__('The connection with %s has been revoked.', 'smooth-entree'), $label);
            } elseif ($connect::isConnected() && 'verified' !== (string) ($connect::state()['profile_status'] ?? '')) {
                /* translators: %s: payment provider name */
                $issues[] = sprintf(__('The %s account has not been approved yet.', 'smooth-entree'), $label);
            }
        }

        if (! $issues && ! GatewayRegistry::hasExternalConfigured()) {
            $issues[] = __('No payment provider is connected yet.', 'smooth-entree');
        }

        return $issues;
    }

    /** Het rode bolletje van WordPress zelf, zoals bij updates. */
    private static function bubble(int $count): string
    {
        if ($count <= 0) {
            return '';
        }

        return sprintf(
            ' <span class="update-plugins count-%1$d" title="%2$s"><span class="plugin-count">%1$d</span></span>',
            $count,
            esc_attr(implode(' ', self::attention()))
        );
    }

    public function enqueue(string $hook): void
    {
        if (! str_contains($hook, 'smoothentree') && PostType::POST_TYPE !== get_post_type()) {
            return;
        }

        wp_enqueue_style(
            'smoothentree-admin',
            Assets::url('assets/admin.css'),
            [],
            Assets::version('assets/admin.css')
        );

        // Bevestigingen, afdrukken en "selecteer dit veld": klein, maar het
        // hoort in een bestand en niet als onclick in de knoppen.
        wp_enqueue_script(
            'smoothentree-admin',
            Assets::url('assets/admin.js'),
            [],
            Assets::version('assets/admin.js'),
            true
        );
    }

    /**
     * Een ingang voor alle formulieren in het beheerscherm. Elk formulier
     * stuurt een veld smoothentree_task mee; de bijbehorende klasse handelt het af.
     */
    public function handlePost(): void
    {
        if (! current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have access to this.', 'smooth-entree'));
        }

        $task = isset($_POST['smoothentree_task']) ? sanitize_key((string) wp_unslash($_POST['smoothentree_task'])) : '';
        check_admin_referer('smoothentree_' . $task);

        $redirect = match (true) {
            str_starts_with($task, 'settings_') => (new SettingsScreen())->handle($task),
            str_starts_with($task, 'order_') => (new OrdersScreen())->handle($task),
            str_starts_with($task, 'device_') => (new DevicesScreen())->handle($task),
            str_starts_with($task, 'import_') => (new ImportScreen())->handle($task),
            str_starts_with($task, 'health_') => (new HealthScreen())->handle($task),
            str_starts_with($task, 'start_') => (new FirstSteps())->handle($task),
            str_starts_with($task, 'feedback_') => (new FeedbackScreen())->handle($task),
            default => admin_url('admin.php?page=' . self::SLUG),
        };

        wp_safe_redirect($redirect);
        exit;
    }

    /**
     * Hulpje voor de formulieren: verborgen velden met nonce en taak.
     *
     * Drukt zelf af in plaats van tekst terug te geven, zodat het ontsnappen
     * gebeurt op het moment dat het naar buiten gaat en niet ergens eerder.
     */
    public static function printFormFields(string $task): void
    {
        printf(
            '<input type="hidden" name="action" value="%s"><input type="hidden" name="smoothentree_task" value="%s">',
            esc_attr('smoothentree_action'),
            esc_attr($task)
        );

        wp_nonce_field('smoothentree_' . $task);
    }

    public static function url(string $page, array $args = []): string
    {
        return add_query_arg(array_merge(['page' => $page], $args), admin_url('admin.php'));
    }

    /** Melding na een omleiding, via de query-string. */
    public static function notice(string $page, string $message, string $type = 'success', array $args = []): string
    {
        return self::url($page, array_merge($args, ['smoothentree_msg' => rawurlencode($message), 'smoothentree_type' => $type]));
    }

    public static function renderNotice(): void
    {
        if (! isset($_GET['smoothentree_msg'])) {
            return;
        }

        $type = isset($_GET['smoothentree_type']) ? sanitize_key((string) wp_unslash($_GET['smoothentree_type'])) : 'success';
        $encoded = sanitize_text_field((string) wp_unslash($_GET['smoothentree_msg']));
        $message = sanitize_text_field(rawurldecode($encoded));

        printf(
            '<div class="notice notice-%s is-dismissible"><p>%s</p></div>',
            esc_attr(in_array($type, ['success', 'error', 'warning', 'info'], true) ? $type : 'info'),
            esc_html($message)
        );
    }
}
