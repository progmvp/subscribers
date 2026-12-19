
<?php
/**
 * PMR: Виджет статистики заявок на прайс-лист.
 */

if (!defined('ABSPATH')) {
    exit;
}


// =====================================================
// РЕГИСТРАЦИЯ ВИДЖЕТА
// =====================================================

add_action('wp_dashboard_setup', function() {

    wp_add_dashboard_widget(
        'pm_pricelist_stats',
        'Статистика заявок на прайс-лист',
        'pm_pricelist_stats'
    );

});


// =====================================================
// ВЫВОД СТАТИСТИКИ
// =====================================================

function pm_pricelist_stats() {

    if (!current_user_can('manage_options')) {
        return;
    }

    if (!function_exists('pmr_pricelist_admin_collect_data')) {

        echo '<p>Функция чтения журнала недоступна.</p>';
        return;
    }

    $data = pmr_pricelist_admin_collect_data();
    $entries = $data['entries'];

    if (!$data['jsonl_readable'] && !$data['legacy_readable']) {

        echo '<p>Файлы журналов недоступны для чтения.</p>';
        return;
    }

    $total = count($entries);
    $accepted = 0;
    $failed = 0;
    $blocked = 0;
    $unknown = 0;

    foreach ($entries as $entry) {

        if ($entry['status'] === 'Почта приняла письмо') {

            $accepted++;

        } elseif ($entry['status'] === 'Заблокирована') {

            $blocked++;

        } elseif ($entry['status'] === 'Ошибка обработки') {

            $failed++;

        } else {

            $unknown++;
        }
    }

    echo '<p><strong>Всего заявок:</strong> ';
    echo esc_html($total);
    echo '</p>';

    echo '<table class="widefat striped">';
    echo '<tbody>';

    echo '<tr>';
    echo '<td>Почта приняла письмо</td>';
    echo '<td><strong>' . esc_html($accepted) . '</strong></td>';
    echo '</tr>';

    echo '<tr>';
    echo '<td>Ошибки обработки</td>';
    echo '<td><strong>' . esc_html($failed) . '</strong></td>';
    echo '</tr>';

    echo '<tr>';
    echo '<td>Заблокированные заявки</td>';
    echo '<td><strong>' . esc_html($blocked) . '</strong></td>';
    echo '</tr>';

    echo '<tr>';
    echo '<td>Без итогового статуса</td>';
    echo '<td><strong>' . esc_html($unknown) . '</strong></td>';
    echo '</tr>';

    echo '</tbody>';
    echo '</table>';

    if (empty($entries)) {

        echo '<p>Заявок пока нет.</p>';
        return;
    }

    echo '<h4>Последние заявки</h4>';

    echo '<table class="widefat striped">';
    echo '<thead><tr>';
    echo '<th>Дата</th>';
    echo '<th>Email</th>';
    echo '<th>Результат</th>';
    echo '</tr></thead>';

    echo '<tbody>';

    foreach (array_slice($entries, 0, 8) as $entry) {

        $date = $entry['timestamp']
            ? date_i18n('d.m.Y H:i', $entry['timestamp'])
            : '—';

        echo '<tr>';

        echo '<td>' . esc_html($date) . '</td>';
        echo '<td>' . esc_html($entry['email'] ?: '—') . '</td>';
        echo '<td>' . esc_html($entry['status']) . '</td>';

        echo '</tr>';
    }

    echo '</tbody>';
    echo '</table>';

    echo '<p class="description">';
    echo 'Принятие письма почтовой системой не является подтверждением доставки.';
    echo '</p>';

    echo '<p><a href="' .
        esc_url(admin_url('admin.php?page=pm-pricelist-log')) .
        '">Открыть полный журнал заявок</a></p>';
}
