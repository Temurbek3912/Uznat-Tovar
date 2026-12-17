/** Карточка товара (создание и правка): фото с камеры, переключатель «место хранения». Штрихкод рисует app.js (data-barcode). */
(function () {
    if (window.initWebcamCapture && document.getElementById('webcamBtn')) {
        initWebcamCapture('photo', 'webcamBtn', 'webcamPreview');
    }
    var toggle = document.getElementById('locToggle');
    var input = document.getElementById('locationInput');
    if (!toggle || !input) { return; }
    toggle.addEventListener('click', function (e) {
        var a = e.target.closest('a');
        if (!a) { return; }
        e.preventDefault();
        toggle.querySelectorAll('a').forEach(function (el) { el.classList.remove('active'); });
        a.classList.add('active');
        input.value = a.dataset.value;
    });
})();
