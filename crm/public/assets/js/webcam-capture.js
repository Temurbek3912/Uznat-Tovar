/**
 * Съёмка фото прямо с веб-камеры браузера, без установки чего-либо —
 * встроенная возможность браузера (getUserMedia). Результат подставляется
 * в обычное поле <input type="file">, поэтому на сервере ничего менять
 * не нужно — он "видит" точно такой же файл, как при обычной загрузке.
 *
 * Использование: initWebcamCapture('photo', 'webcamBtn', 'webcamPreview');
 */
function initWebcamCapture(fileInputId, buttonId, previewId) {
    var fileInput = document.getElementById(fileInputId);
    var button = document.getElementById(buttonId);
    var preview = document.getElementById(previewId);
    if (!fileInput || !button) return;

    button.addEventListener('click', function () {
        openCameraOverlay(function (blob) {
            var file = new File([blob], 'webcam.jpg', { type: 'image/jpeg' });
            var dt = new DataTransfer();
            dt.items.add(file);
            fileInput.files = dt.files;
            // Как при выборе файла: страницы со своим превью (категории, товар) узнают о снимке (этап 7.6).
            fileInput.dispatchEvent(new Event('change', { bubbles: true }));

            if (preview) {
                preview.innerHTML = '';
                var img = document.createElement('img');
                img.src = URL.createObjectURL(blob);
                img.style.cssText = 'width:64px;height:64px;border-radius:8px;object-fit:cover;margin-top:8px;';
                preview.appendChild(img);
            }
        }, button);
    });
}

/**
 * Оверлей съёмки. Это диалог: role=dialog + aria-modal + aria-label, фокус уходит внутрь (на «Снять фото»), Tab не выходит
 * за пределы оверлея, Escape и «Отмена» закрывают его и ВЫКЛЮЧАЮТ камеру, фокус возвращается на кнопку, открывшую оверлей.
 * Тексты приходят из window.CAMERA_MSG (задаёт layout.php по языку интерфейса); русские — запасные, если объекта нет.
 * Проверяется: node docs/dev-tools/preview/dialog-a11y.js
 */
function openCameraOverlay(onCapture, opener) {
    var M = window.CAMERA_MSG || {};
    var txt = {
        dialog: M.dialog || 'Фото с камеры',
        capture: M.capture || 'Снять фото',
        cancel: M.cancel || 'Отмена',
        unavailable: M.unavailable || 'Камера недоступна: браузер её не поддерживает, либо сайт открыт не по защищённому адресу (нужен https:// или localhost).',
        denied: M.denied || 'Не удалось включить камеру — проверьте, что браузеру разрешён доступ к камере.'
    };
    opener = opener || document.activeElement;

    // navigator.mediaDevices есть только в защищённом контексте (https:// или localhost): на http://адрес-в-сети его нет.
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
        alert(txt.unavailable);
        return;
    }

    var overlay = document.createElement('div');
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-label', txt.dialog);
    overlay.style.cssText = 'position:fixed;inset:0;background:rgba(36,28,41,0.85);z-index:1000;display:flex;align-items:center;justify-content:center;flex-direction:column;gap:14px;';

    var video = document.createElement('video');
    video.autoplay = true;
    video.playsInline = true;
    video.style.cssText = 'max-width:90vw;max-height:70vh;border-radius:12px;background:#000;';

    var btnRow = document.createElement('div');
    btnRow.style.cssText = 'display:flex;gap:10px;';

    var captureBtn = document.createElement('button');
    captureBtn.type = 'button';
    captureBtn.className = 'ui-btn ui-btn--accent ui-btn--lg';
    captureBtn.textContent = txt.capture;

    var cancelBtn = document.createElement('button');
    cancelBtn.type = 'button';
    cancelBtn.className = 'ui-btn ui-btn--lg';
    cancelBtn.textContent = txt.cancel;

    btnRow.appendChild(captureBtn);
    btnRow.appendChild(cancelBtn);
    overlay.appendChild(video);
    overlay.appendChild(btnRow);
    document.body.appendChild(overlay);
    captureBtn.focus();

    var stream = null;
    var closed = false;

    function stopStream(s) {
        if (s) { s.getTracks().forEach(function (t) { t.stop(); }); }
    }

    function close() {
        if (closed) { return; }
        closed = true;
        document.removeEventListener('keydown', onKey, true);
        stopStream(stream);
        if (overlay.parentNode) { overlay.parentNode.removeChild(overlay); }
        if (opener && document.contains(opener) && typeof opener.focus === 'function') { opener.focus(); }
    }

    function onKey(e) {
        if (e.key === 'Escape') {
            e.preventDefault();
            close();
        } else if (e.key === 'Tab') {
            var active = document.activeElement;
            if (!overlay.contains(active)) { e.preventDefault(); captureBtn.focus(); }
            else if (e.shiftKey && active === captureBtn) { e.preventDefault(); cancelBtn.focus(); }
            else if (!e.shiftKey && active === cancelBtn) { e.preventDefault(); captureBtn.focus(); }
        }
    }
    document.addEventListener('keydown', onKey, true);

    navigator.mediaDevices.getUserMedia({ video: { facingMode: 'user' } })
        .then(function (s) {
            // Оверлей могли закрыть, пока браузер ждал разрешения/включал камеру: тогда поток никому не нужен — выключаем,
            // иначе камера осталась бы включённой (горит индикатор) без всякого окна.
            if (closed) { stopStream(s); return; }
            stream = s;
            video.srcObject = s;
        })
        .catch(function () {
            if (closed) { return; }
            alert(txt.denied);
            close();
        });

    captureBtn.addEventListener('click', function () {
        if (!video.videoWidth) { return; }           // камера ещё не отдала картинку: нечего снимать
        var canvas = document.createElement('canvas');
        canvas.width = video.videoWidth;
        canvas.height = video.videoHeight;
        canvas.getContext('2d').drawImage(video, 0, 0);
        canvas.toBlob(function (blob) {
            onCapture(blob);
            close();
        }, 'image/jpeg', 0.9);
    });

    cancelBtn.addEventListener('click', close);
}
