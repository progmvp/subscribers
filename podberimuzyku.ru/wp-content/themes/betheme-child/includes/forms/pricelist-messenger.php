<?php
/**
 * Выдача PDF-прайса через ВКонтакте и Telegram.
 *
 * REST endpoints:
 * /wp-json/pmr/v1/vk-callback
 * /wp-json/pmr/v1/telegram-webhook
 */

if (!defined('ABSPATH')) {
    exit;
}

/*
|--------------------------------------------------------------------------
| REST-маршруты
|--------------------------------------------------------------------------
*/

add_action('rest_api_init', function () {

    register_rest_route('pmr/v1', '/vk-callback', [
        'methods'             => 'POST',
        'callback'            => 'pmr_messenger_vk_callback',
        'permission_callback' => '__return_true',
    ]);

    register_rest_route('pmr/v1', '/telegram-webhook', [
        'methods'             => 'POST',
        'callback'            => 'pmr_messenger_telegram_callback',
        'permission_callback' => '__return_true',
    ]);

});

/*
 * VK Callback ожидает обычный текстовый ответ.
 */
add_filter('rest_pre_serve_request', function (
    $served,
    $result,
    $request,
    $server
) {

    if ($request->get_route() !== '/pmr/v1/vk-callback') {
        return $served;
    }

    if (!($result instanceof WP_REST_Response)) {
        return $served;
    }

    $body = $result->get_data();

    if (!is_string($body)) {
        return $served;
    }

    header('Content-Type: text/plain; charset=utf-8');

    echo $body;

    return true;

}, 10, 4);


/*
|--------------------------------------------------------------------------
| Общие функции
|--------------------------------------------------------------------------
*/

function pmr_messenger_log($event, $details = []) {

    if (function_exists('pmr_pricelist_log_event')) {
        pmr_pricelist_log_event($event, $details);
    }
}


/**
 * Получение серверного PDF.
 *
 * Используется Telegram.
 * Резервного источника для Telegram нет.
 */
function pmr_messenger_get_pdf() {

    if (!function_exists('pmr_pricelist_get_pdf_path')) {

        pmr_messenger_log('messenger_pdf_function_missing', [
            'result' => 'error',
        ]);

        return new WP_Error(
            'messenger_pdf_function_missing',
            'Функция поиска PDF недоступна.'
        );
    }

    $file = pmr_pricelist_get_pdf_path();

    if (is_wp_error($file)) {

        pmr_messenger_log('messenger_pdf_unavailable', [
            'result' => 'error',
            'code'   => $file->get_error_code(),
            'error'  => $file->get_error_message(),
        ]);

        return $file;
    }

    $size = filesize($file);

    if (
        $size === false ||
        $size <= 0 ||
        $size > 50 * 1024 * 1024
    ) {

        pmr_messenger_log('messenger_pdf_invalid_size', [
            'result' => 'error',
            'size'   => $size,
        ]);

        return new WP_Error(
            'messenger_pdf_invalid_size',
            'Размер PDF недопустим.'
        );
    }

    if (!is_readable($file)) {

        pmr_messenger_log('messenger_pdf_unreadable', [
            'result'    => 'error',
            'file_name' => basename($file),
        ]);

        return new WP_Error(
            'messenger_pdf_unreadable',
            'PDF недоступен для чтения.'
        );
    }

    return $file;
}


/**
 * Выбирает PDF для VK:
 * сначала серверный каталог, затем резервную короткую ссылку VK.
 */
