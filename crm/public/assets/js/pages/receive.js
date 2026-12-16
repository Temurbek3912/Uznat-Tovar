/**
 * «Товары → Приход» (этап 7.6, products/receive.php). Сканер или поиск (GET /products/receive/search) → строка
 * «было / пришло / станет»; тот же товар ещё раз — +1 в его строке. Закупка за штуку и сумма — только если сервер
 * прислал cost (право products.view_cost). Итог «N штук на сумму», «Напечатать N наклеек», «Провести приход».
 * Сканер вводит код и Enter: при точном совпадении штрихкода товар добавляется сразу. F2 — в поле поиска.
 */
(function () {
    'use strict';
    var D = JSON.parse(document.getElementById('receive-data').textContent);
    var form = document.getElementById('receiveForm');
    var input = document.getElementById('rcvSearch');
    var box = document.getElementById('rcvResults');
    var body = document.getElementById('rcvBody');
    var empty = document.getElementById('rcvEmpty');
    var submit = document.getElementById('rcvSubmit');
    // ui.js (window.QP) подключается после скрипта страницы — берём его функции в момент вызова.
    function fmt(n) { return window.QP && QP.formatMoney ? QP.formatMoney(n) : String(Math.round(n)); }
    function parse(s) { return window.QP && QP.parseMoney ? QP.parseMoney(s) : (Number(String(s).replace(/\s/g, '').replace(',', '.')) || 0); }
    var rows = {};    // «товар:размер» → {tr, p, base, qty, will, cost, sum}; размер 0 — товар без размеров (7.17)
    var seq = 0;
    var found = [];
    var active = -1;
    var gen = 0;
    var timer = null;

    function el(tag, cls, text) {
        var e = document.createElement(tag);
        if (cls) { e.className = cls; }
        if (text != null) { e.textContent = text; }
        return e;
    }
    function svgUse(name) {
        // Значки −/+/× — простые символы, чтобы не тянуть SVG в скрипт.
        return name === 'minus' ? '−' : name === 'plus' ? '+' : '×';
    }

    function totals() {
        var qty = 0, money = 0, n = 0;
        Object.keys(rows).forEach(function (id) {
            var r = rows[id];
            var q = Math.max(0, Number(r.qty.value) || 0);
            qty += q;
            n++;
            r.will.textContent = String(r.base + q);
            if (r.cost) {
                var line = q * parse(r.cost.value);
                r.sum.textContent = fmt(line);
                money += line;
            }
        });
        document.getElementById('rcvSumLabel').textContent = D.sumQty.replace('{n}', qty);
        var m = document.getElementById('rcvSumMoney');
        if (m) { m.textContent = fmt(money); }
        var pr = document.getElementById('rcvPrint');
        if (pr) { pr.textContent = D.printN.replace('{n}', qty); }
        empty.hidden = n > 0;
        submit.disabled = qty <= 0;
    }

    function rowKey(p, v) { return String(p.id) + ':' + (v ? v.id : 0); }

    /**
     * Товар с размерами (этап 7.17) — строка на каждый размер: «было» и «станет» у каждого свои. Сканировали
     * штрихкод размера (pick_variant) — у этого размера сразу 1, остальные с нулём, их можно не заполнять.
     */
    function addRow(p) {
        var vs = p.variants || [];
        if (!vs.length) { addOneRow(p, null, 1); return; }
        var target = Number(p.pick_variant || 0);
        vs.forEach(function (v) { addOneRow(p, v, target && Number(v.id) === target ? 1 : 0); });
    }

    function addOneRow(p, v, startQty) {
        var key = rowKey(p, v);
        if (rows[key]) {
            if (startQty > 0) {
                rows[key].qty.value = String((Number(rows[key].qty.value) || 0) + startQty);
                rows[key].tr.classList.remove('just-added');
                void rows[key].tr.offsetWidth;
                rows[key].tr.classList.add('just-added');
                totals();
            }
            return;
        }
        var base = v ? Number(v.qty) : Number(p.qty);
        var title = v ? p.model + ' · ' + v.name : p.model;
        var i = seq++;
        var tr = el('tr', 'just-added');
        tr.setAttribute('data-rcv-id', key);
        tr.setAttribute('data-rcv-product', p.id);
        if (v) { tr.setAttribute('data-rcv-variant', v.id); }

        var tdName = el('td');
        var wrap = el('div', 'gd-name');
        if (p.thumb) {
            var img = el('img', 'gd-thumb');
            img.src = p.thumb; img.alt = '';
            wrap.appendChild(img);
        } else {
            var ini = el('span', 'gd-thumb gd-ini c-' + (p.color || 'goods'), p.ini);
            ini.setAttribute('aria-hidden', 'true');
            wrap.appendChild(ini);
        }
        var txt = el('div');
        var name = el('b', '', p.model);
        txt.appendChild(name);
        if (v) { txt.appendChild(el('span', 'gd-vsize gd-vsize--row', v.name)); }
        var meta = [p.cat, v ? '' : p.sizes, p.barcode].filter(Boolean).join(' · ');
        var small = el('small', 'gd-meta', meta);
        if (p.wh > 0) { small.appendChild(el('span', 'ui-chip ui-chip--sm ui-chip--info', D.wh.replace('{n}', p.wh))); }
        txt.appendChild(small);
        wrap.appendChild(txt);
        tdName.appendChild(wrap);
        var hid = el('input');
        hid.type = 'hidden'; hid.name = 'items[' + i + '][id]'; hid.value = p.id;
        tdName.appendChild(hid);
        if (v) {
            var hidV = el('input');
            hidV.type = 'hidden'; hidV.name = 'items[' + i + '][variant_id]'; hidV.value = v.id;
            tdName.appendChild(hidV);
        }
        tr.appendChild(tdName);

        tr.appendChild(el('td', 'num', String(base)));

        var tdQty = el('td');
        var step = el('div', 'ui-step ui-step--sm');
        step.setAttribute('data-ui-step', '');
        var minus = el('button', '', svgUse('minus'));
        minus.type = 'button'; minus.setAttribute('data-step', '-1'); minus.setAttribute('aria-label', D.minus);
        var qty = el('input');
        qty.type = 'number'; qty.name = 'items[' + i + '][qty]'; qty.min = v ? '0' : '1'; qty.max = '100000';
        qty.value = String(startQty);
        qty.setAttribute('aria-label', D.qtyLabel + ': ' + title);
        var plus = el('button', '', svgUse('plus'));
        plus.type = 'button'; plus.setAttribute('data-step', '1'); plus.setAttribute('aria-label', D.plus);
        step.appendChild(minus); step.appendChild(qty); step.appendChild(plus);
        tdQty.appendChild(step);
        tr.appendChild(tdQty);

        var will = el('td', 'num rcv-will');
        tr.appendChild(will);

        var cost = null, sum = null;
        if (D.canCost && p.cost !== undefined) {
            var tdCost = el('td', 'num');
            cost = el('input', 'rcv-cost');
            cost.type = 'text'; cost.name = 'items[' + i + '][cost]'; cost.setAttribute('inputmode', 'decimal');
            cost.setAttribute('data-money', '');
            cost.setAttribute('aria-label', D.costLabel + ': ' + title);
            cost.value = p.cost > 0 ? fmt(p.cost) : '';
            tdCost.appendChild(cost);
            tr.appendChild(tdCost);
            sum = el('td', 'num rcv-line money');
            tr.appendChild(sum);
        }

        var tdDel = el('td');
        var del = el('button', 'ui-btn ui-btn--sm ui-btn--icon ui-btn--ghost', svgUse('x'));
        del.type = 'button';
        del.setAttribute('aria-label', D.remove + ': ' + title);
        del.title = D.remove;
        del.addEventListener('click', function () {
            tr.parentNode.removeChild(tr);
            delete rows[key];
            totals();
            input.focus();
        });
        tdDel.appendChild(del);
        tr.appendChild(tdDel);

        body.insertBefore(tr, empty.nextSibling);
        rows[key] = { tr: tr, p: p, base: base, qty: qty, will: will, cost: cost, sum: sum };
        if (window.QP && QP.initMoney) { QP.initMoney(tr); }
        minus.disabled = Number(qty.value) <= Number(qty.min);
        totals();
    }

    // ---- Поиск ----
    function closeBox() { box.style.display = 'none'; box.innerHTML = ''; found = []; active = -1; }
    function setActive(i) {
        active = i;
        Array.prototype.forEach.call(box.children, function (c, k) {
            c.classList.toggle('active', k === i);
            c.setAttribute('aria-selected', k === i ? 'true' : 'false');
        });
    }
    function render(items) {
        box.innerHTML = '';
        found = items;
        active = -1;
        if (!items.length) {
            var none = el('div', 'item muted', D.nothing);
            none.setAttribute('role', 'alert');
            box.appendChild(none);
            box.style.display = 'block';
            return;
        }
        items.forEach(function (p, k) {
            var div = el('div', 'item rcv-item');
            div.setAttribute('role', 'option');
            div.appendChild(el('b', '', p.model));
            var sizes = (p.variants || []).map(function (v) { return v.name + ' · ' + v.qty; }).join(', ');
            div.appendChild(el('span', 'muted', [p.cat, sizes || p.sizes, p.barcode].filter(Boolean).join(' · ') + ' · ' + p.qty));
            div.addEventListener('click', function () { pick(k); });
            box.appendChild(div);
        });
        box.style.display = 'block';
    }
    function pick(k) {
        var p = found[k];
        if (!p) { return; }
        gen++;
        addRow(p);
        closeBox();
        input.value = '';
        input.focus();
    }
    function search(q, thenExact) {
        var g = ++gen;
        fetch('/products/receive/search?q=' + encodeURIComponent(q), { credentials: 'same-origin' })
            .then(function (r) { if (!r.ok) { throw new Error(String(r.status)); } return r.json(); })
            .then(function (items) {
                if (g !== gen) { return; }
                // Сканер: код совпал с штрихкодом одного товара — добавляем сразу.
                if (thenExact && items.length && items[0].barcode === q) {
                    found = items;
                    pick(0);
                    return;
                }
                render(items);
            })
            .catch(function () { if (g === gen) { render([]); } });
    }
    input.addEventListener('input', function () {
        clearTimeout(timer);
        var q = input.value.trim();
        if (q.length < 2) { gen++; closeBox(); return; }
        timer = setTimeout(function () { search(q, false); }, 220);
    });
    input.addEventListener('keydown', function (e) {
        if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
            if (!found.length) { return; }
            e.preventDefault();
            var n = e.key === 'ArrowDown' ? active + 1 : active - 1;
            setActive(n >= found.length ? 0 : n < 0 ? found.length - 1 : n);
        } else if (e.key === 'Escape') {
            closeBox();
        } else if (e.key === 'Enter') {
            e.preventDefault();   // Enter сканера не отправляет приход
            clearTimeout(timer);
            if (active >= 0) { pick(active); return; }
            var q = input.value.trim();
            if (q) { search(q, true); }
        }
    });
    document.addEventListener('click', function (e) {
        if (!e.target.closest('.rcv-scan')) { closeBox(); }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'F2') { e.preventDefault(); e.stopImmediatePropagation(); input.focus(); input.select(); }
    }, true);
    form.addEventListener('input', function (e) {
        if (e.target.closest('#rcvBody')) { totals(); }
    });
    form.addEventListener('change', function (e) {
        if (e.target.closest('#rcvBody')) { totals(); }
    });
    // Enter в поле количества/закупки не отправляет форму случайно — только кнопка «Провести приход».
    form.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && e.target.closest('#rcvBody')) { e.preventDefault(); }
    });

    function start() {
        (D.preload || []).forEach(addRow);
        totals();
    }
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
