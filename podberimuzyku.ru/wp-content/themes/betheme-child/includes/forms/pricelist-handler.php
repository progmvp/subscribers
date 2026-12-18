<?php

if (!defined('ABSPATH')) {
    exit;
}

// =====================================================
// РЕГИСТРАЦИЯ AJAX
// =====================================================

add_action('wp_ajax_pmr_pricelist_request', 'pmr_handle_pricelist_request');
add_action('wp_ajax_nopriv_pmr_pricelist_request', 'pmr_handle_pricelist_request');


// =====================================================
// БЛОКИРОВКА И ЛОГИРОВАНИЕ
// =====================================================

function pmr_pricelist_block($reason) {

    $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

    $log_file = '/var/log/podberimuzyku/pricelist/pricelist-block-log.txt';

    $line = date('Y-m-d H:i:s')
        . ' | ' . $ip
        . ' | BLOCK'
        . ' | ' . $reason
        . PHP_EOL;

    if (is_dir(dirname($log_file)) && is_writable(dirname($log_file))) {
        file_put_contents($log_file, $line, FILE_APPEND | LOCK_EX);
    }

    $messages = [

        'empty-fields' =>
            'Заполните все обязательные поля.',

        'short-name' =>
            'Укажите ваше имя.',

        'long-name' =>
            'Имя слишком длинное.',

        'repeat-name' =>
            'Похоже, имя указано некорректно.',

        'bad-name-symbols' =>
            'Имя должно содержать только буквы, пробел и дефис.',

        'invalid-email' =>
            'Укажите корректный адрес электронной почты.',

        'temporary-email' =>
            'Используйте постоянный адрес электронной почты.',

        'fast-submit' =>
            'Пожалуйста, заполните форму внимательнее и повторите отправку.',

        'nonce' =>
            'Ошибка безопасности. Обновите страницу и попробуйте снова.',

        'no-js' =>
            'Для отправки формы необходимо включить JavaScript.',

        'repeat-request' =>
            'Вы уже отправляли запрос недавно. Попробуйте позже.',

        'suspicious-request' =>
            'Не удалось подтвердить корректность заявки. Проверьте введённые данные.'

    ];

    $message = $messages[$reason]
        ?? 'Ошибка отправки формы. Обновите страницу и попробуйте ещё раз.';

    wp_send_json_error([
        'message' => $message
    ]);
}


// =====================================================
// ОБРАБОТЧИК ФОРМЫ
// =====================================================

