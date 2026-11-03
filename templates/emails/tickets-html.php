<?php
/**
 * De ticketmail. Overschrijfbaar via {thema}/smoothentree/emails/tickets-html.php
 *
 * Beschikbare variabelen: $order, $event_title, $event_start, $event_url,
 * $tickets, $total, $tickets_url, $venue_name, en voor de eigen huisstijl
 * $intro, $note, $accent, $on_accent en $pdf_attached.
 *
 * Alleen inline CSS en tabellen: alles wat moderner is gooit Outlook weg.
 *
 * @var array<string, mixed> $order
 * @var string $event_title
 * @var \DateTimeImmutable|null $event_start
 * @var string $event_url
 * @var array<int, array{code:string, display_code:string, cid:?string, attendee:string, seat?:string}> $tickets
 * @var string $total
 * @var string $tickets_url
 * @var string $ics_url
 * @var string $intro        eigen tekst van de zaak, onder de aanhef
 * @var string $note         tekst die bij deze avond hoort
 * @var string $accent       eigen kleur, voor de knop
 * @var string $on_accent    tekstkleur die op die kleur leesbaar is
 * @var bool   $pdf_attached de kaartjes zitten ook als pdf in de bijlage
 * @var bool   $reminder     dit is de herinnering vlak voor de avond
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

<?php if (! empty($reminder)) : ?>
    <p style="margin:0 0 16px;font-size:17px;">
        <?php
        printf(
            /* translators: 1: event name, 2: date and time */
            esc_html__('A reminder: %1$s is on %2$s. Your tickets are below again, so you have them at hand.', 'smooth-entree'),
            '<strong>' . esc_html($event_title) . '</strong>',
            esc_html($event_start instanceof DateTimeImmutable ? wp_date('l j F, H:i', $event_start->getTimestamp()) : '')
        );
        ?>
    </p>
<?php endif; ?>

<?php if ('' !== (string) ($intro ?? '')) : ?>
    <p style="margin:0 0 16px;"><?php echo nl2br(esc_html((string) $intro)); ?></p>
<?php endif; ?>

<p style="margin:0 0 20px;">
    <?php
    printf(
        esc_html(
            /* translators: %d: number of tickets */
            _n(
                'Your %d ticket is below. Show the QR code at the door, on your phone is fine.',
                'Your %d tickets are below. Show the QR code at the door, on your phone is fine.',
                count($tickets),
                'smooth-entree'
            )
        ),
        count($tickets)
    );

    if (! empty($pdf_attached)) {
        echo ' ' . esc_html__('They are also attached as a PDF, if you prefer to print them.', 'smooth-entree');
    }
    ?>
</p>

<table role="presentation" width="100%" cellpadding="0" cellspacing="0"
       style="background:#f7f7f5;border-radius:8px;margin:0 0 20px;">
    <tr>
        <td style="padding:16px 18px;">
            <div style="font-size:17px;font-weight:600;margin-bottom:4px;">
                <a href="<?php echo esc_url($event_url); ?>" style="color:#1c1c1c;text-decoration:none;">
                    <?php echo esc_html($event_title); ?>
                </a>
            </div>
            <?php if ($event_start instanceof DateTimeImmutable) : ?>
                <div style="font-size:15px;color:#4a4a4a;">
                    <?php echo esc_html(wp_date('l j F Y', $event_start->getTimestamp())); ?>
                    &middot;
                    <?php echo esc_html(wp_date('H:i', $event_start->getTimestamp())); ?>
                </div>
            <?php endif; ?>
        </td>
    </tr>
</table>

<?php if ('' !== (string) ($note ?? '')) : ?>
    <p style="margin:0 0 20px;"><?php echo nl2br(esc_html((string) $note)); ?></p>
<?php endif; ?>

<?php
/*
 * De QR staat boven de tekst en niet ernaast. In een mail op een telefoon is
 * de breedte die van het scherm, en naast elkaar hield dat de code op zo'n
 * 110 pixels: scanbaar op een verlichte tafel, niet in een donkere zaal met
 * iemand achter je in de rij. Boven elkaar kan hij 180 pixels zijn, en dat
 * werkt in elke mailclient, ook in Outlook, want het blijft een tabel.
 */
?>
<?php foreach ($tickets as $index => $ticket) : ?>
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0"
           style="border:1px solid #e3e3df;border-radius:8px;margin:0 0 12px;">
        <?php if (null !== $ticket['cid']) : ?>
            <tr>
                <td align="center" style="padding:18px 14px 0;">
                    <img src="cid:<?php echo esc_attr($ticket['cid']); ?>"
                         width="180" height="180" alt=""
                         style="display:block;width:180px;height:180px;border:0;">
                </td>
            </tr>
        <?php endif; ?>
        <tr>
            <td align="center" style="padding:12px 14px 18px;">
                <div style="font-size:13px;color:#8a8a8a;text-transform:uppercase;letter-spacing:.04em;">
                    <?php
                    printf(
                        /* translators: 1: number of this ticket, 2: total number */
                        esc_html__('Ticket %1$d of %2$d', 'smooth-entree'),
                        (int) $index + 1,
                        count($tickets)
                    );
                    ?>
                </div>
                <?php if ('' !== ($ticket['seat'] ?? '')) : ?>
                    <div style="font-size:18px;font-weight:700;margin-top:2px;">
                        <?php echo esc_html($ticket['seat']); ?>
                    </div>
                <?php endif; ?>
                <?php if ('' !== $ticket['attendee']) : ?>
                    <div style="font-size:16px;font-weight:600;margin-top:2px;">
                        <?php echo esc_html($ticket['attendee']); ?>
                    </div>
                <?php endif; ?>
                <div style="font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:18px;
                            letter-spacing:.08em;margin-top:8px;">
                    <?php echo esc_html($ticket['display_code']); ?>
                </div>
                <div style="font-size:13px;color:#8a8a8a;margin-top:4px;">
                    <?php esc_html_e('QR code not working? Give this code at the door.', 'smooth-entree'); ?>
                </div>
            </td>
        </tr>
    </table>
<?php endforeach; ?>

<p style="margin:20px 0 8px;">
    <a href="<?php echo esc_url($tickets_url); ?>"
       style="display:inline-block;background:<?php echo esc_attr((string) ($accent ?? '#1c1c1c')); ?>;color:<?php echo esc_attr((string) ($on_accent ?? '#ffffff')); ?>;text-decoration:none;
              padding:11px 18px;border-radius:6px;font-weight:600;font-size:15px;margin-right:14px;">
        <?php esc_html_e('View tickets online', 'smooth-entree'); ?>
    </a>
    <a href="<?php echo esc_url($ics_url); ?>"
       style="display:inline-block;color:#1c1c1c;text-decoration:underline;
              padding:11px 0;font-size:15px;">
        <?php esc_html_e('Add to calendar', 'smooth-entree'); ?>
    </a>
</p>

<p style="margin:16px 0 0;font-size:14px;color:#6b6b6b;">
    <?php
    printf(
        /* translators: 1: order number, 2: total amount */
        esc_html__('Order %1$s, total %2$s.', 'smooth-entree'),
        esc_html((string) $order['number']),
        esc_html($total)
    );
    ?>
</p>
