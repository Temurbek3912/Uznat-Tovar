/* Пошаговый мастер первого запуска CRM (progressive enhancement: без JS форма работает целиком). */
(function () {
    'use strict';

    var form = document.getElementById('setupForm');
    if (!form) return;

    var panes = Array.prototype.slice.call(form.querySelectorAll('[data-setup-step]'));
    if (panes.length < 2) return;

    var progress = document.getElementById('setupProgress');
    var stepLabel = document.getElementById('setupStepLabel');
    var stepBadge = document.getElementById('setupStepBadge');
    var progressBar = document.getElementById('setupProgressBar');
    var skipBtn = document.getElementById('setupSkipBtn');
    var total = panes.length;
    var current = 0;

    // Включаем элементы управления мастера, скрытые до загрузки JS.
    if (progress) progress.hidden = false;
    Array.prototype.slice.call(form.querySelectorAll('[data-wizard-only]')).forEach(function (el) {
        el.hidden = false;
    });

    function showStep(index) {
        current = Math.max(0, Math.min(total - 1, index));
        panes.forEach(function (pane, i) {
            pane.hidden = i !== current;
        });
        if (stepLabel) {
            var tpl = stepLabel.getAttribute('data-tpl') || '{n} / {total}';
            stepLabel.textContent = tpl.replace('{n}', String(current + 1)).replace('{total}', String(total));
        }
        if (stepBadge) {
            var isOpt = panes[current].getAttribute('data-step-kind') === 'opt';
            stepBadge.textContent = stepBadge.getAttribute(isOpt ? 'data-opt' : 'data-req') || '';
            stepBadge.classList.toggle('setup-badge--opt', isOpt);
        }
        if (progressBar) {
            progressBar.style.width = Math.round(((current + 1) / total) * 100) + '%';
        }
        var firstInput = panes[current].querySelector('input:not([type="hidden"]):not([type="file"])');
        if (firstInput && typeof firstInput.focus === 'function') {
            try { firstInput.focus(); } catch (e) { /* ignore */ }
        }
    }

    function validateStep(index) {
        var pane = panes[index];
        var fields = Array.prototype.slice.call(pane.querySelectorAll('input, select, textarea'));
        for (var i = 0; i < fields.length; i++) {
            var field = fields[i];
            if (typeof field.reportValidity === 'function' && !field.reportValidity()) {
                return false;
            }
        }
        // На шаге владельца проверяем совпадение пароля до перехода дальше.
        var pw = pane.querySelector('#password');
        var pw2 = pane.querySelector('#password_confirm');
        if (pw && pw2) {
            if (pw.value !== pw2.value) {
                pw2.setCustomValidity(pw2.getAttribute('data-mismatch') || 'Пароли не совпадают');
                pw2.reportValidity();
                pw2.setCustomValidity('');
                return false;
            }
            pw2.setCustomValidity('');
        }
        return true;
    }

    function skipOptionalAndSubmit() {
        // Очищаем необязательные поля последнего шага и сразу завершаем регистрацию.
        var optPane = panes[total - 1];
        Array.prototype.slice.call(optPane.querySelectorAll('input')).forEach(function (inp) {
            if (inp.type === 'file') {
                inp.value = '';
            } else if (inp.type !== 'hidden') {
                inp.value = '';
            }
        });
        if (typeof form.requestSubmit === 'function') form.requestSubmit();
        else form.submit();
    }

    form.addEventListener('click', function (evt) {
        var nextBtn = evt.target.closest('[data-setup-next]');
        if (nextBtn) {
            if (validateStep(current)) showStep(current + 1);
            return;
        }
        var skipFinishBtn = evt.target.closest('[data-setup-skip-finish]');
        if (skipFinishBtn) {
            if (validateStep(current)) skipOptionalAndSubmit();
            return;
        }
        var prevBtn = evt.target.closest('[data-setup-prev]');
        if (prevBtn) {
            showStep(current - 1);
        }
    });

    if (skipBtn) {
        skipBtn.addEventListener('click', skipOptionalAndSubmit);
    }

    // Если сервер вернул ошибку — открываем шаг, где заполнялись данные (чаще всего шаг 2 — логин/пароль).
    var hasServerError = !!document.querySelector('.login-panel .alert-danger');
    var shopNameVal = (document.getElementById('shop_name') || {}).value || '';
    if (hasServerError && shopNameVal.trim() !== '') {
        showStep(1);
    } else {
        showStep(0);
    }
})();
