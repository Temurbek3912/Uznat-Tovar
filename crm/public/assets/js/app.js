/**
 * Общий скрипт всех страниц (подключается в layout.php). Встроенных <script> и обработчиков on*= в шаблонах нет —
 * CSP запрещает их (script-src 'self'). Вместо них — data-атрибуты:
 *   form[data-confirm="текст"]        — спросить подтверждение перед отправкой
 *   [data-autosubmit]                 — отправить форму поля при изменении (change)
 *   [data-print]                      — кнопка «Печать»
 *   [data-copy="текст"]              — скопировать (data-copied — сообщение «Скопировано»)
 *   [data-href="/адрес"]              — строка таблицы, по клику открывающая адрес (ссылки и кнопки внутри — как обычно)
 *   [data-beacon="/адрес"]            — фоновый POST с CSRF-токеном (уведомления в Telegram), ответ не ждём
 *   [data-tabs] a[data-tab] + [data-tab-panel] — вкладки
 * Данные страницы — <script type="application/json" id="app-data"> (View::data в layout.php).
 */
(function () {
    'use strict';

    function readData(id) {
        var el = document.getElementById(id);
        if (!el) { return {}; }
        try { return JSON.parse(el.textContent) || {}; } catch (e) { return {}; }
    }
    var APP = readData('app-data');
    window.CAMERA_MSG = APP.camera || window.CAMERA_MSG;   // тексты для assets/js/webcam-capture.js

    function csrfToken() {
        var el = document.querySelector('input[name="_csrf"]');
        return el ? el.value : '';
    }

    // ---------- Меню на телефоне ----------
    (function () {
        var toggle = document.getElementById('menuToggle');
        var sidebar = document.getElementById('sidebar');
        if (!toggle || !sidebar) { return; }
        // Состояние меню — в одном месте: класс open (CSS) и aria-expanded у кнопки (скринридер) не расходятся.
        function setOpen(open) {
            sidebar.classList.toggle('open', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        toggle.addEventListener('click', function () { setOpen(!sidebar.classList.contains('open')); });
        document.addEventListener('click', function (e) {
            if (sidebar.classList.contains('open') && !sidebar.contains(e.target) && e.target !== toggle && !toggle.contains(e.target)) {
                setOpen(false);
            }
        });
        // Escape закрывает меню; если фокус был внутри него — возвращаем на кнопку «☰».
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && sidebar.classList.contains('open')) {
                var focusInside = sidebar.contains(document.activeElement);
                setOpen(false);
                if (focusInside) { toggle.focus(); }
            }
        });
    })();

    // ---------- Таблицы stack-sm: карточками, если не помещаются ----------
    // Подпись каждой ячейки — из заголовка её столбца; роли возвращают таблице смысл для скринридеров при display:block.
    (function () {
        var tables = document.querySelectorAll('table.stack-sm');
        function labelTable(table) {
            var labels = [], heads = table.querySelectorAll('thead th');
            for (var h = 0; h < heads.length; h++) { labels.push((heads[h].textContent || '').replace(/\s+/g, ' ').trim()); }
            table.setAttribute('role', 'table');
            var parts = table.querySelectorAll('thead, tbody');
            for (var p = 0; p < parts.length; p++) { parts[p].setAttribute('role', 'rowgroup'); }
            var rows = table.querySelectorAll('tr');
            for (var r = 0; r < rows.length; r++) {
                rows[r].setAttribute('role', 'row');
                var cells = rows[r].children;
                for (var c = 0; c < cells.length; c++) {
                    var isHead = cells[c].tagName === 'TH';
                    cells[c].setAttribute('role', isHead ? 'columnheader' : 'cell');
                    if (!isHead && labels[c]) { cells[c].setAttribute('data-label', labels[c]); }
                }
            }
        }
        for (var t = 0; t < tables.length; t++) { labelTable(tables[t]); }
        function avail(el) {
            var cs = getComputedStyle(el);
            return el.clientWidth - (parseFloat(cs.paddingLeft) || 0) - (parseFloat(cs.paddingRight) || 0);
        }
        var MIN_TABLE_WIDTH = 480;   // уже этого места таблица даже «влезая» нечитаема
        function fit() {
            for (var i = 0; i < tables.length; i++) {
                var tb = tables[i], wrap = tb.parentElement;
                tb.classList.remove('is-stacked');
                if (!wrap || !wrap.clientWidth) { continue; }          // скрыта: решим, когда станет видимой
                if (tb.offsetWidth > avail(wrap) + 1 || avail(wrap) < MIN_TABLE_WIDTH) { tb.classList.add('is-stacked'); }
            }
        }
        if (!tables.length) { return; }
        fit();
        // Строки, которые страница дорисовывает сама (корзина продажи), тоже получают подписи и пересчёт режима.
        if (window.MutationObserver) {
            for (var m = 0; m < tables.length; m++) {
                (function (table) {
                    for (var b = 0; b < table.tBodies.length; b++) {
                        new MutationObserver(function () { labelTable(table); fit(); }).observe(table.tBodies[b], { childList: true });
                    }
                })(tables[m]);
            }
        }
        window.addEventListener('load', fit);
        if (document.fonts && document.fonts.ready) { document.fonts.ready.then(fit); }
        document.addEventListener('toggle', fit, true);
        if (window.ResizeObserver) {
            // Только изменение ШИРИНЫ обёртки — иначе переход в карточки, меняющий высоту, запускал бы пересчёт по кругу.
            var ro = new ResizeObserver(function (entries) {
                for (var i = 0; i < entries.length; i++) {
                    var w = Math.round(entries[i].contentRect.width);
                    if (entries[i].target._fitW === w) { continue; }
                    entries[i].target._fitW = w;
                    fit();
                }
            });
            for (var o = 0; o < tables.length; o++) { if (tables[o].parentElement) { ro.observe(tables[o].parentElement); } }
        } else {
            var timer;
            window.addEventListener('resize', function () { clearTimeout(timer); timer = setTimeout(fit, 100); });
        }
    })();

    // ---------- Подтверждение и защита от двойного нажатия ----------
    // Порядок важен: сначала data-confirm (отказ — отправки нет), потом блокировка кнопок.
    (function () {
        var RESET_MS = 12000;
        function release(form) {
            form.dataset.submitting = '';
            var btns = form.querySelectorAll('button[disabled], input[type=submit][disabled]');
            for (var i = 0; i < btns.length; i++) { btns[i].disabled = false; btns[i].removeAttribute('aria-busy'); }
        }
        document.addEventListener('submit', function (e) {
            var form = e.target;
            if (!form || form.tagName !== 'FORM') { return; }
            if (form.dataset.confirm && form.dataset.submitting !== '1' && !window.confirm(form.dataset.confirm)) {
                e.preventDefault();
                return;
            }
            if ((form.method || '').toLowerCase() !== 'post') { return; }
            if (e.defaultPrevented) { return; }          // страница сама остановила отправку (проверка полей)
            if (form.dataset.submitting === '1') { e.preventDefault(); return; }
            form.dataset.submitting = '1';
            // Отключённая кнопка не попадает в отправку: значение нажатой кнопки с name (тема «солнце / луна»:
            // name="theme" value="dark") переносим в скрытое поле, иначе сервер его не получит.
            var sub = e.submitter;
            if (sub && sub.name && sub.form === form) {
                var keep = form.querySelector('input[type=hidden][data-submitter]') || document.createElement('input');
                keep.type = 'hidden';
                keep.setAttribute('data-submitter', '');
                keep.name = sub.name;
                keep.value = sub.value;
                form.appendChild(keep);
            }
            var btns = form.querySelectorAll('button[type=submit], input[type=submit], button:not([type])');
            for (var i = 0; i < btns.length; i++) { btns[i].disabled = true; btns[i].setAttribute('aria-busy', 'true'); }
            setTimeout(function () { release(form); }, RESET_MS);   // если страница осталась (нет сети) — снова разрешаем
        });
        window.addEventListener('pageshow', function (ev) {
            if (!ev.persisted) { return; }               // вернулись кнопкой «Назад»
            var forms = document.querySelectorAll('form');
            for (var i = 0; i < forms.length; i++) { release(forms[i]); }
        });
    })();

    // ---------- data-autosubmit, data-print, data-href ----------
    document.addEventListener('change', function (e) {
        var el = e.target;
        if (el && el.hasAttribute && el.hasAttribute('data-autosubmit') && el.form) { el.form.submit(); }
    });
    document.addEventListener('click', function (e) {
        var t = e.target;
        if (!t || !t.closest) { return; }
        if (t.closest('[data-print]')) { e.preventDefault(); window.print(); return; }
        var copy = t.closest('[data-copy]');
        if (copy && navigator.clipboard) {          // по http с телефона буфера нет — адрес и так виден рядом
            navigator.clipboard.writeText(copy.getAttribute('data-copy')).then(function () {
                if (window.QP && QP.toast) { QP.toast(copy.getAttribute('data-copied') || '', 'success'); }
            }).catch(function () { /* нет разрешения */ });
            return;
        }
        var row = t.closest('[data-href]');
        if (row && !t.closest('a, button, input, select, textarea, label')) { window.location = row.getAttribute('data-href'); }
    });
    document.addEventListener('keydown', function (e) {
        // Строка-ссылка доступна с клавиатуры (tabindex="0" в шаблоне): Enter открывает.
        if (e.key === 'Enter' && e.target && e.target.hasAttribute && e.target.hasAttribute('data-href')) {
            window.location = e.target.getAttribute('data-href');
        }
    });

    // ---------- Вкладки ----------
    (function () {
        var groups = document.querySelectorAll('[data-tabs]');
        Array.prototype.forEach.call(groups, function (tabs) {
            function show(name) {
                var found = false;
                tabs.querySelectorAll('a[data-tab]').forEach(function (el) {
                    var on = el.dataset.tab === name;
                    found = found || on;
                    el.classList.toggle('active', on);
                });
                if (!found) { return false; }
                document.querySelectorAll('[data-tab-panel]').forEach(function (panel) {
                    panel.style.display = (panel.dataset.tabPanel === name) ? '' : 'none';
                });
                return true;
            }
            tabs.addEventListener('click', function (e) {
                var a = e.target.closest('a[data-tab]');
                if (!a) { return; }
                e.preventDefault();
                show(a.dataset.tab);
                if (window.history && history.replaceState) {
                    var url = new URL(window.location.href);
                    url.searchParams.set('tab', a.dataset.tab);
                    history.replaceState(null, '', url.toString());
                }
            });
            // Открыть вкладку из адреса (?tab=backup) — после восстановления сервер возвращает сюда.
            var want = new URL(window.location.href).searchParams.get('tab');
            if (want) { show(want); }
        });
    })();

    // ---------- QR и штрихкоды (локально, без интернета; если не получится — рядом остаётся текст) ----------
    if (window.QrRender) {
        document.querySelectorAll('[data-qr]').forEach(function (el) {
            if (!el.id || !el.getAttribute('data-qr')) { return; }
            try { QrRender.render('#' + el.id, el.getAttribute('data-qr'), { size: Number(el.getAttribute('data-qr-size')) || 140 }); } catch (e) { /* текстовая ссылка остаётся */ }
        });
    }
    if (window.JsBarcode) {
        document.querySelectorAll('svg[data-barcode]').forEach(function (el) {
            var code = el.getAttribute('data-barcode');
            if (!code || !el.id) { return; }
            var opts = { format: 'EAN13' };
            try { var extra = JSON.parse(el.getAttribute('data-barcode-opts') || '{}'); for (var k in extra) { opts[k] = extra[k]; } } catch (e) { /* без доп. настроек */ }
            try { JsBarcode('#' + el.id, code, opts); } catch (e) { /* неверный штрихкод — номер виден рядом */ }
        });
    }

    // ---------- Фоновые уведомления ----------
    document.querySelectorAll('[data-beacon]:not([data-beacon-sent])').forEach(function (el) {
        el.setAttribute('data-beacon-sent', '1');   // общий флаг с assets/js/beacon.js — не отправить дважды
        fetch(el.getAttribute('data-beacon'), {
            method: 'POST',
            credentials: 'same-origin',
            body: new URLSearchParams({ _csrf: csrfToken() })
        }).catch(function () { /* нет интернета — ничего не показываем */ });
    });

    // ---------- Выход: Alt+Q ----------
    var logoutForm = document.querySelector('form.logout-form');
    document.addEventListener('keydown', function (e) {
        if (logoutForm && e.altKey && !e.ctrlKey && !e.metaKey && (e.code === 'KeyQ' || e.key === 'q' || e.key === 'Q')) {
            e.preventDefault();
            logoutForm.submit();
        }
    });

    // ---------- Каркас: F2 — «Продать»; F8 / кнопка-глаз — «Скрыть» / «Показать» суммы (этап 7.3) ----------
    // Состояние скрытия — в сеансе на сервере: кнопка — обычная форма (POST /privacy/show или /privacy/hide), F8 её
    // нажимает. Нужен пароль владельца — F8 открывает окно с паролем. Автоскрытие: N минут без мыши и клавиатуры —
    // страница сама шлёт /privacy/hide и перезагружается (суммы на ней были в HTML); сервер страхует по простою запросов.
    (function () {
        var sellHref = APP.shell && APP.shell.sell;
        var toggle = document.querySelector('[data-privacy-toggle]');
        var pinBox = document.getElementById('privacyPin');

        function openPin() {
            if (!pinBox) { return; }
            pinBox.style.display = 'flex';
            if (toggle) { toggle.setAttribute('aria-expanded', 'true'); }
            var input = pinBox.querySelector('input[name="pin"]');
            if (input) { setTimeout(function () { input.focus(); }, 30); }
        }
        if (pinBox) {
            pinBox.addEventListener('click', function (e) {
                if (e.target === pinBox || (e.target.closest && e.target.closest('.modal-close'))) {
                    pinBox.style.display = 'none';
                    if (toggle) { toggle.setAttribute('aria-expanded', 'false'); }
                }
            });
        }
        document.addEventListener('click', function (e) {
            var opener = e.target.closest ? e.target.closest('[data-pin-open]') : null;
            if (opener) { e.preventDefault(); openPin(); }
        });

        function flip() {
            if (!toggle) { return; }
            if (toggle.hasAttribute('data-pin-open')) { openPin(); return; }
            var form = toggle.form;
            if (form) { if (form.requestSubmit) { form.requestSubmit(toggle); } else { form.submit(); } }
        }

        document.addEventListener('keydown', function (e) {
            if (e.ctrlKey || e.altKey || e.metaKey || e.shiftKey) { return; }
            if (e.key === 'F2' && sellHref) {
                e.preventDefault();
                if (window.location.pathname !== sellHref) { window.location = sellHref; }
            } else if (e.key === 'F8' && toggle) {
                e.preventDefault();
                if (pinBox && pinBox.style.display === 'flex') { return; }
                flip();
            }
        });

        var priv = APP.privacy || {};
        if (!priv.shown || !priv.autohide) { return; }
        var LIMIT = priv.autohide * 60000;
        var last = Date.now();
        var done = false;
        ['mousemove', 'mousedown', 'keydown', 'wheel', 'touchstart', 'input', 'scroll'].forEach(function (ev) {
            document.addEventListener(ev, function () { last = Date.now(); }, { passive: true, capture: true });
        });
        setInterval(function () {
            if (done || Date.now() - last < LIMIT) { return; }
            done = true;
            fetch('/privacy/hide', {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                body: new URLSearchParams({ _csrf: csrfToken(), ajax: '1' })
            }).then(function () {
                if (priv.zone) { window.location.reload(); return; }
                // Не «зона» (форма продажи и т. п.): сумм на странице нет — не перезагружаем, только кнопка «Показать».
                if (toggle && toggle.form) {
                    toggle.form.action = '/privacy/show';
                    toggle.classList.add('is-hidden');
                    var t = toggle.querySelector('.shell-hide__t');
                    if (t) { t.textContent = toggle.getAttribute('data-show-label') || t.textContent; }
                    toggle.title = (toggle.getAttribute('data-show-label') || '') + ' (F8)';
                }
            })
              .catch(function () { done = false; });
        }, 5000);
    })();

    // ---------- Тайм-аут сеанса ----------
    // Сервер завершает сеанс после N минут без запросов. Пока сотрудник печатает или кликает, страница раз в минуту
    // продлевает сеанс (/session/ping). За минуту до конца показывает предупреждение с кнопкой «Продолжить работу».
    // Перед предупреждением и выходом спрашивает /session/status (он сеанс НЕ продлевает) — вдруг работали в другой вкладке.
    (function () {
        var idle = APP.idle;
        if (!idle || !idle.timeout) { return; }
        var TIMEOUT = idle.timeout * 1000;
        var WARN = Math.min(60000, TIMEOUT / 2);
        var PING_EVERY = Math.min(60000, TIMEOUT / 3);
        var expiresAt = Date.now() + TIMEOUT;
        var lastPing = Date.now();
        var banner = null;
        var checking = false;

        function goLogin() { window.location.href = '/login?expired=1'; }

        function hideBanner() {
            if (banner) { banner.remove(); banner = null; }
        }
        function showBanner() {
            if (banner) { return; }
            banner = document.createElement('div');
            banner.className = 'session-warning alert alert-warning';
            banner.setAttribute('role', 'alertdialog');
            banner.setAttribute('aria-live', 'assertive');
            var text = document.createElement('span');
            text.textContent = idle.warn || '';
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'btn btn-primary';
            btn.textContent = idle.stay || 'OK';
            btn.addEventListener('click', function () { ping(true); });
            banner.appendChild(text);
            banner.appendChild(btn);
            document.body.appendChild(banner);
            btn.focus();
        }

        function ping(force) {
            if (!force && Date.now() - lastPing < PING_EVERY) { return; }
            lastPing = Date.now();
            fetch('/session/ping', { credentials: 'same-origin', cache: 'no-store' })
                .then(function (r) {
                    if (r.status === 401) { goLogin(); return null; }
                    return r.ok ? r.json() : null;
                })
                .then(function (d) {
                    if (d && d.ok) { expiresAt = Date.now() + d.timeout * 1000; hideBanner(); }
                })
                .catch(function () { /* сеть пропала — проверим позже */ });
        }

        function status() {
            if (checking) { return; }
            checking = true;
            fetch('/session/status', { credentials: 'same-origin', cache: 'no-store' })
                .then(function (r) { return r.ok || r.status === 401 ? r.json() : null; })
                .then(function (d) {
                    checking = false;
                    if (!d) { return; }
                    if (!d.ok) { goLogin(); return; }
                    expiresAt = Date.now() + d.remaining * 1000;
                    if (d.remaining * 1000 > WARN) { hideBanner(); }
                })
                .catch(function () { checking = false; });
        }

        ['keydown', 'click', 'input', 'touchstart'].forEach(function (ev) {
            document.addEventListener(ev, function () { ping(!!banner); }, { passive: true, capture: true });
        });

        setInterval(function () {
            var left = expiresAt - Date.now();
            if (left <= 0) { status(); return; }
            if (left <= WARN) {
                if (!banner) { status(); }
                if (expiresAt - Date.now() <= WARN) { showBanner(); }
            }
        }, 5000);
    })();
})();
