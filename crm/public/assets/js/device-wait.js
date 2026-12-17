/**
 * Страница ожидания (этап 7.14, app/Views/device/wait.php): раз в 3 секунды спрашивает /device/status, решил ли
 * владелец. Опрос ничего не меняет; разрешили — открываем программу (там устройство получит постоянный ключ).
 * Единственный файл, который сервер отдаёт незнакомому устройству (DeviceGate::PUBLIC_FILE) — секретов здесь нет.
 */
(function () {
    'use strict';
    var main = document.querySelector('[data-device-state]');
    if (!main) { return; }
    var shown = main.getAttribute('data-device-state');
    var again = document.getElementById('deviceAgain');

    function check() {
        fetch('/device/status', { credentials: 'same-origin', cache: 'no-store' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (!d || !d.state || d.state === shown) { return; }
                if (d.state === 'new') {
                    // Заявка просрочена. Сами новую не шлём: забытая вкладка не должна звать владельца весь день.
                    if (again && again.hidden) {
                        again.hidden = false;
                        var waiting = document.getElementById('deviceWaiting');   // цифры и подсказки больше не действуют
                        if (waiting) { waiting.hidden = true; }
                    }
                    return;
                }
                window.location.replace('/');
            })
            .catch(function () { /* Wi-Fi пропал или программа перезапускается — спросим ещё раз */ });
    }
    setInterval(check, 3000);
})();
