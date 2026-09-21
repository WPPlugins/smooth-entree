<?php

declare(strict_types=1);

namespace SmoothEntree\Admin;

use SmoothEntree\Events\PostType;
use SmoothEntree\Payments\GatewayRegistry;
use SmoothEntree\Scan\Devices;
use SmoothEntree\Support\Settings;

/**
 * Wat er nog moet gebeuren voordat je kunt verkopen.
 *
 * Een plugin installeren is het makkelijke deel. Daarna zit iemand naar een
 * leeg scherm te kijken en moet hij zelf bedenken dat er nog een afzenderadres
 * in moet, dat de betaalprovider sleutels wil, en dat er een avond aangemaakt
 * moet worden voordat er iets te verkopen valt. Dit lijstje zegt het gewoon.
 *
 * Het verdwijnt zodra alles gedaan is, en er zit een wegklikknop op voor de
 * zaak die bewust een stap overslaat: een cafe dat alleen gratis laat
 * reserveren heeft geen betaalprovider nodig en hoort daar niet eeuwig aan
 * herinnerd te worden.
 */
final class FirstSteps
{
    private const HIDDEN = 'smoothentree_eerste_stappen_verborgen';

    /** Of deze beheerder het lijstje heeft weggeklikt. */
    public static function isHidden(): bool
    {
        return '1' === (string) get_user_meta(get_current_user_id(), self::HIDDEN, true);
    }

    /** De naam van de gebruikersinstelling, zodat het opruimen hem kent. */
    public static function hiddenMetaKey(): string
    {
        return self::HIDDEN;
    }

    public function render(): void
    {
        if (self::isHidden()) {
            return;
        }

        $steps = $this->steps();
        $todo = array_filter($steps, static fn (array $step): bool => ! $step['done']);

        if (! $todo) {
            return;
        }

        $done = count($steps) - count($todo);

        echo '<div class="smoothentree-panel smoothentree-start">';
        echo '<h2 style="margin-top:0;">' . esc_html__('Getting started', 'smooth-entree') . '</h2>';

        echo '<p class="smoothentree-muted">';
        printf(
            esc_html(
                /* translators: 1: number of steps done, 2: total number of steps */
                __('%1$d of %2$d done. This list disappears by itself once everything is ready.', 'smooth-entree')
            ),
            (int) $done,
            count($steps)
        );
        echo '</p>';

        echo '<ol class="smoothentree-start__list">';

        foreach ($steps as $step) {
            printf(
                '<li class="%s"><strong>%s</strong> <a href="%s">%s</a><br><span class="smoothentree-muted">%s</span></li>',
                $step['done'] ? 'is-done' : 'is-todo',
                esc_html($step['title']),
                esc_url($step['url']),
                esc_html($step['link']),
                esc_html($step['text'])
            );
        }

        echo '</ol>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="smoothentree-inline-form">';
        Menu::printFormFields('start_hide');
        echo '<button class="button-link smoothentree-muted">' . esc_html__('Hide this list', 'smooth-entree') . '</button>';
        echo '</form>';

        echo '</div>';
    }

    public function handle(string $task): string
    {
        if ('start_hide' === $task) {
            update_user_meta(get_current_user_id(), self::HIDDEN, '1');

            return Menu::notice(Menu::SLUG, __('The list is gone. The Health screen always shows how things stand.', 'smooth-entree'));
        }

        return Menu::url(Menu::SLUG);
    }

    /**
     * @return array<int, array{done: bool, title: string, text: string, url: string, link: string}>
     */
    private function steps(): array
    {
        $counts = (array) wp_count_posts(PostType::POST_TYPE);
        $events = 0;

        foreach (['publish', 'future', 'draft', 'private'] as $status) {
            $events += (int) ($counts[$status] ?? 0);
        }

        $settings = Menu::url('smoothentree-settings');
        $recommended = GatewayRegistry::recommended();

        return [
            [
                'done' => '' !== trim((string) Settings::get('venue_name', '')),
                'title' => __('The name of the venue', 'smooth-entree'),
                'text' => __('It appears at the top of the email and on the ticket.', 'smooth-entree'),
                'url' => $settings,
                'link' => __('go to Settings', 'smooth-entree'),
            ],
            [
                'done' => is_email((string) Settings::get('mail_from_email', '')) !== false,
                'title' => __('A sender address on your own domain', 'smooth-entree'),
                'text' => __('Without one, half the tickets end up in the spam folder. The Health screen shows what your hosting provider needs to set up.', 'smooth-entree'),
                'url' => $settings,
                'link' => __('go to Settings', 'smooth-entree'),
            ],
            [
                'done' => [] !== GatewayRegistry::availableForCheckout(),
                'title' => __('A payment provider', 'smooth-entree'),
                'text' => null !== $recommended
                    ? sprintf(
                        /* translators: %s: payment provider name */
                        __('Start with %s, listed first in Settings. Without a provider only free reservations are possible; that is fine too, just dismiss this list.', 'smooth-entree'),
                        $recommended->label()
                    )
                    : __('Without a provider only free reservations are possible. That is fine too, just dismiss this list.', 'smooth-entree'),
                'url' => $settings,
                'link' => __('go to Settings', 'smooth-entree'),
            ],
            [
                'done' => $events > 0,
                'title' => __('Your first event', 'smooth-entree'),
                'text' => __('Date, doors time, a ticket type with a price, and how many people can come in.', 'smooth-entree'),
                'url' => admin_url('post-new.php?post_type=' . PostType::POST_TYPE),
                'link' => __('create an event', 'smooth-entree'),
            ],
            [
                'done' => (new Devices())->activeCount() > 0,
                'title' => __('The phone for the door', 'smooth-entree'),
                'text' => __('Register it once with the QR code; after that it works without wifi too.', 'smooth-entree'),
                'url' => Menu::url('smoothentree-devices'),
                'link' => __('go to Door scanners', 'smooth-entree'),
            ],
        ];
    }
}
