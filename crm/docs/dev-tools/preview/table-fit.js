'use strict';
/**
 * Проверка режима «таблица / карточки» (stack-sm) без PHP — в настоящем Chromium.
 *   node docs/dev-tools/preview/table-fit.js [корень проекта]        (язык: PREVIEW_LANG=uz для узбекского)
 * 1) Матрица «ширина экрана × страница»: что показано (К — карточки, Т — таблица, М — смешано) и нет ли
 *    горизонтальной прокрутки (!). Ожидание: «!» нигде; на телефонах только карточки; на широких экранах таблица.
 * 2) Динамика: вкладка настроек «Сотрудники» (скрыта при загрузке), смена ширины окна после загрузки, раскрытие <details>.
 * Код возврата 0 — всё в порядке, 1 — есть горизонтальная прокрутка или упала динамическая проверка.
 * Данные в страницах — правдоподобные заглушки (runtime.js), поэтому ширины приблизительные.
 */
const fs = require('fs');
const path = require('path');
const ROOT = path.resolve(process.argv[2] || '.');
const { makeEnv, renderPage } = require('./runtime');
const { chromium } = require(process.env.PLAYWRIGHT_NODE || '/home/claude/.npm-global/lib/node_modules/playwright');

const LANG = process.env.PREVIEW_LANG || 'ru';
const PAGES = [
  { name: 'returns', tpl: 'returns/index', uri: '/returns' },
  { name: 'debts', tpl: 'debts/index', uri: '/debts' },
  { name: 'sales', tpl: 'sales/index', uri: '/sales' },
  { name: 'reports', tpl: 'reports/index', uri: '/reports' },        // таблица «Движение денег» внутри <details>
  { name: 'settings', tpl: 'settings/index', uri: '/settings' },
];
const SALE_NEW = { name: 'sale-new', tpl: 'sales/create', uri: '/sales/create' };
const CART_WIDTHS = [320, 390, 768, 1024, 1280, 1440, 1920];
// Товары с длинными названиями — худший случай для ширины корзины.
const CART_PRODUCTS = [
  { id: 1, model: 'Платье «Лейла» вечернее шёлковое с вышивкой', sale_price: 1250000, qty_in_stock: 9, photo: '', barcode: '2000000000015' },
  { id: 2, model: 'Блузка', sale_price: 480000, qty_in_stock: 4, photo: '', barcode: '2000000000022' },
  { id: 3, model: 'Костюм классический двубортный', sale_price: 2300000, qty_in_stock: 7, photo: '', barcode: '2000000000039' },
];
const WIDTHS = [320, 390, 640, 768, 820, 900, 901, 1024, 1100, 1180, 1280, 1366, 1440];

async function open(browser, spec, width, lang = LANG) {
  const ctx0 = { lang, role: 'owner', userName: 'Нишонова Дилфуза' };
  const { html } = renderPage(ROOT, spec, makeEnv(ROOT, ctx0), ctx0);
  const ctx = await browser.newContext({ viewport: { width, height: 900 } });
  const page = await ctx.newPage();
  await page.route('**/*', (r) => {
    const u = new URL(r.request().url());
    if (u.hostname !== 'app.local') return r.abort();
    if (u.pathname === '/p/x') return r.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: html });
    if (u.pathname === '/products/search') return r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(CART_PRODUCTS) });
    const f = path.join(ROOT, 'public', u.pathname);
    return fs.existsSync(f) && fs.statSync(f).isFile() ? r.fulfill({ status: 200, path: f }) : r.fulfill({ status: 404, body: '' });
  });
  await page.goto('http://app.local/p/x', { waitUntil: 'load' });
  await page.waitForTimeout(200);
  return { page, ctx };
}

const tableState = (page) => page.evaluate(() => {
  const ts = [...document.querySelectorAll('table.stack-sm')].filter((t) => t.offsetWidth);          // только видимые
  const over = ts.some((t) => !t.classList.contains('is-stacked') && t.offsetWidth > t.parentElement.clientWidth + 1);
  return { n: ts.length, stacked: ts.filter((t) => t.classList.contains('is-stacked')).length, over,
           page: document.documentElement.scrollWidth > innerWidth + 1 };
});

// Наполняет корзину так же, как кассир: фокус в поле поиска → список → клик по товару.
async function fillCart(page, n) {
  for (let i = 0; i < n; i++) {
    await page.evaluate(() => document.getElementById('productSearch').blur());
    await page.focus('#productSearch');
    await page.waitForSelector('#productResults .item', { state: 'visible' });
    await page.click(`#productResults .item:nth-child(${i + 1})`);
    await page.waitForTimeout(80);
  }
  await page.waitForTimeout(250);
}

