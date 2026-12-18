<?php

if (!defined('ABSPATH')) {
    exit;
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

    $log_file = '/var/log/podberimuzyku/pricelist/pricelist-log.txt';

    echo '<div class="wrap">';
    echo '<h1>Заявки на прайс-лист</h1>';

    if (!file_exists($log_file)) {
        echo '<p>Лог пока пуст.</p>';
        echo '</div>';
        return;
    }

    $lines = file(
        $log_file,
        FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES
    );

    if (!$lines) {
        echo '<p>Лог пока пуст.</p>';
        echo '</div>';
        return;
    }

    $lines = array_reverse($lines);

    echo '<table class="widefat striped">';
    echo '<thead><tr>';
    echo '<th>Дата</th>';
    echo '<th>IP</th>';
    echo '<th>Имя</th>';
    echo '<th>Email</th>';
    echo '</tr></thead>';

    echo '<tbody>';

    foreach ($lines as $line) {

        $parts = array_map('trim', explode('|', $line));

        if (count($parts) < 4) {
            continue;
        }

        echo '<tr>';

        echo '<td>' . esc_html($parts[0]) . '</td>';
        echo '<td>' . esc_html($parts[1]) . '</td>';
        echo '<td>' . esc_html($parts[2]) . '</td>';
        echo '<td>' . esc_html($parts[3]) . '</td>';

        echo '</tr>';
    }

    echo '</tbody>';
    echo '</table>';

    echo '</div>';
}