'use strict';
/**
 * Отрисовывает страницы проекта БЕЗ PHP и проверяет вёрстку в настоящем Chromium.
 *   node docs/dev-tools/preview/render.js <корень проекта> [папка вывода] [фильтр по имени страницы]
 * Результат: скриншоты (desktop / tablet / mobile) и report.json с находками аудита.
 * Данные в страницах — правдоподобные заглушки (см. runtime.js), а не настоящие.
 */
const fs = require('fs');
const path = require('path');
const { makeEnv, renderPage } = require('./runtime');
const { chromium } = require(process.env.PLAYWRIGHT_NODE || '/home/claude/.npm-global/lib/node_modules/playwright');

const ROOT = path.resolve(process.argv[2] || '.');
const OUT = path.resolve(process.argv[3] || '/tmp/preview');
const FILTER = process.argv[4] || '';

const PAGES = [
  { name: 'login', tpl: 'auth/login', noLayout: true, role: null },
  { name: 'dashboard', tpl: 'dashboard/home', uri: '/dashboard' },
  { name: 'overview', tpl: 'dashboard/overview', uri: '/dashboard/overview' },
  { name: 'clients', tpl: 'clients/index', uri: '/clients' },
  { name: 'client-show', tpl: 'clients/show', uri: '/clients/1' },
  { name: 'client-new', tpl: 'clients/create', uri: '/clients/create' },
  { name: 'products', tpl: 'products/index', uri: '/products' },
  { name: 'product-new', tpl: 'products/create', uri: '/products/create' },
  { name: 'sale-new', tpl: 'sales/create', uri: '/sales/create' },
  { name: 'sales', tpl: 'sales/index', uri: '/sales' },
  { name: 'receipt', tpl: 'sales/receipt', noLayout: true, uri: '/sales/1' },
  { name: 'debts', tpl: 'debts/index', uri: '/debts' },
  { name: 'returns', tpl: 'returns/index', uri: '/returns' },
  // График «Деньги по дням»: ReportService::cashByDay всегда отдаёт списки чисел — заглушка по умолчанию их не даёт.
  { name: 'reports', tpl: 'reports/index', uri: '/reports',
    vars: { cashChart: { labels: ['01.10', '02.10', '03.10', '04.10', '05.10'], cash: [1200000, 850000, 0, 2300000, 640000],
                         card: [300000, 0, 450000, 120000, 0], out: [0, 200000, 0, 0, 150000] } } },
  { name: 'categories', tpl: 'categories/index', uri: '/categories' },
  { name: 'settings', tpl: 'settings/index', uri: '/settings' },
  { name: 'not-found', tpl: 'errors/404', noLayout: true },
];
// Цель нажатия: мышью хватает 32 px, пальцем — 40 (CSS обещает 40–44 при `(max-width: 900px), (pointer: coarse)`).
// `touch: true` включает `hasTouch`, а с ним `(pointer: coarse)`; `touch-wide` проверяет вторую половину условия —
// широкое окно с тачскрином (ноутбук-трансформер, планшет в альбомной ориентации), которое по ширине не попадает под 900 px.
const MIN_TARGET_MOUSE = 32;
const MIN_TARGET_TOUCH = Number(process.env.PREVIEW_TOUCH_MIN || 40);
const VIEWPORTS = [
  { key: 'desktop', width: 1440, height: 900, touch: false },
  { key: 'tablet', width: 820, height: 1180, touch: true },
  { key: 'mobile', width: 390, height: 844, touch: true },
  { key: 'touch-wide', width: 1280, height: 800, touch: true },
];

// Добавляет в `base` находки из `extra`, которых там не было (по одному: одинаковые строки считаются по количеству), с пометкой `tag`.
function mergeNew(base, extra, tag) {
  for (const k of Object.keys(base)) {
    if (!Array.isArray(base[k]) || !Array.isArray(extra[k])) continue;
    const rest = base[k].slice();
    for (const item of extra[k]) { const j = rest.indexOf(item); if (j >= 0) rest.splice(j, 1); else base[k].push(tag + ' ' + item); }
  }
}

