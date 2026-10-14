<?php
/**
 * De agenda. Overschrijfbaar via {thema}/smoothentree/agenda/list.php
 *
 * @var array<int, array<string, mixed>> $events
 * @var string $layout
 * @var string $empty_text
 */

declare(strict_types=1);

use SmoothEntree\Support\Money;

if (! defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- dit sjabloon wordt vanuit TemplateLoader::render() ingeladen, dus de variabelen hieronder staan in de scope van die methode.

if (! $events) {
    echo '<p class="smoothentree-agenda-empty">' . esc_html($empty_text) . '</p>';

    return;
}
?>
<ul class="smoothentree-agenda smoothentree-agenda--<?php echo esc_attr($layout); ?>">
    <?php foreach ($events as $event) : ?>
        <li class="smoothentree-agenda__item<?php echo $event['cancelled'] ? ' is-cancelled' : ''; ?>">
            <a class="smoothentree-agenda__link" href="<?php echo esc_url((string) $event['permalink']); ?>">
                <span class="smoothentree-agenda__date" aria-hidden="true">
                    <span class="smoothentree-agenda__day"><?php echo esc_html((string) $event['day']); ?></span>
                    <span class="smoothentree-agenda__month"><?php echo esc_html((string) $event['month']); ?></span>
                </span>

                <span class="smoothentree-agenda__body">
                    <span class="smoothentree-agenda__title"><?php echo esc_html((string) $event['title']); ?></span>

                    <span class="smoothentree-agenda__meta">
                        <?php
                        echo esc_html(
                            trim(
                                sprintf(
                                    '%s %s',
                                    (string) $event['weekday'],
                                    (string) $event['time']
                                )
                            )
                        );
                        ?>
                        <?php if ('' !== (string) $event['lineup']) : ?>
                            &middot; <?php echo esc_html((string) $event['lineup']); ?>
                        <?php endif; ?>
                    </span>

                    <?php if ($event['cancelled']) : ?>
                        <span class="smoothentree-agenda__badge is-cancelled"><?php echo esc_html_x('Cancelled', 'event status', 'smooth-entree'); ?></span>
                    <?php elseif ($event['postponed']) : ?>
                        <span class="smoothentree-agenda__badge"><?php esc_html_e('Postponed', 'smooth-entree'); ?></span>
                    <?php elseif ($event['sold_out']) : ?>
                        <span class="smoothentree-agenda__badge is-soldout"><?php esc_html_e('Sold out', 'smooth-entree'); ?></span>
                    <?php elseif ($event['has_tickets'] && null !== $event['from_price_cents']) : ?>
                        <span class="smoothentree-agenda__badge">
                            <?php
                            if (0 === (int) $event['from_price_cents']) {
                                esc_html_e('Free, reservation required', 'smooth-entree');
                            } else {
                                printf(
                                    /* translators: %s: amount */
                                    esc_html__('From %s', 'smooth-entree'),
                                    esc_html(Money::format((int) $event['from_price_cents']))
                                );
                            }
                            ?>
                        </span>
                    <?php endif; ?>
                </span>
            </a>
        </li>
    <?php endforeach; ?>
</ul>

<p class="smoothentree-agenda__subscribe">
    <a rel="nofollow" href="<?php echo esc_url(\SmoothEntree\Events\IcsRoute::feedUrl()); ?>">
        <?php esc_html_e('Add our calendar to your phone', 'smooth-entree'); ?>
    </a>
</p>
