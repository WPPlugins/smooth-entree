<?php

declare(strict_types=1);

namespace SmoothEntree\Mail;

final class Message
{
    /**
     * @param array<int, array{path:string, cid:string, name:string}> $inlineImages
     * @param array<int|string, string> $attachments paden; een tekstsleutel is de
     *        bestandsnaam die de ontvanger ziet (zoals wp_mail dat sinds 6.2 kent)
     */
    public function __construct(
        public readonly string $to,
        public readonly string $subject,
        public readonly string $html,
        public readonly string $text,
        public readonly string $fromName,
        public readonly string $fromEmail,
        public readonly string $replyTo = '',
        public readonly string $bcc = '',
        public readonly array $inlineImages = [],
        public readonly array $attachments = [],
        public readonly ?int $orderId = null,
        public readonly string $type = 'tickets',
    ) {
    }
}
