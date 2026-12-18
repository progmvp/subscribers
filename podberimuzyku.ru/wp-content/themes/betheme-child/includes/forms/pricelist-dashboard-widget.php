<?php
/**
 * PMR: Виджет статистики заявок на прайс-лист.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_action( 'wp_dashboard_setup', function() {

    wp_add_dashboard_widget(
        'pm_pricelist_stats',
        'Статистика заявок на прайс-лист',
        'pm_pricelist_stats'
    );

} );

function pm_pricelist_stats() {

    $file = '/var/log/podberimuzyku/pricelist/pricelist-log.txt';

    if ( ! is_readable( $file ) ) {
        echo '<p>Файл журнала недоступен.</p>';
        return;
    }

    $lines = file( $file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );

    if ( $lines === false ) {
        echo '<p>Не удалось прочитать журнал.</p>';
        return;
    }

    $applications = array();

    foreach ( $lines as $line ) {

        $parts = array_map( 'trim', explode( '|', $line ) );

        if ( count( $parts ) < 4 ) {
            continue;
        }

        $timestamp = strtotime( $parts[0] );

        if ( $timestamp === false ) {
            continue;
        }

        $applications[] = array(
            'timestamp' => $timestamp,
            'date'      => date( 'd.m.Y H:i', $timestamp ),
            'name'      => $parts[2],
            'email'     => $parts[3],
        );
    }

    echo '<p><strong>Всего заявок:</strong> ' .
        esc_html( count( $applications ) ) .
        '</p>';

    if ( empty( $applications ) ) {
        echo '<p>Заявок пока нет.</p>';
        return;
    }

    usort( $applications, function( $a, $b ) {
        return $b['timestamp'] <=> $a['timestamp'];
    } );

    echo '<table class="widefat striped">';
    echo '<thead><tr>';
    echo '<th>Дата</th>';
    echo '<th>Имя</th>';
    echo '<th>Email</th>';
    echo '</tr></thead>';
    echo '<tbody>';

    foreach ( array_slice( $applications, 0, 10 ) as $application ) {

        echo '<tr>';
        echo '<td>' . esc_html( $application['date'] ) . '</td>';
        echo '<td>' . esc_html( $application['name'] ) . '</td>';
        echo '<td>' . esc_html( $application['email'] ) . '</td>';
        echo '</tr>';
    }

    echo '</tbody>';
    echo '</table>';
}