<?php

declare(strict_types=1);

namespace SmoothEntree\Admin;

use SmoothEntree\Cache\CompatRegistry;
use SmoothEntree\Events\EventTable;
use SmoothEntree\Install\Migrator;
use SmoothEntree\Jobs\Scheduler;
use SmoothEntree\Mail\Deliverability;
use SmoothEntree\Orders\OrderRepository;
use SmoothEntree\Payments\GatewayRegistry;
use SmoothEntree\Payments\PaymentRepository;
use SmoothEntree\Payments\WebhookEndpoint;
use SmoothEntree\Support\Settings;
use SmoothEntree\Tickets\Inventory;

/**
 * Controleert of deze site kaartjes kan verkopen zonder verrassingen.
 *
 * De lijst is opgebouwd uit dingen die in de praktijk misgingen: een
 * cachelaag die de afrekenpagina bewaarde, een cron die stilstond, mail zonder
 * SPF, en tellers die na een storing scheef stonden.
 */
final class HealthScreen
{
    public function render(): void
    {
        echo '<div class="wrap smoothentree-admin">';
        echo '<h1>' . esc_html__('Health', 'smooth-entree') . '</h1>';
        Menu::renderNotice();

        $this->renderSelfTestResult();
        $this->renderChecks();
        $this->renderMail();
        $this->renderWebhooks();
        $this->renderTools();

        echo '</div>';
    }

    /**
     * De uitkomst van een zelftest die net gedraaid heeft. Staat bovenaan,
     * want als je hem net hebt aangeklikt wil je niet eerst langs de rest.
     */
    private function renderSelfTestResult(): void
    {
        $results = get_transient('smoothentree_selftest_result');

        if (! is_array($results) || ! $results) {
            return;
        }

        delete_transient('smoothentree_selftest_result');

        $failed = array_filter($results, static fn (array $r): bool => 'fail' === $r['level']);

        printf(
            '<h2>%s %s</h2>',
            esc_html__('Self-test', 'smooth-entree'),
            $failed
                ? '<span class="smoothentree-tag is-bad">' . sprintf(
                    /* translators: 1: number failed, 2: total */
                    esc_html__('%1$d of %2$d failed', 'smooth-entree'),
                    count($failed),
                    count($results)
                ) . '</span>'
                : '<span class="smoothentree-tag is-good">' . sprintf(
                    /* translators: %d: number of checks */
                    esc_html__('all %d checks passed', 'smooth-entree'),
                    count($results)
                ) . '</span>'
        );

        echo '<table class="widefat striped"><tbody>';

        foreach ($results as $result) {
            $kind = match ($result['level']) {
                'ok' => 'good',
                'warn' => 'wait',
                default => 'bad',
            };

            printf(
                '<tr><td style="width:90px"><span class="smoothentree-tag is-%s">%s</span></td>'
                . '<td style="width:220px"><strong>%s</strong></td><td>%s</td></tr>',
                esc_attr($kind),
                esc_html($this->statusWord((string) $result['level'])),
                esc_html((string) $result['label']),
                esc_html((string) $result['detail'])
            );
        }

        echo '</tbody></table>';
    }

