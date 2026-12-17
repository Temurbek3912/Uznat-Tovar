/* ShopBase 7 — макеты: значки, общий каркас окна, штрихкоды EAN-13, QR-образец, подгонка окон под ширину. */
(function () {
  'use strict';

  var ICONS = {
    home: '<path d="M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6h-6v6H4a1 1 0 0 1-1-1z"/>',
    cart: '<circle cx="9" cy="20" r="1.5"/><circle cx="18" cy="20" r="1.5"/><path d="M2.5 3h2.6l2.4 12h11l2-8H6.2"/>',
    users: '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.6-3.6 3.3-5.5 6.5-5.5s5.9 1.9 6.5 5.5"/><path d="M16 4.6a3.5 3.5 0 0 1 0 6.8M18 14.8c2 .7 3.2 2.4 3.5 5.2"/>',
    box: '<path d="M3 7.5 12 3l9 4.5v9L12 21l-9-4.5z"/><path d="M3 7.5 12 12l9-4.5M12 12v9"/>',
    barcode: '<path d="M3 5v14M6 5v14M9.5 5v14M12 5v14M15.5 5v14M18 5v14M21 5v14"/>',
    cash: '<rect x="2.5" y="6" width="19" height="13" rx="2"/><path d="M2.5 10h19"/><circle cx="16.5" cy="14.5" r="1.3"/>',
    chart: '<path d="M4 20V11M10 20V4M16 20v-7M21 20H3"/>',
    gear: '<circle cx="12" cy="12" r="3"/><path d="M12 2.5v3M12 18.5v3M2.5 12h3M18.5 12h3M5.3 5.3l2.1 2.1M16.6 16.6l2.1 2.1M5.3 18.7l2.1-2.1M16.6 7.4l2.1-2.1"/>',
    eye: '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
    eyeoff: '<path d="M3 3l18 18"/><path d="M10.6 5.1A10 10 0 0 1 12 5c6.5 0 10 7 10 7a17 17 0 0 1-3.2 4.2M6.6 6.6C3.8 8.4 2 12 2 12s3.5 7 10 7a9.6 9.6 0 0 0 5.4-1.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/>',
    search: '<circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/>',
    plus: '<path d="M12 5v14M5 12h14"/>',
    minus: '<path d="M5 12h14"/>',
    trash: '<path d="M4 7h16M10 11v6M14 11v6M6 7l1 13h10l1-13M9 7V4h6v3"/>',
    printer: '<path d="M7 9V3h10v6"/><rect x="3" y="9" width="18" height="8" rx="2"/><path d="M7 14h10v7H7z"/>',
    user: '<circle cx="12" cy="8" r="4"/><path d="M4 21c.8-4 4-6 8-6s7.2 2 8 6"/>',
    useradd: '<circle cx="10" cy="8" r="4"/><path d="M2.5 21c.8-4 3.8-6 7.5-6 1.6 0 3 .3 4.2 1M18 14v6M15 17h6"/>',
    crown: '<path d="M3 8l4.5 4L12 5l4.5 7L21 8l-2 11H5z"/>',
    badge: '<rect x="5" y="3" width="14" height="18" rx="2"/><circle cx="12" cy="10" r="3"/><path d="M8.5 17c.6-1.8 2-2.6 3.5-2.6s2.9.8 3.5 2.6"/>',
    switch: '<path d="M4 8h13l-3-3M20 16H7l3 3"/>',
    phone: '<path d="M5 3h4l2 5-2.5 1.5a11 11 0 0 0 6 6L16 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 5a2 2 0 0 1 2-2z"/>',
    wifi: '<path d="M2 8.5a15 15 0 0 1 20 0M5 12a10 10 0 0 1 14 0M8.5 15.5a5 5 0 0 1 7 0"/><circle cx="12" cy="19" r="1"/>',
    lock: '<rect x="4" y="10.5" width="16" height="10.5" rx="2"/><path d="M8 10.5V7a4 4 0 0 1 8 0v3.5"/>',
    check: '<path d="m5 12.5 4.5 4.5L19 7.5"/>',
    chev: '<path d="m6 9 6 6 6-6"/>',
    back: '<path d="m15 6-6 6 6 6"/>',
    send: '<path d="M21 3 3 10.5l7 2.5 2.5 7z"/><path d="m10 13 4-4"/>',
    coins: '<circle cx="9" cy="9" r="6"/><path d="M15.5 9.3A6 6 0 1 1 9.3 15.5"/>',
    card: '<rect x="2.5" y="5" width="19" height="14" rx="2"/><path d="M2.5 10h19M6 15h4"/>',
    calendar: '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/>',
    truck: '<path d="M3 6h11v10H3zM14 9h4l3 3v4h-7"/><circle cx="7" cy="18" r="1.8"/><circle cx="17" cy="18" r="1.8"/>',
    scan: '<path d="M3 8V5a2 2 0 0 1 2-2h3M16 3h3a2 2 0 0 1 2 2v3M21 16v3a2 2 0 0 1-2 2h-3M8 21H5a2 2 0 0 1-2-2v-3M7 12h10"/>',
    filter: '<path d="M3 5h18l-7 8v6l-4 2v-8z"/>',
    tag: '<path d="M3 12V4h8l10 10-8 8z"/><circle cx="7.5" cy="8" r="1.4"/>',
    shield: '<path d="M12 3l8 3v6c0 4.5-3.4 8-8 9-4.6-1-8-4.5-8-9V6z"/><path d="m8.5 12 2.5 2.5 4.5-5"/>',
    x: '<path d="M6 6l12 12M18 6 6 18"/>',
    dots: '<circle cx="5" cy="12" r="1.2"/><circle cx="12" cy="12" r="1.2"/><circle cx="19" cy="12" r="1.2"/>',
    logout: '<path d="M15 4h4v16h-4M10 8l-4 4 4 4M6 12h10"/>',
    copy: '<rect x="8" y="8" width="13" height="13" rx="2"/><path d="M16 8V5a2 2 0 0 0-2-2H5a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h3"/>',
    receipt: '<path d="M6 3h12v18l-3-2-3 2-3-2-3 2z"/><path d="M9 8h6M9 12h6"/>',
    alert: '<path d="M12 3 2 20h20z"/><path d="M12 10v4M12 17v.5"/>',
    grid: '<rect x="4" y="4" width="7" height="7" rx="1.5"/><rect x="13" y="4" width="7" height="7" rx="1.5"/><rect x="4" y="13" width="7" height="7" rx="1.5"/><rect x="13" y="13" width="7" height="7" rx="1.5"/>',
    list: '<path d="M9 6h11M9 12h11M9 18h11"/><circle cx="4.5" cy="6" r="1"/><circle cx="4.5" cy="12" r="1"/><circle cx="4.5" cy="18" r="1"/>',
    sun: '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M2 12h2M20 12h2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>',
    moon: '<path d="M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5z"/>',
    monitor: '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>',
    camera: '<path d="M4 7h3l2-3h6l2 3h3v13H4z"/><circle cx="12" cy="13" r="3.5"/>',
    pencil: '<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m13 7 4 4"/>',
    shirt: '<path d="M8 3 3 6l2 4 2-1v12h10V9l2 1 2-4-5-3a4 4 0 0 1-8 0z"/>',
    dress: '<path d="M9 3h6l-1 5 4 13H6l4-13z"/>',
    shoe: '<path d="M3 16V8h5l2 4 8 2a3 3 0 0 1 3 3v1H3z"/><path d="M3 19.5h18"/>',
    bag: '<path d="M5 8h14l-1 13H6z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/>',
    jeans: '<path d="M6 3h12l1 18h-5l-2-11-2 11H5z"/>',
    gem: '<path d="M6 3h12l3 6-9 12L3 9z"/><path d="M3 9h18"/>',
    jacket: '<path d="M9 3h6l5 4v14h-5V9M9 3 4 7v14h5V9M9 3l3 4 3-4M12 7v14"/>',
    store: '<path d="M3 21V9l9-6 9 6v12"/><path d="M7 21v-8h10v8M7 17h10"/>'
  };

  // ---------- отчёт: столбики «продано / прибыль» за 20 дней (выдуманные цифры) ----------
  function paintBars(el) {
    var sold = [1.9, 2.4, 1.6, 2.8, 3.1, 1.2, 0.9, 2.2, 2.6, 2.0, 3.4, 2.7, 1.4, 1.1, 2.5, 2.9, 3.0, 2.3, 1.8, 3.45];
    var html = '';
    sold.forEach(function (v, i) {
      var h = Math.round(v / 3.6 * 100);
      html += '<div' + (i === sold.length - 1 ? ' class="today"' : '') + ' style="height:' + h + '%" title="' + (i + 1) + ' ноября: ' + v + ' млн">' +
        '<i style="height:100%"></i><b style="height:' + (27 + (i * 7) % 9) + '%"></b></div>';
    });
    el.innerHTML = html;
  }

  function ic(name) { return '<svg class="i" viewBox="0 0 24 24" aria-hidden="true">' + (ICONS[name] || '') + '</svg>'; }
  window.ic = ic;

  // <i data-i="name"></i> → значок
  function paintIcons(root) {
    root.querySelectorAll('[data-i]').forEach(function (el) { el.outerHTML = ic(el.getAttribute('data-i')); });
  }

  var NAV = [
    ['home', 'Главная', 'home', '--home'],
    ['sell', 'Продать', 'cart', '--sell'],
    ['clients', 'Клиенты и долги', 'users', '--clients'],
    ['goods', 'Товары', 'box', '--goods'],
    ['codes', 'Штрихкоды', 'barcode', '--codes'],
    ['cash', 'Касса', 'cash', '--cash'],
    ['reports', 'Отчёты', 'chart', '--reports']
  ];

  function shell(app) {
    var active = app.getAttribute('data-active');
    var hidden = app.getAttribute('data-hidden') === '1';
    var user = (app.getAttribute('data-user') || 'Nishonova|Владелец|Н').split('|');
    var side = '<aside class="side"><div class="brand"><div class="logo">MM</div><div><b>Made in Moda</b><small>Фергана · центр</small></div></div>';
    NAV.forEach(function (n) {
      var style = 'style="--c:var(' + n[3] + ');--c-soft:var(' + n[3] + '-soft)"';
      if (n[0] === 'sell') {
        side += '<a class="nav sell' + (active === 'sell' ? ' on' : '') + '"><span class="ico">' + ic(n[2]) + '</span>' + n[1] + '<kbd>F2</kbd></a>';
      } else {
        side += '<a class="nav' + (active === n[0] ? ' on' : '') + '" ' + style + '><span class="ico">' + ic(n[2]) + '</span>' + n[1] + '</a>';
      }
    });
    side += '<div class="grow"></div><a class="nav' + (active === 'settings' ? ' on' : '') + '" style="--c:var(--cash);--c-soft:var(--codes-soft)"><span class="ico">' + ic('gear') + '</span>Настройки</a></aside>';
    var top = '<div class="top"><div class="search">' + ic('search') + '<span>Найти клиента, товар или чек</span><kbd>Ctrl K</kbd></div>' +
      '<span class="chip ok"><span class="dot"></span>Смена открыта · с 09:02</span>' +
      (hidden
        ? '<span class="btn eye on">' + ic('eye') + 'Показать <kbd>F8</kbd></span>'
        : '<span class="btn eye">' + ic('eyeoff') + 'Скрыть <kbd>F8</kbd></span>') +
      '<span class="mode" title="Светлая или тёмная тема"><span data-mode="light">' + ic('sun') + '</span><span data-mode="dark">' + ic('moon') + '</span></span>' +
      '<span class="who"><span class="ava">' + user[2] + '</span><span><b>' + user[0] + '</b><small>' + user[1] + '</small></span>' + ic('chev') + '</span></div>';
    app.innerHTML = side + '<div class="main">' + top + app.innerHTML + '</div>';
  }

  // ---------- EAN-13 ----------
  var L = ['0001101','0011001','0010011','0111101','0100011','0110001','0101111','0111011','0110111','0001011'];
  var G = ['0100111','0110011','0011011','0100001','0011101','0111001','0000101','0010001','0001001','0010111'];
  var R = ['1110010','1100110','1101100','1000010','1011100','1001110','1010000','1000100','1001000','1110100'];
  var PAR = ['LLLLLL','LLGLGG','LLGGLG','LLGGGL','LGLLGG','LGGLLG','LGGGLL','LGLGLG','LGLGGL','LGGLGL'];

  function ean13(code12) {
    var s = 0;
    for (var i = 0; i < 12; i++) { s += Number(code12[i]) * (i % 2 ? 3 : 1); }
    return code12 + ((10 - s % 10) % 10);
  }

  function eanSvg(code) {
    var bits = '101';
    var p = PAR[Number(code[0])];
    for (var i = 1; i <= 6; i++) { bits += (p[i - 1] === 'L' ? L : G)[Number(code[i])]; }
    bits += '01010';
    for (var j = 7; j <= 12; j++) { bits += R[Number(code[j])]; }
    bits += '101';
    // 11 модулей тишины слева, 7 справа (GS1). Полосы — SVG, растягивается по высоте ячейки; цифры — обычный текст
    // под полосами (не сплющиваются на маленькой наклейке). Колонки цифр совпадают с половинами кода.
    var qz = 11, w = bits.length + qz + 7, rects = '';
    for (var k = 0; k < bits.length; k++) {
      if (bits[k] !== '1') continue;
      var guard = k < 3 || (k >= 45 && k < 50) || k >= 92;
      rects += '<rect x="' + (qz + k) + '" y="0" width="1.02" height="' + (guard ? 100 : 92) + '"/>';
    }
    return '<div class="ean" role="img" aria-label="Штрихкод ' + code + '">' +
      '<svg viewBox="0 0 ' + w + ' 100" preserveAspectRatio="none" fill="currentColor">' + rects + '</svg>' +
      '<div class="ean-d"><span>' + code[0] + '</span><span></span><span>' + code.slice(1, 7) + '</span><span></span><span>' + code.slice(7) + '</span><span></span></div></div>';
  }

  function paintLabels(root) {
    root.querySelectorAll('[data-ean]').forEach(function (el) { el.outerHTML = eanSvg(ean13(el.getAttribute('data-ean'))); });
    root.querySelectorAll('[data-code]').forEach(function (el) { el.textContent = ean13(el.getAttribute('data-code')); });
  }

  // ---------- QR-образец (картинка-заглушка, не настоящий код) ----------
  function paintQr(el) {
    var n = 25, seed = 7, cells = '';
    function rnd() { seed = (seed * 9301 + 49297) % 233280; return seed / 233280; }
    function finder(x, y) {
      return '<rect x="' + x + '" y="' + y + '" width="7" height="7"/><rect x="' + (x + 1) + '" y="' + (y + 1) + '" width="5" height="5" fill="#fff"/><rect x="' + (x + 2) + '" y="' + (y + 2) + '" width="3" height="3"/>';
    }
    for (var y = 0; y < n; y++) {
      for (var x = 0; x < n; x++) {
        var inF = (x < 8 && y < 8) || (x > n - 9 && y < 8) || (x < 8 && y > n - 9);
        if (!inF && rnd() > 0.52) cells += '<rect x="' + x + '" y="' + y + '" width="1" height="1"/>';
      }
    }
    el.innerHTML = '<svg viewBox="0 0 25 25" shape-rendering="crispEdges" fill="#000" aria-label="QR-код (образец)">' + cells + finder(0, 0) + finder(n - 7, 0) + finder(0, n - 7) + '</svg>';
  }

  // ---------- окна 1280/640 px ужимаются под ширину ----------
  function fit() {
    document.querySelectorAll('.fit').forEach(function (box) {
      var win = box.querySelector('.win');
      if (!win) return;
      var w = win.classList.contains('w640') ? 640 : 1280;
      var z = Math.min(1, box.clientWidth / w);
      win.style.zoom = z;
    });
  }

  // ---------- название на наклейке: 2 строки по центру, длинное — шрифт меньше, совсем длинное — «…» ----------
  // Блок названия фиксированной высоты, поэтому штрихкод и цена от длины названия не двигаются.
  function fitLabelNames(root) {
    root.querySelectorAll('.label .ln span').forEach(function (s) {
      var mm = 2.6;
      s.style.fontSize = mm + 'mm';
      while (s.scrollHeight > s.clientHeight + 1 && mm > 2.05) {
        mm = Math.round((mm - 0.1) * 100) / 100;
        s.style.fontSize = mm + 'mm';
      }
    });
  }

  // ---------- тема: только светлая (по умолчанию) и тёмная ----------
  var root = document.documentElement;
  function syncTheme() {
    var eff = root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
    document.querySelectorAll('.tsw button').forEach(function (b) {
      b.setAttribute('aria-pressed', String(b.getAttribute('data-theme-set') === eff));
    });
    document.querySelectorAll('.mode [data-mode]').forEach(function (s) {
      s.classList.toggle('on', s.getAttribute('data-mode') === eff);
    });
  }
  function setTheme(choice) {
    if (choice === 'dark') { root.setAttribute('data-theme', 'dark'); } else { root.removeAttribute('data-theme'); choice = 'light'; }
    try { localStorage.setItem('sb7-theme', choice); } catch (e) { /* без хранилища — просто не запоминаем */ }
    syncTheme();
  }

  document.querySelectorAll('.app').forEach(shell);
  paintIcons(document);
  paintLabels(document);
  document.querySelectorAll('[data-qr]').forEach(paintQr);
  document.querySelectorAll('#bars').forEach(paintBars);
  fit();
  window.addEventListener('resize', fit);

  var saved = null;
  try { saved = localStorage.getItem('sb7-theme'); } catch (e) { saved = null; }
  if (saved === 'dark') { root.setAttribute('data-theme', 'dark'); } else { root.removeAttribute('data-theme'); }
  syncTheme();
  document.querySelectorAll('.tsw button').forEach(function (b) {
    b.addEventListener('click', function () { setTheme(b.getAttribute('data-theme-set')); });
  });
  document.querySelectorAll('.mode [data-mode]').forEach(function (s) {
    s.style.cursor = 'pointer';
    s.addEventListener('click', function () { setTheme(s.getAttribute('data-mode')); });
  });

  // шрифты грузятся позже — подгоняем названия на наклейках после загрузки
  fitLabelNames(document);
  if (document.fonts && document.fonts.ready) { document.fonts.ready.then(function () { fitLabelNames(document); }); }
})();
