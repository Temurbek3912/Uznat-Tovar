// Формат печати (partials/print_bar.php): «Авто» / 58 мм / 80 мм / A4.
// Ставит <html data-paper="…"> (ширина документа — в CSS .print-doc) и правило @page для бумаги.
// Умолчание — из настроек магазина (data-print-default, этап 7.12). Выбор на документе запоминается в браузере
// этого компьютера отдельно для каждого вида документа и только при том же умолчании: ключ содержит умолчание,
// поэтому смена бумаги в настройках сразу действует на всех компьютерах.
(function () {
    'use strict';
    var bar = document.querySelector('.print-bar[data-print-doc]');
    if (!bar) { return; }
    var allowed = ['auto', '58', '80', 'a4'];
    var fallback = bar.getAttribute('data-print-default') || 'auto';
    if (allowed.indexOf(fallback) < 0) { fallback = 'auto'; }
    var key = 'qarz.paper.' + bar.getAttribute('data-print-doc') + '.' + fallback;

    var pageStyle = document.createElement('style');
    pageStyle.id = 'printPageRule';
    document.head.appendChild(pageStyle);

    function read() {
        try { var v = window.localStorage.getItem(key); return allowed.indexOf(v) >= 0 ? v : fallback; } catch (e) { return fallback; }
    }
    function save(v) {
        try { window.localStorage.setItem(key, v); } catch (e) { /* приватный режим — просто не запомним */ }
    }
    function apply(v) {
        document.documentElement.setAttribute('data-paper', v);
        // Чековая лента — без полей (поля задаёт сам документ); A4 — стандартный лист; «Авто» — как настроен принтер.
        pageStyle.textContent = v === 'a4' ? '@page { size: A4; margin: 0; }'
            : (v === '58' || v === '80') ? '@page { margin: 0; }'
            : '';
        bar.querySelectorAll('input[name="print_format"]').forEach(function (r) {
            r.checked = r.value === v;
            r.closest('label').classList.toggle('active', r.checked);
        });
    }
    // Печатные страницы без общего макета не подключают app.js — кнопку «Печать» обслуживаем здесь.
    // stopPropagation: если app.js всё же есть на странице, окно печати не откроется дважды.
    bar.addEventListener('click', function (e) {
        if (!e.target.closest || !e.target.closest('[data-print]')) { return; }
        e.preventDefault();
        e.stopPropagation();
        window.print();
    });
    bar.addEventListener('change', function (e) {
        if (e.target.name !== 'print_format') { return; }
        save(e.target.value);
        apply(e.target.value);
    });
    apply(read());
})();
