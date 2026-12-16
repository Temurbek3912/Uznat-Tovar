/**
 * Общий поиск: Ctrl+K (⌘K) на любой странице или кнопка [data-open-search]. Окно — #searchPalette в layout.php
 * (фокус, Tab-ловушку и Escape даёт dialog.js). Запрос — GET /search?q= (DashboardController::search):
 * клиенты, товары, чеки. ↓/↑ — выбор, Enter — открыть, Esc — закрыть. Тексты — app-data.search.
 * [data-open-search="pay"] (плитка «Принять платёж», этап 7.15) — только клиенты, ссылка /clients/ID#pay: карточка
 * сама открывает окно платежа (pay-modal.js), так платёж — два нажатия с главной.
 */
(function () {
    'use strict';
    var modal = document.getElementById('searchPalette');
    if (!modal) { return; }
    var input = document.getElementById('spInput');
    var list = document.getElementById('spResults');
    var APP = {};
    try { APP = JSON.parse(document.getElementById('app-data').textContent) || {}; } catch (e) { APP = {}; }
    var T = APP.search || {};
    var items = [];
    var active = -1;
    var timer = null;
    var seq = 0;
    var mode = '';
    var placeholder = input.getAttribute('placeholder') || '';

    function money(n) {
        var f = window.QP && QP.formatMoney ? QP.formatMoney(n) : String(Math.round(n));
        return f + ' ' + (T.currency || '');
    }
    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) { e.className = cls; }
        if (text != null) { e.textContent = text; }
        return e;
    }

    function open(how) {
        mode = how === 'pay' ? 'pay' : '';
        input.setAttribute('placeholder', mode === 'pay' && T.payPlaceholder ? T.payPlaceholder : placeholder);
        input.setAttribute('aria-label', input.getAttribute('placeholder'));
        modal.style.display = 'flex';
        input.value = '';
        render(null);
        setTimeout(function () { input.focus(); }, 0);
    }
    function close() { modal.style.display = 'none'; }
    function isOpen() { return modal.style.display !== 'none'; }

    function setActive(i) {
        active = i;
        items.forEach(function (it, k) {
            it.node.classList.toggle('active', k === i);
            it.node.setAttribute('aria-selected', k === i ? 'true' : 'false');
        });
        if (i >= 0 && items[i]) {
            input.setAttribute('aria-activedescendant', items[i].node.id);
            items[i].node.scrollIntoView({ block: 'nearest' });
        } else {
            input.removeAttribute('aria-activedescendant');
        }
    }

    function group(title, rows, make) {
        if (!rows || !rows.length) { return; }
        list.appendChild(el('div', 'sp-group', title));
        rows.forEach(function (r) {
            var a = make(r);
            a.id = 'sp-item-' + items.length;
            a.setAttribute('role', 'option');
            a.className = 'sp-item';
            var idx = items.length;
            a.addEventListener('mousemove', function () { if (active !== idx) { setActive(idx); } });
            items.push({ node: a, href: a.getAttribute('href') });
            list.appendChild(a);
        });
    }
    function row(href, title, sub, right) {
        var a = el('a');
        a.href = href;
        var main = el('span', 'sp-main');
        main.appendChild(el('span', 'sp-title', title));
        if (sub) { main.appendChild(el('span', 'sp-sub', sub)); }
        a.appendChild(main);
        if (right) { a.appendChild(right); }
        return a;
    }

    function render(data) {
        list.innerHTML = '';
        items = [];
        active = -1;
        input.removeAttribute('aria-activedescendant');
        if (data === null) {
            list.appendChild(el('p', 'sp-empty', (mode === 'pay' ? T.payHint : T.hint) || ''));
            input.setAttribute('aria-expanded', 'false');
            return;
        }
        group(T.clients, data.clients, function (c) {
            var right = null;
            if (Number(c.debt) > 0) { right = el('span', 'badge danger', (T.debt || '') + ' ' + money(Number(c.debt))); }
            return row('/clients/' + encodeURIComponent(c.id) + (mode === 'pay' ? '#pay' : ''), c.full_name, c.phone1 || '', right);
        });
        if (mode === 'pay') { data = { products: [], sales: [] }; }
        group(T.products, data.products, function (p) {
            var right = el('span', 'sp-right', money(Number(p.sale_price)));
            return row('/products?q=' + encodeURIComponent(p.barcode || p.model), p.model, (p.barcode || '') + ' · ' + (T.stock || '') + ' ' + p.qty_in_stock, right);
        });
        group(T.sales, data.sales, function (s) {
            var right = el('span', 'sp-right', money(Number(s.total_amount)));
            return row('/sales/' + encodeURIComponent(s.id) + '/receipt', s.receipt_number, (s.full_name || T.noClient || '') + ' · ' + String(s.created_at || '').slice(0, 16), right);
        });
        if (!items.length) {
            list.appendChild(el('p', 'sp-empty', T.nothing || ''));
        }
        input.setAttribute('aria-expanded', items.length ? 'true' : 'false');
        if (items.length) { setActive(0); }
    }

    function search() {
        var q = input.value.trim();
        if (q.length < 2) { render(null); return; }
        var my = ++seq;
        fetch('/search?q=' + encodeURIComponent(q), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { if (!r.ok) { throw new Error('http ' + r.status); } return r.json(); })
            .then(function (d) { if (my === seq && isOpen()) { render(d); } })
            .catch(function () {
                if (my !== seq) { return; }
                list.innerHTML = '';
                items = [];
                var p = el('p', 'sp-empty', T.failed || '');
                p.setAttribute('role', 'alert');
                list.appendChild(p);
            });
    }

    input.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(search, 180);
    });
    input.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown' && items.length) { e.preventDefault(); setActive((active + 1) % items.length); }
        else if (e.key === 'ArrowUp' && items.length) { e.preventDefault(); setActive((active - 1 + items.length) % items.length); }
        else if (e.key === 'Enter') {
            e.preventDefault();
            if (active >= 0 && items[active]) { window.location.href = items[active].href; }
        }
    });

    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && !e.altKey && !e.shiftKey && (e.key === 'k' || e.key === 'K' || e.code === 'KeyK')) {
            e.preventDefault();
            if (isOpen()) { input.focus(); input.select(); } else { open(''); }
        }
    });
    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('[data-open-search]') : null;
        if (btn) { e.preventDefault(); open(btn.getAttribute('data-open-search')); }
    });
    modal.addEventListener('click', function (e) { if (e.target === modal) { close(); } });
    modal.querySelector('.modal-close').addEventListener('click', close);
})();
