
<?php
if (!defined('ABSPATH')) {
    exit;
}

add_action('wp_ajax_pmr_pricelist_request', 'pmr_handle_pricelist_request');
add_action('wp_ajax_nopriv_pmr_pricelist_request', 'pmr_handle_pricelist_request');

/**
 * Общий каталог прайс-листа.
 */
function pmr_pricelist_directory() {
    return WP_CONTENT_DIR . '/uploads/pricelist';
}

/**
 * Поиск единственного PDF.
 *
 * Возвращает абсолютный путь либо WP_Error.
 * Эту функцию смогут использовать VK и Telegram.
 */
function pmr_pricelist_get_pdf_path() {
    $directory = pmr_pricelist_directory();

    if (!is_dir($directory) || !is_readable($directory)) {
        return new WP_Error(
            'pricelist_directory_unavailable',
            'Каталог прайс-листа недоступен.'
        );
    }

    $files = glob($directory . '/*');
    $pdf_files = [];

    if ($files === false) {
        return new WP_Error('pricelist_scan_failed', 'Не удалось прочитать каталог.');
    }

    foreach ($files as $file) {
        if (is_link($file) || !is_file($file) || !is_readable($file)) {
            continue;
        }

        if (strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'pdf') {
            continue;
        }

        $real_file = realpath($file);
        $real_directory = realpath($directory);

        if (
            !$real_file ||
            !$real_directory ||
            dirname($real_file) !== $real_directory ||
            filesize($real_file) <= 0
        ) {
            continue;
        }

        $handle = fopen($real_file, 'rb');
        $signature = $handle ? fread($handle, 5) : '';
        if ($handle) {
            fclose($handle);
        }

        if ($signature !== '%PDF-') {
            continue;
        }

        $pdf_files[] = $real_file;
    }

    if (count($pdf_files) === 0) {
        return new WP_Error('pricelist_pdf_missing', 'В каталоге не найден корректный PDF-файл.');
    }

    if (count($pdf_files) > 1) {
        return new WP_Error('pricelist_pdf_multiple', 'В каталоге найдено несколько PDF-файлов.');
    }

    return $pdf_files[0];
}

/**
 * Путь к журналам.
 */
function pmr_pricelist_log_directory() {
    return '/var/log/podberimuzyku/pricelist';
}

/**
 * Маскирование персональных данных для нового журнала.
 */
function pmr_pricelist_mask_name($name) {
    $name = trim((string) $name);

    if ($name === '') {
        return '';
    }

    if (function_exists('mb_substr')) {
        return mb_substr($name, 0, 1) . str_repeat('*', max(2, mb_strlen($name) - 1));
    }

    return substr($name, 0, 1) . '***';
}

function pmr_pricelist_mask_email($email) {
    $parts = explode('@', (string) $email, 2);

    if (count($parts) !== 2) {
        return '';
    }

    $local = $parts[0];
    $visible = function_exists('mb_substr') ? mb_substr($local, 0, 1) : substr($local, 0, 1);

    return $visible . '***@' . $parts[1];
}

/**
 * Подробное журналирование в JSON Lines.
 */
function pmr_pricelist_log_event($event, $details = []) {
    $directory = pmr_pricelist_log_directory();

    if (!is_dir($directory) || !is_writable($directory)) {
        return false;
    }

    $context = $GLOBALS['pmr_pricelist_context'] ?? [];

    $record = array_merge([
        'time'       => current_time('mysql'),
        'request_id' => $context['request_id'] ?? '',
        'event'      => (string) $event,
        'stage'      => $context['stage'] ?? '',
        'ip'         => $_SERVER['REMOTE_ADDR'] ?? '',
        'name'       => pmr_pricelist_mask_name($context['name'] ?? ''),
        'email'      => pmr_pricelist_mask_email($context['email'] ?? ''),
        'user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 500),
    ], $details);

    $json = wp_json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if (!$json) {
        return false;
    }

    return file_put_contents(
        $directory . '/pricelist-events.jsonl',
        $json . PHP_EOL,
        FILE_APPEND | LOCK_EX
    ) !== false;
}

/**
 * Запись старого формата блокировок для совместимости.
 */
function pmr_pricelist_legacy_block_log($reason) {
    $file = pmr_pricelist_log_directory() . '/pricelist-block-log.txt';
    $directory = dirname($file);

    if (!is_dir($directory) || !is_writable($directory)) {
        return;
    }

    $line = current_time('mysql')
        . ' | ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown')
        . ' | BLOCK'
        . ' | ' . $reason
        . PHP_EOL;

    file_put_contents($file, $line, FILE_APPEND | LOCK_EX);
}