function pmr_messenger_get_vk_pdf() {

    $fallback_url = 'https://vk.ru/s/v1/doc/71AXlDPTQYiHUPDDoVABKYYfLgAwPRqJZvgJxQDZy6ZwxlrMw-w';

    $fallback_reason = '';

    if (function_exists('pmr_pricelist_get_pdf_path')) {

        $local = pmr_pricelist_get_pdf_path();

        if (!is_wp_error($local)) {

            $size = filesize($local);

            if (
                $size !== false &&
                $size > 0 &&
                $size <= 50 * 1024 * 1024 &&
                is_readable($local)
            ) {

                pmr_messenger_log('vk_pdf_source_selected', [
                    'result'    => 'success',
                    'source'    => 'server_directory',
                    'file_name' => basename($local),
                    'file_size' => $size,
                ]);

                return [
                    'path'      => $local,
                    'source'    => 'server_directory',
                    'temporary' => false,
                ];
            }

            $fallback_reason = 'local_pdf_invalid';

            pmr_messenger_log('vk_pdf_primary_unavailable', [
                'result'    => 'fallback',
                'reason'    => $fallback_reason,
                'file_name' => basename($local),
                'file_size' => $size,
            ]);

        } else {

            $fallback_reason = $local->get_error_code();

            pmr_messenger_log('vk_pdf_primary_unavailable', [
                'result' => 'fallback',
                'reason' => $fallback_reason,
                'error'  => $local->get_error_message(),
            ]);
        }

    } else {

        $fallback_reason = 'pdf_function_missing';

        pmr_messenger_log('vk_pdf_primary_unavailable', [
            'result' => 'fallback',
            'reason' => $fallback_reason,
        ]);
    }

    $response = wp_remote_get($fallback_url, [
        'timeout'             => 45,
        'redirection'         => 5,
        'limit_response_size' => 50 * 1024 * 1024 + 1,
        'headers'             => [
            'Accept' => 'application/pdf,application/octet-stream;q=0.9,*/*;q=0.1',
        ],
    ]);

    if (is_wp_error($response)) {

        pmr_messenger_log('vk_pdf_fallback_download_error', [
            'result' => 'error',
            'source' => 'vk_short_link',
            'reason' => $fallback_reason,
            'error'  => $response->get_error_message(),
        ]);

        return new WP_Error(
            'vk_pdf_fallback_download_failed',
            'Не удалось скачать резервный PDF из VK.'
        );
    }

    $http = (int) wp_remote_retrieve_response_code($response);

    $content_type = (string) wp_remote_retrieve_header(
        $response,
        'content-type'
    );

    $body = wp_remote_retrieve_body($response);

    $size = is_string($body) ? strlen($body) : 0;

    if (
        $http !== 200 ||
        $size < 5 ||
        substr($body, 0, 5) !== '%PDF-' ||
        $size > 50 * 1024 * 1024
    ) {

        pmr_messenger_log('vk_pdf_fallback_invalid', [
            'result'       => 'error',
            'source'       => 'vk_short_link',
            'reason'       => $fallback_reason,
            'http_code'    => $http,
            'content_type' => $content_type,
            'file_size'    => $size,
        ]);

        return new WP_Error(
            'vk_pdf_fallback_invalid',
            'Резервная ссылка VK не вернула корректный PDF.'
        );
    }

    $temp = wp_tempnam('pmr-vk-pricelist');

    if (!$temp) {

        return new WP_Error(
            'vk_pdf_temp_file_failed',
            'Не удалось создать временный PDF-файл.'
        );
    }

    $pdf = $temp . '.pdf';

    if (!@rename($temp, $pdf)) {

        @unlink($temp);

        return new WP_Error(
            'vk_pdf_temp_file_failed',
            'Не удалось подготовить временный PDF-файл.'
        );
    }

    $written = file_put_contents($pdf, $body, LOCK_EX);

    if ($written === false || $written !== $size) {

        @unlink($pdf);

        pmr_messenger_log('vk_pdf_fallback_save_error', [
            'result'    => 'error',
            'source'    => 'vk_short_link',
            'file_size' => $size,
        ]);

        return new WP_Error(
            'vk_pdf_temp_write_failed',
            'Не удалось сохранить временный PDF-файл.'
        );
    }

    pmr_messenger_log('vk_pdf_source_selected', [
        'result'    => 'success',
        'source'    => 'vk_short_link',
        'reason'    => $fallback_reason,
        'file_name' => 'vk-pricelist-fallback.pdf',
        'file_size' => $written,
        'http_code' => $http,
    ]);

    return [
        'path'      => $pdf,
        'source'    => 'vk_short_link',
        'temporary' => true,
    ];
}


/**
 * Нормализация текста команды.
 */
function pmr_messenger_normalize_command($text) {

    $text = trim((string) $text);

    if (function_exists('mb_strtoupper')) {
        $text = mb_strtoupper($text, 'UTF-8');
    } else {
        $text = strtoupper($text);
    }

    return str_replace('Ё', 'Е', $text);
}


/**
 * Проверяет, относится ли сообщение к запросу прайс-листа.
 *
 * Одна функция применяется для VK и Telegram.
 *
 * Учитывает:
 * - прямые запросы прайса;
 * - вопросы о цене и стоимости;
 * - вопросы о тарифах, расценках и оплате;
 * - покупку, заказ и создание музыки;
 * - основные спортивные направления проекта.
 */
