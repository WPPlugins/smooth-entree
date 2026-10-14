<?php

declare(strict_types=1);

namespace SmoothEntree\Mail;

use SmoothEntree\Mail\Transports\PostmarkTransport;
use SmoothEntree\Mail\Transports\ResendTransport;
use SmoothEntree\Mail\Transports\WpMailTransport;
use SmoothEntree\Support\Clock;
use SmoothEntree\Support\Db;
use SmoothEntree\Support\Settings;

/**
 * Versturen, loggen en zien wanneer het misgaat.
 *
 * Het derde deel is het belangrijkste. Een ticketmail die niet aankomt merk je
 * anders pas als er een boze gast aan de deur staat die zegt dat hij betaald
 * heeft. Daarom wordt elke verzending vastgelegd met de status die de
 * verzendpartij teruggeeft, en staat op het dashboard een lijstje "deze gasten
 * hebben hun kaartjes niet gekregen".
 */
final class Mailer
{
    /** @var array<string, Transport>|null */
    private static ?array $transports = null;

    /** @return array<string, Transport> */
    public static function transports(): array
    {
        if (null === self::$transports) {
            $list = [];
            foreach ([new WpMailTransport(), new PostmarkTransport(), new ResendTransport()] as $transport) {
                $list[$transport->id()] = $transport;
            }

            /** @var array<string, Transport> $filtered */
            $filtered = apply_filters('smoothentree_mail_transports', $list);
            self::$transports = $filtered;
        }

        return self::$transports;
    }

    public static function activeTransport(): Transport
    {
        $configured = Settings::string('mail_transport');
        $transports = self::transports();

        if (isset($transports[$configured]) && $transports[$configured]->isConfigured()) {
            return $transports[$configured];
        }

        // Terugvallen op wp_mail is beter dan niet versturen: dan komt de mail
        // misschien in spam, maar hij vertrekt tenminste.
        return $transports['wpmail'];
    }

    /**
     * Verstuurt en legt vast. Geeft het id van de logregel terug.
     */
    public function send(Message $message): int
    {
        // Laatste kans om het bericht aan te passen: een add-on die een regel
        // onder elke mail zet, of een herinnering met een eigen onderwerp. Komt
        // er iets anders dan een Message uit, dan gaat het origineel weg.
        $filtered = apply_filters('smoothentree_mail_message', $message);
        $message = $filtered instanceof Message ? $filtered : $message;

        $transport = self::activeTransport();
        $logId = $this->log($message, $transport->id());

        // De tekstversie via een filter naar PHPMailer, want wp_mail heeft
        // geen parameter voor een alternatieve tekstinhoud.
        $altBody = static fn (): string => $message->text;
        add_filter('smoothentree_mail_alt_body', $altBody);

        $result = $transport->send($message);

        remove_filter('smoothentree_mail_alt_body', $altBody);

        $this->updateLog(
            $logId,
            [
                'status' => $result->ok ? 'sent' : 'failed',
                'transport_message_id' => '' !== $result->messageId ? $result->messageId : null,
                'last_error' => $result->ok ? null : $result->error,
                'sent_at' => $result->ok ? Clock::sql() : null,
            ]
        );

        // Alleen de ticketmail zegt iets over of de gast zijn kaartjes heeft.
        // Telde een herinnering of een afgelastingsmail hier mee, dan stond
        // een gast na een mislukte herinnering op het dashboard als "kaartjes
        // niet ontvangen", met een knop om ze opnieuw te sturen.
        if (null !== $message->orderId && 'tickets' === $message->type) {
            $this->updateOrderMailStatus($message->orderId, $result->ok ? 'sent' : 'failed');
        }

        $this->cleanupInline($message);

        do_action('smoothentree_mail_sent', $message, $result, $logId);

        return $logId;
    }

