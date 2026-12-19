
<?php

if (!defined('ABSPATH')) {
    exit;
}

// =====================================================
// ЧТЕНИЕ И ОБЪЕДИНЕНИЕ ЖУРНАЛОВ ПРАЙС-ЛИСТА
// =====================================================

if (!function_exists('pmr_pricelist_admin_collect_data')) {

    function pmr_pricelist_admin_collect_data() {

        $jsonl_file = '/var/log/podberimuzyku/pricelist/pricelist-events.jsonl';
        $legacy_file = '/var/log/podberimuzyku/pricelist/pricelist-log.txt';

        $requests = array();

        // -------------------------------------------------
        // Новый журнал JSONL
        // -------------------------------------------------

        if (is_readable($jsonl_file)) {

            $lines = file(
                $jsonl_file,
                FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES
            );

            if (is_array($lines)) {

                foreach ($lines as $line) {

                    $data = json_decode($line, true);

                    if (!is_array($data)) {
                        continue;
                    }

                    $request_id = isset($data['request_id'])
                        ? trim((string) $data['request_id'])
                        : '';

                    if ($request_id === '') {
                        continue;
                    }

                    if (!isset($requests[$request_id])) {

                        $requests[$request_id] = array(
                            'request_id'       => $request_id,
                            'timestamp'        => 0,
                            'last_timestamp'   => 0,
                            'ip'               => '',
                            'name'             => '',
                            'email'            => '',
                            'events'           => array(),
                            'last_event'       => '',
                            'legacy_matched'   => false,
                            'historical_only'  => false,
                            'status'           => '',
                        );
                    }

                    $entry = &$requests[$request_id];

                    $event_time = isset($data['time'])
                        ? strtotime($data['time'])
                        : false;

                    if ($event_time !== false) {

                        if (
                            $entry['timestamp'] === 0 ||
                            $event_time < $entry['timestamp']
                        ) {
                            $entry['timestamp'] = $event_time;
                        }

                        if ($event_time >= $entry['last_timestamp']) {
                            $entry['last_timestamp'] = $event_time;
                            $entry['last_event'] = isset($data['event'])
                                ? (string) $data['event']
                                : '';
                        }
                    }

                    if (!empty($data['ip'])) {
                        $entry['ip'] = (string) $data['ip'];
                    }

                    if (!empty($data['name'])) {
                        $entry['name'] = (string) $data['name'];
                    }

                    if (!empty($data['email'])) {
                        $entry['email'] = (string) $data['email'];
                    }

                    if (!empty($data['event'])) {
                        $entry['events'][] = (string) $data['event'];
                    }

                    unset($entry);
                }
            }
        }

        // -------------------------------------------------
        // Определение итогового статуса каждой заявки
        // -------------------------------------------------

        foreach ($requests as &$entry) {

            $events = $entry['events'];

            if (in_array('mail_accepted', $events, true)) {

                $entry['status'] = 'Почта приняла письмо';

            } else {

                $has_error = false;
                $has_block = false;

                foreach ($events as $event) {

                    $event_lower = strtolower($event);

                    if (
                        strpos($event_lower, 'block') !== false ||
                        strpos($event_lower, 'reject') !== false
                    ) {
                        $has_block = true;
                    }

                    if (
                        strpos($event_lower, 'failed') !== false ||
                        strpos($event_lower, 'error') !== false
                    ) {
                        $has_error = true;
                    }
                }

                if ($has_block) {

                    $entry['status'] = 'Заблокирована';

                } elseif ($has_error) {

                    $entry['status'] = 'Ошибка обработки';

                } elseif (in_array('pdf_ready', $events, true)) {

                    $entry['status'] = 'PDF найден, итог отправки неизвестен';

                } else {

                    $entry['status'] = 'Нет итогового события';
                }
            }
        }

        unset($entry);

        // -------------------------------------------------
        // Старый журнал
        // -------------------------------------------------

        $legacy_records = array();

        if (is_readable($legacy_file)) {

            $lines = file(
                $legacy_file,
                FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES
            );

            if (is_array($lines)) {

                foreach ($lines as $line) {

                    $parts = array_map('trim', explode('|', $line));

                    if (count($parts) < 4) {
                        continue;
                    }

                    $timestamp = strtotime($parts[0]);

                    if ($timestamp === false) {
                        continue;
                    }

                    $legacy_records[] = array(
                        'timestamp' => $timestamp,
                        'ip'        => $parts[1],
                        'name'      => $parts[2],
                        'email'     => $parts[3],
                        'matched'   => false,
                    );
                }
            }
        }

        // -------------------------------------------------
        // Объединение старых и новых записей
        // -------------------------------------------------

        foreach ($legacy_records as &$legacy) {

            foreach ($requests as &$request) {

                if ($request['legacy_matched']) {
                    continue;
                }

                if ($request['ip'] !== $legacy['ip']) {
                    continue;
                }

                if ($request['timestamp'] === 0) {
                    continue;
                }

                // Совпадение по IP и времени с допуском 5 секунд.
                if (abs($request['timestamp'] - $legacy['timestamp']) > 5) {
                    continue;
                }

                $request['name'] = $legacy['name'];
                $request['email'] = $legacy['email'];
                $request['legacy_matched'] = true;

                $legacy['matched'] = true;

                break;
            }

            unset($request);
        }

        unset($legacy);

        // -------------------------------------------------
        // Добавление исторических записей без JSONL
        // -------------------------------------------------

        foreach ($legacy_records as $legacy) {

            if ($legacy['matched']) {
                continue;
            }

            $requests['legacy_' . md5(
                $legacy['timestamp'] . $legacy['ip'] . $legacy['email']
            )] = array(
                'request_id'      => '',
                'timestamp'       => $legacy['timestamp'],
                'last_timestamp'  => $legacy['timestamp'],
                'ip'              => $legacy['ip'],
                'name'            => $legacy['name'],
                'email'           => $legacy['email'],
                'events'          => array(),
                'last_event'      => '',
                'legacy_matched'  => false,
                'historical_only' => true,
                'status'          => 'Старая запись без статуса отправки',
            );
        }

        $entries = array_values($requests);

        usort($entries, function($a, $b) {
            return $b['timestamp'] <=> $a['timestamp'];
        });

        return array(
            'entries' => $entries,
            'jsonl_readable' => is_readable($jsonl_file),
            'legacy_readable' => is_readable($legacy_file),
        );
    }
}