// Оракул: сколько видимых таблиц сейчас в состоянии, не совпадающем с «правильным» (карточки ⇔ не помещается или места < 480px).
// Считает сам, не доверяя скрипту страницы, — поэтому ловит и случай, когда пересчёт вообще не запускали.
const mismatches = (page) => page.evaluate(() => {
  let bad = 0;
  for (const t of document.querySelectorAll('table.stack-sm')) {
    const wrap = t.parentElement;
    if (!wrap.clientWidth) continue;                                            // скрыта целиком — решения ещё нет
    const had = t.classList.contains('is-stacked');
    t.classList.remove('is-stacked');
    const cs = getComputedStyle(wrap);
    const avail = wrap.clientWidth - (parseFloat(cs.paddingLeft) || 0) - (parseFloat(cs.paddingRight) || 0);
    const should = t.offsetWidth > avail + 1 || avail < 480;
    if (had) t.classList.add('is-stacked');
    if (should !== had) bad++;
  }
  return bad;
});

(async () => {
  const browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL || undefined });
  let bad = 0;
  console.log(`язык: ${LANG}\n${'экран →'.padEnd(13)}${WIDTHS.map((w) => String(w).padStart(5)).join('')}`);
  for (const spec of PAGES) {
    const row = [];
    for (const w of WIDTHS) {
      const { page, ctx } = await open(browser, spec, w);
      await page.evaluate(() => document.querySelectorAll('details').forEach((d) => { d.open = true; }));
      await page.waitForTimeout(250);
      const s = await tableState(page);
      const mode = s.n === 0 ? '-' : s.stacked === 0 ? 'Т' : s.stacked === s.n ? 'К' : 'М';
      const flag = s.over || s.page ? '!' : ' ';
      if (flag === '!') bad++;
      row.push((mode + flag).padStart(5));
      await ctx.close();
    }
    console.log(spec.name.padEnd(13) + row.join(''));
  }

  // ---- Корзина продажи: строки рисует JS (renderCart), подписи и режим должны появляться сами ----
  console.log(`\nКорзина продажи, 3 товара с длинными названиями («!» — прокрутка вбок или подписи не те)\n${'экран →'.padEnd(13)}${CART_WIDTHS.map((w) => String(w).padStart(5)).join('')}`);
  for (const lang of ['ru', 'uz']) {
    const row = [];
    for (const w of CART_WIDTHS) {
      const { page, ctx } = await open(browser, SALE_NEW, w, lang);
      await fillCart(page, 3);
      const r = await page.evaluate(() => {
        const t = document.querySelector('#cartBody').closest('table');
        const heads = [...t.querySelectorAll('thead th')].map((th) => th.textContent.replace(/\s+/g, ' ').trim());
        const rows = [...t.querySelectorAll('tbody tr')].filter((tr) => !tr.classList.contains('stack-note'));
        const labelsOk = rows.length === 3 && rows.every((tr) => [1, 2, 3, 4].every((i) => tr.children[i].dataset.label === heads[i]));
        return { stacked: t.classList.contains('is-stacked'), labelsOk,
                 over: !t.classList.contains('is-stacked') && t.offsetWidth > t.parentElement.clientWidth + 1,
                 page: document.documentElement.scrollWidth > innerWidth + 1 };
      });
      const flag = r.over || r.page || !r.labelsOk || (await mismatches(page)) ? '!' : ' ';
      if (flag === '!') bad++;
      row.push(((r.stacked ? 'К' : 'Т') + flag).padStart(5));
      await ctx.close();
    }
    console.log(lang.padEnd(13) + row.join(''));
  }

  const dyn = [];
  const check = (name, ok) => { dyn.push([name, ok]); if (!ok) bad++; };
  for (const w of [390, 1024, 1440]) {                                         // скрытая при загрузке вкладка настроек
    const { page, ctx } = await open(browser, PAGES[4], w);
    await page.click('#settingsTabs a[data-tab="staff"]');
    await page.waitForTimeout(300);
    const r = await page.evaluate(() => { const t = document.querySelector('[data-tab-panel="staff"] table.stack-sm');
      return { stacked: t.classList.contains('is-stacked'), over: !t.classList.contains('is-stacked') && t.offsetWidth > t.parentElement.clientWidth + 1 }; });
    check(`вкладка «Сотрудники» @${w}: ${w >= 1440 ? 'таблица' : 'карточки'}, без прокрутки`, !r.over && r.stacked === (w < 1440) && (await mismatches(page)) === 0);
    await ctx.close();
  }
  { const { page, ctx } = await open(browser, PAGES[0], 1440);                  // смена ширины окна уже после загрузки
    const seq = [];
    for (const w of [1440, 390, 1024, 1440, 820, 1440]) {
      await page.setViewportSize({ width: w, height: 900 });
      await page.waitForTimeout(350);
      seq.push(`${w}:${(await tableState(page)).stacked ? 'К' : 'Т'}${(await mismatches(page)) ? '✗' : ''}`);
    }
    check(`смена ширины окна «Возвраты»: ${seq.join(' ')}`, seq.join(' ') === '1440:Т 390:К 1024:К 1440:Т 820:К 1440:Т');
    await ctx.close(); }
  for (const w of [390, 1024, 1280, 1440]) {                                     // <details> «Движение денег» в отчётах
    const { page, ctx } = await open(browser, PAGES[3], w);
    // Длинное примечание без пробелов в закрытом блоке: пока он закрыт, таблица не отрисована и её ширина неизвестна; после
    // раскрытия она шире места на ЛЮБОМ экране — пересчёт обязан сработать именно на раскрытие (слушатель toggle).
    await page.evaluate(() => { const d = document.querySelector('details.cash-moves'); d.open = false;
      const c = d.querySelector('table.stack-sm tbody tr td:last-child'); if (c) c.textContent = 'Ы'.repeat(150); });
    await page.waitForTimeout(100);
    await page.click('details.cash-moves > summary');
    await page.waitForTimeout(300);
    const r = await page.evaluate(() => { const t = document.querySelector('details[open] table.stack-sm');
      return t ? { over: !t.classList.contains('is-stacked') && t.offsetWidth > t.parentElement.clientWidth + 1, stacked: t.classList.contains('is-stacked') } : null; });
    check(`раскрытие «Движение денег» с длинным примечанием @${w}: карточки, без прокрутки`, !!r && r.stacked && !r.over && (await mismatches(page)) === 0);
    await ctx.close();
  }

  for (const w of [390, 1440]) {                                                // корзина работает в обоих режимах
    const { page, ctx } = await open(browser, SALE_NEW, w, 'ru');
    await fillCart(page, 3);
    const total = async () => (await page.textContent('#totalPreview')).replace(/\D/g, '');
    const before = await total();
    await page.fill('#cartBody tr:nth-child(1) .qtyInput', '2');
    await page.press('#cartBody tr:nth-child(1) .qtyInput', 'Tab');
    await page.waitForTimeout(200);
    check(`корзина @${w}: смена количества пересчитывает итог (${before} → ${await total()})`, before === '4030000' && (await total()) === '5280000');
    const inst = () => page.evaluate(() => getComputedStyle(document.getElementById('installmentFields')).display);
    const i0 = await inst();
    await page.check('#cartBody tr:nth-child(2) .creditCheck');
    await page.waitForTimeout(200);
    check(`корзина @${w}: отметка «В долг» открывает блок рассрочки`, i0 === 'none' && (await inst()) !== 'none');
    if (w === 390) {
      const sz = await page.evaluate(() => { const tr = document.querySelector('#cartBody tr'); const h = (q) => tr.querySelector(q).getBoundingClientRect().height;
        return { qty: h('.qtyInput'), price: h('.priceInput'), del: h('button.cart-remove'), chk: h('.creditCheck') }; });
      check(`корзина @390: цели нажатия — поля и «удалить» ≥44px, флажок ≥32px (${Math.round(sz.qty)}/${Math.round(sz.price)}/${Math.round(sz.del)}/${Math.round(sz.chk)})`,
            sz.qty >= 44 && sz.price >= 44 && sz.del >= 44 && sz.chk >= 32);
    }
    for (let i = 0; i < 3; i++) { await page.click('#cartBody tr:nth-child(1) button.cart-remove'); await page.waitForTimeout(120); }
    const empty = await page.evaluate(() => { const r = document.querySelector('#cartBody tr'); return { n: document.querySelectorAll('#cartBody tr').length, note: r && r.classList.contains('stack-note'), text: r ? r.textContent.trim().length > 0 : false }; });
    check(`корзина @${w}: после удаления всех товаров — одно сообщение «Корзина пуста»`, empty.n === 1 && empty.note && empty.text);
    await ctx.close();
  }

  console.log('\nДинамика:');
  for (const [n, ok] of dyn) console.log(`  ${ok ? '✓' : '✗'} ${n}`);
  console.log(bad ? `\nПРОВАЛОВ: ${bad}` : '\nOK — горизонтальной прокрутки нет, динамика в порядке');
  await browser.close();
  process.exit(bad ? 1 : 0);
})();
