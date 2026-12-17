/**
 * «Клиенты и долги» (этап 7.5): строка таблицы → панель клиента справа (на телефоне — поверх списка).
 * Данные панели — JSON #clients-data (суммы уже отформатированы сервером). Платёж — общее окно pay-modal.js
 * (кнопка панели получает те же data-pay-*, что и «Принять» в строке), фото — photo-modal.js.
 * Выбранный клиент держится в адресе (?c=ID) — после платежа страница откроется на нём же.
 */
(function () {
    'use strict';
    // Вкладки прокручиваются на узком экране — выбранную видно сразу.
    var curTab = document.querySelector('.cl-tabs [aria-current="page"]');
    if (curTab && curTab.parentNode.scrollWidth > curTab.parentNode.clientWidth) {
        curTab.parentNode.scrollLeft = curTab.offsetLeft - (curTab.parentNode.clientWidth - curTab.offsetWidth) / 2;
    }
    var panel = document.getElementById('clientPanel');
    var dataEl = document.getElementById('clients-data');
    if (!panel || !dataEl) { return; }
    var DATA = {};
    try { DATA = JSON.parse(dataEl.textContent) || {}; } catch (e) { DATA = {}; }
    var clients = DATA.clients || {};
    var narrow = window.matchMedia('(max-width: 1180px)');
    var opener = null;
    var current = null;

    function f(name) { return panel.querySelector('[data-f="' + name + '"]'); }
    function set(name, text) { var el = f(name); if (el) { el.textContent = text || ''; } }
    function q(sel) { return panel.querySelector(sel); }

    function tiles(plan) {
        var box = document.createElement('div');
        box.className = 'cl-plan';
        var lbl = document.createElement('span');
        lbl.className = 'cl-plan__t';
        lbl.textContent = plan.title;
        box.appendChild(lbl);
        var ol = document.createElement('ol');
        ol.className = 'cl-sched';
        plan.tiles.forEach(function (t) {
            var li = document.createElement('li');
            li.className = 'cl-s cl-s--' + t.s;
            var b = document.createElement('b');
            b.textContent = t.d;
            li.appendChild(b);
            if (t.t) { li.appendChild(document.createTextNode(t.t)); }
            ol.appendChild(li);
        });
        box.appendChild(ol);
        return box;
    }

    function fill(c) {
        current = c;
        set('name', c.name);
        set('phone', c.phone);
        set('since', c.since);
        set('debt', c.debt);
        set('overdue', c.overdue);
        set('days', c.days);
        set('grade', c.grade);
        f('grade').title = c.gradeTitle || '';
        var late = q('[data-f-late]');
        if (late) { late.classList.toggle('is-bad', !!c.late); }
        var img = f('photo');
        if (c.photo) { img.src = c.photo; img.hidden = false; } else { img.removeAttribute('src'); img.hidden = true; }
        set('ini', c.photo ? '' : c.ini);

        var pay = q('[data-panel-pay]');
        if (pay) {
            pay.hidden = !c.pay.length;
            pay.href = '/clients/' + c.id;
            pay.setAttribute('data-pay-plans', JSON.stringify(c.pay));
            pay.setAttribute('data-pay-client', c.name);
            pay.setAttribute('data-pay-redirect', c.redirect);
        }
        var call = q('[data-panel-call]');
        call.hidden = !c.tel;
        call.href = 'tel:' + c.tel;
        var remind = q('[data-panel-remind]');
        remind.hidden = !c.tg;
        remind.action = '/clients/' + c.id + '/remind';
        remind.querySelector('input[name=redirect]').value = c.redirect;
        q('[data-panel-notg]').hidden = c.tg || !c.pay.length;
        var sell = q('[data-panel-sell]');
        if (sell) { sell.href = '/sales/create?client=' + c.id; }
        var photoBtn = q('[data-photo-open]');
        if (photoBtn) {
            photoBtn.setAttribute('data-photo-client', c.id);
            photoBtn.setAttribute('data-photo-name', c.name);
            photoBtn.setAttribute('data-photo-redirect', c.redirect);
        }
        q('[data-panel-history]').href = '/clients/' + c.id;
        var plans = q('[data-panel-plans]');
        plans.innerHTML = '';
        c.plans.forEach(function (p) { plans.appendChild(tiles(p)); });

        Array.prototype.forEach.call(document.querySelectorAll('tr[data-client]'), function (tr) {
            var on = tr.getAttribute('data-client') === String(c.id);
            tr.classList.toggle('is-sel', on);
            var a = tr.querySelector('[data-client-open]');
            if (a) { a.setAttribute('aria-expanded', on && isOpen() ? 'true' : 'false'); }
        });
        panel.hidden = false;
    }

    function isOpen() { return !narrow.matches || panel.classList.contains('is-open'); }

    function remember(id) {
        try {
            var u = new URL(window.location.href);
            u.searchParams.set('c', id);
            u.searchParams.delete('paid_plan');
            window.history.replaceState(null, '', u.pathname + u.search);
        } catch (e) { /* старый браузер — без адреса */ }
    }

    function select(id, focus) {
        var c = clients[id];
        if (!c) { return false; }
        fill(c);
        remember(id);
        if (narrow.matches) {
            panel.classList.add('is-open');
            document.body.classList.add('cl-panel-open');
            q('[data-panel-close]').focus();
        } else if (focus) {
            panel.focus({ preventScroll: true });
        }
        return true;
    }

    function closePanel() {
        if (!panel.classList.contains('is-open')) { return; }
        panel.classList.remove('is-open');
        document.body.classList.remove('cl-panel-open');
        if (opener) { opener.focus(); }
    }

    document.addEventListener('click', function (e) {
        if (!e.target.closest) { return; }
        // Панель поверх списка: щелчок мимо неё (по затемнению) закрывает.
        if (panel.classList.contains('is-open') && !panel.contains(e.target) && !e.target.closest('.modal-backdrop')) {
            e.preventDefault();
            closePanel();
            return;
        }
        var link = e.target.closest('[data-client-open]');
        if (link) {
            if (e.ctrlKey || e.metaKey || e.shiftKey) { return; }   // в новой вкладке — карточка клиента
            opener = link;
            if (select(link.getAttribute('data-client-open'), false)) { e.preventDefault(); }
            return;
        }
        if (e.target.closest('[data-panel-close]')) { closePanel(); return; }
        var tr = e.target.closest('tr[data-client]');
        if (tr && !e.target.closest('a, button, input, form, summary')) {
            opener = tr.querySelector('[data-client-open]');
            select(tr.getAttribute('data-client'), false);
        }
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && panel.classList.contains('is-open') && !document.querySelector('.modal-backdrop[style*="flex"]')) {
            closePanel();
        }
    });

    // Сразу: выбранный в адресе (после платежа — тот же клиент), иначе на широком экране — первый в списке.
    var first = document.querySelector('tr[data-client]');
    var want = DATA.selected && clients[DATA.selected] ? String(DATA.selected) : null;
    if (want) {
        opener = document.querySelector('[data-client-open="' + want + '"]');
        if (narrow.matches) { select(want, false); } else { fill(clients[want]); }
    } else if (first && !narrow.matches) {
        fill(clients[first.getAttribute('data-client')]);
    }
})();
