/**
 * «Так будет выглядеть» (этап 7.10): предпросмотр названия и логотипа магазина меняется на лету.
 * Поля формы: [data-bp-name] — название, [data-bp-logo] — файл логотипа, [data-bp-remove] — «Убрать логотип».
 * Без логотипа — квадрат с инициалами (то же правило, что App\Core\Brand::initials на сервере).
 */
(function () {
    var box = document.querySelector('[data-bp]');
    if (!box) { return; }
    var form = box.closest('form') || document;
    var nameInput = form.querySelector('[data-bp-name]');
    var logoInput = form.querySelector('[data-bp-logo]');
    var removeInput = form.querySelector('[data-bp-remove]');
    var fileLabel = form.querySelector('[data-bp-file]');
    var fallback = box.getAttribute('data-bp-default') || '';
    var firstMark = form.querySelector('[data-bp-mark] img');
    var savedLogo = firstMark ? firstMark.getAttribute('src') : null;
    var pickedUrl = null;

    function initials(name) {
        var words = name.match(/[\p{L}\p{N}][\p{L}\p{N}'’-]*/gu) || [];
        if (!words.length) { return '?'; }
        var big = words.filter(function (w) {
            var c = w.charAt(0);
            return /\p{N}/u.test(c) || c !== c.toLowerCase();
        });
        var use = big.length >= 2 ? big : words;
        var first = function (w) { return Array.from(w)[0].toUpperCase(); };
        return use.length === 1 ? first(use[0]) : first(use[0]) + first(use[use.length - 1]);
    }

    function currentName() {
        var v = nameInput ? nameInput.value.trim() : '';
        return v !== '' ? v : (nameInput && nameInput.placeholder ? nameInput.placeholder : fallback);
    }

    function currentLogo() {
        if (pickedUrl) { return pickedUrl; }
        if (removeInput && removeInput.checked) { return null; }
        return savedLogo;
    }

    function render() {
        var name = currentName();
        box.querySelectorAll('[data-bp-text]').forEach(function (el) { el.textContent = name; });
        var logo = currentLogo();
        var ini = initials(name);
        form.querySelectorAll('[data-bp-mark]').forEach(function (el) {
            el.textContent = '';
            if (logo) {
                var img = document.createElement('img');
                img.src = logo;
                img.alt = '';
                el.appendChild(img);
            } else {
                var s = document.createElement('span');
                s.className = 'bp-ini';
                s.textContent = ini;
                el.appendChild(s);
            }
        });
    }

    if (nameInput) { nameInput.addEventListener('input', render); }
    if (removeInput) {
        removeInput.addEventListener('change', function () {
            if (removeInput.checked && logoInput) {
                logoInput.value = '';
                if (pickedUrl) { URL.revokeObjectURL(pickedUrl); pickedUrl = null; }
                if (fileLabel) { fileLabel.textContent = fileLabel.getAttribute('data-empty') || ''; }
            }
            render();
        });
    }
    if (logoInput) {
        logoInput.addEventListener('change', function () {
            if (pickedUrl) { URL.revokeObjectURL(pickedUrl); pickedUrl = null; }
            var f = logoInput.files && logoInput.files[0];
            if (f && /^image\/(png|jpeg|webp|gif)$/.test(f.type)) {
                pickedUrl = URL.createObjectURL(f);
                if (removeInput) { removeInput.checked = false; }
            }
            if (fileLabel) { fileLabel.textContent = f ? f.name : (fileLabel.getAttribute('data-empty') || ''); }
            render();
        });
    }
    render();
})();