function pmr_messenger_is_price_command($text) {

    $raw_text = trim((string) $text);

    if ($raw_text === '') {
        return false;
    }

    $text = pmr_messenger_normalize_command($raw_text);

    /*
     * Команды Telegram.
     */
    if (
        preg_match(
            '~^/PRICE(?:@PMPRICELISTBOT)?(?:\s|$)~i',
            $text
        )
    ) {
        return true;
    }

    /*
     * Подготовка обычного текста.
     */
    if (function_exists('mb_strtolower')) {
        $normalized = mb_strtolower($raw_text, 'UTF-8');
    } else {
        $normalized = strtolower($raw_text);
    }

    $normalized = str_replace('ё', 'е', $normalized);

    $normalized = preg_replace(
        '/[^\p{L}\p{N}]+/u',
        ' ',
        $normalized
    );

    $normalized = preg_replace(
        '/\s+/u',
        ' ',
        $normalized
    );

    $normalized = trim($normalized);

    if ($normalized === '') {
        return false;
    }

    /*
     * Прямые обозначения прайс-листа.
     */
    $direct_phrases = [
        'прайс',
        'прайс лист',
        'прайслист',
        'прайс на услуги',
        'прайс на музыку',
        'прайс на создание музыки',
        'пришлите прайс',
        'отправьте прайс',
        'можно прайс',
        'нужен прайс',
        'дайте прайс',
        'получить прайс',
        'хочу прайс',
        'покажите прайс',
        'ознакомиться с прайсом',
    ];

    foreach ($direct_phrases as $phrase) {

        if (
            $normalized === $phrase ||
            strpos($normalized, $phrase . ' ') === 0 ||
            strpos($normalized, ' ' . $phrase . ' ') !== false ||
            substr($normalized, -strlen(' ' . $phrase)) === ' ' . $phrase
        ) {
            return true;
        }
    }

    /*
     * Слова, прямо указывающие на вопрос о цене.
     * Основы слов позволяют учитывать окончания и падежи.
     */
    $price_stems = [
        'стоимост',
        'цен',
        'расценк',
        'тариф',
        'оплат',
        'плат',
        'бесплат',
        'бюджет',
        'смет',
        'рубл',
        'сколько',
        'почем',
        'дорого',
        'дешев',
    ];

    $has_price_term = false;

    foreach ($price_stems as $stem) {

        if (strpos($normalized, $stem) !== false) {
            $has_price_term = true;
            break;
        }
    }

    /*
     * Частые разговорные формулировки.
     */
    $price_patterns = [
        '/\bсколько\s+(?:это\s+)?стоит\b/u',
        '/\bсколько\s+будет\s+стоить\b/u',
        '/\bсколько\s+обойд\p{L}*/u',
        '/\bво\s+сколько\s+обойд\p{L}*/u',
        '/\bво\s+сколько\s+выйд\p{L}*/u',
        '/\bкакая\s+стоимость\b/u',
        '/\bкаков\p{L}*\s+стоимост\p{L}*/u',
        '/\bкакая\s+цен\p{L}*/u',
        '/\bкакие\s+цен\p{L}*/u',
        '/\bчто\s+по\s+ценам\b/u',
        '/\bчто\s+по\s+стоимости\b/u',
        '/\bчто\s+по\s+расценкам\b/u',
        '/\bсколько\s+нужно\s+заплатить\b/u',
        '/\bсколько\s+надо\s+заплатить\b/u',
        '/\bсколько\s+денег\b/u',
        '/\bв\s+какую\s+сумму\b/u',
        '/\bкакой\s+бюджет\b/u',
        '/\bсколько\s+примерно\b/u',
        '/\bсколько\s+берете\b/u',
        '/\bсколько\s+вы\s+берете\b/u',
        '/\bсколько\s+у\s+вас\s+стоит\b/u',
    ];

    $has_price_question = false;

    foreach ($price_patterns as $pattern) {

        if (preg_match($pattern, $normalized)) {
            $has_price_question = true;
            break;
        }
    }

    /*
     * Любой однозначный вопрос о цене или прайсе
     * можно принять без дополнительного контекста.
     */
    if ($has_price_term || $has_price_question) {
        return true;
    }

    /*
     * Темы, связанные с музыкальными услугами.
     */
    $music_stems = [
        'музык',
        'муз',
        'композиц',
        'трек',
        'фонограмм',
        'мелоди',
        'саундтрек',
        'аранжиров',
        'минусовк',
        'сопровожд',
        'песн',
        'произведен',
        'нарезк',
        'монтаж',
        'аудио',
        'звук',
    ];

    $has_music_topic = false;

    foreach ($music_stems as $stem) {

        if (strpos($normalized, $stem) !== false) {
            $has_music_topic = true;
            break;
        }
    }

    /*
     * Спортивные направления проекта.
     */
    $sport_stems = [
        'фигурн',
        'фигурист',
        'художественн',
        'ритмическ',
        'гимнаст',
        'синхронн',
        'артистическ',
        'плаван',
        'роликов',
        'роллер',
        'ролик',
        'танцы на льду',
        'танцах на льду',
        'спортивн',
        'спорт',
        'акватик',
        'конькобеж',
        'ледов',
        'льду',
        'фк',
        'хг',
    ];

    $has_sport_topic = false;

    foreach ($sport_stems as $stem) {

        if (strpos($normalized, $stem) !== false) {
            $has_sport_topic = true;
            break;
        }
    }

    /*
     * Намерение заказать, купить, создать или подобрать музыку.
     */
    $request_stems = [
        'заказ',
        'заказать',
        'заказыва',
        'заказат',
        'куп',
        'приобр',
        'созда',
        'сдела',
        'делаете',
        'изготов',
        'подготов',
        'напис',
        'сочин',
        'разработ',
        'обработ',
        'монтир',
        'нарез',
        'подобр',
        'нужн',
        'требу',
        'ищу',
        'ищем',
        'хочу',
        'хотим',
        'хотел',
        'хотела',
        'интересует',
        'интересуем',
        'можно',
        'можете',
        'сможете',
        'занимает',
        'работаете',
        'принимаете',
        'предостав',
        'подскаж',
        'узнать',
        'уточнить',
        'рассчит',
        'есть ли',
        'требуется',
    ];

    $has_request_intent = false;

    foreach ($request_stems as $stem) {

        if (strpos($normalized, $stem) !== false) {
            $has_request_intent = true;
            break;
        }
    }

    /*
     * Заказ музыки для спорта:
     *
     * «Хочу заказать музыку для фигурного катания».
     * «Нужна композиция для художественной гимнастики».
     * «Можно сделать музыку для синхронного плавания».
     * «Интересует музыкальное сопровождение для роликового спорта».
     */
    if (
        $has_request_intent &&
        ($has_music_topic || $has_sport_topic)
    ) {
        return true;
    }

    /*
     * Отдельные формулировки запросов на музыкальные услуги,
     * даже если спортивное направление не указано.
     */
    if (
        $has_request_intent &&
        $has_music_topic
    ) {
        return true;
    }

    /*
     * Англоязычные запросы.
     */
    $english_price_patterns = [
        '/\bprice\b/u',
        '/\bcost\b/u',
        '/\bhow\s+much\b/u',
    ];

    foreach ($english_price_patterns as $pattern) {

        if (preg_match($pattern, $normalized)) {
            return true;
        }
    }

    $english_music = [
        'music',
        'track',
        'soundtrack',
        'composition',
    ];

    $english_request = [
        'order',
        'buy',
        'purchase',
        'create',
        'make',
        'need',
        'looking for',
    ];

    $has_english_music = false;

    foreach ($english_music as $word) {

        if (strpos($normalized, $word) !== false) {
            $has_english_music = true;
            break;
        }
    }

    if ($has_english_music) {

        foreach ($english_request as $word) {

            if (strpos($normalized, $word) !== false) {
                return true;
            }
        }
    }

    return false;
}


