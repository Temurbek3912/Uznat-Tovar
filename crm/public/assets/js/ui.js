/**
 * Компоненты рабочего интерфейса (этап 3). Подключается в layout.php после app.js. Всё — через data-атрибуты,
 * встроенных скриптов нет (CSP script-src 'self'):
 *   table[data-sortable] th[data-sort="num|text|date"]  — сортировка по клику на заголовок; значение ячейки —
 *                                                         td[data-sort-value] или её текст; th[data-sort-default="asc|desc"]
 *   details.action-menu                                 — меню «⋯»: открыто одно, закрывается кликом вне, Escape, после выбора
 *   .toast-stack > .alert                               — уведомления; успех исчезает сам через 6 с, ошибка — по «×»
 *   input[data-money]                                   — маска суммы «1 250 000» (сервер принимает пробелы: Money::parse)
 *   window.QP.toast(text, 'success'|'danger'|'warning') — показать уведомление из скрипта страницы
 *   window.QP.parseMoney(str) → число                  — прочитать сумму из поля с маской
 *   window.QP.formatMoney(n) → '1 250 000'
 */
(function () {
    'use strict';

    var APP = {};
    try { APP = JSON.parse((document.getElementById('app-data') || {}).textContent || '{}') || {}; } catch (e) { APP = {}; }
    var UI = APP.ui || {};
    var QP = window.QP = window.QP || {};

    // ---------- Деньги ----------
    function parseMoney(str) {
        var s = String(str == null ? '' : str).replace(/[\s  ]/g, '').replace(',', '.');
        var n = parseFloat(s);
        return isFinite(n) ? n : 0;
    }
    function groupDigits(intPart) {
        return intPart.replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
    }
    function formatMoney(n) {
        n = Number(n) || 0;
        var neg = n < 0;
        n = Math.abs(n);
        var whole = Math.floor(n + 1e-9);
        var frac = Math.round((n - whole) * 100);
        if (frac === 100) { whole += 1; frac = 0; }
        var out = groupDigits(String(whole)) + (frac ? ',' + (frac < 10 ? '0' : '') + frac : '');
        return (neg ? '-' : '') + out;
    }
    QP.parseMoney = parseMoney;
    QP.formatMoney = formatMoney;

    // Маска: оставляем цифры и одну запятую/точку (до 2 знаков), группируем тысячи пробелом, курсор не прыгает.
    function maskValue(raw) {
        var s = String(raw).replace(/[^\d.,]/g, '');
        var sep = s.search(/[.,]/);
        var intPart = sep >= 0 ? s.slice(0, sep) : s;
        var frac = sep >= 0 ? s.slice(sep + 1).replace(/[.,]/g, '').slice(0, 2) : null;
        intPart = intPart.replace(/^0+(?=\d)/, '');
        return groupDigits(intPart) + (frac !== null ? ',' + frac : '');
    }
    function applyMask(input) {
        var before = input.value;
        var caret = input.selectionStart == null ? before.length : input.selectionStart;
        var digitsBefore = before.slice(0, caret).replace(/[^\d.,]/g, '').length;
        var next = maskValue(before);
        if (next === before) { return; }
        input.value = next;
        var pos = 0, seen = 0;
        while (pos < next.length && seen < digitsBefore) {
            if (/[\d,]/.test(next.charAt(pos))) { seen++; }
            pos++;
        }
        try { input.setSelectionRange(pos, pos); } catch (e) { /* поле не в фокусе */ }
    }
    function initMoney(root) {
        (root || document).querySelectorAll('input[data-money]').forEach(function (input) {
            if (input._qpMoney) { return; }
            input._qpMoney = true;
            if (!input.getAttribute('inputmode')) { input.setAttribute('inputmode', 'decimal'); }
            input.setAttribute('autocomplete', 'off');
            if (input.value) { input.value = maskValue(input.value.replace('.', ',')); }
        });
    }
    document.addEventListener('input', function (e) {
        if (e.target && e.target.matches && e.target.matches('input[data-money]')) { applyMask(e.target); }
    });
    // Нативная проверка required/min для текстового поля: сумма должна быть больше data-money-min (если задан).
    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (!form || !form.querySelectorAll) { return; }
        var fields = form.querySelectorAll('input[data-money][data-money-min]');
        for (var i = 0; i < fields.length; i++) {
            var f = fields[i];
            var min = parseFloat(f.getAttribute('data-money-min'));
            if (f.value !== '' && parseMoney(f.value) < min) {
                f.setCustomValidity(UI.moneyMin || '');
                f.reportValidity();
                f.setCustomValidity('');
                e.preventDefault();
                e.stopImmediatePropagation();
                return;
            }
        }
    }, true);
    QP.initMoney = initMoney;
    initMoney(document);

    // ---------- Сортировка таблиц ----------
    function cellValue(cell, type) {
        if (!cell) { return type === 'text' ? '' : -Infinity; }
        var raw = cell.hasAttribute('data-sort-value') ? cell.getAttribute('data-sort-value') : (cell.textContent || '');
        if (type === 'num') {
            if (raw === '') { return -Infinity; }
            var n = parseMoney(raw.replace(/[^\d.,\-\s]/g, ''));
            return isFinite(n) ? n : -Infinity;
        }
        if (type === 'date') { return raw || ''; }           // ожидаем ISO в data-sort-value (YYYY-MM-DD)
        return raw.replace(/\s+/g, ' ').trim().toLocaleLowerCase();
    }
    function sortTable(table, th, dir) {
        var heads = th.parentElement.children;
        var index = Array.prototype.indexOf.call(heads, th);
        var type = th.getAttribute('data-sort') || 'text';
        var tbody = table.tBodies[0];
        if (!tbody) { return; }
        var rows = Array.prototype.slice.call(tbody.rows).filter(function (r) { return !r.classList.contains('stack-note'); });
        var collator = window.Intl && Intl.Collator ? new Intl.Collator(document.documentElement.lang || 'ru', { numeric: true }) : null;
        rows.forEach(function (r, i) { r._qpIndex = i; });
        rows.sort(function (a, b) {
            var va = cellValue(a.cells[index], type), vb = cellValue(b.cells[index], type);
            var cmp;
            if (type === 'text') { cmp = collator ? collator.compare(va, vb) : (va < vb ? -1 : va > vb ? 1 : 0); }
            else { cmp = va < vb ? -1 : va > vb ? 1 : 0; }
            if (cmp === 0) { return a._qpIndex - b._qpIndex; }   // устойчивая сортировка
            return dir === 'asc' ? cmp : -cmp;
        });
        rows.forEach(function (r) { tbody.appendChild(r); });
        for (var h = 0; h < heads.length; h++) { if (heads[h] !== th) { heads[h].removeAttribute('aria-sort'); } }
        th.setAttribute('aria-sort', dir === 'asc' ? 'ascending' : 'descending');
    }
    document.querySelectorAll('table[data-sortable]').forEach(function (table) {
        table.querySelectorAll('thead th[data-sort]').forEach(function (th) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'sort-btn';
            while (th.firstChild) { btn.appendChild(th.firstChild); }
            th.appendChild(btn);
            if (UI.sortHint) { btn.title = UI.sortHint; }
            btn.addEventListener('click', function () {
                var cur = th.getAttribute('aria-sort');
                var first = th.getAttribute('data-sort') === 'text' ? 'asc' : 'desc';   // числа — сначала большие
                var dir = cur === 'ascending' ? 'desc' : cur === 'descending' ? 'asc' : first;
                sortTable(table, th, dir);
            });
            var def = th.getAttribute('data-sort-default');
            if (def === 'asc' || def === 'desc') { th.setAttribute('aria-sort', def === 'asc' ? 'ascending' : 'descending'); }
        });
        // Узкий экран: таблица показана карточками, шапки не видно — сортировка выбирается списком над таблицей
        // (CSS показывает его только при table.is-stacked).
        var heads = table.querySelectorAll('thead th[data-sort]');
        var anchor = table.closest('.table-scroll') || table;
        if (!heads.length || !anchor.parentNode) { return; }
        var bar = document.createElement('label');
        bar.className = 'table-sort-bar';
        var caption = document.createElement('span');
        caption.textContent = UI.sortBy || '';
        var sel = document.createElement('select');
        var blank = document.createElement('option');
        blank.value = '';
        blank.textContent = '—';
        sel.appendChild(blank);
        heads.forEach(function (th, i) {
            var name = (th.textContent || '').replace(/\s+/g, ' ').trim();
            ['desc', 'asc'].forEach(function (dir) {
                var o = document.createElement('option');
                o.value = i + ':' + dir;
                o.textContent = name + ' ' + (dir === 'asc' ? '↑' : '↓');
                sel.appendChild(o);
            });
        });
        sel.addEventListener('change', function () {
            var parts = sel.value.split(':');
            if (parts.length === 2) { sortTable(table, heads[Number(parts[0])], parts[1]); }
        });
        bar.appendChild(caption);
        bar.appendChild(sel);
        anchor.parentNode.insertBefore(bar, anchor);
    });
    QP.sortTable = sortTable;

    // ---------- Меню действий «⋯» ----------
    function closeMenus(except) {
        document.querySelectorAll('details.action-menu[open]').forEach(function (d) { if (d !== except) { d.removeAttribute('open'); } });
    }
    document.addEventListener('toggle', function (e) {
        var d = e.target;
        if (!d || !d.classList || !d.classList.contains('action-menu') || !d.open) { return; }
        closeMenus(d);
        // Не помещается снизу — открываем вверх.
        d.classList.remove('up');
        var menu = d.querySelector('.menu');
        if (menu) {
            var r = menu.getBoundingClientRect();
            if (r.bottom > window.innerHeight - 8 && d.getBoundingClientRect().top > r.height + 16) { d.classList.add('up'); }
            var first = menu.querySelector('a, button');
            if (first && document.activeElement === d.querySelector('summary') && d._qpKeyboard) { first.focus(); }
        }
    }, true);
    document.addEventListener('keydown', function (e) {
        var s = e.target && e.target.closest ? e.target.closest('details.action-menu > summary') : null;
        if (s && (e.key === 'Enter' || e.key === ' ')) { s.parentElement._qpKeyboard = true; }
        if (e.key === 'Escape') {
            var open = document.querySelector('details.action-menu[open]');
            if (open) { open.removeAttribute('open'); var sm = open.querySelector('summary'); if (sm) { sm.focus(); } }
        }
        if ((e.key === 'ArrowDown' || e.key === 'ArrowUp') && e.target.closest && e.target.closest('details.action-menu[open] .menu')) {
            var items = Array.prototype.slice.call(e.target.closest('.menu').querySelectorAll('a, button'));
            var i = items.indexOf(document.activeElement);
            if (i >= 0) {
                e.preventDefault();
                items[(i + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length].focus();
            }
        }
    });
    document.addEventListener('click', function (e) {
        var inside = e.target.closest ? e.target.closest('details.action-menu') : null;
        closeMenus(inside);
        if (inside && e.target.closest('.menu a, .menu button[type=button]')) { inside.removeAttribute('open'); }
    });

    // ---------- Уведомления ----------
    var stack = document.querySelector('.toast-stack');
    function ensureStack() {
        if (!stack) {
            stack = document.createElement('div');
            stack.className = 'toast-stack';
            document.body.appendChild(stack);
        }
        return stack;
    }
    function dismiss(el) {
        if (!el || el._qpLeaving) { return; }
        el._qpLeaving = true;
        el.classList.add('leaving');
        setTimeout(function () { if (el.parentNode) { el.parentNode.removeChild(el); } }, 220);
    }
    function decorate(el) {
        if (el._qpToast) { return; }
        el._qpToast = true;
        var btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'toast-close';
        btn.setAttribute('aria-label', UI.close || '×');
        btn.innerHTML = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>';
        btn.addEventListener('click', function () { dismiss(el); });
        el.appendChild(btn);
        if (el.classList.contains('alert-success')) {
            var timer = setTimeout(function () { dismiss(el); }, 6000);
            // Пока мышь над уведомлением или фокус в нём — не убираем.
            el.addEventListener('mouseenter', function () { clearTimeout(timer); });
            el.addEventListener('focusin', function () { clearTimeout(timer); });
        }
    }
    if (stack) { Array.prototype.forEach.call(stack.children, decorate); }
    QP.toast = function (text, kind) {
        kind = kind === 'danger' || kind === 'warning' ? kind : 'success';
        var el = document.createElement('div');
        el.className = 'alert alert-' + kind;
        el.setAttribute('role', kind === 'danger' ? 'alert' : 'status');
        var span = document.createElement('span');
        span.textContent = text;
        el.appendChild(span);
        ensureStack().appendChild(el);
        decorate(el);
        return el;
    };

    // ---------- Дизайн-система 2.0 (этап 7.1): степпер, выпадающий фильтр, панель справа ----------
    // Степпер: <div class="ui-step" data-ui-step><button data-step="-1">…<input type="number" min max>…<button data-step="1">
    function stepSync(box) {
        var input = box.querySelector('input');
        if (!input) { return; }
        var v = Number(input.value) || 0;
        var min = input.min !== '' ? Number(input.min) : -Infinity;
        var max = input.max !== '' ? Number(input.max) : Infinity;
        Array.prototype.forEach.call(box.querySelectorAll('button[data-step]'), function (b) {
            var d = Number(b.getAttribute('data-step'));
            b.disabled = d < 0 ? v <= min : v >= max;
        });
    }
    document.addEventListener('click', function (e) {
        var b = e.target.closest ? e.target.closest('[data-ui-step] button[data-step]') : null;
        if (!b) { return; }
        var box = b.closest('[data-ui-step]');
        var input = box.querySelector('input');
        if (!input) { return; }
        var step = Number(input.step) > 0 ? Number(input.step) : 1;
        var v = (Number(input.value) || 0) + Number(b.getAttribute('data-step')) * step;
        if (input.min !== '') { v = Math.max(Number(input.min), v); }
        if (input.max !== '') { v = Math.min(Number(input.max), v); }
        input.value = String(v);
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.dispatchEvent(new Event('change', { bubbles: true }));
        stepSync(box);
    });
    document.addEventListener('input', function (e) {
        var box = e.target.closest ? e.target.closest('[data-ui-step]') : null;
        if (box) { stepSync(box); }
    });
    Array.prototype.forEach.call(document.querySelectorAll('[data-ui-step]'), stepSync);

    // Выпадающий фильтр <details class="ui-drop">: открыт один; клик вне и Escape закрывают; выбор пункта — тоже.
    function closeDrops(except) {
        Array.prototype.forEach.call(document.querySelectorAll('details.ui-drop[open]'), function (d) {
            if (d !== except) { d.open = false; }
        });
    }
    document.addEventListener('toggle', function (e) {
        var d = e.target;
        if (d && d.classList && d.classList.contains('ui-drop') && d.open) { closeDrops(d); }
    }, true);
    document.addEventListener('click', function (e) {
        var inside = e.target.closest ? e.target.closest('details.ui-drop') : null;
        closeDrops(inside);
        if (inside && e.target.closest('.ui-drop__menu a, .ui-drop__menu button')) { inside.open = false; }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') { return; }
        var open = document.querySelector('details.ui-drop[open]');
        if (open) {
            open.open = false;
            var s = open.querySelector('summary');
            if (s) { s.focus(); }
        }
    });

    // Панель справа: кнопка data-drawer-open="id" открывает .ui-drawer-scrim; «×» и щелчок по подложке закрывают
    // (Escape, фокус и ловушку Tab даёт dialog.js — он нажимает «×»).
    document.addEventListener('click', function (e) {
        var opener = e.target.closest ? e.target.closest('[data-drawer-open]') : null;
        if (opener) {
            var d = document.getElementById(opener.getAttribute('data-drawer-open'));
            if (d) { d.style.display = 'flex'; opener.setAttribute('aria-expanded', 'true'); }
            return;
        }
        var scrim = e.target.classList && e.target.classList.contains('ui-drawer-scrim') ? e.target : null;
        var close = e.target.closest ? e.target.closest('.ui-drawer-scrim .modal-close') : null;
        var box = scrim || (close && close.closest('.ui-drawer-scrim'));
        if (box) {
            box.style.display = 'none';
            Array.prototype.forEach.call(document.querySelectorAll('[data-drawer-open="' + box.id + '"]'), function (o) {
                o.setAttribute('aria-expanded', 'false');
            });
        }
    });
})();