    private function renderChecks(): void
    {
        $checks = [];

        $checks[] = Migrator::innodbAvailable()
            ? $this->ok(__('Database', 'smooth-entree'), __('InnoDB available.', 'smooth-entree'))
            : $this->bad(
                __('Database', 'smooth-entree'),
                __('This database has no InnoDB. When two guests buy the last ticket at the same time, that can go wrong.', 'smooth-entree')
            );

        /*
         * Permalinks op "Standaard" (?p=123).
         *
         * Dan bestaan er geen mooie adressen, en dus ook geen /agenda/12.ics
         * en geen deurscanner op /deurscan/. Evenementpagina's werken nog wel,
         * want die vallen terug op een query-parameter, dus je merkt het pas
         * als een gast op "Zet in je agenda" klikt of als de bardienst zijn
         * telefoon niet aan de praat krijgt. Bij een verse WordPress staat dit
         * goed; bij een site die van ver komt niet altijd.
         */
        $checks[] = '' !== (string) get_option('permalink_structure')
            ? $this->ok(__('URLs', 'smooth-entree'), __('Pretty permalinks are on.', 'smooth-entree'))
            : $this->bad(
                __('URLs', 'smooth-entree'),
                sprintf(
                    /* translators: %s: link to the permalink settings */
                    __('Permalinks are set to "Plain". The calendar file and the door scanner will not work. Set them to "Post name" under Settings, Permalinks (%s).', 'smooth-entree'),
                    admin_url('options-permalink.php')
                )
            );

        $cachePlugins = CompatRegistry::activeAdapterNames();
        $checks[] = $cachePlugins
            ? $this->ok(
                __('Cache', 'smooth-entree'),
                sprintf(
                    /* translators: %s: names of caching plugins */
                    __('%s found; the checkout and tickets pages are excluded from caching.', 'smooth-entree'),
                    implode(', ', $cachePlugins)
                )
            )
            : $this->info(__('Cache', 'smooth-entree'), __('No known caching plugin active.', 'smooth-entree'));

        $cron = Scheduler::cronHealth();

        if ($cron['stale']) {
            $checks[] = $this->warn(
                __('Background tasks', 'smooth-entree'),
                __('The last task ran more than half an hour ago. Set up a real cron job for wp-cron.php, every five minutes.', 'smooth-entree')
            );
        } else {
            $checks[] = $this->ok(
                __('Background tasks', 'smooth-entree'),
                $cron['action_scheduler']
                    ? __('Action Scheduler is running.', 'smooth-entree')
                    : __('wp-cron is running.', 'smooth-entree')
            );
        }

        /*
         * Kaartjes die klaarstaan maar nog niet weg zijn.
         *
         * Een paar minuten is normaal: de mail gaat naar de wachtrij. Staat er
         * iets van een kwartier oud, dan loopt die wachtrij niet, en dat merkt
         * een gast eerder dan een uitbater.
         */
        $wachtend = (new OrderRepository())->awaitingTickets(50);
        $lang = array_filter(
            $wachtend,
            static fn (array $order): bool => strtotime((string) $order['paid_at']) < time() - 15 * MINUTE_IN_SECONDS
        );

        $checks[] = $lang
            ? $this->warn(
                __('Email delivery', 'smooth-entree'),
                sprintf(
                    /* translators: %d: number of orders */
                    __('%d order(s) have been waiting more than fifteen minutes for their tickets. Check whether cron is running.', 'smooth-entree'),
                    count($lang)
                )
            )
            : $this->ok(__('Email delivery', 'smooth-entree'), __('No tickets stuck waiting.', 'smooth-entree'));

        $gateways = GatewayRegistry::availableForCheckout();
        $checks[] = $gateways
            ? $this->ok(
                __('Payments', 'smooth-entree'),
                sprintf(
                    /* translators: %s: names of payment providers */
                    __('Configured: %s.', 'smooth-entree'),
                    implode(', ', array_map(static fn ($g): string => $g->label(), $gateways))
                )
            )
            : $this->bad(__('Payments', 'smooth-entree'), __('No payment provider is configured, so only free reservations are possible.', 'smooth-entree'));

        $checks[] = \SmoothEntree\Tickets\QrCode::hasPngSupport()
            ? $this->ok(__('QR codes', 'smooth-entree'), __('This server can create images.', 'smooth-entree'))
            : $this->warn(
                __('QR codes', 'smooth-entree'),
                __('No GD and no Imagick on this server. Tickets in the email will not get a QR code, only the code as text. Ask your hosting provider for the GD extension.', 'smooth-entree')
            );

        $stray = (new PaymentRepository())->paidOnClosedOrders(50);
        $checks[] = $stray
            ? $this->bad(
                __('Stray payments', 'smooth-entree'),
                sprintf(
                    /* translators: %d: number of payments */
                    __('%d payment(s) came in for an order that was already closed. Those guests paid without getting a ticket; the list is on the dashboard.', 'smooth-entree'),
                    count($stray)
                )
            )
            : $this->ok(__('Stray payments', 'smooth-entree'), __('No money received without a ticket.', 'smooth-entree'));

        $drift = Inventory::findDrift();
        $checks[] = $drift
            ? $this->warn(
                __('Stock counters', 'smooth-entree'),
                sprintf(
                    /* translators: %d: number of mismatches */
                    __('%d mismatch(es) between the counters and the actual tickets.', 'smooth-entree'),
                    count($drift)
                )
            )
            : $this->ok(__('Stock counters', 'smooth-entree'), __('Match the tickets.', 'smooth-entree'));

        $this->renderTable(__('General', 'smooth-entree'), $checks);
    }

