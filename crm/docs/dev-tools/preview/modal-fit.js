'use strict';
/**
 * Модальные окна на низком и узком экране телефона (быстро, ~20 с, без PHP):
 *   node docs/dev-tools/preview/modal-fit.js [корень проекта]
 *
 * Зачем: render.js рисует страницы с закрытыми окнами (display:none), поэтому их кнопки и размеры он не видит, а на низком
 * окне (панель браузера, открытая клавиатура, альбомная ориентация) окно выше экрана обрезалось и сверху, и снизу.
 * Проверяется для окна «Новый пароль» (settings, форма с двумя полями) и окна штрихкода (products):
 *  1) кнопка «×» достижима прокруткой (колёсиком, а не scrollTop — он двигает и overflow:hidden) при высоте окна 600, 300
 *     (телефон с клавиатурой) и 200 px (альбомная ориентация с клавиатурой); само окно ~320–345 px, помещается при высоте > ~360;
 *  2) кнопка отправки формы достижима так же;
 *  3) «×» не меньше 40×40 px на сенсорном экране;
 *  4) строки заголовка (в нём имя сотрудника) не заходят под кнопку «×» и не вылезают за края окна (длинное слово без дефисов);
 *  5) «×» закрывает окно; на широком экране окно по-прежнему по центру.
 * Код возврата 1 при любом провале.
 */
const fs = require('fs');
const path = require('path');
const ROOT = path.resolve(process.argv[2] || '.');
const { makeEnv, renderPage } = require('./runtime');
const { chromium } = require(process.env.PLAYWRIGHT_NODE || '/home/claude/.npm-global/lib/node_modules/playwright');

const PAGES = {
  settings: { name: 'settings', tpl: 'settings/index', uri: '/settings' },
  products: { name: 'products', tpl: 'products/index', uri: '/products' },
};
let failed = 0;
const check = (name, ok, extra = '') => { if (!ok) failed++; console.log(`  ${ok ? '✓' : '✗'} ${name}${ok || !extra ? '' : '\n      ' + extra}`); };

async function open(browser, spec, width, height, touch = true) {
  const c0 = { lang: 'ru', role: 'owner', userName: 'X' };
  const { html } = renderPage(ROOT, spec, makeEnv(ROOT, c0), c0);
  const ctx = await browser.newContext({ viewport: { width, height }, hasTouch: touch });
  const page = await ctx.newPage();
  await page.route('**/*', (r) => {
    const u = new URL(r.request().url());
    if (u.hostname !== 'app.local') return r.abort();
    if (u.pathname === '/p/x') return r.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: html });
    const f = path.join(ROOT, 'public', u.pathname);
    return fs.existsSync(f) && fs.statSync(f).isFile() ? r.fulfill({ status: 200, path: f }) : r.fulfill({ status: 404, body: '' });
  });
  await page.goto('http://app.local/p/x', { waitUntil: 'load' });
  await page.waitForTimeout(150);
  return { page, ctx };
}

// Длинное слово БЕЗ дефисов: по дефису браузер переносит и так, а без overflow-wrap такое слово вылезает из заголовка под «×».
// (31 буква: заведомо шире окна в любом шрифте, превью рисует запасным, у настоящего Manrope слова шире.)
const LONG_NAME = 'Иванов Абдуллаходжаевичевскийзадеоглы';
// отчёт о положении кнопок внутри окна с id = modalId; submitSel — кнопка отправки или null
const rects = (page, modalId, submitSel) => page.evaluate(([id, sub]) => {
  const m = document.getElementById(id); const box = m.querySelector('.modal-box');
  const close = m.querySelector('.modal-close').getBoundingClientRect();
  const s = sub ? m.querySelector(sub).getBoundingClientRect() : null;
  const h3 = m.querySelector('h3'); const lines = [];
  const rg = document.createRange(); rg.selectNodeContents(h3);
  for (const q of rg.getClientRects()) lines.push({ left: Math.round(q.left), right: Math.round(q.right), top: Math.round(q.top), bottom: Math.round(q.bottom) });
  const b = box.getBoundingClientRect();
  return {
    vh: innerHeight, closeTop: Math.round(close.top), closeLeft: Math.round(close.left), closeRight: Math.round(close.right), closeBottom: Math.round(close.bottom), closeW: Math.round(close.width), closeH: Math.round(close.height),
    submitTop: s ? Math.round(s.top) : null, submitBottom: s ? Math.round(s.bottom) : null, lines, boxCenterY: Math.round((b.top + b.bottom) / 2), boxLeft: Math.round(b.left), boxRight: Math.round(b.right),
  };
}, [modalId, submitSel]);

