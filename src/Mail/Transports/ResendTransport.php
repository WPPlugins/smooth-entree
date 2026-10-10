<?php

declare(strict_types=1);

namespace SmoothEntree\Mail\Transports;

use SmoothEntree\Mail\Message;
use SmoothEntree\Mail\SendResult;
use SmoothEntree\Mail\Transport;
use SmoothEntree\Support\Http;
use SmoothEntree\Support\Settings;

/**
 * Resend. Heeft een gratis laag die ruim genoeg is voor een cafe: de pilot
 * verstuurt ongeveer zestig mails per maand.
 */
final class ResendTransport implements Transport
{
    private const ENDPOINT = 'https://api.resend.com/emails';

    public function id(): string
    {
        return 'resend';
    }

    public function label(): string
    {
        return 'Resend';
    }

    public function isConfigured(): bool
    {
        return '' !== $this->apiKey();
    }

    public function send(Message $message): SendResult
    {
        $payload = [
            'from' => sprintf('%s <%s>', $message->fromName, $message->fromEmail),
            'to' => [$message->to],
            'subject' => $message->subject,
            'html' => $message->html,
            'text' => $message->text,
        ];

        if ('' !== $message->replyTo) {
            $payload['reply_to'] = [$message->replyTo];
        }

        if ('' !== $message->bcc) {
            $payload['bcc'] = [$message->bcc];
        }

        $attachments = [];

        foreach ($message->inlineImages as $image) {
            $content = @file_get_contents($image['path']);
            if (false === $content) {
                continue;
            }
            $attachments[] = [
                'filename' => $image['name'],
                'content' => base64_encode($content),
                'content_id' => $image['cid'],
            ];
        }

        // Gewone bijlagen, zoals het pdf-kaartje. Een tekstsleutel is de naam
        // die de ontvanger ziet.
        foreach ($message->attachments as $name => $path) {
            $content = @file_get_contents($path);
            if (false === $content) {
                continue;
            }
            $attachments[] = [
                'filename' => is_string($name) ? $name : basename($path),
                'content' => base64_encode($content),
            ];
        }

        if ($attachments) {
            $payload['attachments'] = $attachments;
        }

        $response = Http::postJson(
            self::ENDPOINT,
            $payload,
            ['Authorization' => 'Bearer ' . $this->apiKey()]
        );

        if (! $response['ok']) {
            $retryable = $response['status'] >= 500 || 0 === $response['status'] || 429 === $response['status'];

            return SendResult::failure($response['error'], $retryable);
        }

        return SendResult::success((string) ($response['json']['id'] ?? ''));
    }

    public function dnsRequirements(): array
    {
        return [
            'spf' => 'amazonses.com',
            'dkim' => ['resend._domainkey'],
            'dmarc' => true,
        ];
    }

    public function settingsFields(): array
    {
        return [
            'api_key' => [
                'label' => __('API key', 'smooth-entree'),
                'type' => 'password',
                'required' => true,
                'help' => __('Starts with re_. Create it in the Resend dashboard.', 'smooth-entree'),
            ],
        ];
    }

    private function apiKey(): string
    {
        return (string) (Settings::gateway('mail_resend')['api_key'] ?? '');
    }
}
