<?php

declare(strict_types=1);

namespace SmoothEntree\Events;

use SmoothEntree\Orders\OrderStatus;
use SmoothEntree\Support\Db;

/**
 * Een avond waar geld voor is binnengekomen kan niet verdwijnen.
 *
 * De prullenbak is niet het probleem: die zet de avond alleen uit de agenda en
 * laat de bestellingen staan. Het probleem is wat er daarna gebeurt.
 * WordPress leegt de prullenbak zelf na dertig dagen, en dan is de post weg.
 * De bestellingen blijven bestaan, maar ze wijzen naar een avond die niet meer
 * bestaat: geen naam, geen datum, alleen een bedrag. Dat is precies wat je een
 * jaar later bij de boekhouding niet wilt aantreffen, en het gebeurt zonder
 * dat iemand er nog een knop voor indrukt.
 *
 * Dus: definitief verwijderen mag niet zolang er bestellingen aan hangen. Niet
 * doorgaan? Zet de avond op afgelast; dan blijft hij zichtbaar met de melding
 * erbij en blijft de geschiedenis kloppen.
 */
final class DeleteGuard
{
    public function register(): void
    {
        add_filter('pre_delete_post', [$this, 'maybeBlock'], 10, 2);
        add_filter('post_row_actions', [$this, 'rowActions'], 10, 2);
    }

    /**
     * @param \WP_Post|false|null $check
     * @return \WP_Post|false|null
     */
    public function maybeBlock($check, $post)
    {
        if (null !== $check) {
            return $check;
        }

        if (! $post instanceof \WP_Post || PostType::POST_TYPE !== $post->post_type) {
            return $check;
        }

        return $this->orderCount((int) $post->ID) > 0 ? false : $check;
    }

    /**
     * @param array<string, string> $actions
     * @return array<string, string>
     */
    public function rowActions(array $actions, \WP_Post $post): array
    {
        // "Definitief verwijderen" staat alleen bij een avond in de
        // prullenbak. Zonder deze regel zou elke rij van de gewone lijst een
        // extra query kosten voor een knop die er niet staat.
        if (! isset($actions['delete']) || PostType::POST_TYPE !== $post->post_type) {
            return $actions;
        }

        if (0 === $this->orderCount((int) $post->ID)) {
            return $actions;
        }

        unset($actions['delete']);

        return $actions;
    }

    /**
     * Bestellingen die meetellen: alles waar geld in omgaat of is omgegaan.
     * Een verlopen reservering van iemand die nooit betaalde houdt een avond
     * niet gegijzeld.
     */
    private function orderCount(int $eventId): int
    {
        global $wpdb;

        $statuses = [
            OrderStatus::PAID,
            OrderStatus::PARTIALLY_REFUNDED,
            OrderStatus::REFUNDED,
        ];

        $placeholders = implode(',', array_fill(0, count($statuses), '%s'));

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i' . "
                  WHERE event_id = %d AND status IN ({$placeholders})",
                Db::table('orders'),
                ...array_merge([$eventId], $statuses)
            )
        );
    }
}
