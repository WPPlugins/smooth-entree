<?php

declare(strict_types=1);

namespace SmoothEntree\Mail;

use SmoothEntree\Frontend\TemplateLoader;

/**
 * Rendert een mailtemplate in de taal van de order.
 *
 * switch_to_locale() is hier het hele punt: de gast die in het Engels heeft
 * gekocht krijgt een Engelse mail, ook als de beheerder de bestelling later
 * vanuit een Nederlandse admin opnieuw verstuurt.
 */
final class Renderer
{
    /**
     * @param array<string, mixed> $data
     * @return array{subject:string, html:string, text:string}
     */
    public function render(string $template, string $locale, array $data): array
    {
        $switched = $this->switchLocale($locale);

        try {
            $html = TemplateLoader::capture('emails/' . $template . '-html.php', $data);
            $text = TemplateLoader::capture('emails/' . $template . '-text.php', $data);
            $subject = (string) ($data['subject'] ?? '');

            return [
                'subject' => $subject,
                'html' => $this->wrap($html, $data),
                'text' => '' !== trim($text) ? $this->plainText($text) : $this->textFromHtml($html),
            ];
        } finally {
            if ($switched) {
                restore_previous_locale();
            }
        }
    }

    /**
     * Callback uitvoeren in een andere taal. Handig voor het onderwerp, dat
     * buiten de template wordt samengesteld.
     *
     * @template T
     * @param callable():T $callback
     * @return T
     */
    public function inLocale(string $locale, callable $callback)
    {
        $switched = $this->switchLocale($locale);

        try {
            return $callback();
        } finally {
            if ($switched) {
                restore_previous_locale();
            }
        }
    }

    /**
     * Het tekstsjabloon ontsnapt alles wat het afdrukt met esc_html(), zoals
     * elke uitvoer in de plugin. Een text/plain-mail kent alleen geen
     * entiteiten: een gast zou l&#039;evenement lezen in plaats van
     * l'evenement. Dus gaan ze hier, als laatste stap voor het versturen,
     * terug naar gewone tekens. Tags zijn er op dit punt niet meer; die heeft
     * esc_html() al onschadelijk gemaakt.
     */
    private function plainText(string $escaped): string
    {
        return html_entity_decode($escaped, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function switchLocale(string $locale): bool
    {
        if ('' === $locale || $locale === determine_locale()) {
            return false;
        }

        return switch_to_locale($locale);
    }

    /**
     * De buitenkant van de mail. Bewust simpel: een tabel met inline CSS,
     * omdat mailclients al het andere weggooien. Geen webfonts, geen
     * achtergrondafbeeldingen, geen media queries waar Outlook over valt.
     *
     * @param array<string, mixed> $data
     */
    private function wrap(string $content, array $data): string
    {
        $preheader = esc_html((string) ($data['preheader'] ?? ''));
        $venue = esc_html((string) ($data['venue_name'] ?? get_bloginfo('name')));
        // De voettekst mag een link bevatten (de voorwaarden) en regels van de
        // zaak zelf; de rest is al ontsnapt door wie hem samenstelt. Met
        // esc_html() stond die link er als losse code in plaats van als link.
        $footer = wp_kses((string) ($data['footer'] ?? ''), ['a' => ['href' => true, 'style' => true], 'br' => []]);

        // Het logo van de zaak in plaats van de naam, als ingesloten
        // afbeelding; de naam blijft als alt-tekst voor wie geen
        // afbeeldingen laadt.
        $logo = $data['logo'] ?? null;
        $header = is_array($logo)
            ? sprintf(
                '<img src="cid:%s" width="%d" height="%d" alt="%s" style="display:block;border:0;max-width:100%%;height:auto;">',
                esc_attr((string) $logo['cid']),
                (int) $logo['width'],
                (int) $logo['height'],
                esc_attr((string) ($data['venue_name'] ?? ''))
            )
            : $venue;

        // De eigen kleur als rand boven de kaart; zonder eigen kleur blijft
        // de mail zoals hij altijd was.
        $accent = (string) ($data['accent'] ?? '');
        $topBorder = 1 === preg_match('/^#[0-9a-f]{6}$/i', $accent) && Branding::DEFAULT_ACCENT !== strtolower($accent)
            ? 'border-top:5px solid ' . $accent . ';'
            : '';

        return '<!DOCTYPE html><html lang="' . esc_attr(substr(get_locale(), 0, 2)) . '"><head>'
            . '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . esc_html((string) ($data['subject'] ?? '')) . '</title></head>'
            . '<body style="margin:0;padding:0;background:#f4f4f2;">'
            . '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">' . $preheader . '</div>'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f2;padding:24px 12px;">'
            . '<tr><td align="center">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" '
            . 'style="max-width:560px;background:#ffffff;border-radius:10px;' . esc_attr($topBorder)
            . 'font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:#1c1c1c;">'
            . '<tr><td style="padding:24px 24px ' . (is_array($logo) ? '16px' : '8px') . ';font-size:15px;font-weight:600;color:#6b6b6b;">' . $header . '</td></tr>'
            . '<tr><td style="padding:0 24px 24px;font-size:16px;line-height:1.55;">' . $content . '</td></tr>'
            . '</table>'
            . ('' !== $footer
                ? '<div style="max-width:560px;padding:16px 8px;font-size:12px;line-height:1.5;color:#8a8a8a;'
                    . 'font-family:-apple-system,Segoe UI,Roboto,Helvetica,Arial,sans-serif;">' . $footer . '</div>'
                : '')
            . '</td></tr></table></body></html>';
    }

    private function textFromHtml(string $html): string
    {
        $text = preg_replace('#<br\s*/?>#i', "\n", $html) ?? $html;
        $text = preg_replace('#</(p|div|tr|h[1-6])>#i', "\n\n", $text) ?? $text;

        return trim((string) preg_replace("/\n{3,}/", "\n\n", wp_strip_all_tags($text)));
    }
}
