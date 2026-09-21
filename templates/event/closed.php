<?php
/**
 * Wat er staat als er niets (meer) te koop is.
 *
 * De datum staat er ook hier bij. Een bezoeker die op een gedeelde link klikt
 * moet kunnen zien om welke avond het ging, ook als hij te laat is.
 *
 * @var array<string, mixed> $event
 * @var \DateTimeImmutable|null $start
 * @var bool $cancelled
 * @var string $message
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}
?>
<div class="smoothentree-buy smoothentree-buy--closed">
    <?php if ($start instanceof DateTimeImmutable) : ?>
        <p class="smoothentree-buy__when">
            <time datetime="<?php echo esc_attr($start->format('c')); ?>">
                <?php echo esc_html(wp_date('l j F Y', $start->getTimestamp())); ?>
                &middot;
                <?php echo esc_html(wp_date('H:i', $start->getTimestamp())); ?>
            </time>
        </p>
    <?php endif; ?>

    <p class="smoothentree-buy__closed<?php echo $cancelled ? ' is-cancelled' : ''; ?>">
        <?php echo esc_html($message); ?>
    </p>
</div>
