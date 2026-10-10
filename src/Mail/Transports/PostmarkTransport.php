<?php

declare(strict_types=1);

namespace SmoothEntree\Mail\Transports;

use SmoothEntree\Mail\Message;
use SmoothEntree\Mail\SendResult;
use SmoothEntree\Mail\Transport;
use SmoothEntree\Support\Http;
use SmoothEntree\Support\Settings;

/**
 * Postmark via de API in plaats van SMTP.
 *
 * Reden: op gedeelde hosting zijn uitgaande SMTP-poorten geregeld dicht, en
 * dan werkt een SMTP-plugin gewoon niet. Een HTTPS-verzoek komt er altijd
 * doorheen. Bijkomend voordeel: we krijgen een message-id terug en bounces
 * komen via een webhook binnen, zodat het beheerscherm kan laten zien welke
 * gast zijn kaartje niet heeft gekregen.
 */
final class PostmarkTransport implements Transport
{
    private const ENDPOINT = 'https://api.postmarkapp.com/email';

    public function id(): string
    {
        return 'postmark';
    }

    public function label(): string
    {
        return 'Postmark';
    }

    public function isConfigured(): bool
    {
        return '' !== $this->token();
    }

    public function send(Message $message): SendResult
    {
        $payload = [
            'From' => sprintf('%s <%s>', $message->fromName, $message->fromEmail),
            'To' => $message->to,
            'Subject' => $message->subject,
            'HtmlBody' => $message->html,
            'TextBody' => $message->text,
            'MessageStream' => $this->stream(),
            'TrackOpens' => false,
        ];

        if ('' !== $message->replyTo) {
            $payload['ReplyTo'] = $message->replyTo;
        }

        if ('' !== $message->bcc) {
            $payload['Bcc'] = $message->bcc;
        }

        $attachments = [];

        foreach ($message->inlineImages as $image) {
            $content = @file_get_contents($image['path']);
            if (false === $content) {
                continue;
            }
            $attachments[] = [
                'Name' => $image['name'],
                'Content' => base64_encode($content),
                'ContentType' => (string) (wp_check_filetype($image['name'])['type'] ?: 'image/png'),
                'ContentID' => 'cid:' . $image['cid'],
            ];
        }

        foreach ($message->attachments as $name => $path) {
            $content = @file_get_contents($path);
            if (false === $content) {
                continue;
            }
            $filename = is_string($name) ? $name : basename($path);
            $attachments[] = [
                'Name' => $filename,
                'Content' => base64_encode($content),
                'ContentType' => str_ends_with(strtolower($filename), '.pdf') ? 'application/pdf' : 'application/octet-stream',
            ];
        }

        if ($attachments) {
            $payload['Attachments'] = $attachments;
        }

        $response = Http::postJson(
            self::ENDPOINT,
            $payload,
            ['X-Postmark-Server-Token' => $this->token()]
        );

        if (! $response['ok']) {
            // 4xx betekent dat het verzoek zelf niet klopt (verkeerd
            // afzenderadres, geblokkeerd adres). Opnieuw proberen helpt dan
            // niet, en zou de wachtrij vol laten lopen.
            $retryable = $response['status'] >= 500 || 0 === $response['status'];

            return SendResult::failure($response['error'], $retryable);
        }

        return SendResult::success((string) ($response['json']['MessageID'] ?? ''));
    }

    public function dnsRequirements(): array
    {
        return [
            'spf' => 'spf.mtasv.net',
            'dkim' => ['pm._domainkey'],
            'dmarc' => true,
        ];
    }

    public function settingsFields(): array
    {
        return [
            'token' => [
                'label' => __('Server API token', 'smooth-entree'),
                'type' => 'password',
                'required' => true,
                'help' => __('Found in Postmark under Servers, API Tokens.', 'smooth-entree'),
            ],
            'stream' => [
                'label' => __('Message stream', 'smooth-entree'),
                'type' => 'text',
                'help' => __('Default "outbound". Do not use a broadcast stream for tickets.', 'smooth-entree'),
            ],
        ];
    }

    private function token(): string
    {
        return (string) (Settings::gateway('mail_postmark')['token'] ?? '');
    }

    private function stream(): string
    {
        $stream = (string) (Settings::gateway('mail_postmark')['stream'] ?? '');

        return '' !== $stream ? $stream : 'outbound';
    }
}
