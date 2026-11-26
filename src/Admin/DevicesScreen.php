<?php

declare(strict_types=1);

namespace SmoothEntree\Admin;

use SmoothEntree\Scan\AppRoute;
use SmoothEntree\Scan\Devices;
use SmoothEntree\Scan\Door;
use SmoothEntree\Support\Clock;
use SmoothEntree\Tickets\QrCode;

/**
 * Deurscanners aanmelden en intrekken.
 *
 * Elk toestel krijgt een eigen token. Dat token is precies een keer te zien:
 * daarna staat alleen de hash in de database. Kwijt betekent intrekken en een
 * nieuw toestel aanmaken, en dat is goedkoper dan een token dat terug te lezen
 * is uit een gestolen back-up.
 */
final class DevicesScreen
{
    public function __construct(
        private readonly Devices $devices = new Devices(),
    ) {
    }

    public function render(): void
    {
        echo '<div class="wrap smoothentree-admin">';
        echo '<h1>' . esc_html__('Door scanners', 'smooth-entree') . '</h1>';
        Menu::renderNotice();

        $this->renderFreshToken();

        echo '<div class="smoothentree-panel">';
        echo '<p>' . esc_html__('On the bar staff\'s phone, open this address and register the device:', 'smooth-entree') . '</p>';
        printf('<p><code>%s</code></p>', esc_html(home_url('/' . AppRoute::PATH . '/')));
        echo '<p class="smoothentree-muted">' . esc_html__('After that the scanner also works without internet: the tickets are on the device and scans are sent as soon as there is a connection again.', 'smooth-entree') . '</p>';
        echo '</div>';

        echo '<h2>' . esc_html__('New device', 'smooth-entree') . '</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="smoothentree-inline-form">';
        Menu::printFormFields('device_create');
        printf(
            '<input type="text" name="name" placeholder="%s" required> ',
            esc_attr__('For example: bar phone', 'smooth-entree')
        );
        echo '<button class="button button-primary">' . esc_html__('Create', 'smooth-entree') . '</button>';
        echo '</form>';

        $this->renderDoors();
        $this->renderList();

        echo '</div>';
    }