function pmr_handle_pricelist_request() {

    // NONCE

    if (
        !isset($_POST['pricelist_nonce']) ||
        !wp_verify_nonce(
            sanitize_text_field(wp_unslash($_POST['pricelist_nonce'])),
            'pricelist_request'
        )
    ) {
        pmr_pricelist_block('nonce');
    }


    // HONEYPOT

    if (!empty($_POST['website'])) {
        pmr_pricelist_block('honeypot');
    }


    // JAVASCRIPT

    if (
        empty($_POST['js_check']) ||
        $_POST['js_check'] !== 'ok'
    ) {
        pmr_pricelist_block('no-js');
    }


    // ВРЕМЯ ЗАПОЛНЕНИЯ

    $form_time = absint($_POST['form_time'] ?? 0);

    if (!$form_time) {
        pmr_pricelist_block('no-form-time');
    }

    $fill_time = time() - $form_time;

    if ($fill_time < 5) {
        pmr_pricelist_block('fast-submit');
    }

    if ($fill_time > 86400) {
        pmr_pricelist_block('old-form');
    }


    // USER AGENT

    $user_agent = $_SERVER['HTTP_USER_AGENT'] ?? '';

    if (!$user_agent) {
        pmr_pricelist_block('no-user-agent');
    }

    $bad_agents = [
        'bot',
        'crawler',
        'spider',
        'curl',
        'wget',
        'python',
        'httpclient'
    ];

    foreach ($bad_agents as $agent) {
        if (stripos($user_agent, $agent) !== false) {
            pmr_pricelist_block('bad-agent-' . $agent);
        }
    }


    // ОБЯЗАТЕЛЬНЫЕ ПОЛЯ

    if (
        !isset($_POST['name']) ||
        !isset($_POST['email'])
    ) {
        pmr_pricelist_block('empty-fields');
    }


    // ПОЛУЧЕНИЕ ДАННЫХ

    $name = sanitize_text_field(wp_unslash($_POST['name']));
    $email = sanitize_email(wp_unslash($_POST['email']));


    // ПРОВЕРКА ИМЕНИ

    if (mb_strlen($name) < 2) {
        pmr_pricelist_block('short-name');
    }

    if (mb_strlen($name) > 40) {
        pmr_pricelist_block('long-name');
    }

    if (preg_match('/^(.)\1+$/u', $name)) {
        pmr_pricelist_block('repeat-name');
    }

    if (!preg_match('/^[a-zA-Zа-яА-ЯёЁ\s\-]+$/u', $name)) {
        pmr_pricelist_block('bad-name-symbols');
    }


    // ПОДОЗРИТЕЛЬНЫЕ НАБОРЫ БУКВ

    $bad_names = [
        'qwerty',
        'asdf',
        'test',
        'admin',
        'user',
        'guest',
        'unknown'
    ];

    $name_lower = mb_strtolower($name);

    foreach ($bad_names as $bad) {
        if (mb_strpos($name_lower, $bad) !== false) {
            pmr_pricelist_block('bad-name-' . $bad);
        }
    }


    // ПРОВЕРКА РЕГИСТРА — ТЕПЕРЬ ЭТО СИГНАЛ РИСКА, А НЕ БЛОКИРОВКА

    $risk_score = 0;

    $upper_count = preg_match_all('/[A-ZА-ЯЁ]/u', $name);
    $lower_count = preg_match_all('/[a-zа-яё]/u', $name);

    if (
        $upper_count > 3 &&
        $lower_count > 3 &&
        mb_strlen($name) > 12
    ) {
        $risk_score += 1;
    }


    // EMAIL

    if (!is_email($email)) {
        pmr_pricelist_block('invalid-email');
    }

    $email_domain = strtolower(substr(strrchr($email, '@'), 1));

    $temp_domains = [
        'mailinator.com',
        'guerrillamail.com',
        'guerrillamail.de',
        '10minutemail.com',
        '10minutemail.net',
        'tempmail.com',
        'temp-mail.org',
        'throwawaymail.com',
        'yopmail.com',
        'fakeinbox.com'
    ];

    if (in_array($email_domain, $temp_domains, true)) {
        pmr_pricelist_block('temporary-email');
    }


    // ПОДОЗРИТЕЛЬНАЯ ЧАСТЬ EMAIL

    $email_local = strtolower(strstr($email, '@', true));

    if (preg_match('/^[a-z0-9]{15,}$/', $email_local)) {
        $risk_score += 2;
    }


    // ПОВТОРНЫЕ ЗАПРОСЫ

    $user_ip = $_SERVER['REMOTE_ADDR'] ?? '';

    $transient_key = 'pm_pricelist_' . md5(
        $user_ip . '_' . strtolower($email)
    );

    if (get_transient($transient_key)) {
        pmr_pricelist_block('repeat-request');
    }


    // СОВПАДЕНИЕ НЕСКОЛЬКИХ ПРИЗНАКОВ РИСКА

    if ($risk_score >= 3) {
        pmr_pricelist_block('suspicious-request');
    }


    // ФАЙЛ ПРАЙС-ЛИСТА

    $file = ABSPATH . 'wp-content/uploads/pricelist/price-list-2026.pdf';

    if (!file_exists($file)) {
        wp_send_json_error([
            'message' => 'Файл прайс-листа временно недоступен'
        ]);
    }


    // HTML ПИСЬМО

    $safe_name = esc_html($name);

    $subject = 'Прайс-лист PODBERIMUZYKU.RU';

    $message = '
    <html>
    <body style="font-family:Arial,sans-serif;line-height:1.6;color:#333">

    <p>Здравствуйте, <strong>' . $safe_name . '</strong>!</p>

    <p>
    Вы запросили <strong>прайс-лист на создание и компоновку музыкальных треков
    для спортивных программ</strong>.
    </p>

    <p>Файл прайс-листа находится во вложении письма.</p>

    <hr>

    <p>
    Проект <strong>PODBERIMUZYKU.RU</strong> работает с 2012 года.<br>
    Создано более <strong>1600 музыкальных треков</strong>.
    </p>

    <p>Примеры работ:</p>

    <p>
    https://podberimuzyku.ru/category/figurnoe-katanie<br>
    https://podberimuzyku.ru/category/xudozhestvennaya-gimnastika<br>
    https://podberimuzyku.ru/category/rollersport
    </p>

    <p>
    Условия подготовки материалов:<br>
    https://podberimuzyku.ru/usloviya-dlya-komponovki-audio-treka
    </p>

    <hr>

    <p>
    С уважением<br>
    Команда <strong>PODBERIMUZYKU.RU</strong>
    </p>

    </body>
    </html>
    ';


    // ЗАГОЛОВКИ

    $headers = [
        'Content-Type: text/html; charset=UTF-8',
        'From: PODBERIMUZYKU.RU <info@podberimuzyku.ru>',
        'Reply-To: info@podberimuzyku.ru'
    ];

    add_action('phpmailer_init', function ($phpmailer) {
        $phpmailer->Sender = 'info@podberimuzyku.ru';
    });


    // ОТПРАВКА

    $mail = wp_mail(
        $email,
        $subject,
        $message,
        $headers,
        [$file]
    );


    if (!$mail) {
        wp_send_json_error([
            'message' => 'Ошибка отправки письма'
        ]);
    }


    // ФИКСИРУЕМ ПОВТОРНЫЙ ЗАПРОС ПОСЛЕ УСПЕШНОЙ ОТПРАВКИ

    set_transient(
        $transient_key,
        true,
        600
    );


    // ЛОГ УСПЕШНЫХ ЗАЯВОК

    $log_file = '/var/log/podberimuzyku/pricelist/pricelist-log.txt';

    $log_line = date('Y-m-d H:i:s')
        . ' | ' . $user_ip
        . ' | ' . $name
        . ' | ' . $email
        . PHP_EOL;

    if (is_dir(dirname($log_file)) && is_writable(dirname($log_file))) {
        file_put_contents($log_file, $log_line, FILE_APPEND | LOCK_EX);
    }


    // ОТВЕТ

    wp_send_json_success([
        'message' => 'Прайс-лист отправлен на ваш e-mail'
    ]);
}