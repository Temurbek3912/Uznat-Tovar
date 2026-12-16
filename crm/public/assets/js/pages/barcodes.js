/**
 * «Штрихкоды» (этап 7.11, barcodes/index.php): фильтры, галочки, число наклеек, предпросмотр и итог.
 *
 * Данные — #bc-data: items [{id, name, code, price, qty, cat, catName, sizes, age}], preset {id: n|null} (что выбрать
 * сразу: ?pick / ?receipt / ?move), sizes (таблица LabelSettings::SIZES), max (500), gap (мм между наклейками).
 * Число наклеек: «по остатку» (остаток, но не меньше 1), «по 1», «вручную» (степпер; изменение степпера само
 * включает «вручную»). Выбор и режим живут в sessionStorage — «Назад» с печатной страницы их не теряет.
 * Размер и «что печатать» сохраняются в настройках магазина (POST /barcodes/settings) сразу при изменении.
 */
(function () {
    var el = document.getElementById('bc-data');
    if (!el) { return; }
    var data = JSON.parse(el.textContent);
    var KEY = 'qarz.barcodes';
    var byId = {};
    data.items.forEach(function (it) { byId[it.id] = it; });

    var tiles = Array.prototype.slice.call(document.querySelectorAll('.bc-tile'));
    var tileById = {};
    tiles.forEach(function (t) { tileById[t.getAttribute('data-id')] = t; });

    var state = { sel: {}, mode: 'stock' };
    var filters = { q: '', cat: '', came: '', stock: '', nocode: false };
    var form = document.getElementById('bcPrintForm');
    var preview = document.getElementById('bcPreview');

    function hasCode(id) { return byId[id] && byId[id].code !== ''; }
    function auto(id) { return state.mode === 'one' ? 1 : Math.max(1, byId[id].qty); }
    function countFor(id) {
        if (state.mode === 'manual' && state.sel[id] != null) { return state.sel[id]; }
        return auto(id);
    }

    function load() {
        if (data.preset) {
            var manual = false;
            Object.keys(data.preset).forEach(function (id) {
                if (!hasCode(id)) { return; }
                var n = data.preset[id];
                state.sel[id] = n;
                if (n != null) { manual = true; }
            });
            state.mode = manual ? 'manual' : 'stock';
            if (manual) {
                Object.keys(state.sel).forEach(function (id) { if (state.sel[id] == null) { state.sel[id] = auto(id); } });
            }
            return;
        }
        try {
            var saved = JSON.parse(window.sessionStorage.getItem(KEY) || 'null');
            if (saved && saved.sel) {
                Object.keys(saved.sel).forEach(function (id) { if (hasCode(id)) { state.sel[id] = saved.sel[id]; } });
                state.mode = ['stock', 'one', 'manual'].indexOf(saved.mode) !== -1 ? saved.mode : 'stock';
            }
        } catch (e) { /* без сохранённого выбора */ }
    }
    function save() {
        try { window.sessionStorage.setItem(KEY, JSON.stringify(state)); } catch (e) { /* приватный режим */ }
    }

    function fill(tpl, map) {
        return tpl.replace(/\{(\w+)\}/g, function (m, k) { return map[k] != null ? map[k] : m; });
    }

    function visible(it) {
        var q = filters.q;
        if (q && it.name.toLowerCase().indexOf(q) === -1 && it.code.toLowerCase().indexOf(q) !== 0) { return false; }
        if (filters.cat !== '' && String(it.cat) !== filters.cat) { return false; }
        if (filters.came === 'today' && it.age > 0) { return false; }
        if (filters.came === 'week' && it.age > 6) { return false; }
        if (filters.stock === 'yes' && it.qty <= 0) { return false; }
        if (filters.stock === 'out' && it.qty > 0) { return false; }
        if (filters.nocode && it.code !== '') { return false; }
        return true;
    }

    function size() { var r = form.querySelector('input[name=size]:checked'); return r ? r.value : '50x30'; }
    function fields() {
        return Array.prototype.map.call(form.querySelectorAll('input[name="f[]"]:checked'), function (c) { return c.value; });
    }

    function render() {
        var shown = 0;
        var goods = 0;
        var labels = 0;
        var visibleWithCode = 0;
        var visibleChecked = 0;
        tiles.forEach(function (t) {
            var id = t.getAttribute('data-id');
            var it = byId[id];
            var on = Object.prototype.hasOwnProperty.call(state.sel, id);
            var show = visible(it);
            t.hidden = !show;
            if (show) {
                shown++;
                if (it.code !== '') { visibleWithCode++; if (on) { visibleChecked++; } }
            }
            t.classList.toggle('is-on', on);
            var box = t.querySelector('input[data-pick]');
            if (box) { box.checked = on; }
            var n = t.querySelector('input[data-n]');
            if (n && document.activeElement !== n) { n.value = String(on ? countFor(id) : auto(id)); }
            if (on) { goods++; labels += countFor(id); }
        });
        var nothing = document.getElementById('bcNothing');
        if (nothing) { nothing.hidden = shown > 0; }
        var all = document.getElementById('bcAll');
        if (all) {
            all.checked = visibleWithCode > 0 && visibleChecked === visibleWithCode;
            all.indeterminate = visibleChecked > 0 && visibleChecked < visibleWithCode;
            all.disabled = visibleWithCode === 0;
        }
        Array.prototype.forEach.call(document.querySelectorAll('[data-mode]'), function (b) {
            b.setAttribute('aria-pressed', b.getAttribute('data-mode') === state.mode ? 'true' : 'false');
        });

        var spec = data.sizes[size()];
        var tape = labels * (spec.h + data.gap) / 1000;
        document.getElementById('bcSum').textContent = fill(data.txt.sum, { n: goods, m: labels });
        document.getElementById('bcSumGoods').textContent = String(goods);
        document.getElementById('bcSumLabels').textContent = String(labels);
        document.getElementById('bcSumTape').textContent = tape.toFixed(1).replace('.', ',') + ' ' + data.txt.m;
        var over = labels > data.max;
        document.getElementById('bcLimit').hidden = !over;
        document.getElementById('bcPrint').disabled = labels === 0 || over;
        var fl = document.getElementById('bcFloatPrint');
        if (fl) {
            fl.disabled = labels === 0 || over;
            document.getElementById('bcFloatSum').textContent = fill(data.txt.sum, { n: goods, m: labels });
        }

        var steps = document.querySelectorAll('[data-bc-step]');
        steps[0].classList.toggle('is-done', goods > 0);
        steps[0].classList.toggle('is-cur', goods === 0);
        steps[1].classList.toggle('is-cur', goods > 0);
        document.querySelector('[data-bc-sub="1"]').textContent = fill(data.txt.goods, { n: goods, m: data.items.filter(function (i) { return i.code !== ''; }).length });
        document.querySelector('[data-bc-sub="2"]').textContent = fill(data.txt.label, { size: spec.w + ' × ' + spec.h });
        document.querySelector('[data-bc-sub="3"]').textContent = fill(data.txt.print, { n: labels });
        save();
    }

    // ---- Предпросмотр: первая отмеченная (иначе образец) в выбранном размере и с выбранными полями ----
    var previewKey = '';
    function renderPreview() {
        if (!preview || !window.LabelKit) { return; }
        var firstId = null;
        tiles.some(function (t) { var id = t.getAttribute('data-id'); if (state.sel[id] !== undefined) { firstId = id; return true; } return false; });
        var it = firstId ? byId[firstId] : null;
        var l = it ? { name: it.name, code: it.code, price: it.price, category: it.catName, sizes: it.sizes } : data.sample;
        var sz = size();
        var fs = fields();
        var key = JSON.stringify([l, sz, fs]);
        if (key === previewKey) { return; }
        previewKey = key;
        var spec = data.sizes[sz];
        var vars = window.LabelKit.vars(spec, fs);
        Object.keys(vars).forEach(function (k) { preview.style.setProperty(k, vars[k]); });
        preview.setAttribute('data-module', String(spec.module));
        preview.setAttribute('data-name-min', String(spec.name_min));
        preview.className = 'lbl-sheet bc-preview' + fs.map(function (f) { return ' f-' + f; }).join('');
        preview.style.zoom = String(Math.min(1.5, 270 / (spec.w * window.LabelKit.PX_MM)).toFixed(3));
        var lbl = preview.querySelector('.lbl');
        lbl.setAttribute('data-code', l.code);
        lbl.classList.remove('is-nocode');
        lbl.querySelector('.lbl__name span').textContent = l.name;
        lbl.querySelector('.lbl__name span').style.fontSize = '';
        lbl.querySelector('.lbl__cat').textContent = l.category || '';
        lbl.querySelector('.lbl__size').textContent = l.sizes || '';
        lbl.querySelector('.lbl__price b').textContent = l.price;
        window.LabelKit.paint(preview);
    }

    function refresh() { render(); renderPreview(); }

    function toggle(id, on) {
        if (!hasCode(id)) { return; }
        if (on) { state.sel[id] = state.mode === 'manual' ? auto(id) : null; } else { delete state.sel[id]; }
    }

    // ---- События ----
    document.addEventListener('change', function (e) {
        var t = e.target;
        if (t.matches('input[data-pick]')) { toggle(t.value, t.checked); refresh(); return; }
        if (t.id === 'bcAll') {
            tiles.forEach(function (tile) { if (!tile.hidden) { toggle(tile.getAttribute('data-id'), t.checked); } });
            refresh();
            return;
        }
        if (t.form === form && (t.name === 'size' || t.name === 'f[]')) {
            refresh();
            saveSettings();
        }
    });
    document.addEventListener('input', function (e) {
        var t = e.target;
        if (t.id === 'bcSearch') { filters.q = t.value.trim().toLowerCase(); render(); return; }
        if (t.matches('input[data-n]')) {
            var id = t.closest('.bc-tile').getAttribute('data-id');
            var n = Math.max(0, Math.min(data.max, Math.floor(Number(t.value) || 0)));
            if (state.mode !== 'manual') {
                Object.keys(state.sel).forEach(function (k) { state.sel[k] = countFor(k); });
                state.mode = 'manual';
            }
            if (n > 0) { state.sel[id] = n; } else { delete state.sel[id]; }
            refresh();
        }
    });
    document.addEventListener('click', function (e) {
        var t = e.target;
        var mode = t.closest('[data-mode]');
        if (mode) {
            var m = mode.getAttribute('data-mode');
            if (m === 'manual' && state.mode !== 'manual') {
                Object.keys(state.sel).forEach(function (k) { state.sel[k] = countFor(k); });
            }
            state.mode = m;
            refresh();
            return;
        }
        var opt = t.closest('.ui-drop[data-f] .ui-drop__menu button');
        if (opt) {
            var drop = opt.closest('.ui-drop');
            var key = drop.getAttribute('data-f');
            filters[key] = opt.getAttribute('data-v');
            Array.prototype.forEach.call(drop.querySelectorAll('.ui-drop__menu button'), function (b) { b.classList.toggle('is-on', b === opt); });
            drop.querySelector('[data-f-label]').textContent = opt.textContent;
            drop.classList.toggle('is-on', filters[key] !== '');
            render();
            return;
        }
        var nc = t.closest('[data-f-nocode]');
        if (nc) {
            filters.nocode = !filters.nocode;
            nc.setAttribute('aria-pressed', filters.nocode ? 'true' : 'false');
            nc.classList.toggle('is-on', filters.nocode);
            render();
            return;
        }
        if (t.closest('#bcClear')) { state.sel = {}; refresh(); return; }
        // Щелчок по плитке (не по полю, кнопке или ссылке) — та же галочка.
        var tile = t.closest('.bc-tile');
        if (tile && !t.closest('input, button, a, label, form, .ui-step')) {
            var box = tile.querySelector('input[data-pick]');
            if (box && !box.disabled) { box.checked = !box.checked; toggle(box.value, box.checked); refresh(); }
        }
    });

    form.addEventListener('submit', function (e) {
        var holder = document.getElementById('bcPicked');
        holder.textContent = '';
        var total = 0;
        tiles.forEach(function (t) {
            var id = t.getAttribute('data-id');
            if (state.sel[id] === undefined) { return; }
            var n = countFor(id);
            if (n <= 0) { return; }
            total += n;
            var inp = document.createElement('input');
            inp.type = 'hidden';
            inp.name = 'p[' + id + ']';
            inp.value = String(n);
            holder.appendChild(inp);
        });
        if (total === 0 || total > data.max) { e.preventDefault(); }
    });

    var saveTimer = null;
    function saveSettings() {
        window.clearTimeout(saveTimer);
        saveTimer = window.setTimeout(function () {
            var body = new FormData();
            body.append('_csrf', data.csrf);
            body.append('size', size());
            fields().forEach(function (f) { body.append('f[]', f); });
            fetch('/barcodes/settings', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
                .catch(function () { /* не сохранилось — в этот раз печать всё равно в выбранном размере */ });
        }, 250);
    }

    load();
    refresh();
    // Пришли из прихода / перемещения / карточки товара — отмеченные плитки сразу видно.
    if (data.preset) {
        var firstOn = document.querySelector('.bc-tile.is-on');
        if (firstOn && firstOn.scrollIntoView && firstOn.getBoundingClientRect().top > window.innerHeight) { firstOn.scrollIntoView({ block: 'center' }); }
    }
})();
