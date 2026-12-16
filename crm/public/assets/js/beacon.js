// Фоновые уведомления для печатных страниц без общего макета (чек): app.js там не подключается.
//   <div hidden data-beacon="/адрес"><input type="hidden" name="_csrf" value="…"></div>
// POST с CSRF-токеном, ответ не ждём. Повтор при обновлении страницы отсекает сервер (флаг в сеансе).
// data-beacon-sent: если на странице окажется и app.js, запрос не уйдёт дважды.
(function () {
    'use strict';
    document.querySelectorAll('[data-beacon]:not([data-beacon-sent])').forEach(function (el) {
        el.setAttribute('data-beacon-sent', '1');
        var input = el.querySelector('input[name="_csrf"]') || document.querySelector('input[name="_csrf"]');
        fetch(el.getAttribute('data-beacon'), {
            method: 'POST',
            credentials: 'same-origin',
            body: new URLSearchParams({ _csrf: input ? input.value : '' })
        }).catch(function () { /* нет интернета — ничего не показываем */ });
    });
})();
