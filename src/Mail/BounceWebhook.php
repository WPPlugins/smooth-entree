<?php

declare(strict_types=1);

namespace SmoothEntree\Mail;

use SmoothEntree\Cache\NoCache;
use SmoothEntree\Support\Settings;
use SmoothEntree\Support\Uuid;

/**
 * Meldingen van de verzendpartij dat een mail niet is aangekomen.
 *
 * Zonder dit is "de kaartjes zijn verstuurd" alles wat je weet, en dat is niet
 * hetzelfde als aangekomen. Een bounce betekent meestal een typefout in het
 * adres, en dat is te repareren zolang je het voor zondag ziet.
 *
 * Het adres is te vinden bij Kaartverkoop, Controle. Zet het bij Postmark
 * onder Webhooks (bounce en spam complaint) of bij Resend onder Webhooks
 * (email.bounced en email.complained).
 *
 * Beveiliging: een geheim in de URL. Geen handtekeningcontrole, want beide
 * partijen doen dat anders en het ergste wat een vervalste melding kan doen is
 * een mail als niet-aangekomen markeren. Dat is zichtbaar en te herstellen.
 */
final class BounceWebhook
{
    public const QUERY_VAR = 'smoothentree-bounce';
    public const OPTION_SECRET = 'smoothentree_bounce_secret';

    public function register(): void
    {
        add_action('init', [$this, 'maybeHandle'], 1);
    }

    public static function secret(): string
    {
        $secret = get_option(self::OPTION_SECRET);

        if (! is_string($secret) || strlen($secret) < 16) {
            $secret = Uuid::token(12);
            update_option(self::OPTION_SECRET, $secret, false);
        }

        return $secret;
    }

    public static function url(): string
    {
        return add_query_arg(self::QUERY_VAR, self::secret(), home_url('/'));
    }

    public function maybeHandle(): void
    {
        $given = isset($_GET[self::QUERY_VAR])
            ? sanitize_text_field((string) wp_unslash($_GET[self::QUERY_VAR]))
            : '';

        if ('' === $given) {
            return;
        }

        NoCache::disable();

        if (! hash_equals(self::secret(), $given)) {
            status_header(403);
            exit;
        }

        $payload = json_decode((string) file_get_contents('php://input'), true);

        if (is_array($payload)) {
            $this->process(self::clean($payload));
        }

        status_header(200);
        header('Content-Type: application/json');
        echo '{"ok":true}';
        exit;
    }

    /**
     * Postmark en Resend sturen een andere vorm, dus beide worden herkend aan
     * de velden die erin zitten in plaats van aan een instelling. Dat scheelt
     * een keuzemenu dat iemand verkeerd zet.
     *
     * @param array<string, mixed> $payload
     */
    /**
     * json_decode() maakt niets schoon: wat de verzendpartij stuurt is invoer
     * van buiten, ook als het JSON heet. Alles wat we eruit lezen gaat daarom
     * eerst door sanitize_text_field.
     *
     * @param array<mixed, mixed> $payload
     * @return array<mixed, mixed>
     */
    private static function clean(array $payload): array
    {
        $out = [];

        foreach ($payload as $key => $value) {
            $sleutel = is_string($key) ? sanitize_text_field($key) : $key;

            if (is_array($value)) {
                $out[$sleutel] = self::clean($value);
                continue;
            }

            $out[$sleutel] = is_string($value) ? sanitize_text_field($value) : $value;
        }

        return $out;
    }

    private function process(array $payload): void
    {
        $mailer = new Mailer();

        // Postmark: {"RecordType":"Bounce","MessageID":"...","Description":"..."}
        if (isset($payload['RecordType'], $payload['MessageID'])) {
            $type = (string) $payload['RecordType'];

            if (in_array($type, ['Bounce', 'SpamComplaint', 'SubscriptionChange'], true)) {
                $mailer->markBounced(
                    (string) $payload['MessageID'],
                    (string) ($payload['Description'] ?? $payload['Details'] ?? $type)
                );
            } elseif ('Delivery' === $type) {
                $mailer->markDelivered((string) $payload['MessageID']);
            }

            return;
        }

        // Resend: {"type":"email.bounced","data":{"email_id":"...", ...}}
        $type = (string) ($payload['type'] ?? '');
        $messageId = (string) ($payload['data']['email_id'] ?? '');

        if ('' === $messageId) {
            return;
        }

        if (in_array($type, ['email.bounced', 'email.complained'], true)) {
            $mailer->markBounced(
                $messageId,
                (string) ($payload['data']['reason'] ?? $type)
            );

            return;
        }

        if ('email.delivered' === $type) {
            $mailer->markDelivered($messageId);
        }
    }

    /** Alleen tonen als er een verzendpartij is die bounces kan melden. */
    public static function isUseful(): bool
    {
        return in_array(Settings::string('mail_transport'), ['postmark', 'resend'], true);
    }
}
