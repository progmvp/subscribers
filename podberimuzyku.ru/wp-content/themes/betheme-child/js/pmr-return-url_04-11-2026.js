(function () {
    'use strict';

    var LARAVEL_URL = 'https://lk.podberimuzyku.ru';

    /**
     * Проверяем ссылку на страницу оформления подписки.
     */
    function isSubscriptionLink(url) {
        try {
            var parsed = new URL(url, window.location.href);

            return (
                (
                    parsed.hostname === 'podberimuzyku.ru' ||
                    parsed.hostname === 'www.podberimuzyku.ru' ||
                    parsed.hostname === 'lk.podberimuzyku.ru'
                ) &&
                /^\/member-subscribers\/?$/.test(parsed.pathname)
            );

        } catch (error) {
            return false;
        }
    }

    /**
     * Проверяем ссылку на вход в личный кабинет.
     */
    function isLoginLink(url) {
        try {
            var parsed = new URL(url, window.location.href);

            return (
                parsed.hostname === 'lk.podberimuzyku.ru' &&
                /^\/login\/?$/.test(parsed.pathname)
            );

        } catch (error) {
            return false;
        }
    }

    /**
     * Добавляем адрес исходной страницы
     * к ссылке оформления подписки.
     */
    function updateSubscriptionLink(link) {

        var href = link.getAttribute('href');

        if (!href || !isSubscriptionLink(href)) {
            return;
        }

        var target = new URL(LARAVEL_URL + '/member-subscribers/');

        target.searchParams.set(
            'return_url',
            window.location.href
        );

        link.setAttribute('href', target.toString());
    }

    /**
     * Добавляем адрес исходной страницы
     * к ссылке входа в личный кабинет.
     */
    function updateLoginLink(link) {

        var href = link.getAttribute('href');

        if (!href || !isLoginLink(href)) {
            return;
        }

        var target = new URL(LARAVEL_URL + '/login');

        target.searchParams.set(
            'return_url',
            window.location.href
        );

        link.setAttribute('href', target.toString());
        link.setAttribute('target', '_self');
    }

    /**
     * Обрабатываем ссылку.
     */
    function updateLink(link) {

        updateSubscriptionLink(link);
        updateLoginLink(link);

    }

    /**
     * Обрабатываем существующие ссылки.
     */
    function init() {

        document.querySelectorAll('a[href]').forEach(function (link) {
            updateLink(link);
        });

    }

    if (document.readyState === 'loading') {

        document.addEventListener('DOMContentLoaded', init);

    } else {

        init();

    }

    /**
     * Обрабатываем ссылки, которые могут появиться позднее.
     */
    document.addEventListener('click', function (event) {

        var link = event.target.closest('a[href]');

        if (!link) {
            return;
        }

        if (isLoginLink(link.href)) {
            updateLoginLink(link);
            event.preventDefault();
            window.location.assign(link.href);
            return;
        }

        updateLink(link);

    }, true);
})();