// =====================================================
// НАЗВАНИЯ СОБЫТИЙ
// =====================================================

if (!function_exists('pmr_pricelist_admin_event_label')) {

    function pmr_pricelist_admin_event_label($event) {

        $labels = array(
            'request_started'   => 'Запрос начат',
            'validation_passed' => 'Проверка пройдена',
            'pdf_ready'         => 'PDF найден',
            'mail_accepted'     => 'Почта приняла письмо',
            'mail_failed'       => 'Ошибка отправки',
        );

        if (isset($labels[$event])) {
            return $labels[$event];
        }

        $event_lower = strtolower($event);

        if (strpos($event_lower, 'block') !== false) {
            return 'Блокировка';
        }

        if (
            strpos($event_lower, 'failed') !== false ||
            strpos($event_lower, 'error') !== false
        ) {
            return 'Ошибка';
        }

        return $event !== '' ? $event : 'Неизвестное событие';
    }
}


// =====================================================
// МЕНЮ В АДМИНКЕ
// =====================================================

add_action('admin_menu', 'pm_pricelist_menu');

function pm_pricelist_menu() {

    add_menu_page(
        'Заявки прайс-листа',
        'Заявки прайса',
        'manage_options',
        'pm-pricelist-log',
        'pm_pricelist_page',
        'dashicons-email',
        26
    );
}


// =====================================================
// СТРАНИЦА ЖУРНАЛА
// =====================================================

function pm_pricelist_page() {

    if (!current_user_can('manage_options')) {
        return;
    }

    $data = pmr_pricelist_admin_collect_data();
    $entries = $data['entries'];

    echo '<div class="wrap">';
    echo '<h1>Заявки на прайс-лист</h1>';

    echo '<p>Основной источник: подробный журнал обработки заявок. ';
    echo 'Старые записи сохраняются отдельно и объединяются с новыми, ';
    echo 'если удаётся определить соответствующую заявку.</p>';

    if (!$data['jsonl_readable']) {
        echo '<div class="notice notice-warning"><p>';
        echo 'Новый журнал pricelist-events.jsonl недоступен для чтения.';
        echo '</p></div>';
    }

    if (!$data['legacy_readable']) {
        echo '<div class="notice notice-warning"><p>';
        echo 'Старый журнал pricelist-log.txt недоступен для чтения.';
        echo '</p></div>';
    }

    if (empty($entries)) {
        echo '<p>Заявок пока нет.</p>';
        echo '</div>';
        return;
    }

    echo '<p><strong>Всего записей:</strong> ';
    echo esc_html(count($entries));
    echo '</p>';

    echo '<table class="widefat striped">';
    echo '<thead><tr>';
    echo '<th>Дата</th>';
    echo '<th>IP</th>';
    echo '<th>Имя</th>';
    echo '<th>Email</th>';
    echo '<th>Результат</th>';
    echo '<th>Последнее событие</th>';
    echo '<th>ID заявки</th>';
    echo '</tr></thead>';

    echo '<tbody>';

    foreach (array_slice($entries, 0, 500) as $entry) {

        $date = $entry['timestamp']
            ? date_i18n('d.m.Y H:i:s', $entry['timestamp'])
            : '—';

        $last_event = pmr_pricelist_admin_event_label(
            $entry['last_event']
        );

        echo '<tr>';

        echo '<td>' . esc_html($date) . '</td>';
        echo '<td>' . esc_html($entry['ip'] ?: '—') . '</td>';
        echo '<td>' . esc_html($entry['name'] ?: '—') . '</td>';
        echo '<td>' . esc_html($entry['email'] ?: '—') . '</td>';
        echo '<td>' . esc_html($entry['status']) . '</td>';
        echo '<td>' . esc_html($last_event) . '</td>';

        echo '<td>';

        if (!empty($entry['request_id'])) {
            echo '<code>' . esc_html($entry['request_id']) . '</code>';
        } else {
            echo '—';
        }

        echo '</td>';

        echo '</tr>';
    }

    echo '</tbody>';
    echo '</table>';

    echo '<p class="description">';
    echo '«Почта приняла письмо» означает успешную передачу письма почтовой системе, ';
    echo 'но не подтверждает его фактическую доставку получателю.';
    echo '</p>';

    echo '</div>';
}
