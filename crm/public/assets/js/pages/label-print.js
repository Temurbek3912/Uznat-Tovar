/**
 * Печатная страница наклеек (barcodes/print.php): нарисовать полосы, подогнать названия, логотип в чёрно-белый —
 * и только потом печать. data-auto-print (пришли кнопкой «Печать» с экрана «Штрихкоды») — окно печати само.
 */
(function () {
    var sheet = document.getElementById('lblSheet');
    var ready = window.LabelKit ? window.LabelKit.paint(sheet) : Promise.resolve();
    ready.then(function () {
        document.body.setAttribute('data-ready', '1');
        if (sheet && sheet.hasAttribute('data-auto-print') && sheet.querySelector('.lbl')) {
            window.setTimeout(function () { window.print(); }, 150);
        }
    });
    document.addEventListener('click', function (e) {
        if (!e.target.closest || !e.target.closest('[data-print]')) { return; }
        e.preventDefault();
        ready.then(function () { window.print(); });
    });
})();