/**
 * Единая блокировка с записью в оба журнала.
 */
function pmr_pricelist_block($reason) {
    $GLOBALS['pmr_pricelist_context']['stage'] = 'validation';

    pmr_pricelist_legacy_block_log($reason);
    pmr_pricelist_log_event('blocked', [
        'reason' => (string) $reason,
        'result' => 'rejected',
    ]);

    $messages = [
        'empty-fields'       => 'Заполните все обязательные поля.',
        'short-name'         => 'Укажите ваше имя.',
        'long-name'          => 'Имя слишком длинное.',
        'repeat-name'        => 'Похоже, имя указано некорректно.',
        'bad-name-symbols'   => 'Имя должно содержать только буквы, пробел и дефис.',
        'invalid-email'      => 'Укажите корректный адрес электронной почты.',
        'temporary-email'    => 'Используйте постоянный адрес электронной почты.',
        'fast-submit'        => 'Пожалуйста, заполните форму внимательнее и повторите отправку.',
        'nonce'              => 'Ошибка безопасности. Обновите страницу и попробуйте снова.',
        'no-js'              => 'Для отправки формы необходимо включить JavaScript.',
        'repeat-request'     => 'Вы уже отправляли запрос недавно. Попробуйте позже.',
        'suspicious-request' => 'Не удалось подтвердить корректность заявки. Проверьте введённые данные.',
    ];

    $message = $messages[$reason] ?? 'Ошибка отправки формы. Обновите страницу и попробуйте ещё раз.';

    wp_send_json_error(['message' => $message]);
}

/**
 * Сбор ошибок WordPress Mail.
 */
function pmr_pricelist_capture_mail_error($error) {
    if (!is_wp_error($error)) {
        return;
    }

    $GLOBALS['pmr_pricelist_mail_error'] = [
        'message' => $error->get_error_message(),
        'code'    => $error->get_error_code(),
    ];

    pmr_pricelist_log_event('mail_error', [
        'result' => 'error',
        'error'  => $error->get_error_message(),
        'code'   => $error->get_error_code(),
    ]);
}
add_action('wp_mail_failed', 'pmr_pricelist_capture_mail_error');

/**
 * Обработчик формы.
 */
