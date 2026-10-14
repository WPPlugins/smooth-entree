<?php
/**
 * De mail als betalen even niet lukte: "je plek staat vast", of later "je
 * kunt nu betalen".
 *
 * Overschrijfbaar via {thema}/smoothentree/emails/deferred-html.php
 *
 * @var array<string, mixed> $order
 * @var bool $paylink               true: betalen kan weer
 * @var string $event_title
 * @var \DateTimeImmutable|null $event_start
 * @var \DateTimeImmutable|null $hold_until tot wanneer de plek vaststaat
 * @var bool $until_start           het vasthouden loopt tot de aanvang
 * @var string $pay_url
 * @var string $total
 * @var string $accent
 * @var string $on_accent
 */

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- dit sjabloon wordt vanuit TemplateLoader::render() ingeladen, dus de variabelen hieronder staan in de scope van die methode.

$when = $event_start instanceof DateTimeImmutable ? wp_date('l j F, H:i', $event_start->getTimestamp()) : '';
$until = $hold_until instanceof DateTimeImmutable ? wp_date('l j F, H:i', $hold_until->getTimestamp()) : '';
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

<?php if ($paylink) : ?>
    <p style="margin:0 0 18px;font-size:17px;">
        <?php
        printf(
            /* translators: 1: event name, 2: date and time */
            esc_html__('Paying works again. Complete your order for %1$s on %2$s, and you will get your tickets straight away.', 'smooth-entree'),
            '<strong>' . esc_html($event_title) . '</strong>',
            esc_html($when)
        );
        ?>
    </p>
<?php else : ?>
    <p style="margin:0 0 18px;font-size:17px;">
        <?php esc_html_e('Paying did not work just now, because of a fault at the payment service. That is not your fault, and nothing has been charged.', 'smooth-entree'); ?>
    </p>
<?php endif; ?>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0"
       style="background:#f7f7f5;border-radius:8px;margin:0 0 20px;">
    <tr>
        <td style="padding:16px 18px;font-size:15px;">
            <?php if ($until_start) : ?>
                <?php
                printf(
                    /* translators: 1: event name, 2: date and time */
                    esc_html__('Your place for %1$s on %2$s is reserved. If you have not paid by the time the event starts, you simply pay at the door.', 'smooth-entree'),
                    '<strong>' . esc_html($event_title) . '</strong>',
                    esc_html($when)
                );
                ?>
            <?php else : ?>
                <?php
                printf(
                    /* translators: 1: event name, 2: date and time of the event, 3: date and time the reservation ends */
                    esc_html__('Your place for %1$s on %2$s is reserved until %3$s. If you have not paid by then, the reservation lapses.', 'smooth-entree'),
                    '<strong>' . esc_html($event_title) . '</strong>',
                    esc_html($when),
                    esc_html($until)
                );
                ?>
            <?php endif; ?>
            <?php if (! $paylink) : ?>
                <div style="font-size:14px;color:#6b6b6b;margin-top:8px;">
                    <?php esc_html_e('As soon as paying works again, you will get an email with a link to pay.', 'smooth-entree'); ?>
                </div>
            <?php endif; ?>
        </td>
    </tr>
</table>

<p style="margin:0 0 20px;">
    <a href="<?php echo esc_url($pay_url); ?>"
       style="display:inline-block;background:<?php echo esc_attr((string) ($accent ?? '#1c1c1c')); ?>;color:<?php echo esc_attr((string) ($on_accent ?? '#ffffff')); ?>;text-decoration:none;
              padding:11px 18px;border-radius:6px;font-weight:600;font-size:15px;">
        <?php echo esc_html($paylink ? __('Pay now', 'smooth-entree') : __('Try paying now', 'smooth-entree')); ?>
    </a>
</p>

<p style="margin:0;font-size:14px;color:#6b6b6b;">
    <?php
    printf(
        /* translators: 1: order number, 2: total amount */
        esc_html__('Order %1$s, total %2$s.', 'smooth-entree'),
        esc_html((string) $order['number']),
        esc_html($total)
    );
    ?>
</p>
