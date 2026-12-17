/**
 * «Проверить принтер» (settings/printer_test.php, этап 7.12): нарисовать полосы образца штрихкода и наклейку,
 * показать выбранную бумагу; на странице наклейки — кнопка «Печать» (у чека её обслуживает print-format.js).
 * Готовность — body[data-ready="1"] (для e2e).
 */
(function () {
    'use strict';
    document.querySelectorAll('svg.pt-bars[data-code]').forEach(function (svg) {
        var enc = window.BarcodeRender ? window.BarcodeRender.encode(svg.getAttribute('data-code')) : null;
        if (!enc) { return; }
        window.BarcodeRender.drawBars(svg, enc, {
            module: parseFloat(svg.getAttribute('data-module')) || 0.33,
            height: parseFloat(svg.getAttribute('data-height')) || 10
        });
    });

    var paperOut = document.querySelector('[data-pt-paper]');
    function showPaper() {
        if (!paperOut) { return; }
        var on = document.querySelector('.print-bar input[name="print_format"]:checked');
        var label = on ? on.closest('label').textContent.trim() : '';
        paperOut.textContent = label;
    }
    document.addEventListener('change', function (e) {
        if (e.target && e.target.name === 'print_format') { showPaper(); }
    });
    showPaper();

    var sheet = document.getElementById('lblSheet');
    var ready = sheet && window.LabelKit ? window.LabelKit.paint(sheet) : Promise.resolve();
    ready.then(function () { document.body.setAttribute('data-ready', '1'); });
    if (sheet) {
        document.addEventListener('click', function (e) {
            if (!e.target.closest || !e.target.closest('[data-print]')) { return; }
            e.preventDefault();
            ready.then(function () { window.print(); });
        });
    }
})();
