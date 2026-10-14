<?php

declare(strict_types=1);

namespace SmoothEntree\Privacy;

use SmoothEntree\Payments\Mollie\MollieConnect;
use SmoothEntree\Payments\Stripe\StripeConnect;
use SmoothEntree\Support\Settings;

/**
 * Een voorstel voor de privacyverklaring van de zaak.
 *
 * WordPress heeft daar een eigen plek voor: Instellingen, Privacy, de
 * handleiding voor het privacybeleid. Een plugin biedt daar tekst aan en de
 * beheerder neemt over wat van toepassing is. Bewust geen pagina die de
 * plugin zelf op de site zet: dat is een credit op de openbare site, en dat
 * mag op wordpress.org alleen als de beheerder er zelf voor kiest.
 *
 * De tekst volgt de instellingen: alleen de betaal- en maildiensten die de
 * zaak echt gebruikt staan erin, en de bewaartermijn is die uit de
 * instellingen. Verandert er iets, dan meldt WordPress zelf dat de
 * voorgestelde tekst is bijgewerkt.
 */
final class PolicyText
{
    private const PRIVACY = [
        'mollie' => 'https://www.mollie.com/privacy',
        'stripe' => 'https://stripe.com/privacy',
        'postmark' => 'https://postmarkapp.com/privacy-policy',
        'resend' => 'https://resend.com/legal/privacy-policy',
        'smoothentree' => 'https://smoothentree.com/privacy.html',
    ];

    public function register(): void
    {
        add_action('admin_init', [$this, 'add']);
    }

    public function add(): void
    {
        if (! function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        wp_add_privacy_policy_content('Smooth Entree', self::content());
    }

    public static function content(): string
    {
        $suggested = [];

        $suggested[] = __('When you buy or reserve a ticket, we store your name, your email address, the tickets you ordered and any details you entered on the order form. We use these to send you your tickets, to check them at the door and for our accounts.', 'smooth-entree');
        $suggested[] = __('When your ticket is scanned at the door, we record the time and the device that scanned it.', 'smooth-entree');

        $months = Settings::int('retention_months');
        if ($months > 0) {
            $suggested[] = sprintf(
                /* translators: %d: number of months */
                _n(
                    '%d month after the event, your name and email address are removed from the order. The amounts stay, without your name, because we have to keep our accounts.',
                    '%d months after the event, your name and email address are removed from the order. The amounts stay, without your name, because we have to keep our accounts.',
                    $months,
                    'smooth-entree'
                ),
                $months
            );
        }

        $mollie = MollieConnect::isConnected();
        $stripe = StripeConnect::isConnected();

        if ($mollie) {
            $suggested[] = sprintf(
                /* translators: %s: web address of the privacy statement of Mollie */
                __('Online payments are handled by Mollie. We pass on the order number, the amount and a short description; you enter your payment details at Mollie itself. See the <a href="%s">privacy statement of Mollie</a>.', 'smooth-entree'),
                esc_url(self::PRIVACY['mollie'])
            );
        }

        if ($stripe) {
            $suggested[] = sprintf(
                /* translators: 1: web address of the privacy statement of Stripe, 2: web address of the privacy statement of Smooth Entree */
                __('Online payments are handled by Stripe. We pass on the order number, the amount, a short description and your email address; you enter your payment details at Stripe itself. This goes through smoothentree.com, the service of the ticketing software we use, which passes it on without storing it. See the <a href="%1$s">privacy statement of Stripe</a> and the <a href="%2$s">privacy statement of Smooth Entree</a>.', 'smooth-entree'),
                esc_url(self::PRIVACY['stripe']),
                esc_url(self::PRIVACY['smoothentree'])
            );
        }

        if ($mollie || $stripe) {
            $suggested[] = __('For each paid ticket, a small service fee goes to Smooth Entree, the ticketing software we use. It is split off during payment.', 'smooth-entree');
        }

        $transport = Settings::string('mail_transport');
        $mailServices = ['postmark' => 'Postmark', 'resend' => 'Resend'];

        if (isset($mailServices[$transport])) {
            $suggested[] = sprintf(
                /* translators: 1: name of the email service, 2: web address of its privacy statement */
                __('Our emails are sent through %1$s. That service receives your email address and the content of the email, and tells us whether it was delivered. See the <a href="%2$s">privacy statement of %1$s</a>.', 'smooth-entree'),
                $mailServices[$transport],
                esc_url(self::PRIVACY[$transport])
            );
        }

        $suggested[] = __('You can ask us for a copy of the details we hold about you, or to have them removed. Amounts we need for our accounts are kept, without your name.', 'smooth-entree');

        $html = '<p class="privacy-policy-tutorial">'
            . esc_html__('Smooth Entree stores the details below for every order. Copy what applies to your site into your privacy policy. The text follows your settings: it only mentions the payment and email services you use.', 'smooth-entree')
            . '</p>';

        $html .= '<p><strong class="privacy-policy-tutorial">' . esc_html__('Suggested text:', 'smooth-entree') . '</strong> ';
        $html .= wp_kses(implode('</p><p>', $suggested), ['a' => ['href' => true], 'p' => []]);
        $html .= '</p>';

        return $html;
    }
}
