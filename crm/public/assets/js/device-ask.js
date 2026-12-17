/**
 * Окно «Новый телефон просит доступ» (этап 7.14) — только у владельца на компьютере магазина и только когда доступ
 * включён (layout.php подключает файл тогда же). Раз в 5 секунд спрашивает /settings/devices/pending — этот адрес не
 * продлевает ни сеанс, ни показ сумм. Ответ уходит через fetch: страница с незаконченной продажей не перезагружается.
 * Окно появляется само, поэтому: фокус не забирает (сканер продолжает вводить в своё поле), первую секунду «Разрешить»
 * и «Отклонить» не нажимаются (курсор мог оказаться над ними случайно), «Позже» прячет эту заявку до новых цифр — она
 * остаётся в «Настройки → Доступ с телефона». Если открыта эта страница и адреса на ней ещё нет, она обновляется сама,
 * когда лаунчер сообщил что-то новое (этап 7.14b): открыл сеть, ждёт разрешения в брандмауэре, не смог.
 */
(function () {
    'use strict';
    var box = document.getElementById('deviceAsk');
    if (!box) { return; }
    var name = box.querySelector('[data-ask-name]');
    var code = box.querySelector('[data-ask-code]');
    var more = box.querySelector('[data-ask-more]');
    var buttons = box.querySelectorAll('button[data-ask-do]');
    var current = null;
    var busy = false;
    var timer = null;
    var guard = null;
    var LATER = 'qarz.device_later';

    function hidden() {
        try { return JSON.parse(sessionStorage.getItem(LATER) || '[]') || []; } catch (e) { return []; }
    }
    function lock(on) { buttons.forEach(function (b) { b.disabled = on; }); }
    function token() {
        var el = document.querySelector('input[name="_csrf"]');
        return el ? el.value : '';
    }
    function show(all) {
        var later = hidden();
        var list = all.filter(function (d) { return later.indexOf(d.id + ':' + d.code) < 0; });
        var next = list[0] || null;
        // Заявку, на которую владелец смотрит, не подменяем другой: иначе «Разрешить» попадёт не в то устройство.
        if (current) {
            list.forEach(function (d) { if (d.id === current.id && d.code === current.code) { next = d; } });
        }
        var changed = !current || !next || current.id !== next.id || current.code !== next.code;
        current = next;
        box.hidden = !next;
        if (!next) { return; }
        more.hidden = list.length < 2;
        more.textContent = list.length < 2 ? '' : (more.getAttribute('data-text') || '').replace('{n}', String(list.length - 1));
        if (changed) {
            name.textContent = next.name || name.getAttribute('data-unknown') || '';
            code.textContent = next.code;
            lock(true);
            clearTimeout(guard);
            guard = setTimeout(function () { if (!busy) { lock(false); } }, 1000);
        }
    }
    /** Ждём адрес, а ответ лаунчера изменился — показать страницу заново (если в ней сейчас ничего не вводят). */
    function refreshNet(mark) {
        var pane = document.querySelector('[data-net-mark]');
        if (!pane || !mark || pane.getAttribute('data-net-mark') === mark || current) { return; }
        if (pane.querySelector('details[open]')) { return; }
        window.location.reload();
    }
    function poll() {
        if (busy || document.hidden) { return; }
        fetch('/settings/devices/pending', { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) {
                if (r.status === 401 || r.status === 403) { clearInterval(timer); show([]); return null; }
                return r.ok ? r.json() : null;
            })
            .then(function (d) { if (d && d.ok && !busy) { show(d.devices || []); refreshNet(d.net); } })
            .catch(function () { /* программа перезапускается — спросим ещё раз */ });
    }
    box.addEventListener('click', function (e) {
        if (e.target.closest && e.target.closest('[data-ask-later]') && current && !busy) {
            try { sessionStorage.setItem(LATER, JSON.stringify(hidden().concat(current.id + ':' + current.code).slice(-20))); } catch (err) { /* нет хранилища */ }
            current = null;
            box.hidden = true;
            poll();
            return;
        }
        var btn = e.target.closest ? e.target.closest('button[data-ask-do]') : null;
        if (!btn || !current || busy) { return; }
        busy = true;
        lock(true);
        fetch('/settings/devices/' + current.id + '/' + btn.getAttribute('data-ask-do'), {
            method: 'POST', credentials: 'same-origin', cache: 'no-store',
            body: new URLSearchParams({ _csrf: token(), code: current.code, ajax: '1' })
        })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (window.QP && QP.toast) { QP.toast(d.message || '', d.ok ? 'success' : 'danger'); }
                current = null;
                box.hidden = true;
                // Список устройств открыт — показать его новым.
                if (document.querySelector('[data-device-list]')) { window.location.reload(); }
            })
            .catch(function () { if (window.QP && QP.toast) { QP.toast(box.getAttribute('data-failed') || '', 'danger'); } })
            .then(function () {
                busy = false;
                lock(false);
                poll();
            });
    });
    document.addEventListener('visibilitychange', poll);
    poll();
    timer = setInterval(poll, 5000);
})();
