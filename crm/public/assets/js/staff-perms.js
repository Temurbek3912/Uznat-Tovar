/*
 * Настройки → «Сотрудники»: права (этап 7.8). Только удобство — форма работает и без скрипта.
 *  - «Кассир» / «Менеджер» — переключатели встают как в готовом наборе;
 *  - тронули переключатель — набор становится «Своё» (или снова «Кассир»/«Менеджер», если совпало с набором);
 *  - подпись «Сбросить к …» следует за выбранным набором.
 */
(function () {
    'use strict';
    var form = document.querySelector('[data-staff-perms]');
    if (!form) {
        return;
    }
    var presets = JSON.parse(form.getAttribute('data-presets') || '{}');
    var resetLabels = JSON.parse(form.getAttribute('data-reset-label') || '{}');
    var baseInput = form.querySelector('input[name="base_role"]');
    var baseRole = baseInput.value;
    var radios = Array.prototype.slice.call(form.querySelectorAll('input[name="preset"]'));
    var boxes = Array.prototype.slice.call(form.querySelectorAll('input[name="perms[]"]'));
    var resetBtn = form.querySelector('[data-staff-reset]');

    function checked() {
        return boxes.filter(function (b) { return b.checked; }).map(function (b) { return b.value; }).sort();
    }
    function same(a, b) {
        return a.length === b.length && a.every(function (v, i) { return v === b[i]; });
    }
    function mark(value) {
        radios.forEach(function (r) {
            r.checked = r.value === value;
            r.parentNode.classList.toggle('is-on', r.checked);
        });
    }
    function role() {
        var r = radios.filter(function (x) { return x.checked; })[0];
        return r && presets[r.value] ? r.value : baseRole;
    }
    function updateReset() {
        if (resetBtn && resetLabels[role()]) {
            resetBtn.textContent = resetLabels[role()];
        }
    }

    radios.forEach(function (r) {
        r.addEventListener('change', function () {
            if (presets[r.value]) {
                baseRole = r.value;
                baseInput.value = r.value;
                boxes.forEach(function (b) { b.checked = presets[r.value].indexOf(b.value) !== -1; });
            }
            mark(r.value);
            updateReset();
        });
    });
    boxes.forEach(function (b) {
        b.addEventListener('change', function () {
            var now = checked();
            var base = role();
            mark(same(now, (presets[base] || []).slice().sort()) ? base : 'custom');
        });
    });
})();
