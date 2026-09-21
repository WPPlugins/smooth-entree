<?php

declare(strict_types=1);

namespace SmoothEntree\Mail;

use SmoothEntree\Support\Settings;

/**
 * Controleert of de ticketmail een kans maakt om aan te komen.
 *
 * Dit is geen luxe. Op gedeelde hosting verstuurt PHP standaard vanaf een IP
 * dat door honderden sites gedeeld wordt, zonder DKIM, met een afzender die
 * niet bij het domein hoort. Zo'n mail komt in de spammap of nergens, en de
 * gast staat aan de deur.
 *
 * De plugin kan dat niet voor je oplossen, maar wel voor je zien en je precies
 * vertellen welke DNS-regel ontbreekt.
 */
final class Deliverability
{
    /**
     * @return array<int, array{
     *   id:string, status:'ok'|'warn'|'fail', label:string, detail:string, fix:string
     * }>
     */
    public function check(): array
    {
        $checks = [];
        $transport = Mailer::activeTransport();
        $fromEmail = (string) Settings::get('mail_from_email', '');
        $domain = $this->domainOf($fromEmail);
        $siteDomain = $this->domainOf('x@' . (string) wp_parse_url((string) home_url(), PHP_URL_HOST));

        $checks[] = $this->checkFromAddress($fromEmail, $domain, $siteDomain);

        if ('' === $domain) {
            return $checks;
        }

        $requirements = $transport->dnsRequirements();

        $checks[] = $this->checkSpf($domain, $requirements['spf'] ?? null);

        foreach ($requirements['dkim'] ?? [] as $selector) {
            $checks[] = $this->checkDkim($domain, $selector);
        }

        if (! empty($requirements['dmarc'])) {
            $checks[] = $this->checkDmarc($domain);
        }

        $checks[] = $this->checkTransport($transport);

        return array_values(array_filter($checks));
    }

