<?php
/**
 * De kaartjespagina.
 *
 * @var array<string, mixed> $order
 * @var string $event_title
 * @var string $event_url
 * @var \DateTimeImmutable|null $start
 * @var bool $cancelled
 * @var array<int, array{code:string, display_code:string, qr:?string, attendee:string, seat?:string, used:bool}> $tickets
 * @var string $pdf_url leeg als de zaak geen pdf-kaartjes aanbiedt
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- dit sjabloon wordt vanuit TemplateLoader::render() ingeladen, dus de variabelen hieronder staan in de scope van die methode.
?>
<div class="smoothentree-status">
    <h2 style="margin-top:0;">
        <a href="<?php echo esc_url($event_url); ?>"><?php echo esc_html($event_title); ?></a>
    </h2>

    <?php if ($start instanceof DateTimeImmutable) : ?>
        <p>
            <?php echo esc_html(wp_date('l j F Y, H:i', $start->getTimestamp())); ?>
            <a class="smoothentree-buy__ics" rel="nofollow" href="<?php echo esc_url(\SmoothEntree\Events\IcsRoute::url((int) $order['event_id'])); ?>">
                <?php esc_html_e('Add to calendar', 'smooth-entree'); ?>
            </a>
        </p>
    <?php endif; ?>

    <?php if ($cancelled) : ?>
        <p><strong><?php esc_html_e('Note: this event has been cancelled.', 'smooth-entree'); ?></strong></p>
    <?php endif; ?>

    <p><?php esc_html_e('Show the QR code at the door. On your phone is fine.', 'smooth-entree'); ?></p>

    <?php if ('' !== (string) ($pdf_url ?? '')) : ?>
        <p>
            <a class="smoothentree-buy__ics" rel="nofollow" href="<?php echo esc_url($pdf_url); ?>">
                <?php esc_html_e('Download the tickets as a PDF, to print', 'smooth-entree'); ?>
            </a>
        </p>
    <?php endif; ?>

    <p class="smoothentree-status__tip">
        <?php esc_html_e('Turn your screen to full brightness and scanning is done in no time.', 'smooth-entree'); ?>
    </p>
</div>

<div class="smoothentree-tickets">
    <?php foreach ($tickets as $ticket) : ?>
        <div class="smoothentree-ticket<?php echo $ticket['used'] ? ' is-used' : ''; ?>">
            <?php if (null !== $ticket['qr']) : ?>
                <img src="<?php echo esc_attr($ticket['qr']); ?>" alt="" width="128" height="128">
            <?php endif; ?>
            <div>
                <?php if ('' !== ($ticket['seat'] ?? '')) : ?>
                    <div class="smoothentree-ticket__seat"><?php echo esc_html($ticket['seat']); ?></div>
                <?php endif; ?>
                <?php if ('' !== $ticket['attendee']) : ?>
                    <div><strong><?php echo esc_html($ticket['attendee']); ?></strong></div>
                <?php endif; ?>
                <div class="smoothentree-ticket__code"><?php echo esc_html($ticket['display_code']); ?></div>
                <?php if ($ticket['used']) : ?>
                    <div><?php esc_html_e('Already scanned', 'smooth-entree'); ?></div>
                <?php endif; ?>
            </div>
        </div>
    <?php endforeach; ?>
</div>

<p style="margin-top:16px;opacity:.7;font-size:14px;">
    <?php
    printf(
        /* translators: %s: order number */
        esc_html__('Order %s', 'smooth-entree'),
        esc_html((string) $order['number'])
    );
    ?>
</p>
