/**
 * Окно «Фото клиента» (app/Views/partials/photo_modal.php). Кнопка data-photo-open (data-photo-client — id,
 * data-photo-name, data-photo-redirect) открывает окно; форма уходит на POST /clients/{id}/photo.
 * Снимок камерой — webcam-capture.js кладёт его в то же поле файла. Фокус, Tab и Escape — dialog.js.
 */
(function () {
    'use strict';
    var modal = document.getElementById('photoModal');
    if (!modal) { return; }
    var form = document.getElementById('photoForm');
    var file = document.getElementById('photoFile');
    var preview = document.getElementById('photoPreview');
    var camReady = false;

    function showPreview() {
        preview.innerHTML = '';
        if (!file.files || !file.files[0]) { return; }
        var img = document.createElement('img');
        img.alt = '';
        img.src = URL.createObjectURL(file.files[0]);
        preview.appendChild(img);
    }
    function open(btn) {
        var id = btn.getAttribute('data-photo-client');
        if (!id) { return; }
        form.action = '/clients/' + encodeURIComponent(id) + '/photo';
        form.querySelector('input[name=redirect]').value = btn.getAttribute('data-photo-redirect') || window.location.pathname + window.location.search;
        document.getElementById('photoModalClient').textContent = btn.getAttribute('data-photo-name') || '';
        file.value = '';
        preview.innerHTML = '';
        if (!camReady && window.initWebcamCapture) {
            window.initWebcamCapture('photoFile', 'photoCam', 'photoPreview');
            camReady = true;
        }
        modal.style.display = 'flex';
    }
    function close() { modal.style.display = 'none'; }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('[data-photo-open]') : null;
        if (btn) { e.preventDefault(); open(btn); }
    });
    file.addEventListener('change', showPreview);   // снимок камерой webcam-capture.js показывает сам
    modal.addEventListener('click', function (e) { if (e.target === modal) { close(); } });
    modal.querySelector('.modal-close').addEventListener('click', close);
})();
