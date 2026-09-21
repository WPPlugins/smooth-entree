<?php
/**
 * De mail bij een afgelaste avond of een teruggenomen kaartje.
 *
 * Overschrijfbaar via {thema}/smoothentree/emails/cancelled-html.php
 *
 * @var array<string, mixed> $order
 * @var string $event_title
 * @var \DateTimeImmutable|null $event_start
 * @var bool $event_cancelled
 * @var bool $partial
 * @var int $refunded
 * @var string $refunded_formatted
 * @var string $reason
 * @var array<int, array{display_code:string, attendee:string}> $tickets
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
    <?php if ($event_cancelled) : ?>
        <?php
        printf(
            /* translators: 1: event name, 2: date */
            esc_html__('Unfortunately, %1$s on %2$s has been cancelled.', 'smooth-entree'),
            '<strong>' . esc_html($event_title) . '</strong>',
            esc_html($event_start instanceof DateTimeImmutable ? wp_date('j F', $event_start->getTimestamp()) : '')
        );
        ?>
    <?php elseif ($partial) : ?>
        <?php
        printf(
            esc_html(
                /* translators: 1: number of tickets, 2: event name */
                _n(
                    '%1$d of your tickets for %2$s has been withdrawn. The rest remain valid.',
                    '%1$d of your tickets for %2$s have been withdrawn. The rest remain valid.',
                    count($tickets),
                    'smooth-entree'
                )
            ),
            count($tickets),
            '<strong>' . esc_html($event_title) . '</strong>'
        );
        ?>
    <?php else : ?>
        <?php
        printf(
            /* translators: %s: event name */
            esc_html__('Your tickets for %s have been cancelled.', 'smooth-entree'),
            '<strong>' . esc_html($event_title) . '</strong>'
        );
        ?>
    <?php endif; ?>
</p>

<?php if ('' !== $reason) : ?>
    <p style="margin:0 0 18px;color:#4a4a4a;"><?php echo esc_html($reason); ?></p>
<?php endif; ?>

<?php if ($refunded > 0) : ?>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
           style="background:#f7f7f5;border-radius:8px;margin:0 0 20px;">
        <tr>
            <td style="padding:16px 18px;">
                <div style="font-size:15px;color:#4a4a4a;"><?php esc_html_e('You will get back', 'smooth-entree'); ?></div>
                <div style="font-size:24px;font-weight:700;margin-top:2px;">
                    <?php echo esc_html($refunded_formatted); ?>
                </div>
                <div style="font-size:14px;color:#6b6b6b;margin-top:8px;">
                    <?php esc_html_e('The amount goes back to the account you paid with. This usually takes a few working days.', 'smooth-entree'); ?>
                </div>
            </td>
        </tr>
    </table>
<?php endif; ?>

<?php if ($tickets) : ?>
    <p style="margin:0 0 6px;font-size:14px;color:#6b6b6b;">
        <?php
        echo esc_html(
            /* translators: %d: number of tickets */
            _n('This is the ticket:', 'These are the tickets:', count($tickets), 'smooth-entree')
        );
        ?>
    </p>
    <ul style="margin:0 0 20px;padding-left:18px;color:#4a4a4a;font-size:14px;">
        <?php foreach ($tickets as $ticket) : ?>
            <li>
                <span style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace;">
                    <?php echo esc_html($ticket['display_code']); ?>
                </span>
                <?php if ('' !== $ticket['attendee']) : ?>
                    &middot; <?php echo esc_html($ticket['attendee']); ?>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<p style="margin:0;font-size:14px;color:#6b6b6b;">
    <?php
    printf(
        /* translators: %s: order number */
        esc_html__('Order %s.', 'smooth-entree'),
        esc_html((string) $order['number'])
    );
    ?>
    <?php esc_html_e('Sorry for the inconvenience, and hopefully see you another time.', 'smooth-entree'); ?>
</p>