// Вкладки-сегмент (этап 7.3, «Кто должен заплатить» на главной): <div class="ui-seg" role="tablist" data-seg-tabs>
// <button role="tab" aria-controls="id">…; панели role="tabpanel" с hidden. Стрелки ←/→ переходят по вкладкам.
(function () {
    'use strict';
    function select(list, tab, focus) {
        Array.prototype.forEach.call(list.querySelectorAll('[role="tab"]'), function (t) {
            var on = t === tab;
            t.setAttribute('aria-selected', on ? 'true' : 'false');
            t.classList.toggle('is-on', on);
            if (on) { t.removeAttribute('tabindex'); } else { t.setAttribute('tabindex', '-1'); }
            var panel = document.getElementById(t.getAttribute('aria-controls'));
            if (panel) { panel.hidden = !on; }
        });
        if (focus) { tab.focus(); }
    }
    Array.prototype.forEach.call(document.querySelectorAll('[data-seg-tabs]'), function (list) {
        list.addEventListener('click', function (e) {
            var tab = e.target.closest ? e.target.closest('[role="tab"]') : null;
            if (tab && list.contains(tab)) { select(list, tab, false); }
        });
        list.addEventListener('keydown', function (e) {
            if (e.key !== 'ArrowRight' && e.key !== 'ArrowLeft') { return; }
            var tabs = Array.prototype.slice.call(list.querySelectorAll('[role="tab"]'));
            var i = tabs.indexOf(document.activeElement);
            if (i < 0) { return; }
            e.preventDefault();
            var next = tabs[(i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
            select(list, next, true);
        });
    });
})();
