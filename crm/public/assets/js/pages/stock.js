/**
 * «Товары → Склад» (этап 7.7, products/stock.php). Галочка у товара — он в панели «Переместить» справа;
 * направление «Магазин → Склад» / «Склад → Магазин»; «сколько» не больше, чем есть там, откуда переносим;
 * подпись «склад 6 → 3 · магазин 1 → 4» и кнопка «Переместить N шт. в магазин». Проверяет всё равно сервер.
 */
(function () {
    'use strict';
    var D = JSON.parse(document.getElementById('stock-data').textContent);
    var form = document.getElementById('stockForm');
    var picked = document.getElementById('stPicked');
    var submit = document.getElementById('stSubmit');
    if (!form || !picked || !submit) { return; }
    var rows = Array.prototype.slice.call(form.querySelectorAll('[data-stock-row]'));
    var syncing = false;

    function dir() {
        var r = form.querySelector('input[name="to"]:checked');
        return r ? r.value : 'shop';
    }
    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) { e.className = cls; }
        if (text != null) { e.textContent = text; }
        return e;
    }
    function fill(tpl, map) {
        return tpl.replace(/\{(\w+)\}/g, function (m, k) { return map[k] != null ? String(map[k]) : m; });
    }
    function parts(tr) {
        return { box: tr.querySelector('input[type="checkbox"]'), qty: tr.querySelector('input[type="number"]'),
            shop: Number(tr.getAttribute('data-shop')) || 0, wh: Number(tr.getAttribute('data-wh')) || 0 };
    }

    function update() {
        var toShop = dir() === 'shop';
        var total = 0;
        picked.innerHTML = '';
        rows.forEach(function (tr) {
            var p = parts(tr);
            if (!p.box || !p.qty) { return; }
            var have = toShop ? p.wh : p.shop;
            var off = have <= 0;
            p.box.disabled = off;
            p.qty.disabled = off;
            if (off) { p.box.checked = false; }
            tr.classList.toggle('is-off', off);
            p.qty.max = String(Math.max(1, have));
            var n = Math.floor(Number(p.qty.value) || 0);
            if (n < 1) { n = 1; }
            if (have > 0 && n > have) { n = have; }
            if (String(n) !== p.qty.value) { p.qty.value = String(n); }
            syncing = true;
            p.qty.dispatchEvent(new Event('input', { bubbles: true }));   // ui.js обновит кнопки −/+
            syncing = false;
            tr.classList.toggle('is-sel', p.box.checked);
            if (!p.box.checked) { return; }
            total += n;
            var s2 = toShop ? p.shop + n : p.shop - n;
            var w2 = toShop ? p.wh - n : p.wh + n;
            var li = el('div', 'st-mv');
            var txt = el('span', 'st-mv__t');
            txt.appendChild(el('b', null, tr.getAttribute('data-name') || ''));
            txt.appendChild(el('small', null, fill(D.line, { wh1: p.wh, wh2: w2, s1: p.shop, s2: s2 })));
            li.appendChild(txt);
            li.appendChild(el('b', 'st-mv__n', n + ' ' + D.pcs));
            picked.appendChild(li);
        });
        if (!total) {
            picked.appendChild(el('p', 'st-hint', D.hint));
        }
        submit.disabled = total === 0;
        form.classList.toggle('has-pick', total > 0);   // на телефоне кнопка «Переместить» прилипает к низу экрана
        submit.querySelector('span').textContent = total ? fill(toShop ? D.submitShop : D.submitWh, { n: total }) : D.submit;
    }

    form.addEventListener('change', function (e) {
        if (e.target.matches('input[type="number"]') && !syncing) {
            var tr = e.target.closest('[data-stock-row]');
            var box = tr && tr.querySelector('input[type="checkbox"]');
            if (box && !box.disabled) { box.checked = true; }
        }
        update();
    });
    form.addEventListener('input', function (e) {
        if (syncing || !e.target.matches('input[type="number"]')) { return; }
        var tr = e.target.closest('[data-stock-row]');
        var box = tr && tr.querySelector('input[type="checkbox"]');
        if (box && !box.disabled && !box.checked) { box.checked = true; }
        update();
    });
    // Щелчок по строке (не по кнопкам и полю) — отметить товар: на телефоне маленькая галочка неудобна.
    form.addEventListener('click', function (e) {
        var tr = e.target.closest('[data-stock-row]');
        if (!tr || e.target.closest('input, button, a, label')) { return; }
        var box = tr.querySelector('input[type="checkbox"]');
        if (box && !box.disabled) { box.checked = !box.checked; update(); }
    });
    update();
})();