function pmr_handle_pricelist_request() {
    $GLOBALS['pmr_pricelist_context'] = [
        'request_id' => wp_generate_uuid4(),
        'stage'      => 'started',
        'name'       => '',
        'email'      => '',
    ];

    pmr_pricelist_log_event('request_started');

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
        sanitize_text_field(wp_unslash($_POST['js_check'])) !== 'ok'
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

    foreach (['bot', 'crawler', 'spider', 'curl', 'wget', 'python', 'httpclient'] as $agent) {
        if (stripos($user_agent, $agent) !== false) {
            pmr_pricelist_block('bad-agent-' . $agent);
        }
    }

    // ОБЯЗАТЕЛЬНЫЕ ПОЛЯ
    if (!isset($_POST['name'], $_POST['email'])) {
        pmr_pricelist_block('empty-fields');
    }

    $name = sanitize_text_field(wp_unslash($_POST['name']));
    $email = sanitize_email(wp_unslash($_POST['email']));

    $GLOBALS['pmr_pricelist_context']['name'] = $name;
    $GLOBALS['pmr_pricelist_context']['email'] = $email;

    // ИМЯ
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

    $bad_names = ['qwerty', 'asdf', 'test', 'admin', 'user', 'guest', 'unknown'];
    $name_lower = mb_strtolower($name);

    foreach ($bad_names as $bad) {
        if (mb_strpos($name_lower, $bad) !== false) {
            pmr_pricelist_block('bad-name-' . $bad);
        }
    }

    // ОЦЕНКА РИСКА
    $risk_score = 0;
    $upper_count = preg_match_all('/[A-ZА-ЯЁ]/u', $name);
    $lower_count = preg_match_all('/[a-zа-яё]/u', $name);

    if ($upper_count > 3 && $lower_count > 3 && mb_strlen($name) > 12) {
        $risk_score++;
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
        'fakeinbox.com',
    ];

    if (in_array($email_domain, $temp_domains, true)) {
        pmr_pricelist_block('temporary-email');
    }

    $email_local = strtolower(strstr($email, '@', true));

    if (preg_match('/^[a-z0-9]{15,}$/', $email_local)) {
        $risk_score += 2;
    }

    // ПОВТОРНЫЕ ЗАПРОСЫ
    $user_ip = $_SERVER['REMOTE_ADDR'] ?? '';
    $transient_key = 'pm_pricelist_' . md5($user_ip . '_' . strtolower($email));

    if (get_transient($transient_key)) {
        pmr_pricelist_block('repeat-request');
    }

    if ($risk_score >= 3) {
        pmr_pricelist_block('suspicious-request');
    }

    pmr_pricelist_log_event('validation_passed', [
        'risk_score' => $risk_score,
        'fill_time'  => $fill_time,
    ]);

    // PDF
    $GLOBALS['pmr_pricelist_context']['stage'] = 'pdf_check';
    $file = pmr_pricelist_get_pdf_path();

    if (is_wp_error($file)) {
        pmr_pricelist_log_event('pdf_unavailable', [
            'result' => 'error',
            'error'  => $file->get_error_message(),
            'code'   => $file->get_error_code(),
        ]);

        wp_send_json_error([
            'message' => 'Файл прайс-листа временно недоступен. Попробуйте позднее.',
        ]);
    }

    pmr_pricelist_log_event('pdf_ready', [
        'file_name' => basename($file),
        'file_size' => filesize($file),
    ]);

    // ПИСЬМО
    $GLOBALS['pmr_pricelist_context']['stage'] = 'mail';
    $GLOBALS['pmr_pricelist_mail_error'] = null;

    $safe_name = esc_html($name);
    $subject = 'Прайс-лист PODBERIMUZYKU.RU';

    $message = '
    <html><body style="font-family:Arial,sans-serif;line-height:1.6;color:#333">
    <p>Здравствуйте, <strong>' . $safe_name . '</strong>!</p>
    <p>Вы запросили <strong>прайс-лист на создание и компоновку музыкальных треков для спортивных программ</strong>.</p>
    <p>Файл прайс-листа находится во вложении письма.</p>
    <hr>
    <p>Проект <strong>PODBERIMUZYKU.RU</strong> работает с 2012 года.<br>
    Создано более <strong>1600 музыкальных треков</strong>.</p>
    <p>Примеры работ:</p>
    <p>
    https://podberimuzyku.ru/category/figurnoe-katanie<br>
    https://podberimuzyku.ru/category/xudozhestvennaya-gimnastika<br>
    https://podberimuzyku.ru/category/rollersport
    </p>
    <p>Условия подготовки материалов:<br>
    https://podberimuzyku.ru/usloviya-dlya-komponovki-audio-treka</p>
    <hr>
    <p>С уважением<br>Команда <strong>PODBERIMUZYKU.RU</strong></p>
    </body></html>';

    // Отправитель задаётся фильтрами в pricelist-mail.php.
    $headers = [
        'Content-Type: text/html; charset=UTF-8',
        'Reply-To: info@podberimuzyku.ru',
    ];

    $mail = wp_mail($email, $subject, $message, $headers, [$file]);

    if (!$mail) {
        $mail_error = $GLOBALS['pmr_pricelist_mail_error'];

        pmr_pricelist_log_event('mail_not_accepted', [
            'result' => 'error',
            'error'  => $mail_error['message'] ?? 'wp_mail вернул false без подробностей.',
            'code'   => $mail_error['code'] ?? '',
        ]);

        wp_send_json_error([
            'message' => 'Не удалось передать письмо почтовой системе. Попробуйте позднее.',
        ]);
    }

    // wp_mail(true) означает передачу почтовому механизму, а не подтверждение доставки.
    set_transient($transient_key, true, 600);

    pmr_pricelist_log_event('mail_accepted', [
        'result' => 'accepted_by_mailer',
    ]);

    // Старый журнал сохраняется для совместимости с текущей админкой.
    $legacy_file = pmr_pricelist_log_directory() . '/pricelist-log.txt';

    if (is_dir(dirname($legacy_file)) && is_writable(dirname($legacy_file))) {
        $legacy_line = current_time('mysql')
            . ' | ' . $user_ip
            . ' | ' . $name
            . ' | ' . $email
            . PHP_EOL;

        file_put_contents($legacy_file, $legacy_line, FILE_APPEND | LOCK_EX);
    }

    wp_send_json_success([
        'message' => 'Запрос принят почтовой системой. Проверьте входящие письма и папку «Спам».',
    ]);
}
