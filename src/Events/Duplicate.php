<?php

declare(strict_types=1);

namespace SmoothEntree\Events;

use SmoothEntree\Admin\Menu;
use SmoothEntree\Tickets\TicketTypeRepository;

/**
 * Een evenement kopiëren: zelfde opzet, nieuwe avond.
 *
 * Voor een losse avond die lijkt op een vorige (zelfde kaartsoorten, prijzen,
 * tekst in de ticketmail) in plaats van alles opnieuw in te vullen. De kopie
 * is een concept, zodat hij niet in de agenda of de verkoop verschijnt
 * voordat de datum klopt.
 *
 * Wat mee gaat: tekst, uitgelichte afbeelding, categorieën, tijden,
 * capaciteit, de mailtekst en de kaartsoorten. Wat niet mee gaat: verkochte
 * kaartjes en bestellingen (die horen bij de oude avond), de reeks (een kopie
 * is een losse avond) en verkoopvensters (die hoorden bij de oude datum).
 * Bij Event Tickets ging bij het dupliceren de verkoop van de oude avond
 * verloren (review ET #38); hier wordt de oude avond alleen gelezen.
 */
final class Duplicate
{
    private const ACTION = 'smoothentree_duplicate_event';

    /** Meta die bij de opzet van een avond hoort. De reeks hoort er niet bij. */
    private const META = [
        '_smoothentree_start',
        '_smoothentree_end',
        '_smoothentree_doors',
        '_smoothentree_lineup',
        '_smoothentree_note',
        '_smoothentree_mail_note',
        '_smoothentree_capacity',
    ];

    public function register(): void
    {
        add_filter('post_row_actions', [$this, 'rowAction'], 10, 2);
        add_action('admin_post_' . self::ACTION, [$this, 'handle']);
        add_action('admin_notices', [$this, 'notice']);
        add_action('enqueue_block_editor_assets', [$this, 'blockEditorNotice']);
    }

    public static function url(int $postId): string
    {
        return wp_nonce_url(
            add_query_arg(['action' => self::ACTION, 'post' => $postId], admin_url('admin-post.php')),
            self::ACTION . '_' . $postId
        );
    }

    /**
     * @param array<string, string> $actions
     * @return array<string, string>
     */
    public function rowAction(array $actions, \WP_Post $post): array
    {
        if (PostType::POST_TYPE !== $post->post_type || 'trash' === $post->post_status || ! current_user_can('edit_post', $post->ID)) {
            return $actions;
        }

        $actions['smoothentree_duplicate'] = sprintf(
            '<a href="%s">%s</a>',
            esc_url(self::url((int) $post->ID)),
            esc_html__('Duplicate', 'smooth-entree')
        );

        return $actions;
    }

    public function handle(): void
    {
        $postId = isset($_GET['post']) ? absint($_GET['post']) : 0;

        check_admin_referer(self::ACTION . '_' . $postId);

        if (! current_user_can('edit_post', $postId) || ! current_user_can('edit_posts')) {
            wp_die(esc_html__('You do not have access to this.', 'smooth-entree'));
        }

        $copy = self::copy($postId);

        if (0 === $copy) {
            wp_die(esc_html__('This event could not be copied.', 'smooth-entree'));
        }

        wp_safe_redirect(
            add_query_arg(
                [
                    'smoothentree_msg' => rawurlencode(__('Copy made. Check the date and the tickets, then publish.', 'smooth-entree')),
                    'smoothentree_type' => 'success',
                ],
                (string) get_edit_post_link($copy, 'raw')
            )
        );
        exit;
    }

    /**
     * De melding na het kopiëren, op het bewerkscherm van de kopie. Alleen
     * voor de klassieke editor: de blok-editor toont geen beheermeldingen,
     * die krijgt hem via blockEditorNotice().
     */
    public function notice(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        if (null !== $screen && 'post' === $screen->base && PostType::POST_TYPE === $screen->post_type && ! $screen->is_block_editor()) {
            Menu::renderNotice();
        }
    }

    /** Dezelfde melding in de blok-editor, via de meldingen van de editor zelf. */
    public function blockEditorNotice(): void
    {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- alleen een melding tonen, er verandert niets.
        if (null === $screen || PostType::POST_TYPE !== $screen->post_type || ! isset($_GET['smoothentree_msg'])) {
            return;
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- zie hierboven.
        $message = sanitize_text_field(rawurldecode(sanitize_text_field((string) wp_unslash($_GET['smoothentree_msg']))));

        wp_add_inline_script(
            'wp-edit-post',
            sprintf(
                'wp.domReady(function () { wp.data.dispatch("core/notices").createNotice("success", %s, { isDismissible: true }); });',
                wp_json_encode($message)
            )
        );
    }

    /** Maakt de kopie en geeft het nieuwe post-ID terug, of 0. */
    public static function copy(int $postId): int
    {
        $post = get_post($postId);

        if (! $post instanceof \WP_Post || PostType::POST_TYPE !== $post->post_type) {
            return 0;
        }

        $copy = wp_insert_post(
            [
                'post_type' => PostType::POST_TYPE,
                'post_status' => 'draft',
                'post_title' => $post->post_title,
                'post_content' => $post->post_content,
                'post_excerpt' => $post->post_excerpt,
                'post_author' => get_current_user_id() ?: (int) $post->post_author,
            ],
            true
        );

        if (is_wp_error($copy) || 0 === (int) $copy) {
            return 0;
        }

        $copy = (int) $copy;

        foreach (self::META as $key) {
            $value = get_post_meta($postId, $key, true);

            if ('' !== $value && null !== $value) {
                update_post_meta($copy, $key, $value);
            }
        }

        // Een kopie van een afgelaste avond is een nieuwe avond.
        update_post_meta($copy, '_smoothentree_status', 'scheduled');

        $thumbnail = get_post_thumbnail_id($postId);
        if ($thumbnail) {
            set_post_thumbnail($copy, $thumbnail);
        }

        $terms = wp_get_object_terms($postId, PostType::TAXONOMY, ['fields' => 'ids']);
        if (! is_wp_error($terms) && $terms) {
            wp_set_object_terms($copy, $terms, PostType::TAXONOMY, false);
        }

        $repository = new TicketTypeRepository();
        $typeMap = [];
        foreach ($repository->forEvent($postId) as $type) {
            $typeMap[(int) $type['id']] = $repository->create(
                [
                    'event_id' => $copy,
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

        // De zaalindeling gaat mee, de bezette stoelen niet.
        \SmoothEntree\Tickets\SeatPlan::copy($postId, $copy, $typeMap);

        (new EventTable())->syncFromPost($copy);

        return $copy;
    }
}
