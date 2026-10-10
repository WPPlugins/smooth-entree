<?php

declare(strict_types=1);

namespace SmoothEntree\Mail\Transports;

use SmoothEntree\Mail\Message;
use SmoothEntree\Mail\SendResult;
use SmoothEntree\Mail\Transport;

/**
 * De standaardweg: wp_mail(). Werkt samen met een SMTP-plugin als die er is.
 *
 * Ingesloten afbeeldingen (de QR) gaan via PHPMailer's addEmbeddedImage, want
 * dat is de enige manier die het in zowel Gmail als Outlook doet. Een
 * data-URI wordt door Gmail geweigerd, een externe afbeelding door Outlook
 * standaard geblokkeerd.
 */
final class WpMailTransport implements Transport
{
    /** @var array<int, array{path:string, cid:string, name:string}> */
    private array $pendingInline = [];

    private string $pendingReplyTo = '';

    public function id(): string
    {
        return 'wpmail';
    }

    public function label(): string
    {
        return __('WordPress default (wp_mail)', 'smooth-entree');
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function send(Message $message): SendResult
    {
        $this->pendingInline = $message->inlineImages;
        $this->pendingReplyTo = $message->replyTo;

        $headers = ['Content-Type: text/html; charset=UTF-8'];

        if ('' !== $message->fromEmail) {
            $headers[] = sprintf('From: %s <%s>', $message->fromName, $message->fromEmail);
        }

        if ('' !== $message->replyTo) {
            $headers[] = 'Reply-To: ' . $message->replyTo;
        }

        if ('' !== $message->bcc) {
            $headers[] = 'Bcc: ' . $message->bcc;
        }

        add_action('phpmailer_init', [$this, 'attachInline']);

        $sent = wp_mail($message->to, $message->subject, $message->html, $headers, $message->attachments);

        remove_action('phpmailer_init', [$this, 'attachInline']);
        $this->pendingInline = [];

        if (! $sent) {
            return SendResult::failure(
                __('wp_mail() returned false. Check whether an SMTP plugin is active and whether the sender belongs to the domain.', 'smooth-entree')
            );
        }

        return SendResult::success();
    }

    /** @param mixed $phpmailer */
    public function attachInline($phpmailer): void
    {
        if (! is_object($phpmailer)) {
            return;
        }

        // Tekstversie meesturen. Een mail zonder tekstalternatief scoort
        // slechter bij spamfilters, en dat is precies wat we niet willen bij
        // een kaartje.
        if (property_exists($phpmailer, 'AltBody') && '' === (string) $phpmailer->AltBody) {
            // Wordt door Mailer gevuld via het filter hieronder.
            $phpmailer->AltBody = (string) apply_filters('smoothentree_mail_alt_body', '');
        }

        foreach ($this->pendingInline as $image) {
            if (! file_exists($image['path']) || ! method_exists($phpmailer, 'addEmbeddedImage')) {
                continue;
            }

            try {
                $type = wp_check_filetype($image['name'])['type'];
                $phpmailer->addEmbeddedImage($image['path'], $image['cid'], $image['name'], 'base64', is_string($type) && '' !== $type ? $type : 'image/png');
            } catch (\Throwable) {
                // Zonder QR is de mail nog steeds bruikbaar: de code staat er
                // ook als tekst in.
            }
        }
    }

    public function dnsRequirements(): array
    {
        return [
            'dmarc' => true,
        ];
    }

    public function settingsFields(): array
    {
        return [];
    }
}