/**
 * Ключ защиты от повторной обработки одного сообщения.
 */
function pmr_messenger_dedup_key($platform, $identifier) {

    return 'pmr_msg_' . md5($platform . '|' . $identifier);
}


function pmr_messenger_lock($platform, $identifier) {

    $key = pmr_messenger_dedup_key($platform, $identifier);

    if (get_transient($key)) {
        return false;
    }

    set_transient($key, 1, DAY_IN_SECONDS);

    return true;
}


/**
 * Ключ отметки об уже выданном прайсе.
 */
function pmr_messenger_delivery_key($platform, $user_id) {

    return 'pmr_price_sent_' . md5($platform . '|' . $user_id);
}


/**
 * Проверяет, отправлялся ли прайс этому пользователю.
 */
function pmr_messenger_price_already_sent($platform, $user_id) {

    return (bool) get_transient(
        pmr_messenger_delivery_key($platform, $user_id)
    );
}


/**
 * Запоминает успешную отправку прайса на 24 часа.
 */
function pmr_messenger_mark_price_sent($platform, $user_id) {

    set_transient(
        pmr_messenger_delivery_key($platform, $user_id),
        1,
        DAY_IN_SECONDS
    );
}


/**
 * Ограничение частоты обращений.
 */
function pmr_messenger_rate_limit($platform, $user_id) {

    $key = 'pmr_rate_' . md5($platform . '|' . $user_id);

    if (get_transient($key)) {
        return false;
    }

    set_transient($key, 1, 60);

    return true;
}


/*
|--------------------------------------------------------------------------
| HTTP и загрузка файлов
|--------------------------------------------------------------------------
*/

function pmr_messenger_vk_api($method, $params = []) {

    if (
        !defined('PMR_VK_ACCESS_TOKEN') ||
        !PMR_VK_ACCESS_TOKEN
    ) {

        return new WP_Error(
            'vk_token_missing',
            'Не настроен ключ доступа VK.',
            [
                'method' => $method,
            ]
        );
    }

    pmr_messenger_log('vk_api_call_started', [
        'result' => 'started',
        'method' => $method,
    ]);

    $params['access_token'] = PMR_VK_ACCESS_TOKEN;
    $params['v'] = '5.131';

    $response = wp_remote_post(
        'https://api.vk.com/method/' . $method,
        [
            'timeout' => 30,
            'body'    => $params,
        ]
    );

    if (is_wp_error($response)) {

        pmr_messenger_log('vk_api_call_error', [
            'result' => 'error',
            'method' => $method,
            'stage'  => 'http',
            'error'  => $response->get_error_message(),
        ]);

        return new WP_Error(
            'vk_transport_error',
            $response->get_error_message(),
            [
                'method' => $method,
                'stage'  => 'http',
            ]
        );
    }

    $body = json_decode(
        wp_remote_retrieve_body($response),
        true
    );

    if (!is_array($body)) {

        pmr_messenger_log('vk_api_call_error', [
            'result' => 'error',
            'method' => $method,
            'stage'  => 'response',
            'error'  => 'Некорректный ответ VK.',
        ]);

        return new WP_Error(
            'vk_invalid_response',
            'VK вернул некорректный ответ.',
            [
                'method' => $method,
                'stage'  => 'response',
            ]
        );
    }

    if (isset($body['error'])) {

        $vk_error = $body['error'];

        $error_code = isset($vk_error['error_code'])
            ? (int) $vk_error['error_code']
            : 0;

        $error_message = $vk_error['error_msg']
            ?? 'Ошибка VK API.';

        pmr_messenger_log('vk_api_call_error', [
            'result'        => 'error',
            'method'        => $method,
            'stage'         => 'vk_api',
            'vk_error_code' => $error_code,
            'error'         => $error_message,
        ]);

        return new WP_Error(
            'vk_api_error',
            $error_message,
            [
                'method'        => $method,
                'stage'         => 'vk_api',
                'vk_error_code' => $error_code,
                'vk_error_msg'  => $error_message,
            ]
        );
    }

    if (!isset($body['response'])) {

        pmr_messenger_log('vk_api_call_error', [
            'result' => 'error',
            'method' => $method,
            'stage'  => 'response',
            'error'  => 'VK не вернул ожидаемый результат.',
        ]);

        return new WP_Error(
            'vk_empty_response',
            'VK не вернул ожидаемый результат.',
            [
                'method' => $method,
            ]
        );
    }

    pmr_messenger_log('vk_api_call_success', [
        'result' => 'success',
        'method' => $method,
    ]);

    return $body['response'];
}


