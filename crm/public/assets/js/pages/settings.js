/** Настройки: окно «новый пароль сотрудника». Вкладки переключает app.js (data-tabs). */
(function () {
    var D = JSON.parse(document.getElementById('settings-data').textContent);
    var modal = document.getElementById('resetPwdModal');
    if (!modal) { return; }

    function open(userId, fullName) {
        document.getElementById('resetPwdTitle').textContent = D.newPasswordFor + ' — ' + fullName;
        document.getElementById('resetPwdForm').action = '/settings/users/' + Number(userId) + '/reset-password';
        document.getElementById('reset_new_password').value = '';
        document.getElementById('reset_new_password_confirm').value = '';
        modal.style.display = 'flex';
    }
    function close() { modal.style.display = 'none'; }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-reset-password]');
        if (btn) { open(btn.getAttribute('data-reset-password'), btn.getAttribute('data-name')); }
    });
    modal.addEventListener('click', function (e) { if (e.target === modal) { close(); } });
    modal.querySelector('.modal-close').addEventListener('click', close);
})();