async function scrollBackdrop(page, dy, vh) {
  await page.mouse.move(4, Math.round(vh / 2));   // над подложкой, вне самого окна
  await page.mouse.wheel(0, dy); await page.waitForTimeout(250);
}

async function runModal(browser, label, spec, openJs, modalId, submitSel, closeJs) {
  for (const [width, height] of [[390, 600], [390, 300], [390, 200], [320, 568], [320, 200]]) {
    console.log(`\n${label}, окно ${width}×${height}:`);
    const { page, ctx } = await open(browser, spec, width, height);
    await page.evaluate(openJs); await page.waitForTimeout(300);
    await scrollBackdrop(page, -3000, height);
    let r = await rects(page, modalId, submitSel);
    check('«×» достижима: после прокрутки к началу кнопка в окне', r.closeTop >= 0 && r.closeBottom <= r.vh, JSON.stringify(r));
    check('«×» не меньше 40×40 px (палец)', r.closeW >= 40 && r.closeH >= 40, `${r.closeW}×${r.closeH}`);
    // настоящее пересечение прямоугольников: по горизонтали любое, по вертикали больше 2 px (касание краем не считается)
    const under = r.lines.filter((q) => q.right > r.closeLeft && q.left < r.closeRight && Math.min(q.bottom, r.closeBottom) - Math.max(q.top, r.closeTop) > 2);
    check('строки заголовка не заходят под «×»', under.length === 0, JSON.stringify({ closeLeft: r.closeLeft, closeRight: r.closeRight, closeTop: r.closeTop, closeBottom: r.closeBottom, under }));
    const out = r.lines.filter((q) => q.left < r.boxLeft || q.right > r.boxRight);
    check('заголовок не вылезает за края окна (длинное слово переносится)', out.length === 0, JSON.stringify({ boxLeft: r.boxLeft, boxRight: r.boxRight, out }));
    if (submitSel) {
      await scrollBackdrop(page, 3000, height);
      r = await rects(page, modalId, submitSel);
      check('кнопка отправки достижима: после прокрутки к концу целиком в окне', r.submitTop >= 0 && r.submitBottom <= r.vh, JSON.stringify(r));
    }
    await page.evaluate(closeJs); await page.waitForTimeout(150);
    const hidden = await page.evaluate((id) => getComputedStyle(document.getElementById(id)).display === 'none', modalId);
    check('закрытие скрывает окно', hidden);
    await ctx.close();
  }
}

(async () => {
  const browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL || undefined });
  await runModal(browser, 'Окно «Новый пароль»', PAGES.settings, `(() => { const b = document.createElement('button'); b.type = 'button'; b.setAttribute('data-reset-password', '1'); b.setAttribute('data-name', ${JSON.stringify(LONG_NAME)}); document.body.appendChild(b); b.click(); b.remove(); })()`, 'resetPwdModal', '#resetPwdForm button[type=submit]', "document.querySelector('#resetPwdModal .modal-close').click()");
  await runModal(browser, 'Окно штрихкода', PAGES.products, `(() => { const b = document.createElement('button'); b.type = 'button'; b.setAttribute('data-show-barcode', '4600000000001'); b.setAttribute('data-name', ${JSON.stringify(LONG_NAME)}); document.body.appendChild(b); b.click(); b.remove(); })()`, 'barcodeModal', null, "document.querySelector('#barcodeModal .modal-close').click()");

  console.log('\nШирокий экран 1440×900 (мышь):');
  {
    const { page, ctx } = await open(browser, PAGES.settings, 1440, 900, false);
    await page.evaluate(`(() => { const b = document.createElement('button'); b.type = 'button'; b.setAttribute('data-reset-password', '1'); b.setAttribute('data-name', ${JSON.stringify(LONG_NAME)}); document.body.appendChild(b); b.click(); b.remove(); })()`); await page.waitForTimeout(300);
    const r = await rects(page, 'resetPwdModal', '#resetPwdForm button[type=submit]');
    check('окно по-прежнему по центру по вертикали (±2 px)', Math.abs(r.boxCenterY - 450) <= 2, JSON.stringify(r));
    await ctx.close();
  }

  await browser.close();
  console.log(failed ? `\nПРОВАЛОВ: ${failed}` : '\nOK — окна достижимы на низком и узком экране, «×» удобно нажимать');
  process.exit(failed ? 1 : 0);
})();
