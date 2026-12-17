'use strict';
/**
 * Доступные имена у полей и кнопок, которые рисует JS корзины, и у кнопок-иконок (быстро, ~15 с, без PHP):
 *   node docs/dev-tools/preview/cart-a11y.js [корень проекта]
 *
 * Почему отдельно от render.js: корзина при загрузке пуста, строки рисует JS позже — статический аудит их не видит.
 * Проверяется:
 *  1) в строке корзины у «Кол-во», «Цена», «В долг» и кнопки «удалить» есть aria-label вида «<действие>: <название товара>» —
 *     на русском и узбекском (подписи берутся из i18n);
 *  2) название с кавычками и тегами (Куртка "Бэтмен" <b>X</b>) попадает в атрибут целиком, не обрывает его и не внедряет
 *     разметку (набор атрибутов у поля — ровно ожидаемый, <b> в корзине нет);
 *  3) кнопки-иконки карточки товара: aria-label есть и равен title. Остальные кнопки-иконки по всем вьюхам (в том числе в условных
 *     ветвях, которых нет в данных заглушки, — например, удаление пустой категории) проверяет docs/dev-tools/check_a11y.py.
 * Код возврата 1 при любом провале.
 */
const fs = require('fs');
const path = require('path');
const ROOT = path.resolve(process.argv[2] || '.');
const { makeEnv, renderPage } = require('./runtime');
const { chromium } = require(process.env.PLAYWRIGHT_NODE || '/home/claude/.npm-global/lib/node_modules/playwright');

const NASTY = 'Куртка "Бэтмен" <b>X</b> \'a\' & co';
const PRODUCTS = [
  { id: 1, model: 'Платье «Лейла»', sale_price: 1250000, qty_in_stock: 9, photo: '', barcode: '2000000000015' },
  { id: 2, model: NASTY, sale_price: 480000, qty_in_stock: 4, photo: '', barcode: '2000000000022' },
];
const LABELS = { ru: { qty: 'Кол-во', price: 'Цена', credit: 'В долг', remove: 'Удалить', less: 'Меньше', more: 'Больше' },
                 uz: { qty: 'Soni', price: 'Narx', credit: 'Qarzga', remove: "O'chirish", less: 'Kamroq', more: "Ko'proq" } };
let failed = 0;
const check = (name, ok, extra = '') => { if (!ok) failed++; console.log(`  ${ok ? '✓' : '✗'} ${name}${ok || !extra ? '' : '\n      ' + extra}`); };

async function open(browser, spec, lang, width = 390) {
  const c0 = { lang, role: 'owner', userName: 'X' };
  const { html } = renderPage(ROOT, spec, makeEnv(ROOT, c0), c0);
  const ctx = await browser.newContext({ viewport: { width, height: 900 } });
  const page = await ctx.newPage();
  await page.route('**/*', (r) => {
    const u = new URL(r.request().url());
    if (u.hostname !== 'app.local') return r.abort();
    if (u.pathname === '/p/x') return r.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: html });
    if (u.pathname === '/products/search') return r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(PRODUCTS) });
    const f = path.join(ROOT, 'public', u.pathname);
    return fs.existsSync(f) && fs.statSync(f).isFile() ? r.fulfill({ status: 200, path: f }) : r.fulfill({ status: 404, body: '' });
  });
  await page.goto('http://app.local/p/x', { waitUntil: 'load' });
  await page.waitForTimeout(200);
  return { page, ctx };
}

(async () => {
  const browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL || undefined });
  for (const lang of ['ru', 'uz']) {
    console.log(`\nКорзина, язык ${lang}:`);
    const L = LABELS[lang];
    const { page, ctx } = await open(browser, { name: 'sale-new', tpl: 'sales/create', uri: '/sales/create' }, lang);
    for (let i = 1; i <= 2; i++) {
      await page.evaluate(() => document.getElementById('productSearch').blur());
      await page.focus('#productSearch');
      await page.waitForSelector('#productResults .item', { state: 'visible' });
      await page.click(`#productResults .item:nth-child(${i})`);
      await page.waitForTimeout(100);
    }
    await page.waitForTimeout(250);
    const rows = await page.evaluate(() => [...document.querySelectorAll('#cartBody tr')].map((tr) => ({
      qty: tr.querySelector('.qtyInput').getAttribute('aria-label'),
      price: tr.querySelector('.priceInput').getAttribute('aria-label'),
      credit: tr.querySelector('.creditCheck').getAttribute('aria-label'),
      remove: tr.querySelector('button.cart-remove').getAttribute('aria-label'),
      removeTitle: tr.querySelector('button.cart-remove').getAttribute('title'),
      steps: [...tr.querySelectorAll('button.qtyStep')].map((b) => b.getAttribute('aria-label')),
      qtyAttrs: [...tr.querySelector('.qtyInput').attributes].map((a) => a.name).sort().join(','),
      cells: tr.children.length,
    })));
    const names = ['Платье «Лейла»', NASTY];
    rows.forEach((r, i) => {
      check(`строка ${i + 1}: «${L.qty}», «${L.price}», «${L.credit}», «${L.remove}» — имя «действие: товар»`,
        r.qty === `${L.qty}: ${names[i]}` && r.price === `${L.price}: ${names[i]}` && r.credit === `${L.credit}: ${names[i]}` && r.remove === `${L.remove}: ${names[i]}`,
        JSON.stringify(r));
      check(`строка ${i + 1}: у кнопки «удалить» есть и title (подсказка мышью)`, r.removeTitle === L.remove, `title=${r.removeTitle}`);
      check(`строка ${i + 1}: кнопки «−» и «+» количества названы «действие: товар»`,
        r.steps.length === 2 && r.steps[0] === `${L.less}: ${names[i]}` && r.steps[1] === `${L.more}: ${names[i]}`, JSON.stringify(r.steps));
    });
    check('название с кавычками/тегами не оборвало атрибут: у поля ровно ожидаемый набор атрибутов',
      rows[1] && rows[1].qtyAttrs === 'aria-label,class,data-idx,max,min,type,value', rows[1] && rows[1].qtyAttrs);
    check('название с тегом <b> не внедрило разметку в корзину', (await page.evaluate(() => document.querySelectorAll('#cartBody b').length)) === 0);
    check('в каждой строке по-прежнему 6 ячеек', rows.every((r) => r.cells === 6));
    await ctx.close();
  }

  console.log('\nКнопки-иконки (aria-label = title):');
  for (const [spec, sel, label] of [
    [{ name: 'products', tpl: 'products/index', uri: '/products' }, '.product-card .foot-btn', 'карточка товара'],
  ]) {
    const { page, ctx } = await open(browser, spec, 'ru');
    const r = await page.evaluate((s) => [...document.querySelectorAll(s)].map((e) => ({ t: e.getAttribute('title'), a: e.getAttribute('aria-label') })), sel);
    check(`${label}: ${r.length} кнопок, у каждой aria-label равен title`, r.length > 0 && r.every((x) => x.t && x.a === x.t), JSON.stringify(r.slice(0, 3)));
    await ctx.close();
  }
  await browser.close();
  console.log(failed ? `\nПРОВАЛОВ: ${failed}` : '\nOK — у полей и кнопок есть доступные имена');
  process.exit(failed ? 1 : 0);
})();