    public function hasProblems(): bool
    {
        foreach ($this->check() as $check) {
            if ('ok' !== $check['status']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verstuurt een testmail en geeft terug wat eruit kwam. Dit is het enige
     * dat echt bewijst dat de keten werkt.
     *
     * @return array{ok:bool, message:string}
     */
    public function sendTest(string $to, Mailer $mailer = new Mailer()): array
    {
        if (! is_email($to)) {
            return ['ok' => false, 'message' => __('That is not a valid email address.', 'smooth-entree')];
        }

        $message = new Message(
            to: $to,
            subject: sprintf(
                /* translators: %s: venue name */
                __('Test email from %s', 'smooth-entree'),
                (string) Settings::get('venue_name', get_bloginfo('name'))
            ),
            html: '<p>' . esc_html__('If you are reading this, the ticket email arrives.', 'smooth-entree') . '</p>'
                . '<p style="color:#6b6b6b;font-size:13px;">'
                . esc_html__('Also check that it did not end up in the spam folder.', 'smooth-entree') . '</p>',
            text: __('If you are reading this, the ticket email arrives.', 'smooth-entree'),
            fromName: (string) Settings::get('mail_from_name', get_bloginfo('name')),
            fromEmail: (string) Settings::get('mail_from_email', get_option('admin_email')),
            replyTo: (string) Settings::get('mail_reply_to', ''),
            type: 'test',
        );

        $logId = $mailer->send($message);

        global $wpdb;
        $row = $wpdb->get_row(
            $wpdb->prepare(
                'SELECT status, last_error FROM %i WHERE id = %d',
                \SmoothEntree\Support\Db::table('mail_log'),
                $logId
            ),
            ARRAY_A
        );

        if (is_array($row) && 'sent' === $row['status']) {
            return [
                'ok' => true,
                'message' => sprintf(
                    /* translators: %s: email address */
                    __('Test email sent to %s. Check the spam folder too.', 'smooth-entree'),
                    $to
                ),
            ];
        }

        return [
            'ok' => false,
            'message' => (string) ($row['last_error'] ?? __('Sending failed.', 'smooth-entree')),
        ];
    }

    /** @return array{id:string, status:string, label:string, detail:string, fix:string} */
    private function checkFromAddress(string $fromEmail, string $domain, string $siteDomain): array
    {
        if ('' === $fromEmail || ! is_email($fromEmail)) {
            return [
                'id' => 'from',
                'status' => 'fail',
                'label' => __('Sender address', 'smooth-entree'),
                'detail' => __('No valid sender address has been set.', 'smooth-entree'),
                'fix' => __('Enter an address on your own domain, for example tickets@yourvenue.com.', 'smooth-entree'),
            ];
        }

        $freeProviders = [
            'gmail.com', 'googlemail.com', 'hotmail.com', 'outlook.com', 'live.com', 'msn.com', 'yahoo.com',
            'icloud.com', 'me.com', 'aol.com', 'proton.me', 'protonmail.com',
            'live.nl', 'ziggo.nl', 'kpnmail.nl', 'telenet.be', 'skynet.be',
            'gmx.de', 'gmx.net', 'web.de', 't-online.de', 'orange.fr', 'free.fr', 'laposte.net', 'libero.it',
        ];

        if (in_array($domain, $freeProviders, true)) {
            return [
                'id' => 'from',
                'status' => 'fail',
                'label' => __('Sender address', 'smooth-entree'),
                'detail' => sprintf(
                    /* translators: %s: domain name */
                    __('Sending on behalf of %s is no longer allowed: Gmail and Microsoft reject that email.', 'smooth-entree'),
                    $domain
                ),
                'fix' => __('Use an address on the site\'s domain and put this address in Reply-To.', 'smooth-entree'),
            ];
        }

        if ('' !== $siteDomain && $domain !== $siteDomain) {
            return [
                'id' => 'from',
                'status' => 'warn',
                'label' => __('Sender address', 'smooth-entree'),
                'detail' => sprintf(
                    /* translators: 1: sender domain, 2: site domain */
                    __('The sender domain (%1$s) differs from the site\'s domain (%2$s).', 'smooth-entree'),
                    $domain,
                    $siteDomain
                ),
                'fix' => __('That can be correct, but then check that SPF and DKIM are set up properly for that domain.', 'smooth-entree'),
            ];
        }

        return [
            'id' => 'from',
            'status' => 'ok',
            'label' => __('Sender address', 'smooth-entree'),
            'detail' => $fromEmail,
            'fix' => '',
        ];
    }

    /** @return array{id:string, status:string, label:string, detail:string, fix:string} */
    private function checkSpf(string $domain, ?string $expectedInclude): array
    {
        $records = $this->txtRecords($domain);
        $spf = '';

        foreach ($records as $record) {
            if (str_starts_with(strtolower($record), 'v=spf1')) {
                $spf = $record;
                break;
            }
        }

        if ('' === $spf) {
            return [
                'id' => 'spf',
                'status' => 'fail',
                'label' => 'SPF',
                'detail' => sprintf(
                    /* translators: %s: domain name */
                    __('There is no SPF record on %s.', 'smooth-entree'),
                    $domain
                ),
                'fix' => null !== $expectedInclude
                    ? sprintf('v=spf1 include:%s ~all', $expectedInclude)
                    : __('Ask your hosting provider which SPF record belongs to their mail servers.', 'smooth-entree'),
            ];
        }

        if (null !== $expectedInclude && ! str_contains($spf, $expectedInclude)) {
            return [
                'id' => 'spf',
                'status' => 'warn',
                'label' => 'SPF',
                'detail' => sprintf(
                    /* translators: 1: the missing include, 2: the record found */
                    __('SPF exists, but is missing include:%1$s. Now: %2$s', 'smooth-entree'),
                    $expectedInclude,
                    $spf
                ),
                'fix' => sprintf(
                    /* translators: %s: the include that belongs in the SPF record */
                    __('Add include:%s to the existing SPF record.', 'smooth-entree'),
                    $expectedInclude
                ),
            ];
        }

        return ['id' => 'spf', 'status' => 'ok', 'label' => 'SPF', 'detail' => $spf, 'fix' => ''];
    }

    /** @return array{id:string, status:string, label:string, detail:string, fix:string} */
    private function checkDkim(string $domain, string $selector): array
    {
        $host = $selector . '.' . $domain;
        $records = array_merge($this->txtRecords($host), $this->cnameRecords($host));

        if (! $records) {
            return [
                'id' => 'dkim-' . $selector,
                'status' => 'fail',
                'label' => 'DKIM (' . $selector . ')',
                'detail' => sprintf(
                    /* translators: %s: host name */
                    __('No record found on %s.', 'smooth-entree'),
                    $host
                ),
                'fix' => __('Add the DKIM record your email service provides to the DNS.', 'smooth-entree'),
            ];
        }

        return [
            'id' => 'dkim-' . $selector,
            'status' => 'ok',
            'label' => 'DKIM (' . $selector . ')',
            'detail' => __('Found.', 'smooth-entree'),
            'fix' => '',
        ];
    }

    /** @return array{id:string, status:string, label:string, detail:string, fix:string} */
    private function checkDmarc(string $domain): array
    {
        $records = $this->txtRecords('_dmarc.' . $domain);

        foreach ($records as $record) {
            if (str_starts_with(strtolower($record), 'v=dmarc1')) {
                return [
                    'id' => 'dmarc',
                    'status' => 'ok',
                    'label' => 'DMARC',
                    'detail' => $record,
                    'fix' => '',
                ];
            }
        }

        return [
            'id' => 'dmarc',
            'status' => 'warn',
            'label' => 'DMARC',
            'detail' => sprintf(
                /* translators: %s: domain name */
                __('No DMARC record on %s.', 'smooth-entree'),
                $domain
            ),
            'fix' => 'v=DMARC1; p=none; rua=mailto:postmaster@' . $domain,
        ];
    }

    /** @return array{id:string, status:string, label:string, detail:string, fix:string} */
    private function checkTransport(Transport $transport): array
    {
        if ('wpmail' !== $transport->id()) {
            return [
                'id' => 'transport',
                'status' => 'ok',
                'label' => __('Sending method', 'smooth-entree'),
                'detail' => $transport->label(),
                'fix' => '',
            ];
        }

        $smtpPluginActive = defined('WPMS_ON') || class_exists('PostSMTP') || function_exists('fluentmail_migrate');

        if ($smtpPluginActive) {
            return [
                'id' => 'transport',
                'status' => 'ok',
                'label' => __('Sending method', 'smooth-entree'),
                'detail' => __('wp_mail with an SMTP plugin in front of it.', 'smooth-entree'),
                'fix' => '',
            ];
        }

        return [
            'id' => 'transport',
            'status' => 'warn',
            'label' => __('Sending method', 'smooth-entree'),
            'detail' => __('wp_mail without an email service: mail leaves from the hosting\'s IP address.', 'smooth-entree'),
            'fix' => __('Choose an email service (Postmark or Resend). Then you can also see whether an email arrived.', 'smooth-entree'),
        ];
    }

    /** @return array<int, string> */
    private function txtRecords(string $host): array
    {
        if (! function_exists('dns_get_record')) {
            return [];
        }

        $records = @dns_get_record($host, DNS_TXT);

        if (! is_array($records)) {
            return [];
        }

        $out = [];
        foreach ($records as $record) {
            if (isset($record['txt'])) {
                $out[] = (string) $record['txt'];
            } elseif (isset($record['entries']) && is_array($record['entries'])) {
                $out[] = implode('', array_map('strval', $record['entries']));
            }
        }

        return $out;
    }

    /** @return array<int, string> */
    private function cnameRecords(string $host): array
    {
        if (! function_exists('dns_get_record')) {
            return [];
        }

        $records = @dns_get_record($host, DNS_CNAME);

        if (! is_array($records)) {
            return [];
        }

        return array_values(
            array_filter(
                array_map(static fn (array $r): string => (string) ($r['target'] ?? ''), $records)
            )
        );
    }

    private function domainOf(string $email): string
    {
        $at = strrpos($email, '@');

        if (false === $at) {
            return '';
        }

        return strtolower(preg_replace('/^www\./', '', substr($email, $at + 1)) ?? '');
    }
}