function pmr_messenger_upload_file($url, $field_name, $file_path) {

    if (
        !function_exists('curl_init') ||
        !function_exists('curl_file_create')
    ) {

        return new WP_Error(
            'curl_unavailable',
            'На сервере недоступно расширение PHP cURL.'
        );
    }

    if (!is_readable($file_path)) {

        return new WP_Error(
            'file_unreadable',
            'PDF недоступен для чтения.'
        );
    }

    $curl_file = curl_file_create(
        $file_path,
        'application/pdf',
        basename($file_path)
    );

    $curl = curl_init($url);

    curl_setopt_array($curl, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => [
            $field_name => $curl_file,
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $response = curl_exec($curl);
    $http_code = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $content_type = (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
    $curl_error = curl_error($curl);
    $curl_errno = curl_errno($curl);

    curl_close($curl);

    $response_excerpt = '';

    if (is_string($response) && $response !== '') {

        $response_excerpt = substr($response, 0, 1000);

        $response_excerpt = preg_replace(
            '/[\x00-\x08\x0B\x0C\x0E-\x1F]/',
            '',
            $response_excerpt
        );
    }

    if (
        $response === false ||
        $http_code < 200 ||
        $http_code >= 300
    ) {

        return new WP_Error(
            'file_upload_failed',
            'Ошибка загрузки файла.',
            [
                'stage'            => 'file_upload',
                'http_code'        => $http_code,
                'curl_errno'       => $curl_errno,
                'curl_error'       => $curl_error,
                'content_type'     => $content_type,
                'response_excerpt' => $response_excerpt,
            ]
        );
    }

    $decoded = json_decode($response, true);

    if (!is_array($decoded)) {

        return new WP_Error(
            'file_upload_invalid_response',
            'Сервер загрузки вернул некорректный ответ.',
            [
                'stage'            => 'file_upload_response',
                'http_code'        => $http_code,
                'content_type'     => $content_type,
                'response_excerpt' => $response_excerpt,
                'json_error'       => json_last_error_msg(),
            ]
        );
    }

    /*
     * Скрываем содержимое поля file:
     * в VK-ответе там может находиться служебная строка загрузки.
     */
    $diagnostic_excerpt = preg_replace(
        '/"file"\s*:\s*"[^"]*"/',
        '"file":"[REDACTED]"',
        substr($response, 0, 1000)
    );

    $diagnostic_excerpt = preg_replace(
        '/[\x00-\x08\x0B\x0C\x0E-\x1F]/',
        '',
        $diagnostic_excerpt
    );

    $decoded['_diagnostic_response_excerpt'] = $diagnostic_excerpt;

    return $decoded;
}


/*
|--------------------------------------------------------------------------
| ВКонтакте
|--------------------------------------------------------------------------
*/

function pmr_messenger_vk_send_pdf($peer_id) {

    $pdf = pmr_messenger_get_vk_pdf();

    if (is_wp_error($pdf)) {
        return $pdf;
    }

    $file = $pdf['path'];
    $source = $pdf['source'];
    $temporary = !empty($pdf['temporary']);

    $result = (function () use ($peer_id, $file, $source) {

        $upload_server = pmr_messenger_vk_api(
            'docs.getMessagesUploadServer',
            [
                'peer_id' => (int) $peer_id,
                'type'    => 'doc',
            ]
        );

        if (is_wp_error($upload_server)) {
            return $upload_server;
        }

        if (empty($upload_server['upload_url'])) {

            return new WP_Error(
                'vk_upload_url_missing',
                'VK не вернул адрес загрузки документа.'
            );
        }

        $upload = pmr_messenger_upload_file(
            $upload_server['upload_url'],
            'file',
            $file
        );

        if (is_wp_error($upload)) {
            return $upload;
        }

        if (empty($upload['file'])) {

            $excerpt = $upload['_diagnostic_response_excerpt'] ?? '';

            $safe_keys = array_values(array_diff(
                array_keys($upload),
                ['_diagnostic_response_excerpt']
            ));

            pmr_messenger_log('vk_upload_response_unexpected', [
                'result'            => 'error',
                'response_keys'     => $safe_keys,
                'response_excerpt'  => $excerpt,
                'has_error'         => isset($upload['error']),
                'error'             => is_scalar($upload['error'] ?? null)
                    ? (string) $upload['error']
                    : '',
                'has_file'          => array_key_exists('file', $upload),
                'file_value_type'   => gettype($upload['file'] ?? null),
                'file_value_length' => is_string($upload['file'] ?? null)
                    ? strlen($upload['file'])
                    : 0,
            ]);

            return new WP_Error(
                'vk_upload_file_missing',
                'VK не подтвердил загрузку документа.',
                [
                    'stage'            => 'file_upload_response',
                    'response_excerpt' => $excerpt,
                    'pdf_source'       => $source,
                ]
            );
        }

        $saved = pmr_messenger_vk_api(
            'docs.save',
            [
                'file'  => $upload['file'],
                'title' => 'Прайс-лист PODBERIMUZYKU.RU',
            ]
        );

        if (is_wp_error($saved)) {
            return $saved;
        }

        if (
            isset($saved['doc']) &&
            is_array($saved['doc'])
        ) {

            $document = $saved['doc'];

        } elseif (
            isset($saved[0]) &&
            is_array($saved[0])
        ) {

            $document = $saved[0];

        } else {

            $document = [];
        }

        if (
            empty($document['owner_id']) ||
            empty($document['id'])
        ) {

            return new WP_Error(
                'vk_document_save_failed',
                'VK не вернул идентификатор документа.'
            );
        }

        $attachment = 'doc'
            . $document['owner_id']
            . '_'
            . $document['id'];

        $sent = pmr_messenger_vk_api(
            'messages.send',
            [
                'peer_id'    => (int) $peer_id,
                'random_id'  => random_int(1, 2147483647),
                'message'    => 'Прайс-лист проекта PODBERIMUZYKU.RU находится во вложении.',
                'attachment' => $attachment,
            ]
        );

        if (is_wp_error($sent)) {
            return $sent;
        }

        return true;

    })();

    if ($temporary && is_file($file)) {
        @unlink($file);
    }

    if (is_wp_error($result)) {

        $data = $result->get_error_data();

        if (!is_array($data)) {
            $data = [];
        }

        $data['pdf_source'] = $source;

        return new WP_Error(
            $result->get_error_code(),
            $result->get_error_message(),
            $data
        );
    }

    pmr_messenger_log('vk_pdf_delivery_source', [
        'result' => 'sent',
        'source' => $source,
    ]);

    return true;
}


function pmr_messenger_vk_callback(WP_REST_Request $request) {

    if (
        !defined('PMR_VK_GROUP_ID') ||
        !defined('PMR_VK_CALLBACK_SECRET') ||
        !defined('PMR_VK_CONFIRMATION')
    ) {

        return new WP_REST_Response(
            'Configuration error',
            500
        );
    }

    $data = $request->get_json_params();

    if (!is_array($data)) {
        return new WP_REST_Response('Invalid JSON', 400);
    }

    if (
        (int) ($data['group_id'] ?? 0) !==
        (int) PMR_VK_GROUP_ID
    ) {

        return new WP_REST_Response('Forbidden', 403);
    }

    if (
        !isset($data['secret']) ||
        !hash_equals(
            (string) PMR_VK_CALLBACK_SECRET,
            (string) $data['secret']
        )
    ) {

        pmr_messenger_log('vk_invalid_secret', [
            'result' => 'rejected',
        ]);

        return new WP_REST_Response('Forbidden', 403);
    }

    $type = $data['type'] ?? '';

    if ($type === 'confirmation') {

        return new WP_REST_Response(
            (string) PMR_VK_CONFIRMATION,
            200,
            ['Content-Type' => 'text/plain; charset=utf-8']
        );
    }

    if ($type !== 'message_new') {

        return new WP_REST_Response(
            'ok',
            200,
            ['Content-Type' => 'text/plain; charset=utf-8']
        );
    }

    $message = $data['object']['message'] ?? [];

    if (!is_array($message)) {
        return new WP_REST_Response('ok', 200);
    }

    $from_id = (int) ($message['from_id'] ?? 0);
    $peer_id = (int) ($message['peer_id'] ?? 0);
    $out = (int) ($message['out'] ?? 0);
    $text = (string) ($message['text'] ?? '');

    if (
        $from_id <= 0 ||
        $peer_id <= 0 ||
        $out !== 0
    ) {

        return new WP_REST_Response('ok', 200);
    }

    if (!pmr_messenger_is_price_command($text)) {
        return new WP_REST_Response('ok', 200);
    }

    $message_id = (int) ($message['id'] ?? 0);

    $identifier = $message_id > 0
        ? $from_id . '_' . $message_id
        : $from_id . '_' . md5($text);

    if (!pmr_messenger_lock('vk', $identifier)) {
        return new WP_REST_Response('ok', 200);
    }

    /*
     * Не отправляем прайс повторно на уточнения
     * после успешной выдачи в этом диалоге.
     */
    if (pmr_messenger_price_already_sent('vk', $from_id)) {

        pmr_messenger_log('vk_price_already_sent', [
            'result' => 'skipped',
        ]);

        return new WP_REST_Response('ok', 200);
    }

    if (!pmr_messenger_rate_limit('vk', $from_id)) {

        pmr_messenger_log('vk_rate_limited', [
            'result' => 'rejected',
        ]);

        return new WP_REST_Response('ok', 200);
    }

    pmr_messenger_log('vk_price_command_received', [
        'result' => 'processing',
    ]);

    $result = pmr_messenger_vk_send_pdf($peer_id);

    if (is_wp_error($result)) {

        $error_data = $result->get_error_data();

        $log_data = [
            'result' => 'error',
            'code'   => $result->get_error_code(),
            'error'  => $result->get_error_message(),
        ];

        if (is_array($error_data)) {

            foreach ([
                'method',
                'stage',
                'vk_error_code',
                'http_code',
                'curl_errno',
                'curl_error',
                'content_type',
                'response_excerpt',
                'json_error',
                'pdf_source',
            ] as $diagnostic_key) {

                if (array_key_exists($diagnostic_key, $error_data)) {
                    $log_data[$diagnostic_key] =
                        $error_data[$diagnostic_key];
                }
            }
        }

        pmr_messenger_log(
            'vk_document_send_error',
            $log_data
        );

        return new WP_REST_Response('ok', 200);
    }

    pmr_messenger_mark_price_sent('vk', $from_id);

    pmr_messenger_log('vk_document_sent', [
        'result' => 'sent',
    ]);

    return new WP_REST_Response(
        'ok',
        200,
        ['Content-Type' => 'text/plain; charset=utf-8']
    );
}


/*
|--------------------------------------------------------------------------
| Telegram
|--------------------------------------------------------------------------
*/

/**
 * Общий вызов Telegram Bot API.
 */
function pmr_messenger_telegram_api($method, $params = []) {

    if (
        !defined('PMR_TELEGRAM_BOT_TOKEN') ||
        !PMR_TELEGRAM_BOT_TOKEN
    ) {

        return new WP_Error(
            'telegram_token_missing',
            'Не настроен токен Telegram.'
        );
    }

    $url = 'https://api.telegram.org/bot'
        . PMR_TELEGRAM_BOT_TOKEN
        . '/'
        . $method;

    $response = wp_remote_post(
        $url,
        [
            'timeout' => 30,
            'body'    => $params,
        ]
    );

    if (is_wp_error($response)) {

        pmr_messenger_log('telegram_api_transport_error', [
            'result' => 'error',
            'method' => $method,
            'error'  => $response->get_error_message(),
        ]);

        return new WP_Error(
            'telegram_transport_error',
            $response->get_error_message()
        );
    }

    $http_code = (int) wp_remote_retrieve_response_code($response);

    $body_raw = wp_remote_retrieve_body($response);

    $body = json_decode($body_raw, true);

    if (
        $http_code < 200 ||
        $http_code >= 300 ||
        !is_array($body) ||
        empty($body['ok'])
    ) {

        $description = is_array($body)
            ? ($body['description'] ?? 'Ошибка Telegram API.')
            : 'Telegram вернул некорректный ответ.';

        pmr_messenger_log('telegram_api_error', [
            'result'        => 'error',
            'method'        => $method,
            'http_code'     => $http_code,
            'description'   => $description,
            'response_body' => substr((string) $body_raw, 0, 1000),
        ]);

        return new WP_Error(
            'telegram_api_error',
            $description,
            [
                'method'    => $method,
                'http_code' => $http_code,
            ]
        );
    }

    return $body['result'] ?? true;
}


/**
 * Сообщение о невозможности отправить PDF.
 *
 * Telegram не использует резервный PDF.
 * Пользователь получает инструкцию перейти в VK.
 */
function pmr_messenger_telegram_send_fallback_message($chat_id) {

    $message = "К сожалению, сейчас не удалось отправить прайс-лист в Telegram.\n\n"
        . "Вы можете получить его в нашем сообществе ВКонтакте: https://vk.ru/podberimuzykuru\n\n"
        . "Напишите в сообщения сообщества слово «Прайс», и мы отправим вам файл.";

    $result = pmr_messenger_telegram_api(
        'sendMessage',
        [
            'chat_id' => (string) $chat_id,
            'text'    => $message,
            'disable_web_page_preview' => 'true',
        ]
    );

    if (is_wp_error($result)) {

        pmr_messenger_log('telegram_fallback_message_error', [
            'result' => 'error',
            'code'   => $result->get_error_code(),
            'error'  => $result->get_error_message(),
        ]);

        return $result;
    }

    pmr_messenger_log('telegram_fallback_message_sent', [
        'result' => 'sent',
    ]);

    return true;
}


/**
 * Отправка PDF вложением через Telegram Bot API.
 */
function pmr_messenger_telegram_upload_document($chat_id, $file) {

    if (
        !defined('PMR_TELEGRAM_BOT_TOKEN') ||
        !PMR_TELEGRAM_BOT_TOKEN
    ) {

        return new WP_Error(
            'telegram_token_missing',
            'Не настроен токен Telegram.'
        );
    }

    if (
        !function_exists('curl_init') ||
        !function_exists('curl_file_create')
    ) {

        return new WP_Error(
            'curl_unavailable',
            'На сервере недоступно расширение PHP cURL.'
        );
    }

    if (
        !is_file($file) ||
        !is_readable($file)
    ) {

        return new WP_Error(
            'telegram_file_unreadable',
            'PDF недоступен для чтения.'
        );
    }

    $size = filesize($file);

    if (
        $size === false ||
        $size <= 0 ||
        $size > 50 * 1024 * 1024
    ) {

        return new WP_Error(
            'telegram_file_invalid_size',
            'Размер PDF недопустим.'
        );
    }

    $handle = fopen($file, 'rb');

    $signature = $handle
        ? fread($handle, 5)
        : '';

    if ($handle) {
        fclose($handle);
    }

    if ($signature !== '%PDF-') {

        return new WP_Error(
            'telegram_file_invalid_signature',
            'Файл не является корректным PDF.'
        );
    }

    $url = 'https://api.telegram.org/bot'
        . PMR_TELEGRAM_BOT_TOKEN
        . '/sendDocument';

    $curl_file = curl_file_create(
        $file,
        'application/pdf',
        basename($file)
    );

    $curl = curl_init($url);

    curl_setopt_array($curl, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => [
            'chat_id'  => (string) $chat_id,
            'document' => $curl_file,
            'caption'  => 'Прайс-лист проекта PODBERIMUZYKU.RU',
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT        => 60,

        /*
         * На сервере IPv4-соединение с Telegram API
         * завершается тайм-аутом, IPv6 работает.
         *
         * Принудительно используем IPv6 только
         * для отправки PDF-документа.
         */
        CURLOPT_IPRESOLVE      => CURL_IPRESOLVE_V6,

        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
    ]);

    $response = curl_exec($curl);

    $http_code = (int) curl_getinfo(
        $curl,
        CURLINFO_HTTP_CODE
    );

    $content_type = (string) curl_getinfo(
        $curl,
        CURLINFO_CONTENT_TYPE
    );

    $curl_error = curl_error($curl);
    $curl_errno = curl_errno($curl);

    curl_close($curl);

    if ($response === false) {

        pmr_messenger_log('telegram_document_transport_error', [
            'result'      => 'error',
            'http_code'   => $http_code,
            'curl_errno'  => $curl_errno,
            'curl_error'  => $curl_error,
            'file_name'   => basename($file),
            'file_size'   => $size,
        ]);

        return new WP_Error(
            'telegram_upload_transport_error',
            'Не удалось передать документ в Telegram.',
            [
                'http_code'  => $http_code,
                'curl_errno' => $curl_errno,
                'curl_error' => $curl_error,
            ]
        );
    }

    $body = json_decode($response, true);

    if (
        $http_code < 200 ||
        $http_code >= 300 ||
        !is_array($body) ||
        empty($body['ok'])
    ) {

        $description = is_array($body)
            ? ($body['description'] ?? 'Telegram не принял документ.')
            : 'Telegram вернул некорректный ответ.';

        pmr_messenger_log('telegram_document_api_error', [
            'result'        => 'error',
            'http_code'     => $http_code,
            'content_type'  => $content_type,
            'description'   => $description,
            'response_body' => substr((string) $response, 0, 1000),
            'file_name'     => basename($file),
            'file_size'     => $size,
        ]);

        return new WP_Error(
            'telegram_upload_failed',
            $description,
            [
                'http_code' => $http_code,
            ]
        );
    }

    return $body['result'] ?? true;
}


/**
 * Telegram webhook.
 */
function pmr_messenger_telegram_callback(WP_REST_Request $request) {

    if (
        !defined('PMR_TELEGRAM_BOT_TOKEN') ||
        !defined('PMR_TELEGRAM_WEBHOOK_SECRET')
    ) {

        pmr_messenger_log('telegram_configuration_error', [
            'result' => 'error',
        ]);

        return new WP_REST_Response(
            'Configuration error',
            500
        );
    }

    /*
     * Проверка секретного заголовка Telegram.
     */
    $received_secret = $request->get_header(
        'x-telegram-bot-api-secret-token'
    );

    if (
        !$received_secret ||
        !hash_equals(
            (string) PMR_TELEGRAM_WEBHOOK_SECRET,
            (string) $received_secret
        )
    ) {

        pmr_messenger_log('telegram_invalid_secret', [
            'result' => 'rejected',
        ]);

        return new WP_REST_Response('Forbidden', 403);
    }

    $update = $request->get_json_params();

    if (!is_array($update)) {
        return new WP_REST_Response('ok', 200);
    }

    $message = $update['message'] ?? [];

    if (!is_array($message)) {
        return new WP_REST_Response('ok', 200);
    }

    $chat = $message['chat'] ?? [];

    /*
     * Обрабатываем только личные сообщения боту.
     */
    if (
        !is_array($chat) ||
        ($chat['type'] ?? '') !== 'private'
    ) {

        return new WP_REST_Response('ok', 200);
    }

    $chat_id = $chat['id'] ?? 0;
    $from_id = $message['from']['id'] ?? 0;
    $text = (string) ($message['text'] ?? '');

    if (!$chat_id || !$from_id) {
        return new WP_REST_Response('ok', 200);
    }

    /*
     * Обрабатываем запросы о прайсе, цене,
     * стоимости, покупке и заказе музыки.
     */
    if (!pmr_messenger_is_price_command($text)) {
        return new WP_REST_Response('ok', 200);
    }

    $update_id = (string) ($update['update_id'] ?? '');

    if ($update_id === '') {
        return new WP_REST_Response('ok', 200);
    }

    /*
     * Защита от повторной обработки одного webhook.
     */
    if (!pmr_messenger_lock('telegram', $update_id)) {
        return new WP_REST_Response('ok', 200);
    }

    /*
     * Не отправляем прайс повторно на уточнения
     * после успешной выдачи в этом диалоге.
     */
    if (pmr_messenger_price_already_sent('telegram', $from_id)) {

        pmr_messenger_log('telegram_price_already_sent', [
            'result' => 'skipped',
        ]);

        return new WP_REST_Response('ok', 200);
    }

    /*
     * Ограничение частоты обращений.
     */
    if (!pmr_messenger_rate_limit('telegram', $from_id)) {

        pmr_messenger_log('telegram_rate_limited', [
            'result' => 'rejected',
        ]);

        return new WP_REST_Response('ok', 200);
    }

    pmr_messenger_log('telegram_price_command_received', [
        'result' => 'processing',
    ]);

    /*
     * Шаг 1. Получаем только серверный PDF.
     */
    $file = pmr_messenger_get_pdf();

    if (is_wp_error($file)) {

        pmr_messenger_log('telegram_document_send_error', [
            'result' => 'error',
            'stage'  => 'pdf_check',
            'code'   => $file->get_error_code(),
            'error'  => $file->get_error_message(),
        ]);

        /*
         * Серверного PDF нет.
         * Отправляем человеку инструкцию получить файл в VK.
         */
        pmr_messenger_telegram_send_fallback_message($chat_id);

        return new WP_REST_Response('ok', 200);
    }

    /*
     * Шаг 2. Отправляем PDF вложением.
     */
    $result = pmr_messenger_telegram_upload_document(
        $chat_id,
        $file
    );

    if (is_wp_error($result)) {

        pmr_messenger_log('telegram_document_send_error', [
            'result' => 'error',
            'stage'  => 'document_upload',
            'code'   => $result->get_error_code(),
            'error'  => $result->get_error_message(),
        ]);

        /*
         * Telegram не принял документ.
         * Не оставляем пользователя без ответа.
         */
        pmr_messenger_telegram_send_fallback_message($chat_id);

        return new WP_REST_Response('ok', 200);
    }

    /*
     * Запоминаем успешную отправку.
     * Повторные уточнения не вызовут повторную выдачу PDF.
     */
    pmr_messenger_mark_price_sent('telegram', $from_id);

    pmr_messenger_log('telegram_document_sent', [
        'result'    => 'sent',
        'file_name' => basename($file),
        'file_size' => filesize($file),
    ]);

    return new WP_REST_Response('ok', 200);
}
