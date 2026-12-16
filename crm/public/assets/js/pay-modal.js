/**
 * Окно «Принять платёж» (app/Views/partials/pay_modal.php). Кнопка-ссылка с data-pay-plan открывает окно вместо перехода:
 *   data-pay-plan, data-pay-client, data-pay-remaining, data-pay-due, data-pay-redirect — один план;
 *   data-pay-plans='[{"id":1,"label":"…","remaining":…,"due":…}]' — карточка клиента с несколькими планами (выбор в окне).
 * Форма уходит на POST /debts/{id}/pay — тот же обработчик, что и раньше (сервер сам ограничит сумму остатком).
 * Фокус, Tab-ловушку и Escape даёт dialog.js (по смене style.display).
 */
(function () {
    'use strict';
    var modal = document.getElementById('payModal');
    if (!modal) { return; }
    var form = document.getElementById('payForm');
    var amount = document.getElementById('payAmount');
    var clientEl = document.getElementById('payModalClient');
    var planField = document.getElementById('payPlanField');
    var planSelect = document.getElementById('payPlan');
    var leftEl = document.getElementById('payLeft');
    var MSG = {};
    try { MSG = JSON.parse(document.getElementById('pay-data').textContent) || {}; } catch (e) { MSG = {}; }

    function QP() { return window.QP || { formatMoney: function (n) { return String(Math.round(n)); }, parseMoney: function (s) { return parseFloat(String(s).replace(/\s/g, '').replace(',', '.')) || 0; } }; }
    function money(n) { return QP().formatMoney(n) + ' ' + (MSG.currency || ''); }
    function fill(text, vars) { return String(text || '').replace(/\{(\w+)\}/g, function (m, k) { return vars[k] != null ? vars[k] : m; }); }

    var plans = [];
    var current = null;

    function selectPlan(p) {
        current = p;
        form.action = '/debts/' + encodeURIComponent(p.id) + '/pay';
        var due = p.due > 0 ? Math.min(p.due, p.remaining) : p.remaining;
        amount.value = QP().formatMoney(due);
        modal.querySelector('[data-pay-fill="due"] span').textContent = money(due);
        modal.querySelector('[data-pay-fill="due"]').hidden = !(p.due > 0) || Math.abs(due - p.remaining) < 0.5;
        modal.querySelector('[data-pay-fill="all"] span').textContent = money(p.remaining);
        updateLeft();
    }
    function updateLeft() {
        if (!current) { return; }
        var v = QP().parseMoney(amount.value);
        if (v > current.remaining + 0.004) {
            leftEl.textContent = fill(MSG.over, { amount: money(current.remaining) });
            leftEl.classList.add('danger');
        } else {
            leftEl.textContent = fill(MSG.left, { amount: money(Math.max(0, current.remaining - v)) });
            leftEl.classList.remove('danger');
        }
    }

    function open(btn) {
        var many = btn.getAttribute('data-pay-plans');
        plans = [];
        if (many) {
            try { plans = JSON.parse(many) || []; } catch (e) { plans = []; }
        } else {
            plans = [{
                id: btn.getAttribute('data-pay-plan'),
                label: '',
                remaining: parseFloat(btn.getAttribute('data-pay-remaining')) || 0,
                due: parseFloat(btn.getAttribute('data-pay-due')) || 0
            }];
        }
        if (!plans.length) { return false; }
        clientEl.textContent = btn.getAttribute('data-pay-client') || '';
        form.querySelector('input[name=redirect]').value = btn.getAttribute('data-pay-redirect') || window.location.pathname;
        form.querySelector('#payNote').value = '';
        var cash = form.querySelector('input[name=payment_method][value=cash]');
        if (cash) { cash.checked = true; syncSegments(); }
        planSelect.innerHTML = '';
        plans.forEach(function (p, i) {
            var o = document.createElement('option');
            o.value = String(i);
            o.textContent = p.label;
            planSelect.appendChild(o);
        });
        var want = btn.getAttribute('data-pay-plan');
        var idx = 0;
        plans.forEach(function (p, i) { if (want && String(p.id) === want) { idx = i; } });
        planSelect.value = String(idx);
        planField.hidden = plans.length < 2;
        selectPlan(plans[idx]);
        modal.style.display = 'flex';
        setTimeout(function () { amount.focus(); amount.select(); }, 0);
        return true;
    }
    function close() { modal.style.display = 'none'; }

    function syncSegments() {
        modal.querySelectorAll('.segmented label').forEach(function (l) {
            var r = l.querySelector('input');
            l.classList.toggle('active', !!(r && r.checked));
        });
    }

    document.addEventListener('click', function (e) {
        var btn = e.target.closest ? e.target.closest('[data-pay-plan], [data-pay-plans]') : null;
        if (btn && !modal.contains(btn)) {
            if (open(btn)) { e.preventDefault(); }
            return;
        }
        var chip = e.target.closest ? e.target.closest('[data-pay-fill]') : null;
        if (chip && current) {
            var due = current.due > 0 ? Math.min(current.due, current.remaining) : current.remaining;
            amount.value = QP().formatMoney(chip.getAttribute('data-pay-fill') === 'all' ? current.remaining : due);
            updateLeft();
            amount.focus();
        }
    });
    planSelect.addEventListener('change', function () { selectPlan(plans[Number(planSelect.value)] || plans[0]); });
    amount.addEventListener('input', updateLeft);
    modal.addEventListener('change', function (e) { if (e.target.name === 'payment_method') { syncSegments(); } });
    modal.addEventListener('click', function (e) { if (e.target === modal) { close(); } });
    modal.querySelector('.modal-close').addEventListener('click', close);
    syncSegments();

    // Карточка клиента по ссылке …#pay (поиск «Принять платёж» на главной, этап 7.15): окно открывается само.
    if (window.location.hash === '#pay') {
        try { window.history.replaceState(null, '', window.location.pathname + window.location.search); } catch (e) { /* старый браузер */ }
        var auto = document.querySelector('[data-pay-auto]');
        if (auto) { open(auto); } else {
            var none = document.querySelector('[data-pay-none]');
            if (none) { none.hidden = false; }
        }
    }
})();