    /**
     * Per avond waar de afgelopen anderhalve dag gescand werd: welk toestel
     * hoofdscanner is, welke hulpscanners er zijn (erkend of wachtend), en
     * wie wanneer hoofdscanner werd. Zo is achteraf te zien dat iemand bewust
     * het risico op dubbel binnen nam (docs/17-hoofdtoestel.md).
     */
    private function renderDoors(): void
    {
        $door = new Door();
        $events = $door->recentEvents();

        if (! $events) {
            return;
        }

        echo '<h2>' . esc_html__('At the door', 'smooth-entree') . '</h2>';
        echo '<p class="smoothentree-muted">' . esc_html__('One phone per event is the main scanner and can also scan without a connection. The other phones ask the website for every scan, so they need a connection. While the main scanner is offline they are paused, unless someone at the door chooses to scan on their own; a ticket could then get in twice, and the guest list shows that afterwards.', 'smooth-entree') . '</p>';

        foreach ($events as $eventId) {
            $devices = $door->devices($eventId);

            if (! $devices) {
                continue;
            }

            $title = html_entity_decode(wp_strip_all_tags((string) get_the_title($eventId)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

            echo '<div class="smoothentree-panel">';
            printf('<h3 style="margin-top:0">%s</h3>', esc_html('' !== $title ? $title : '#' . $eventId));
            echo '<table class="widefat striped"><thead><tr>';
            echo '<th>' . esc_html__('Name', 'smooth-entree') . '</th>';
            echo '<th>' . esc_html__('Role', 'smooth-entree') . '</th>';
            echo '<th>' . esc_html__('Last seen', 'smooth-entree') . '</th>';
            echo '<th></th></tr></thead><tbody>';

            foreach ($devices as $device) {
                $seen = Clock::utcToLocal($device['last_seen_at']);
                $main = 'main' === $device['role'];

                if ($main) {
                    $role = __('Main scanner', 'smooth-entree');
                } elseif ($device['api_version'] < 3) {
                    // Een oudere app: die weet niets van een hoofdscanner en
                    // beslist zelf, zoals voor 0.5.0.
                    $role = __('older app, decides on its own', 'smooth-entree');
                } elseif ($device['acknowledged']) {
                    $role = __('Helper scanner', 'smooth-entree');
                } else {
                    $role = __('Helper scanner, waiting for the main scanner', 'smooth-entree');
                }

                echo '<tr>';
                printf(
                    '<td><strong>%s</strong>%s</td>',
                    esc_html($device['name']),
                    '' !== $device['client'] ? '<br><span class="smoothentree-muted">' . esc_html($device['client']) . '</span>' : ''
                );
                printf('<td>%s</td>', esc_html($role));
                printf('<td>%s</td>', esc_html(null !== $seen ? wp_date('j M H:i', $seen->getTimestamp()) : ''));
                echo '<td>';

                if (! $main && $device['api_version'] >= 3) {
                    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                    Menu::printFormFields('device_make_main');
                    printf('<input type="hidden" name="event_id" value="%d">', (int) $eventId);
                    printf('<input type="hidden" name="device_id" value="%d">', (int) $device['id']);
                    printf(
                        '<button class="button-link" data-smoothentree-confirm="%s">%s</button>',
                        esc_attr__('This phone becomes the main scanner. The current main scanner hears it at its next contact with the website; until then both can let guests in on their own. Continue?', 'smooth-entree'),
                        esc_html__('make main scanner', 'smooth-entree')
                    );
                    echo '</form>';
                }

                echo '</td></tr>';
            }

            echo '</tbody></table>';

            $history = $door->history($eventId);

            if ($history) {
                echo '<p style="margin-bottom:4px"><strong>' . esc_html__('Main scanner changes', 'smooth-entree') . '</strong></p>';
                echo '<ul style="margin-top:0">';

                foreach ($history as $change) {
                    printf('<li>%s</li>', esc_html(self::historyLine($change)));
                }

                echo '</ul>';
            }

            echo '</div>';
        }
    }

    /**
     * Een regel uit de geschiedenis van de hoofdscanner, in gewone woorden.
     *
     * @param array{kind:string, seq:int, device:string, previous:string, confirmed:bool, taken_at:string} $change
     */
    private static function historyLine(array $change): string
    {
        $at = Clock::utcToLocal($change['taken_at']);
        $time = null !== $at ? wp_date('H:i', $at->getTimestamp()) : '';

        return match ($change['kind']) {
            /* translators: 1: time, 2: name of a door phone */
            'first' => sprintf(__('%1$s: %2$s became the main scanner by opening the event first.', 'smooth-entree'), $time, $change['device']),
            'handover' => sprintf(
                /* translators: 1: time, 2: name of the new main scanner, 3: name of the previous main scanner */
                __('%1$s: %2$s took over from %3$s, confirmed by %3$s.', 'smooth-entree'),
                $time,
                $change['device'],
                $change['previous']
            ),
            'takeover' => '' !== $change['previous']
                ? sprintf(
                    /* translators: 1: time, 2: name of the new main scanner, 3: name of the previous main scanner */
                    __('%1$s: %2$s took over from %3$s without confirmation from %3$s.', 'smooth-entree'),
                    $time,
                    $change['device'],
                    $change['previous']
                )
                /* translators: 1: time, 2: name of a door phone */
                : sprintf(__('%1$s: %2$s became the main scanner.', 'smooth-entree'), $time, $change['device']),
            /* translators: 1: time, 2: name of a door phone */
            'late' => sprintf(__('%1$s: %2$s also took over, but another phone was earlier. It became a helper scanner.', 'smooth-entree'), $time, $change['device']),
            /* translators: 1: time, 2: name of a door phone */
            'admin' => sprintf(__('%1$s: %2$s was made the main scanner in the admin screen.', 'smooth-entree'), $time, $change['device']),
            /* translators: 1: time, 2: name of a door phone */
            'released' => sprintf(__('%1$s: %2$s was revoked. The next phone that opens the event becomes the main scanner.', 'smooth-entree'), $time, $change['device']),
            default => '',
        };
    }

    /**
     * Het token wordt na aanmaken eenmalig getoond, met een QR erbij zodat je
     * hem met de telefoon kunt scannen in plaats van overtikken.
     */
    private function renderFreshToken(): void
    {
        $token = get_transient('smoothentree_fresh_device_token');

        if (! is_string($token) || '' === $token) {
            return;
        }

        delete_transient('smoothentree_fresh_device_token');

        $url = $this->devices->enrollmentUrl($token);
        $qr = QrCode::dataUri($url, 6);

        echo '<div class="notice notice-success smoothentree-panel">';
        echo '<h2 style="margin-top:0">' . esc_html__('Device created', 'smooth-entree') . '</h2>';
        echo '<p>' . esc_html__('Scan this code with the phone that will scan at the door. You will not see it again after this.', 'smooth-entree') . '</p>';

        if (null !== $qr) {
            printf('<p><img src="%s" width="220" height="220" alt=""></p>', esc_attr($qr));
        }

        printf('<p><input type="text" class="widefat" readonly value="%s" data-smoothentree-select></p>', esc_attr($url));
        echo '</div>';
    }

    private function renderList(): void
    {
        $devices = $this->devices->all(true);

        if (! $devices) {
            return;
        }

        echo '<h2>' . esc_html__('Registered devices', 'smooth-entree') . '</h2>';
        echo '<table class="widefat striped"><thead><tr>';
        echo '<th>' . esc_html__('Name', 'smooth-entree') . '</th>';
        echo '<th>' . esc_html__('Last seen', 'smooth-entree') . '</th>';
        echo '<th>' . esc_html__('Status', 'smooth-entree') . '</th>';
        echo '<th></th></tr></thead><tbody>';

        foreach ($devices as $device) {
            $seen = Clock::utcToLocal((string) $device['last_seen_at']);
            $revoked = null !== $device['revoked_at'];

            echo '<tr>';
            printf('<td><strong>%s</strong></td>', esc_html((string) $device['name']));
            printf(
                '<td>%s</td>',
                esc_html(null !== $seen ? wp_date('j M H:i', $seen->getTimestamp()) : __('not yet', 'smooth-entree'))
            );
            printf(
                '<td><span class="smoothentree-tag is-%s">%s</span></td>',
                $revoked ? 'bad' : 'good',
                esc_html($revoked ? __('revoked', 'smooth-entree') : __('active', 'smooth-entree'))
            );

            echo '<td>';
            if (! $revoked) {
                echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
                Menu::printFormFields('device_revoke');
                printf('<input type="hidden" name="device_id" value="%d">', (int) $device['id']);
                printf(
                    '<button class="button-link smoothentree-danger" data-smoothentree-confirm="%s">%s</button>',
                    esc_attr__('This device will no longer be able to scan. Continue?', 'smooth-entree'),
                    esc_html__('revoke', 'smooth-entree')
                );
                echo '</form>';
            }
            echo '</td></tr>';
        }

        echo '</tbody></table>';
    }

    public function handle(string $task): string
    {
        if ('device_create' === $task) {
            $name = isset($_POST['name']) ? sanitize_text_field((string) wp_unslash($_POST['name'])) : '';

            if ('' === $name) {
                return Menu::notice('smoothentree-devices', __('Give the device a name.', 'smooth-entree'), 'error');
            }

            if ($this->devices->atLimit()) {
                return Menu::notice(
                    'smoothentree-devices',
                    sprintf(
                        /* translators: %d: number of devices */
                        __('Only %d can be registered at the same time. Revoke one first.', 'smooth-entree'),
                        Devices::limit()
                    ),
                    'error'
                );
            }

            $created = $this->devices->create($name);
            set_transient('smoothentree_fresh_device_token', $created['token'], 5 * MINUTE_IN_SECONDS);

            return Menu::url('smoothentree-devices');
        }

        if ('device_make_main' === $task) {
            $eventId = isset($_POST['event_id']) ? (int) $_POST['event_id'] : 0;
            $deviceId = isset($_POST['device_id']) ? (int) $_POST['device_id'] : 0;

            if ($eventId > 0 && null !== $this->devices->find($deviceId) && (new Door())->assign($eventId, $deviceId)) {
                return Menu::notice('smoothentree-devices', __('Main scanner changed.', 'smooth-entree'));
            }

            return Menu::notice('smoothentree-devices', __('The main scanner could not be changed. Try again.', 'smooth-entree'), 'error');
        }

        if ('device_revoke' === $task) {
            $this->devices->revoke(isset($_POST['device_id']) ? (int) $_POST['device_id'] : 0);

            return Menu::notice('smoothentree-devices', __('Device revoked.', 'smooth-entree'));
        }

        return Menu::url('smoothentree-devices');
    }
}