// -------------------------------------------------------------- аудит внутри страницы
function auditInPage(minTarget) {
  const res = { overflowX: false, wide: [], contrast: [], smallTargets: [], noLabel: [], noAlt: [], dupIds: [], h1: 0, fonts: '', emptyLinks: [] };
  const vw = window.innerWidth;
  res.overflowX = document.documentElement.scrollWidth > vw + 1;
  res.fonts = getComputedStyle(document.body).fontFamily;
  res.h1 = document.querySelectorAll('h1').length;

  const sel = (el) => {
    let s = el.tagName.toLowerCase();
    if (el.id) return s + '#' + el.id;
    const cls = (el.getAttribute('class') || '').trim().split(/\s+/).filter(Boolean).slice(0, 2).join('.');
    return cls ? s + '.' + cls : s;
  };
  const visible = (el) => {
    const r = el.getBoundingClientRect();
    const cs = getComputedStyle(el);
    return r.width > 0 && r.height > 0 && cs.visibility !== 'hidden' && cs.display !== 'none' && parseFloat(cs.opacity) > 0.05;
  };
  const parseColor = (c) => {
    const m = c.match(/rgba?\(([^)]+)\)/);
    if (!m) return null;
    const p = m[1].split(/[ ,/]+/).filter(Boolean).map(Number);
    return { r: p[0], g: p[1], b: p[2], a: p[3] === undefined ? 1 : p[3] };
  };
  const over = (fg, bg) => ({ r: fg.r * fg.a + bg.r * (1 - fg.a), g: fg.g * fg.a + bg.g * (1 - fg.a), b: fg.b * fg.a + bg.b * (1 - fg.a), a: 1 });
  const lum = ({ r, g, b }) => {
    const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); };
    return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b);
  };
  const bgOf = (el) => {
    let n = el;
    const layers = [];
    while (n && n.nodeType === 1) {
      const cs = getComputedStyle(n);
      if (cs.backgroundImage && cs.backgroundImage !== 'none') return null;   // градиент/картинка — не считаем
      const c = parseColor(cs.backgroundColor);
      if (c && c.a > 0) { layers.push(c); if (c.a >= 1) break; }
      n = n.parentElement;
    }
    let base = { r: 255, g: 255, b: 255, a: 1 };
    for (let i = layers.length - 1; i >= 0; i--) base = over(layers[i], base);
    return base;
  };

  // широкие элементы
  for (const el of document.querySelectorAll('body *')) {
    if (!visible(el)) continue;
    const r = el.getBoundingClientRect();
    if (r.right > vw + 2 && getComputedStyle(el).position !== 'fixed') {
      // Элемент, полностью обрезанный родителем с overflow:hidden/clip в пределах экрана (например, визуально скрытая шапка
      // таблицы-карточек), экран не расширяет — не считаем. Прокручиваемые обёртки (overflow:auto) НЕ исключаем: широкая
      // таблица, которую приходится листать вбок, — именно то, о чём аудит должен сообщать.
      let clipped = false;
      for (let a = el.parentElement; a && a !== document.body; a = a.parentElement) {
        const ov = getComputedStyle(a).overflowX;
        if ((ov === 'hidden' || ov === 'clip') && a.getBoundingClientRect().right <= vw + 2) { clipped = true; break; }
      }
      if (!clipped && res.wide.length < 6) res.wide.push(sel(el) + ' (правый край ' + Math.round(r.right) + 'px)');
    }
  }

  // контраст
  const seen = new Set();
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
  let node;
  while ((node = walker.nextNode())) {
    const txt = node.nodeValue.trim();
    if (!txt) continue;
    const el = node.parentElement;
    if (!el || !visible(el) || /^(SCRIPT|STYLE)$/.test(el.tagName)) continue;
    const cs = getComputedStyle(el);
    const fg = parseColor(cs.color);
    const bg = bgOf(el);
    if (!fg || !bg) continue;
    const f = over(fg, bg);
    const L1 = lum(f), L2 = lum(bg);
    const ratio = (Math.max(L1, L2) + 0.05) / (Math.min(L1, L2) + 0.05);
    const size = parseFloat(cs.fontSize);
    const bold = parseInt(cs.fontWeight, 10) >= 700;
    const need = (size >= 24 || (size >= 18.66 && bold)) ? 3 : 4.5;
    if (ratio < need) {
      const key = sel(el) + cs.color + JSON.stringify(bg);
      if (seen.has(key)) continue;
      seen.add(key);
      if (res.contrast.length < 25) res.contrast.push({ el: sel(el), text: txt.slice(0, 30), ratio: Math.round(ratio * 100) / 100, need, size: Math.round(size), fg: cs.color });
    }
  }

  // размеры целей нажатия и подписи
  const inter = document.querySelectorAll('a[href], button, input:not([type=hidden]), select, textarea, [role=button], summary');
  for (const el of inter) {
    if (!visible(el)) continue;
    const r = el.getBoundingClientRect();
    // Исключение WCAG 2.5.8: ссылка внутри предложения («Нет в списке? Добавить клиента.») может быть ниже строки; ссылки в ячейках
    // таблиц, списках и навигации — нет. Крупнее такую ссылку делает класс tap-link там, где её нажимают пальцем (кассa).
    const inlineInSentence = el.tagName === 'A' && el.parentElement && !el.closest('td, th, li, nav, button') &&
      (el.parentElement.textContent.trim().length - el.textContent.trim().length) > 6;
    if (Math.min(r.width, r.height) < minTarget && !inlineInSentence && res.smallTargets.length < 15) {
      res.smallTargets.push(sel(el) + ' ' + Math.round(r.width) + '×' + Math.round(r.height) + (el.textContent.trim() ? ' «' + el.textContent.trim().slice(0, 18) + '»' : ''));
    }
    const tag = el.tagName;
    const hasText = el.textContent.trim().length > 0 || el.querySelector('img[alt]:not([alt=""])');
    const aria = el.getAttribute('aria-label') || el.getAttribute('aria-labelledby') || el.getAttribute('title');
    if ((tag === 'A' || tag === 'BUTTON') && !hasText && !aria) res.emptyLinks.push(sel(el));
    if (/^(INPUT|SELECT|TEXTAREA)$/.test(tag) && el.type !== 'submit' && el.type !== 'button') {
      const labelled = aria || (el.id && document.querySelector('label[for="' + CSS.escape(el.id) + '"]')) || el.closest('label');
      if (!labelled && res.noLabel.length < 12) res.noLabel.push(sel(el) + (el.placeholder ? ' placeholder=«' + el.placeholder.slice(0, 20) + '»' : ''));
    }
  }
  for (const img of document.querySelectorAll('img')) if (!img.hasAttribute('alt')) res.noAlt.push(img.getAttribute('src'));
  const ids = {};
  for (const el of document.querySelectorAll('[id]')) ids[el.id] = (ids[el.id] || 0) + 1;
  res.dupIds = Object.keys(ids).filter((k) => ids[k] > 1);
  return res;
}

