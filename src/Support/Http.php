<?php

declare(strict_types=1);

namespace SmoothEntree\Support;

/**
 * Dun laagje om wp_remote_request. Bestaat vooral zodat elke adapter dezelfde
 * time-outs, dezelfde user agent en dezelfde foutafhandeling heeft.
 *
 * Time-outs zijn bewust kort. Een webhook van Pay. wacht 5 seconden op ons
 * antwoord; als wij daarbinnen ook nog een trage API-call doen, lopen we die
 * grens over en krijgen we een herhaling die niets oplost.
 */
final class Http
{
    public const TIMEOUT_INTERACTIVE = 8;
    public const TIMEOUT_WEBHOOK = 3;

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>|string|null $body
     * @return array{ok:bool, status:int, json:array<string, mixed>, body:string, error:string}
     */
    public static function request(
        string $method,
        string $url,
        array $headers = [],
        array|string|null $body = null,
        int $timeout = self::TIMEOUT_INTERACTIVE
    ): array {
        $args = [
            'method' => strtoupper($method),
            'timeout' => $timeout,
            'redirection' => 3,
            'headers' => array_merge(
                [
                    'Accept' => 'application/json',
                    'User-Agent' => self::userAgent(),
                ],
                $headers
            ),
        ];

        if (null !== $body) {
            if (is_array($body)) {
                $args['body'] = (string) wp_json_encode($body);
                $args['headers']['Content-Type'] = 'application/json';
            } else {
                $args['body'] = $body;
            }
        }

        $response = wp_remote_request($url, $args);

        if (is_wp_error($response)) {
            return [
                'ok' => false,
                'status' => 0,
                'json' => [],
                'body' => '',
                'error' => $response->get_error_message(),
            ];
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $raw = (string) wp_remote_retrieve_body($response);
        $json = json_decode($raw, true);

        return [
            'ok' => $status >= 200 && $status < 300,
            'status' => $status,
            'json' => is_array($json) ? $json : [],
            'body' => $raw,
            'error' => $status >= 200 && $status < 300 ? '' : self::errorFrom($json, $raw, $status),
        ];
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed> $body
     * @return array{ok:bool, status:int, json:array<string, mixed>, body:string, error:string}
     */
    public static function postJson(string $url, array $body, array $headers = [], int $timeout = self::TIMEOUT_INTERACTIVE): array
    {
        return self::request('POST', $url, $headers, $body, $timeout);
    }

    /**
     * @param array<string, string> $headers
     * @return array{ok:bool, status:int, json:array<string, mixed>, body:string, error:string}
     */
    public static function getJson(string $url, array $headers = [], int $timeout = self::TIMEOUT_INTERACTIVE): array
    {
        return self::request('GET', $url, $headers, null, $timeout);
    }

    public static function basicAuth(string $user, string $password): string
    {
        return 'Basic ' . base64_encode($user . ':' . $password);
    }

    private static function userAgent(): string
    {
        return sprintf(
            'SmoothEntree/%s (WordPress/%s; %s)',
            defined('SmoothEntree\VERSION') ? \SmoothEntree\VERSION : 'dev',
            get_bloginfo('version'),
            home_url()
        );
    }

    /** @param mixed $json */
    private static function errorFrom($json, string $raw, int $status): string
    {
        if (is_array($json)) {
            foreach (['detail', 'message', 'error_description', 'title'] as $key) {
                if (isset($json[$key]) && is_string($json[$key]) && '' !== $json[$key]) {
                    return $json[$key];
                }
            }

            if (isset($json['error']) && is_array($json['error']) && isset($json['error']['message'])) {
                return (string) $json['error']['message'];
            }

            if (isset($json['error']) && is_string($json['error'])) {
                return $json['error'];
            }
        }

        return sprintf('HTTP %d: %s', $status, substr(trim($raw), 0, 200));
    }
}
