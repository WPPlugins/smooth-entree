<?php
/**
 * De mail als een avond een nieuwe datum krijgt, of wordt uitgesteld.
 *
 * Overschrijfbaar via {thema}/smoothentree/emails/changed-html.php
 *
 * @var array<string, mixed> $order
 * @var string $event_title
 * @var \DateTimeImmutable|null $event_start
 * @var \DateTimeImmutable|null $event_doors
 * @var bool $postponed
 * @var int $count aantal geldige kaartjes
 * @var string $message de boodschap van de zaak, mag leeg zijn
 * @var string $ics_url
 * @var string $accent
 * @var string $on_accent
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- dit sjabloon wordt vanuit TemplateLoader::render() ingeladen, dus de variabelen hieronder staan in de scope van die methode.
?>
<p style="margin:0 0 16px;">
    <?php
    printf(
        /* translators: %s: buyer name */
        esc_html__('Hi %s,', 'smooth-entree'),
        esc_html((string) $order['buyer_name'])
    );
    ?>
</p>

<p style="margin:0 0 18px;font-size:17px;">
    <?php if ($postponed) : ?>
        <?php
        printf(
            /* translators: 1: event name, 2: original date */
            esc_html__('Unfortunately, %1$s on %2$s has been postponed. The new date is not known yet; you will hear from us as soon as it is.', 'smooth-entree'),
            '<strong>' . esc_html($event_title) . '</strong>',
            esc_html($event_start instanceof DateTimeImmutable ? wp_date('j F', $event_start->getTimestamp()) : '')
        );
        ?>
    <?php else : ?>
        <?php
        printf(
            /* translators: 1: event name, 2: new date and time */
            esc_html__('%1$s has moved to a new date: %2$s.', 'smooth-entree'),
            '<strong>' . esc_html($event_title) . '</strong>',
            '<strong>' . esc_html($event_start instanceof DateTimeImmutable ? wp_date('l j F Y, H:i', $event_start->getTimestamp()) : '') . '</strong>'
        );
        ?>
        <?php if ($event_doors instanceof DateTimeImmutable) : ?>
            <?php
            printf(
                /* translators: %s: time the doors open */
                esc_html__('doors open at %s', 'smooth-entree'),
                esc_html(wp_date('H:i', $event_doors->getTimestamp()))
            );
            ?>
        <?php endif; ?>
    <?php endif; ?>
</p>

<?php if ('' !== $message) : ?>
    <p style="margin:0 0 18px;color:#4a4a4a;"><?php echo nl2br(esc_html($message)); ?></p>
<?php endif; ?>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0"
       style="background:#f7f7f5;border-radius:8px;margin:0 0 20px;">
    <tr>
        <td style="padding:16px 18px;font-size:15px;">
            <?php
            if ($postponed) {
                echo esc_html(
                    /* translators: %d: number of tickets */
                    _n('Your ticket stays valid. Keep this email and your ticket email.', 'Your tickets stay valid. Keep this email and your ticket email.', $count, 'smooth-entree')
                );
            } else {
                echo esc_html(
                    /* translators: %d: number of tickets */
                    _n('Your ticket stays valid for the new date. You do not need to do anything.', 'Your tickets stay valid for the new date. You do not need to do anything.', $count, 'smooth-entree')
                );
            }
            ?>
            <div style="font-size:14px;color:#6b6b6b;margin-top:8px;">
                <?php esc_html_e('Can you not make it? Reply to this email and we will sort it out with you.', 'smooth-entree'); ?>
            </div>
        </td>
    </tr>
</table>

<?php if (! $postponed) : ?>
    <p style="margin:0 0 20px;">
        <a href="<?php echo esc_url($ics_url); ?>"
           style="display:inline-block;background:<?php echo esc_attr((string) ($accent ?? '#1c1c1c')); ?>;color:<?php echo esc_attr((string) ($on_accent ?? '#ffffff')); ?>;text-decoration:none;
                  padding:11px 18px;border-radius:6px;font-weight:600;font-size:15px;">
            <?php esc_html_e('Put the new date in your calendar', 'smooth-entree'); ?>
        </a>
    </p>
<?php endif; ?>

<p style="margin:0;font-size:14px;color:#6b6b6b;">
    <?php
    printf(
        /* translators: %s: order number */
        esc_html__('Order %s.', 'smooth-entree'),
        esc_html((string) $order['number'])
    );
    ?>
</p>
