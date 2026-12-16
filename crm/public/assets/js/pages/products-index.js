/**
 * «Товары» (этап 7.6, products/index.php): панель «Новый товар» справа. Открывается кнопкой data-drawer-open (ui.js)
 * или сразу (?new=1, ошибка на сервере — data-open-now). Здесь: превью фото (файл или камера), размеры с количеством
 * (S·2, M·3 → остаток 5), «+ новая категория» (POST /categories/quick), штрихкод «создать сам / есть на бирке»,
 * «Сразу напечатать N наклеек». Тексты — #products-data.
 */
(function () {
    'use strict';
    var drawer = document.getElementById('productDrawer');
    if (!drawer) { return; }
    var M = JSON.parse(document.getElementById('products-data').textContent);
    var form = document.getElementById('productForm');
    var pick = document.getElementById('sizesPick');
    var qtyField = document.getElementById('qtyField');
    var qtyInput = qtyField.querySelector('input');
    var hint = document.getElementById('sizesHint');
    var printLabel = document.getElementById('printLabel');
    var fileInput = document.getElementById('productPhoto');
    var preview = document.getElementById('productPhotoPreview');

    function openDrawer() {
        drawer.style.display = 'flex';
        Array.prototype.forEach.call(document.querySelectorAll('[data-drawer-open="productDrawer"]'), function (o) { o.setAttribute('aria-expanded', 'true'); });
        var first = form.querySelector('input[name=model]');
        if (first) { setTimeout(function () { first.focus(); }, 30); }
    }
    function closeDrawer() {
        var x = drawer.querySelector('.modal-close');
        if (x) { x.click(); }
    }

    // ---- Размеры ----
    function sizesTotal() {
        var total = 0, any = false;
        Array.prototype.forEach.call(pick.querySelectorAll('[data-size].is-on input[type=number]'), function (i) {
            any = true;
            total += Math.max(0, Number(i.value) || 0);
        });
        return any ? total : null;
    }
    function sync() {
        var t = sizesTotal();
        qtyField.hidden = t !== null;
        qtyInput.disabled = t !== null;
        hint.textContent = t === null ? M.sizesHint : M.sizeTotal.replace('{n}', t);
        var n = t === null ? Math.max(0, Number(qtyInput.value) || 0) : t;
        if (printLabel) { printLabel.textContent = M.printN.replace('{n}', n); }
    }
    function toggle(box, on) {
        var input = box.querySelector('input[type=number]');
        box.classList.toggle('is-on', on);
        box.querySelector('button').setAttribute('aria-pressed', on ? 'true' : 'false');
        input.hidden = !on;
        if (on && !(Number(input.value) > 0)) { input.value = '1'; }
        if (!on) { input.value = '0'; }
        if (on) { input.focus(); input.select(); }
        sync();
    }
    pick.addEventListener('click', function (e) {
        var b = e.target.closest('[data-size] > button');
        if (b) { var box = b.parentNode; toggle(box, !box.classList.contains('is-on')); }
    });
    pick.addEventListener('input', function (e) {
        if (e.target.type === 'number') {
            var box = e.target.closest('[data-size]');
            if (box && Number(e.target.value) <= 0 && e.target.value !== '') { toggle(box, false); return; }
            sync();
        }
    });
    qtyInput.addEventListener('input', sync);
    document.getElementById('sizeAdd').addEventListener('click', function () {
        var name = (window.prompt(M.sizePrompt) || '').replace(/[\s,]+/g, ' ').trim().slice(0, 12);
        if (!name) { return; }
        var exists = Array.prototype.some.call(pick.querySelectorAll('[data-size] > button'), function (b) { return b.textContent.toUpperCase() === name.toUpperCase(); });
        if (exists) { return; }
        var box = document.createElement('span');
        box.className = 'gd-size';
        box.setAttribute('data-size', '');
        var b = document.createElement('button');
        b.type = 'button';
        b.textContent = name;
        b.setAttribute('aria-pressed', 'false');
        var h = document.createElement('input');
        h.type = 'hidden'; h.name = 'size_name[]'; h.value = name;
        var n = document.createElement('input');
        n.type = 'number'; n.name = 'size_qty[]'; n.min = '0'; n.max = '10000'; n.value = '0'; n.hidden = true;
        n.setAttribute('aria-label', M.sizeQty.replace('{size}', name));
        box.appendChild(b); box.appendChild(h); box.appendChild(n);
        pick.insertBefore(box, document.getElementById('sizeAdd'));
        toggle(box, true);
    });

    // ---- Штрихкод: «создать сам» / «есть на бирке» (сканер печатает код в поле и жмёт Enter — форму не отправляем) ----
    function showCode() {
        var mode = (form.querySelector('input[name=barcode_mode]:checked') || {}).value || 'auto';
        Array.prototype.forEach.call(form.querySelectorAll('[data-code-pane]'), function (p) { p.hidden = p.getAttribute('data-code-pane') !== mode; });
        var code = document.getElementById('productBarcode');
        code.required = mode === 'tag';
        if (mode === 'tag') { code.focus(); }
    }
    form.addEventListener('change', function (e) {
        if (e.target.name === 'barcode_mode') { showCode(); }
        if (e.target === fileInput && fileInput.files && fileInput.files[0]) {
            preview.innerHTML = '';
            var img = document.createElement('img');
            img.alt = '';
            img.src = URL.createObjectURL(fileInput.files[0]);
            preview.appendChild(img);
            document.getElementById('productPhotoTitle').textContent = M.photoOk;
        }
    });
    document.getElementById('productBarcode').addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); }
    });

    // ---- «+ новая категория» прямо из списка ----
    var newBtn = form.querySelector('[data-new-cat]');
    var newBox = document.getElementById('newCatBox');
    var newName = document.getElementById('newCatName');
    var newMsg = document.getElementById('newCatMsg');
    var select = document.getElementById('productCat');
    newBtn.addEventListener('click', function () {
        newBox.hidden = !newBox.hidden;
        newBtn.setAttribute('aria-expanded', newBox.hidden ? 'false' : 'true');
        if (!newBox.hidden) { newName.focus(); }
    });
    function addCategory() {
        var name = newName.value.trim();
        if (!name) { newName.focus(); return; }
        var body = new URLSearchParams();
        body.set('_csrf', form.querySelector('input[name=_csrf]').value);
        body.set('name', name);
        fetch('/categories/quick', { method: 'POST', body: body, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json().then(function (j) { return { status: r.status, j: j }; }); })
            .then(function (res) {
                var cat = res.j && res.j.category;
                if (!cat) { throw new Error(res.j && res.j.error || ''); }
                var opt = select.querySelector('option[value="' + cat.id + '"]');
                if (!opt) {
                    opt = document.createElement('option');
                    opt.value = cat.id;
                    opt.textContent = cat.name;
                    select.appendChild(opt);
                }
                select.value = String(cat.id);
                newName.value = '';
                newBox.hidden = true;
                newBtn.setAttribute('aria-expanded', 'false');
                newMsg.hidden = false;
                newMsg.textContent = res.status === 409 ? M.catExists : M.catAdded.replace('{name}', cat.name);
                select.focus();
            })
            .catch(function (err) {
                newMsg.hidden = false;
                newMsg.textContent = (err && err.message) || M.catFail;
            });
    }
    document.getElementById('newCatAdd').addEventListener('click', addCategory);
    newName.addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); addCategory(); } });

    // ---- Прочее ----
    form.querySelector('[data-drawer-cancel]').addEventListener('click', closeDrawer);
    if (typeof initWebcamCapture === 'function') { initWebcamCapture('productPhoto', 'productCam', null); }
    showCode();
    sync();
    if (drawer.hasAttribute('data-open-now')) { openDrawer(); }
})();