    /**
     * Hoeveel pogingen deze mail al gehad heeft. De achtergrondtaak gebruikt
     * dit om te bepalen of het nog zin heeft.
     */
    public function attemptsFor(int $orderId, string $type): int
    {
        global $wpdb;

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE order_id = %d AND type = %s',
                Db::table('mail_log'),
                $orderId,
                $type
            )
        );
    }

    public function alreadySent(int $orderId, string $type): bool
    {
        global $wpdb;

        $found = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT id FROM %i' . "
                  WHERE order_id = %d AND type = %s AND status IN ('sent','delivered')
                  LIMIT 1",
                Db::table('mail_log'),
                $orderId,
                $type
            )
        );

        return null !== $found;
    }

    /**
     * Is er na dit moment al een bericht van dit soort verstuurd?
     *
     * Bij een deelrefund is "al een keer gestuurd" niet genoeg om over te
     * slaan: bij een tweede terugbetaling op dezelfde bestelling hoort de gast
     * opnieuw iets te horen. Maar een taak die twee keer draait mag geen
     * tweede mail opleveren. Het moment van de laatste terugbetaling is precies
     * de grens daartussen.
     */
    public function sentSince(int $orderId, string $type, string $since): bool
    {
        global $wpdb;

        $found = $wpdb->get_var(
            $wpdb->prepare(
                'SELECT id FROM %i' . "
                  WHERE order_id = %d AND type = %s AND status IN ('sent','delivered')
                    AND queued_at >= %s
                  LIMIT 1",
                Db::table('mail_log'),
                $orderId,
                $type,
                $since
            )
        );

        return null !== $found;
    }

    /** Bounce-melding van de verzendpartij verwerken. */
    public function markBounced(string $messageId, string $reason): bool
    {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT * FROM %i WHERE transport_message_id = %s',
                Db::table('mail_log'),
                $messageId
            ),
            ARRAY_A
        );

        if (! is_array($row)) {
            return false;
        }

        $this->updateLog((int) $row['id'], ['status' => 'bounced', 'last_error' => $reason]);

        if (! empty($row['order_id'])) {
            $this->updateOrderMailStatus((int) $row['order_id'], 'bounced');
        }

        return true;
    }

    public function markDelivered(string $messageId): bool
    {
        global $wpdb;

        $updated = $wpdb->update(
            Db::table('mail_log'),
            ['status' => 'delivered', 'updated_at' => Clock::sql()],
            ['transport_message_id' => $messageId]
        );

        return (int) $updated > 0;
    }

    /** @return array<int, array<string, mixed>> */
    public function recentFailures(int $limit = 20): array
    {
        global $wpdb;

        /** @var array<int, array<string, mixed>>|null $rows */
        $rows = $wpdb->get_results(
            $wpdb->prepare(
                'SELECT * FROM %i' . "
                  WHERE status IN ('failed','bounced')
                  ORDER BY id DESC LIMIT %d",
                Db::table('mail_log'),
                $limit
            ),
            ARRAY_A
        );

        return is_array($rows) ? $rows : [];
    }

    private function log(Message $message, string $transportId): int
    {
        global $wpdb;

        $now = Clock::sql();

        $wpdb->insert(
            Db::table('mail_log'),
            [
                'order_id' => $message->orderId,
                'type' => $message->type,
                'recipient' => $message->to,
                'subject' => $message->subject,
                'transport' => $transportId,
                'status' => 'queued',
                'attempts' => 1,
                'queued_at' => $now,
                'updated_at' => $now,
            ]
        );

        return (int) $wpdb->insert_id;
    }

    /** De status van een logregel: queued, sent, failed of delivered. */
    public function logStatus(int $id): string
    {
        global $wpdb;

        return (string) $wpdb->get_var(
            $wpdb->prepare('SELECT status FROM %i WHERE id = %d', Db::table('mail_log'), $id)
        );
    }

    /** @param array<string, mixed> $data */
    private function updateLog(int $id, array $data): void
    {
        global $wpdb;

        $data['updated_at'] = Clock::sql();
        $wpdb->update(Db::table('mail_log'), $data, ['id' => $id]);
    }

    private function updateOrderMailStatus(int $orderId, string $status): void
    {
        global $wpdb;

        $data = ['mail_status' => $status, 'updated_at' => Clock::sql()];

        if ('sent' === $status) {
            $data['tickets_sent_at'] = Clock::sql();
        }

        $wpdb->update(Db::table('orders'), $data, ['id' => $orderId]);
    }

    /**
     * Wat alleen voor deze mail in de tijdelijke map is gemaakt weer weghalen:
     * de QR-plaatjes en een pdf-bijlage. Een logo uit de mediabibliotheek
     * staat daar niet en blijft dus staan.
     */
    private function cleanupInline(Message $message): void
    {
        $temp = get_temp_dir();
        $paths = array_merge(array_column($message->inlineImages, 'path'), array_values($message->attachments));

        foreach ($paths as $path) {
            $path = (string) $path;

            if (str_starts_with($path, $temp) && file_exists($path)) {
                wp_delete_file($path);
            }
        }
    }
}
