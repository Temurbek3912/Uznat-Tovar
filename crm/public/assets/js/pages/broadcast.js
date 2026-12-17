// Рассылка (/broadcast): при смене вида «поступление / акция» подставляем шаблон текста,
// если сотрудник ещё не правил текст руками. Данные — View::data('broadcast-data').
(function () {
    'use strict';
    var dataEl = document.getElementById('broadcast-data');
    var form = document.querySelector('.broadcast-form');
    if (!dataEl || !form) { return; }
    var tpl = JSON.parse(dataEl.textContent).templates || {};
    var ru = document.getElementById('textRu');
    var uz = document.getElementById('textUz');
    var current = (form.querySelector('[data-broadcast-kind]:checked') || {}).value || 'arrival';

    form.addEventListener('change', function (e) {
        if (!e.target.matches('[data-broadcast-kind]')) { return; }
        var next = e.target.value;
        if (tpl[current] && tpl[next]) {
            if (ru.value === tpl[current].ru) { ru.value = tpl[next].ru; }
            if (uz.value === tpl[current].uz) { uz.value = tpl[next].uz; }
        }
        current = next;
    });
})();