// -------------------------------------------------------------- основной цикл
(async () => {
  fs.mkdirSync(path.join(OUT, 'shots'), { recursive: true });
  const report = { pages: {}, errors: {} };
  const browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL || undefined });
  const lang = process.env.PREVIEW_LANG || 'ru';

  const htmlByName = {};
  for (const spec of PAGES) {
    if (FILTER && !spec.name.includes(FILTER)) continue;
    const ctx = { lang, role: spec.role === undefined ? 'owner' : spec.role, userName: 'Нишонова Дилфуза' };
    const env = makeEnv(ROOT, ctx);
    try {
      const { html, missingVars } = renderPage(ROOT, spec, env, ctx);
      htmlByName[spec.name] = html;
      report.pages[spec.name] = { missing: [...missingVars, ...env.missing].slice(0, 20), bytes: html.length };
    } catch (e) {
      report.errors[spec.name] = String(e.message).slice(0, 700);
    }
  }

  for (const [name, html] of Object.entries(htmlByName)) {
    for (const vp of VIEWPORTS) {
      const ctx = await browser.newContext({ viewport: { width: vp.width, height: vp.height }, locale: 'ru-RU', hasTouch: vp.touch });
      const page = await ctx.newPage();
      const consoleErrors = [];
      page.on('console', (m) => { if (m.type() === 'error') consoleErrors.push(m.text().slice(0, 200)); });
      page.on('response', (r) => { if (r.status() >= 400) consoleErrors.push('HTTP ' + r.status() + ' ' + new URL(r.url()).pathname); });
      page.on('pageerror', (e) => consoleErrors.push('pageerror: ' + String(e.message).slice(0, 200)));
      await page.route('**/*', (route) => {
        const u = new URL(route.request().url());
        if (u.hostname !== 'app.local') return route.abort();
        if (u.pathname === '/p/' + name) return route.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: html });
        const f = path.join(ROOT, 'public', u.pathname);
        if (fs.existsSync(f) && fs.statSync(f).isFile()) return route.fulfill({ status: 200, path: f });
        return route.fulfill({ status: 404, body: '' });
      });
      await page.goto('http://app.local/p/' + name, { waitUntil: 'load' });
      await page.waitForTimeout(1400);
      const audit = await page.evaluate(auditInPage, vp.touch ? MIN_TARGET_TOUCH : MIN_TARGET_MOUSE);
      audit.consoleErrors = consoleErrors;
      const minT = vp.touch ? MIN_TARGET_TOUCH : MIN_TARGET_MOUSE;
      // Скрытое первый проход не видит (visible() пропускает visibility:hidden и display:none), поэтому показываем его,
      // прогоняем тот же аудит и добавляем то, чего не было в первом проходе, с пометкой. ВАЖНО: всё это — ДО скриншота:
      // fullPage-скриншот Playwright сбрасывает эмуляцию касания (pointer: coarse становится false), и размеры меняются.
      // После каждого прохода страница возвращается в исходное состояние, чтобы скриншот остался прежним.
      // 1) На ≤900 px меню закрыто с visibility: hidden — открываем, пометка «[меню]».
      if (vp.width <= 900) {
        const opened = await page.evaluate(() => { const sb = document.getElementById('sidebar'); if (!sb) return false; sb.classList.add('open'); return true; });
        if (opened) {
          await page.waitForTimeout(350);   // выезд 0.2 s
          mergeNew(audit, await page.evaluate(auditInPage, minT), '[меню]');
          await page.evaluate(() => document.getElementById('sidebar').classList.remove('open'));
          await page.waitForTimeout(350);   // меню снова закрыто: иначе его элементы попали бы и в проход по окнам
        }
      }
      // 2) Модальные окна (.modal-backdrop) закрыты display:none — показываем все, пометка «[окно]».
      const modals = await page.evaluate(() => { const els = document.querySelectorAll('.modal-backdrop'); els.forEach((m) => { m.dataset.prevDisplay = m.style.display; m.style.display = 'flex'; }); return els.length; });
      if (modals) {
        await page.waitForTimeout(400);   // анимация popIn 0.2 s: в её середине окно сжато до 95 %, и размеры занижены
        mergeNew(audit, await page.evaluate(auditInPage, minT), '[окно]');
        await page.evaluate(() => document.querySelectorAll('.modal-backdrop').forEach((m) => { m.style.display = m.dataset.prevDisplay; }));
      }
      await page.screenshot({ path: path.join(OUT, 'shots', `${name}.${vp.key}.png`), fullPage: true });
      report.pages[name][vp.key] = audit;
      await ctx.close();
    }
  }
  await browser.close();
  fs.writeFileSync(path.join(OUT, 'report.json'), JSON.stringify(report, null, 2));
  console.log('Страниц отрисовано:', Object.keys(htmlByName).length, '| ошибок разбора:', Object.keys(report.errors).length);
  for (const [k, v] of Object.entries(report.errors)) console.log('  ✗', k, '—', v.split('\n')[0]);
})();
