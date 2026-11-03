<?php
/**
 * De koopblok op een evenementpagina.
 *
 * Let op: hier staat geen voorraad in. Prijzen en namen mogen gecachet worden,
 * "nog 2 kaartjes" niet. Dat laatste vult de JavaScript in nadat hij het bij
 * de server heeft opgehaald.
 *
 * @var int $event_id
 * @var array<string, mixed> $event
 * @var \DateTimeImmutable|null $start
 * @var array<int, array<string, mixed>> $ticket_types per soort ook platform_fee_cents
 * @var int $service_fee_cents
 * @var string $service_fee_label
 * @var string $terms_url
 */

declare(strict_types=1);

use SmoothEntree\Support\Money;

if (! defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- dit sjabloon wordt vanuit TemplateLoader::render() ingeladen, dus de variabelen hieronder staan in de scope van die methode.
?>
<div class="smoothentree-buy" id="smoothentree-buy" data-event="<?php echo esc_attr((string) $event_id); ?>">
    <?php
    /*
     * Wanneer is het. Staat hier omdat een thema de datum van een eigen post
     * type niet vanzelf toont: zonder deze regel leest een bezoeker wel de
     * prijs maar niet de avond waarop hij komt.
     */
    if ($start instanceof DateTimeImmutable) :
        $doors = isset($event['doors_utc']) && null !== $event['doors_utc']
            ? \SmoothEntree\Support\Clock::utcToLocal((string) $event['doors_utc'])
            : null;
        ?>
        <p class="smoothentree-buy__when">
            <time datetime="<?php echo esc_attr($start->format('c')); ?>">
                <?php echo esc_html(wp_date('l j F Y', $start->getTimestamp())); ?>
                &middot;
                <?php echo esc_html(wp_date('H:i', $start->getTimestamp())); ?>
            </time>
            <?php if ($doors instanceof DateTimeImmutable) : ?>
                <span class="smoothentree-buy__doors">
                    <?php
                    printf(
                        /* translators: %s: time the doors open */
                        esc_html__('doors open at %s', 'smooth-entree'),
                        esc_html(wp_date('H:i', $doors->getTimestamp()))
                    );
                    ?>
                </span>
            <?php endif; ?>
            <a class="smoothentree-buy__ics" rel="nofollow" href="<?php echo esc_url(\SmoothEntree\Events\IcsRoute::url($event_id)); ?>">
                <?php esc_html_e('Add to calendar', 'smooth-entree'); ?>
            </a>
        </p>
    <?php endif; ?>

    <h2 class="smoothentree-buy__title"><?php esc_html_e('Tickets', 'smooth-entree'); ?></h2>

    <div class="smoothentree-buy__notice" id="smoothentree-notice" hidden></div>

    <ul class="smoothentree-buy__types">
        <?php foreach ($ticket_types as $soort) : ?>
            <li class="smoothentree-buy__type" data-type="<?php echo esc_attr((string) $soort['id']); ?>">
                <div class="smoothentree-buy__info">
                    <span class="smoothentree-buy__name"><?php echo esc_html((string) $soort['name']); ?></span>
                    <?php if ('' !== (string) $soort['description']) : ?>
                        <span class="smoothentree-buy__desc"><?php echo esc_html((string) $soort['description']); ?></span>
                    <?php endif; ?>
                    <span class="smoothentree-buy__avail" data-avail></span>
                </div>

                <div class="smoothentree-buy__price">
                    <?php echo esc_html((string) $soort['price']); ?>
                    <span class="smoothentree-buy__platform" data-platform<?php echo (int) $soort['platform_fee_cents'] > 0 ? '' : ' hidden'; ?>>
                        <?php
                        printf(
                            /* translators: %s: service fee per ticket, such as €0.10 */
                            esc_html__('+ %s service fee', 'smooth-entree'),
                            esc_html(Money::format((int) $soort['platform_fee_cents']))
                        );
                        ?>
                    </span>
                </div>

                <div class="smoothentree-buy__qty">
                    <button type="button" class="smoothentree-buy__step" data-step="-1"
                            aria-label="<?php esc_attr_e('Fewer', 'smooth-entree'); ?>">&minus;</button>
                    <input type="number" inputmode="numeric" value="0" min="0"
                           max="<?php echo esc_attr((string) $soort['max']); ?>"
                           data-qty
                           aria-label="<?php
                           echo esc_attr(
                               sprintf(
                                   /* translators: %s: ticket type name */
                                   __('Quantity of %s', 'smooth-entree'),
                                   (string) $soort['name']
                               )
                           );
                           ?>">
                    <button type="button" class="smoothentree-buy__step" data-step="1"
                            aria-label="<?php esc_attr_e('More', 'smooth-entree'); ?>">+</button>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>

    <?php // De plattegrond, als het evenement genummerde plaatsen heeft. Het script vult hem met wat er vrij is. ?>
    <div class="smoothentree-seats" id="smoothentree-seats" hidden></div>

    <?php if (array_filter(array_column($ticket_types, 'platform_fee_cents'))) : ?>
        <p class="smoothentree-buy__fee" data-platform-note>
            <?php esc_html_e('The service fee goes to Smooth Entree, the ticketing system this venue uses.', 'smooth-entree'); ?>
        </p>
    <?php endif; ?>

    <?php if ($service_fee_cents > 0) : ?>
        <p class="smoothentree-buy__fee">
            <?php
            printf(
                /* translators: 1: name of the fee, 2: amount per ticket */
                esc_html__('%1$s: %2$s per ticket.', 'smooth-entree'),
                esc_html($service_fee_label),
                esc_html(Money::format($service_fee_cents))
            );
            ?>
        </p>
    <?php endif; ?>

    <div class="smoothentree-buy__form" id="smoothentree-form" hidden>
        <div class="smoothentree-buy__field">
            <label for="smoothentree-name"><?php esc_html_e('Name', 'smooth-entree'); ?></label>
            <input type="text" id="smoothentree-name" name="name" autocomplete="name" required>
        </div>

        <div class="smoothentree-buy__field">
            <label for="smoothentree-email"><?php esc_html_e('Email address', 'smooth-entree'); ?></label>
            <input type="email" id="smoothentree-email" name="email" autocomplete="email" required>
            <span class="smoothentree-buy__hint"><?php esc_html_e('This is where we send your tickets.', 'smooth-entree'); ?></span>
        </div>

        <?php // Honeypot: onzichtbaar voor mensen, onweerstaanbaar voor bots. ?>
        <div class="smoothentree-buy__hp" aria-hidden="true">
            <label for="smoothentree-website"><?php esc_html_e('Website', 'smooth-entree'); ?></label>
            <input type="text" id="smoothentree-website" name="website" tabindex="-1" autocomplete="off">
        </div>

        <div class="smoothentree-buy__summary">
            <span><?php esc_html_e('Total', 'smooth-entree'); ?></span>
            <strong id="smoothentree-total">&euro; 0,00</strong>
        </div>

        <button type="button" class="smoothentree-buy__submit" id="smoothentree-submit">
            <?php esc_html_e('Continue to payment', 'smooth-entree'); ?>
        </button>

        <?php if ('' !== $terms_url) : ?>
            <p class="smoothentree-buy__terms">
                <?php
                printf(
                    /* translators: %s: link to the terms and conditions */
                    esc_html__('By ordering you agree to the %s.', 'smooth-entree'),
                    '<a href="' . esc_url($terms_url) . '">' . esc_html__('terms and conditions', 'smooth-entree') . '</a>'
                );
                ?>
            </p>
        <?php endif; ?>
    </div>
</div>
