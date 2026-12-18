<?php
/**
 * PMR: Настройки отправителя почты.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_filter( 'wp_mail_from', function( $email ) {
    return 'info@podberimuzyku.ru';
} );

add_filter( 'wp_mail_from_name', function( $name ) {
    return 'PODBERIMUZYKU.RU';
} );