    private function renderMail(): void
    {
        $rows = [];

        foreach ((new Deliverability())->check() as $check) {
            $rows[] = [
                'status' => $check['status'],
                'label' => $check['label'],
                'detail' => $check['detail'] . ('' !== $check['fix'] ? ' ' . $check['fix'] : ''),
            ];
        }

        $this->renderTable(__('Email', 'smooth-entree'), $rows);

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="smoothentree-inline-form">';
        Menu::printFormFields('health_testmail');
        printf(
            '<input type="email" name="email" value="%s" placeholder="%s"> ',
            esc_attr((string) get_option('admin_email')),
            esc_attr__('Email address', 'smooth-entree')
        );
        echo '<button class="button">' . esc_html__('Send test email', 'smooth-entree') . '</button>';
        echo '</form>';

        if (\SmoothEntree\Mail\BounceWebhook::isUseful()) {
            printf(
                '<p class="smoothentree-muted">%s<br><code>%s</code></p>',
                esc_html__('Set this address as the bounce webhook at your email service, and you will see here which guest did not get their ticket:', 'smooth-entree'),
                esc_html(\SmoothEntree\Mail\BounceWebhook::url())
            );
        }
    }

    private function renderWebhooks(): void
    {
        echo '<h2>' . esc_html__('Notifications from the payment provider', 'smooth-entree') . '</h2>';

        $events = (new PaymentRepository())->recentEvents(15);

        if (! $events) {
            echo '<p>' . esc_html__('No notifications have come in yet. That is normal as long as nothing has been sold.', 'smooth-entree') . '</p>';
        } else {
            echo '<table class="widefat striped"><thead><tr>';
            echo '<th>' . esc_html__('When', 'smooth-entree') . '</th>';
            echo '<th>' . esc_html__('Provider', 'smooth-entree') . '</th>';
            echo '<th>' . esc_html__('Notification', 'smooth-entree') . '</th>';
            echo '<th>' . esc_html__('Result', 'smooth-entree') . '</th>';
            echo '</tr></thead><tbody>';

            foreach ($events as $event) {
                printf(
                    '<tr><td>%s</td><td>%s</td><td><code>%s</code></td><td>%s</td></tr>',
                    esc_html((string) $event['received_at']),
                    esc_html((string) $event['gateway']),
                    esc_html((string) $event['event_key']),
                    esc_html((string) ($event['result'] ?? '-')) . ('' !== (string) ($event['error'] ?? '')
                        ? ' <span class="smoothentree-muted">' . esc_html((string) $event['error']) . '</span>'
                        : '')
                );
            }

            echo '</tbody></table>';
        }

        echo '<p class="smoothentree-muted">' . esc_html__('URLs to set at the provider:', 'smooth-entree') . '</p><ul class="smoothentree-list">';
        foreach (GatewayRegistry::all() as $id => $gateway) {
            if (in_array($id, ['free', 'manual'], true)) {
                continue;
            }
            printf('<li>%s: <code>%s</code></li>', esc_html($gateway->label()), esc_html(WebhookEndpoint::url($id)));
        }
        echo '</ul>';
    }

    private function renderTools(): void
    {
        echo '<h2>' . esc_html__('Repair', 'smooth-entree') . '</h2>';
        echo '<div class="smoothentree-panel">';

        foreach (
            [
                'health_rebuild' => [
                    __('Rebuild calendar', 'smooth-entree'),
                    __('Reads all events again and recounts the stock from the tickets. Safe to do.', 'smooth-entree'),
                ],
                'health_sync' => [
                    __('Check pending payments', 'smooth-entree'),
                    __('Asks the provider for the status of payments that have not completed yet.', 'smooth-entree'),
                ],
                'health_cache' => [
                    __('Reset cache exclusions', 'smooth-entree'),
                    __('Needed after installing or switching a caching plugin.', 'smooth-entree'),
                ],
                'health_selftest' => [
                    __('Run self-test', 'smooth-entree'),
                    __('Sells a ticket, pays, scans it at the door, refunds it and cleans up afterwards. Takes a few seconds.', 'smooth-entree'),
                ],
            ] as $task => [$label, $help]
        ) {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="smoothentree-inline-form">';
            Menu::printFormFields($task);
            printf('<button class="button">%s</button> <span class="smoothentree-muted">%s</span>', esc_html($label), esc_html($help));
            echo '</form>';
        }

        echo '</div>';
    }

