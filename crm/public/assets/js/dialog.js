/**
 * Модальные окна (.modal-backdrop > .modal-box): семантика диалога и управление фокусом для всех страниц.
 *
 * Страницы по-прежнему сами открывают и закрывают окно (style.display) — этот файл только следит за ними и добавляет то,
 * без чего окном нельзя пользоваться с клавиатуры и скринридера:
 *  - role="dialog", aria-modal="true", aria-labelledby (по заголовку h2/h3 с id);
 *  - при открытии запоминает, откуда пришёл фокус, и переводит его в окно (в первое поле формы, иначе на «×»);
 *  - Tab и Shift+Tab не выводят фокус за пределы окна;
 *  - Escape закрывает окно (нажимает его «×», чтобы сработал код самой страницы);
 *  - при закрытии (любым способом: «×», подложка, Escape, отправка) возвращает фокус туда, откуда он пришёл.
 * Проверяется: node docs/dev-tools/preview/dialog-a11y.js
 */
(function () {
    'use strict';
    var FOCUSABLE = 'a[href], button:not([disabled]), input:not([disabled]):not([type=hidden]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';
    var backdrops = Array.prototype.slice.call(document.querySelectorAll('.modal-backdrop'));
    if (!backdrops.length) { return; }

    function isOpen(b) { return getComputedStyle(b).display !== 'none'; }
    function focusables(box) {
        return Array.prototype.filter.call(box.querySelectorAll(FOCUSABLE), function (el) { return el.offsetParent !== null; });
    }

    // Safari (macOS/iOS) не переводит фокус на кнопку при клике: activeElement там <body>. Запоминаем последний нажатый
    // элемент, чтобы вернуть фокус хотя бы на него.
    var lastTrigger = null;
    document.addEventListener('click', function (e) {
        var t = e.target && e.target.closest ? e.target.closest('button, a[href], [tabindex]') : null;
        if (t) { lastTrigger = t; }
    }, true);

    var wins = [];
    backdrops.forEach(function (backdrop) {
        var box = backdrop.querySelector('.modal-box');
        if (!box) { return; }
        var title = box.querySelector('h2[id], h3[id]');
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-modal', 'true');
        if (title) { box.setAttribute('aria-labelledby', title.id); }

        var win = { backdrop: backdrop, box: box, opener: null, wasOpen: isOpen(backdrop) };
        wins.push(win);

        // Окно показывает и прячет код страницы через style.display — реагируем на смену.
        new MutationObserver(function () {
            var now = isOpen(backdrop);
            if (now && !win.wasOpen) {
                var ae = document.activeElement;
                win.opener = (ae && ae !== document.body) ? ae : lastTrigger;
                var first = box.querySelector('input:not([type=hidden]):not([disabled]), select:not([disabled]), textarea:not([disabled])')
                    || box.querySelector('.modal-close');
                if (!first) { box.setAttribute('tabindex', '-1'); first = box; }
                first.focus();
            } else if (!now && win.wasOpen) {
                var o = win.opener;
                win.opener = null;
                if (o && document.contains(o) && typeof o.focus === 'function') { o.focus(); }
            }
            win.wasOpen = now;
        }).observe(backdrop, { attributes: true, attributeFilter: ['style'] });
    });

    document.addEventListener('keydown', function (e) {
        var current = null;
        for (var i = wins.length - 1; i >= 0; i--) { if (wins[i].wasOpen) { current = wins[i]; break; } }
        if (!current) { return; }
        if (e.key === 'Escape') {
            e.preventDefault();
            var closeBtn = current.box.querySelector('.modal-close');
            if (closeBtn) { closeBtn.click(); } else { current.backdrop.style.display = 'none'; }
        } else if (e.key === 'Tab') {
            var items = focusables(current.box);
            if (!items.length) { e.preventDefault(); return; }
            var firstEl = items[0], lastEl = items[items.length - 1], active = document.activeElement;
            if (!current.box.contains(active)) { e.preventDefault(); firstEl.focus(); }
            else if (e.shiftKey && active === firstEl) { e.preventDefault(); lastEl.focus(); }
            else if (!e.shiftKey && active === lastEl) { e.preventDefault(); firstEl.focus(); }
        }
    });
})();
