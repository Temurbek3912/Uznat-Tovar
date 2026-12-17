/**
 * «Товары → Категории» (этап 7.6, categories/index.php): окно «Новая категория» и правка категории — одно окно
 * #catModal, данные — #cat-data. Цвет, «Фото / Значок», значок, фото (файл или камера), «быстрая кнопка в Продать».
 * ?open=new|ID — после ошибки на сервере окно открывается снова.
 */
(function () {
    'use strict';
    var D = JSON.parse(document.getElementById('cat-data').textContent);
    var modal = document.getElementById('catModal');
    var form = document.getElementById('catForm');
    var del = document.getElementById('catDelete');
    var noDel = document.getElementById('catNoDelete');
    var preview = document.getElementById('catPhotoPreview');
    var fileInput = document.getElementById('catPhoto');
    var emptyPreview = preview.innerHTML;
    var COLORS = ['reports', 'clients', 'sell', 'cash', 'goods', 'bad', 'codes'];

    function byId(id) {
        for (var i = 0; i < D.cats.length; i++) { if (D.cats[i].id === id) { return D.cats[i]; } }
        return null;
    }
    function check(name, value) {
        var el = form.querySelector('input[name="' + name + '"][value="' + value + '"]');
        if (el) { el.checked = true; }
    }
    function showLook() {
        var look = (form.querySelector('input[name=look]:checked') || {}).value || 'icon';
        Array.prototype.forEach.call(form.querySelectorAll('[data-look-pane]'), function (p) {
            p.hidden = p.getAttribute('data-look-pane') !== look;
        });
    }
    function setPreview(src) {
        preview.innerHTML = '';
        if (src) {
            var img = document.createElement('img');
            img.src = src;
            img.alt = '';
            preview.appendChild(img);
        } else {
            preview.innerHTML = emptyPreview;
        }
    }

    function open(cat) {
        form.reset();
        fileInput.value = '';
        document.getElementById('catModalTitle').textContent = cat ? D.titleEdit : D.titleNew;
        form.querySelector('#catSubmit span').textContent = cat ? D.save : D.create;
        form.action = cat ? '/categories/' + cat.id + '/update' : '/categories';
        document.getElementById('catName').value = cat ? cat.name : '';
        check('color', cat ? cat.color : COLORS[D.cats.length % COLORS.length]);
        check('icon', cat ? cat.icon : 'tag');
        check('look', cat && cat.photo ? 'photo' : 'icon');
        form.querySelector('input[name=quick]').checked = cat ? cat.quick : true;
        setPreview(cat && cat.photo ? cat.thumb : '');
        showLook();
        del.hidden = !(cat && cat.empty);
        noDel.hidden = !(cat && !cat.empty);
        if (cat) { del.action = '/categories/' + cat.id + '/delete'; }
        modal.style.display = 'flex';
    }
    function close() { modal.style.display = 'none'; }

    document.addEventListener('click', function (e) {
        var edit = e.target.closest('[data-cat-edit]');
        if (edit) { open(byId(Number(edit.getAttribute('data-cat-edit')))); return; }
        if (e.target.closest('[data-cat-new]')) { open(null); return; }
        if (e.target === modal || e.target.closest('#catModal .modal-close') || e.target.closest('#catModal [data-modal-cancel]')) { close(); }
    });
    form.addEventListener('change', function (e) {
        if (e.target.name === 'look') { showLook(); }
        if (e.target === fileInput && fileInput.files && fileInput.files[0]) { setPreview(URL.createObjectURL(fileInput.files[0])); }
    });
    // Выбрали «Фото», а файла нет и прежнего фото нет — подсказка браузера, а не ошибка сервера.
    form.addEventListener('submit', function (e) {
        var look = (form.querySelector('input[name=look]:checked') || {}).value;
        var hasOld = preview.querySelector('img') !== null;
        if (look === 'photo' && !hasOld && !(fileInput.files && fileInput.files.length)) {
            e.preventDefault();
            e.stopImmediatePropagation();
            fileInput.focus();
            preview.classList.add('is-bad');
        }
    }, true);

    if (typeof initWebcamCapture === 'function') { initWebcamCapture('catPhoto', 'catCam', null); }

    if (D.open === 'new') { open(null); } else if (D.open !== '' && byId(Number(D.open))) { open(byId(Number(D.open))); }
})();