    public function handle(string $task): string
    {
        $message = '';
        $type = 'success';

        switch ($task) {
            case 'health_testmail':
                $email = isset($_POST['email']) ? sanitize_email((string) wp_unslash($_POST['email'])) : '';
                $result = (new Deliverability())->sendTest($email);
                $message = $result['message'];
                $type = $result['ok'] ? 'success' : 'error';
                break;

            case 'health_rebuild':
                $count = EventTable::rebuildAll();
                $message = sprintf(
                    /* translators: %d: number of events */
                    __('%d events read again.', 'smooth-entree'),
                    $count
                );
                break;

            case 'health_sync':
                $count = (new \SmoothEntree\Payments\PaymentSync())->syncOpenPayments(50);
                $message = sprintf(
                    /* translators: %d: number of payments */
                    __('%d payments checked.', 'smooth-entree'),
                    $count
                );
                break;

            case 'health_selftest':
                $results = (new \SmoothEntree\Cli\SelfTest())->execute();
                set_transient('smoothentree_selftest_result', $results, 5 * MINUTE_IN_SECONDS);

                $failed = array_filter($results, static fn (array $r): bool => 'fail' === $r['level']);
                $message = $failed
                    ? sprintf(
                        /* translators: %d: number of failed checks */
                        __('Self-test done: %d check(s) failed.', 'smooth-entree'),
                        count($failed)
                    )
                    : __('Self-test done: everything is fine.', 'smooth-entree');
                $type = $failed ? 'error' : 'success';
                break;

            case 'health_cache':
                $notices = CompatRegistry::applyExclusions();
                $message = $notices
                    ? implode(' ', $notices)
                    : __('Cache exclusions are set.', 'smooth-entree');
                $type = $notices ? 'warning' : 'success';
                break;
        }

        return Menu::notice('smoothentree-health', $message, $type);
    }

    /** @param array<int, array{status:string, label:string, detail:string}> $rows */
    private function renderTable(string $title, array $rows): void
    {
        printf('<h2>%s</h2>', esc_html($title));
        echo '<table class="widefat striped"><tbody>';

        foreach ($rows as $row) {
            $kind = match ($row['status']) {
                'ok' => 'good',
                'warn' => 'wait',
                'fail' => 'bad',
                default => 'neutral',
            };

            printf(
                '<tr><td style="width:150px"><strong>%s</strong></td><td style="width:90px"><span class="smoothentree-tag is-%s">%s</span></td><td>%s</td></tr>',
                esc_html($row['label']),
                esc_attr($kind),
                esc_html($this->statusWord($row['status'])),
                esc_html($row['detail'])
            );
        }

        echo '</tbody></table>';
    }

    private function statusWord(string $status): string
    {
        return match ($status) {
            'ok' => __('ok', 'smooth-entree'),
            'warn' => __('warning', 'smooth-entree'),
            'fail' => __('error', 'smooth-entree'),
            default => __('info', 'smooth-entree'),
        };
    }

    /** @return array{status:string, label:string, detail:string} */
    private function ok(string $label, string $detail): array
    {
        return ['status' => 'ok', 'label' => $label, 'detail' => $detail];
    }

    /** @return array{status:string, label:string, detail:string} */
    private function warn(string $label, string $detail): array
    {
        return ['status' => 'warn', 'label' => $label, 'detail' => $detail];
    }

    /** @return array{status:string, label:string, detail:string} */
    private function bad(string $label, string $detail): array
    {
        return ['status' => 'fail', 'label' => $label, 'detail' => $detail];
    }

    /** @return array{status:string, label:string, detail:string} */
    private function info(string $label, string $detail): array
    {
        return ['status' => 'info', 'label' => $label, 'detail' => $detail];
    }
}
