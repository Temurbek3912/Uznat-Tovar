/** Карточка клиента (создание и правка): фото с камеры; при создании — подсказка о возможном дубликате. */
(function () {
    if (window.initWebcamCapture && document.getElementById('webcamBtn')) {
        initWebcamCapture('photo', 'webcamBtn', 'webcamPreview');
    }
    // Выбранный файл сразу видно в квадрате фото (снимок камерой показывает webcam-capture.js).
    var photoInput = document.getElementById('photo');
    var photoBox = document.getElementById('webcamPreview');
    if (photoInput && photoBox) {
        photoInput.addEventListener('change', function () {
            if (!photoInput.files || !photoInput.files[0]) { return; }
            var img = document.createElement('img');
            img.alt = '';
            img.src = URL.createObjectURL(photoInput.files[0]);
            photoBox.innerHTML = '';
            photoBox.appendChild(img);
        });
    }

    var dataEl = document.getElementById('client-form-data');
    var nameInput = document.getElementById('full_name');
    var phoneInput = document.getElementById('phone1');
    var box = document.getElementById('duplicateWarning');
    if (!dataEl || !nameInput || !phoneInput || !box) { return; }
    var msgDuplicate = JSON.parse(dataEl.textContent).duplicate;
    var debounceTimer;

    function esc(s) {
        var div = document.createElement('div');
        div.textContent = String(s == null ? '' : s);
        return div.innerHTML;
    }

    function check() {
        clearTimeout(debounceTimer);
        debounceTimer = setTimeout(function () {
            var name = nameInput.value.trim();
            var phone = phoneInput.value.trim();
            if (name.length < 3 && !phone) { box.innerHTML = ''; return; }

            fetch('/clients/check-duplicate?name=' + encodeURIComponent(name) + '&phone=' + encodeURIComponent(phone))
                .then(function (r) { if (!r.ok) { throw new Error('http ' + r.status); } return r.json(); })
                .catch(function () { return null; })   // проверка дубликатов — подсказка, без неё карточку тоже можно создать
                .then(function (items) {
                    if (items === null) { return; }
                    if (!items.length) { box.innerHTML = ''; return; }
                    var list = items.map(function (c) {
                        return '<a href="/clients/' + Number(c.id) + '" target="_blank">' + esc(c.full_name) + ', ' + esc(c.phone1) + '</a>';
                    }).join('<br>');
                    box.innerHTML = '<div class="ui-chip ui-chip--bad settings-notice fm-dup" role="status"><span>' + esc(msgDuplicate) + '<br>' + list + '</span></div>';
                });
        }, 400);
    }

    nameInput.addEventListener('input', check);
    phoneInput.addEventListener('input', check);
})();
