<?php

if (!defined('ABSPATH')) {
    exit;
}

function pmr_pricelist_form_shortcode() {

    ob_start();
    ?>

    <form
        id="price-request-form"
        class="price-request-form"
        method="post"
        data-ajax-url="<?php echo esc_url(admin_url('admin-ajax.php')); ?>"
    >

        <?php wp_nonce_field('pricelist_request', 'pricelist_nonce'); ?>

        <input type="hidden" name="action" value="pmr_pricelist_request">

        <div class="form-field">
            <label for="name">Ваше имя *</label>
            <input
                type="text"
                id="name"
                name="name"
                required
                maxlength="50"
                autocomplete="name"
                placeholder="Иван Иванов"
            >
        </div>

        <div class="form-field">
            <label for="email">E-mail *</label>
            <input
                type="email"
                id="email"
                name="email"
                required
                autocomplete="email"
                placeholder="ivanov@example.com"
            >
        </div>

        <div style="display:none!important">
            <label>Website
                <input type="text" name="website" value="" autocomplete="off">
            </label>
        </div>

        <input type="hidden" name="form_time" value="<?php echo esc_attr(time()); ?>">
        <input type="hidden" name="js_check" id="js_check" value="">

        <div class="form-field">
            <button type="submit" class="btn">Получить прайс-лист</button>
        </div>

        <div id="pricelist-response" role="status" aria-live="polite"></div>

    </form>

    <script>
    (function () {

        const form = document.getElementById('price-request-form');

        if (!form || form.dataset.initialized === '1') {
            return;
        }

        form.dataset.initialized = '1';

        form.addEventListener('submit', function (e) {

            e.preventDefault();

            // Яндекс.Метрика: попытка запроса прайс-листа
            if (typeof ym === 'function') {
                ym(93330852, 'reachGoal', 'price_list_request');
            }

            const button = form.querySelector('button[type="submit"]');
            const response = document.getElementById('pricelist-response');

            button.disabled = true;
            response.textContent = '';

            fetch(form.dataset.ajaxUrl, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin'
            })

            .then(function (res) {
                return res.json();
            })

            .then(function (data) {

                response.textContent = data.data && data.data.message
                    ? data.data.message
                    : 'Ошибка отправки формы. Попробуйте ещё раз.';

                if (data.success) {
                    form.reset();
                    form.querySelector('[name="js_check"]').value = 'ok';
                    form.querySelector('[name="form_time"]').value =
                        Math.floor(Date.now() / 1000);
                }

            })

            .catch(function () {
                response.textContent = 'Ошибка соединения. Попробуйте ещё раз.';
            })

            .finally(function () {
                button.disabled = false;
            });

        });

    })();
    </script>

    <?php

    return ob_get_clean();
}

add_shortcode('pmr_price_list_form', 'pmr_pricelist_form_shortcode');