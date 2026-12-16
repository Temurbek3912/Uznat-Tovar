'use strict';
/**
 * Выпадающие списки поиска на странице продажи — товары и клиенты (быстро, ~25 с, без PHP):
 *   node docs/dev-tools/preview/search-a11y.js [корень проекта]
 *
 * Зачем: render.js рисует страницу до запроса, и списка выдачи в нём нет; а выбрать товар из списка по названию раньше можно было
 * только мышью/касанием (строки — div с click, без роли и фокуса). Проверяется:
 *  1) ARIA (шаблон combobox/listbox): у поля role=combobox, aria-controls, aria-expanded; у списка role=listbox, у строк role=option
 *     и уникальные id; активная строка — aria-selected и aria-activedescendant;
 *  2) клавиатура: ↓/↑ (по кругу), Enter по выбранной строке добавляет товар / выбирает клиента, Escape закрывает список
 *     (текст остаётся), ввод текста сбрасывает выбор, клик мышью работает по-прежнему;
 *  3) сканер штрихкодов НЕ сломан: точный штрихкод + Enter добавляет товар сразу; несколько совпадений по названию + Enter
 *     без выбора ничего не добавляют; после скана список не открывается заново (отложенный поиск не должен оживать на пустом поле).
 * Код возврата 1 при любом провале.
 */
const fs = require('fs');
const path = require('path');
const ROOT = path.resolve(process.argv[2] || '.');
const { makeEnv, renderPage } = require('./runtime');
const { chromium } = require(process.env.PLAYWRIGHT_NODE || '/home/claude/.npm-global/lib/node_modules/playwright');

const PRODUCTS = [
  { id: 1, model: 'Платье «Лейла»', sale_price: 1250000, qty_in_stock: 9, photo: '', barcode: '2000000000015' },
  { id: 2, model: 'Куртка «Бэтмен»', sale_price: 480000, qty_in_stock: 4, photo: '', barcode: '2000000000022' },
  { id: 3, model: 'Платье «Роза»', sale_price: 990000, qty_in_stock: 6, photo: '', barcode: '2000000000039' },
];
const CLIENTS = [
  { id: 7, full_name: 'Иванова Мадина', phone1: '+998901112233' },
  { id: 8, full_name: 'Иванов Рустам', phone1: '+998909998877' },
];
let failed = 0;
const check = (name, ok, extra = '') => { if (!ok) failed++; console.log(`  ${ok ? '✓' : '✗'} ${name}${ok || !extra ? '' : '\n      ' + extra}`); };

async function open(browser, width = 390) {
  const c0 = { lang: 'ru', role: 'owner', userName: 'X' };
  const { html } = renderPage(ROOT, { name: 'sale-new', tpl: 'sales/create', uri: '/sales/create' }, makeEnv(ROOT, c0), c0);
  const ctx = await browser.newContext({ viewport: { width, height: 900 } });
  const page = await ctx.newPage();
  await page.route('**/*', (r) => {
    const u = new URL(r.request().url());
    if (u.hostname !== 'app.local') return r.abort();
    const q = (u.searchParams.get('q') || '').toLowerCase();
    if (u.pathname === '/p/x') return r.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: html });
    if (u.pathname === '/products/search') {
      const hit = PRODUCTS.filter((p) => p.barcode === q);
      const list = q === '' ? PRODUCTS : hit.length ? hit : PRODUCTS.filter((p) => p.model.toLowerCase().includes(q));
      return r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(list) });
    }
    if (u.pathname === '/clients/search') {
      const list = q === '' ? CLIENTS : CLIENTS.filter((c) => c.full_name.toLowerCase().includes(q));
      return r.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(list) });
    }
    const f = path.join(ROOT, 'public', u.pathname);
    return fs.existsSync(f) && fs.statSync(f).isFile() ? r.fulfill({ status: 200, path: f }) : r.fulfill({ status: 404, body: '' });
  });
  await page.goto('http://app.local/p/x', { waitUntil: 'load' });
  await page.waitForTimeout(200);
  return { page, ctx };
}

const tick = (page) => page.waitForTimeout(80);             // MutationObserver/ARIA успевает отработать
const waitList = (page, boxId, n) => page.waitForFunction(([id, k]) => {
  const b = document.getElementById(id);
  return getComputedStyle(b).display === 'block' && b.querySelectorAll('.item').length === k;
}, [boxId, n], { timeout: 4000 });
const state = (page, inputId, boxId) => page.evaluate(([i, b]) => {
  const inp = document.getElementById(i), box = document.getElementById(b);
  const opts = [...box.querySelectorAll('.item')];
  return {
    role: inp.getAttribute('role'), ctrl: inp.getAttribute('aria-controls'), exp: inp.getAttribute('aria-expanded'),
    ad: inp.getAttribute('aria-activedescendant') || '', boxRole: box.getAttribute('role'),
    shown: getComputedStyle(box).display !== 'none', optRoles: opts.map((o) => o.getAttribute('role')),
    ids: opts.map((o) => o.id), sel: opts.map((o) => o.getAttribute('aria-selected')), value: inp.value,
  };
}, [inputId, boxId]);
const ROWS = '#cartBody tr:not(#cartEmptyRow)';
const cartNames = (page) => page.evaluate((sel) => [...document.querySelectorAll(sel + ' td:first-child')].map((td) => (td.querySelector('strong') || td).textContent), ROWS);
const waitRows = (page, n) => page.waitForFunction(([sel, k]) => document.querySelectorAll(sel).length === k, [ROWS, n], { timeout: 3000 }).catch(() => {});
const N = { 1: 'Платье «Лейла»', 2: 'Куртка «Бэтмен»', 3: 'Платье «Роза»' };
const refocus = async (page, id) => { await page.evaluate((x) => document.getElementById(x).blur(), id); await page.focus('#' + id); };
const activeIdx = (s) => s.sel.indexOf('true');
const onlyOneActive = (s) => s.sel.filter((x) => x === 'true').length === 1;

(async () => {
  const browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL || undefined });

  console.log('\nПоиск товара:');
  {
    const { page, ctx } = await open(browser);
    let s = await state(page, 'productSearch', 'productResults');
    // у поля товаров autofocus: список открыт уже при загрузке, поэтому проверяем не «false», а соответствие состоянию
    check('поле: role=combobox, aria-controls=productResults, aria-expanded соответствует состоянию списка', s.role === 'combobox' && s.ctrl === 'productResults' && s.exp === String(s.shown && s.optRoles.length > 0), JSON.stringify(s));
    check('контейнер списка: role=listbox', s.boxRole === 'listbox', 'role=' + s.boxRole);

    // autofocus: фокус при загрузке то успевает до установки обработчика, то нет — поэтому снимаем и ставим заново
    await refocus(page, 'productSearch'); await waitList(page, 'productResults', 3); await tick(page);
    s = await state(page, 'productSearch', 'productResults');
    check('список из 3 строк: у каждой role=option и уникальный id', s.optRoles.length === 3 && s.optRoles.every((r) => r === 'option') && new Set(s.ids).size === 3 && s.ids.every(Boolean), JSON.stringify(s));
    check('список открыт: aria-expanded=true, активной строки нет', s.exp === 'true' && s.ad === '' && !s.sel.includes('true'), JSON.stringify(s));

    await page.keyboard.press('ArrowDown'); s = await state(page, 'productSearch', 'productResults');
    check('↓: активна первая строка (aria-selected и aria-activedescendant)', activeIdx(s) === 0 && onlyOneActive(s) && s.ad === s.ids[0], JSON.stringify(s));
    await page.keyboard.press('ArrowDown'); s = await state(page, 'productSearch', 'productResults');
    check('↓: активна вторая строка, первая сброшена', activeIdx(s) === 1 && onlyOneActive(s) && s.ad === s.ids[1], JSON.stringify(s));
    await page.keyboard.press('ArrowUp'); await page.keyboard.press('ArrowUp'); s = await state(page, 'productSearch', 'productResults');
    check('↑ с первой строки переходит на последнюю (по кругу)', activeIdx(s) === 2 && onlyOneActive(s) && s.ad === s.ids[2], JSON.stringify(s));

    await page.keyboard.press('ArrowDown'); await page.keyboard.press('ArrowDown');           // последняя → первая → вторая
    s = await state(page, 'productSearch', 'productResults');
    check('↓ с последней строки переходит на первую (по кругу)', activeIdx(s) === 1, JSON.stringify(s));
    await page.keyboard.press('Enter');
    await waitRows(page, 1);
    let ids = await cartNames(page);
    check('Enter по выбранной строке добавляет именно её («Куртка»)', ids.length === 1 && ids[0] === N[2], JSON.stringify(ids));
    await tick(page); s = await state(page, 'productSearch', 'productResults');
    check('после выбора: список закрыт, поле пустое, aria-expanded=false, выбора нет', !s.shown && s.value === '' && s.exp === 'false' && s.ad === '', JSON.stringify(s));

    // --- сканер штрихкодов
    await page.fill('#productSearch', '2000000000015'); await page.keyboard.press('Enter');
    await waitRows(page, 2);
    ids = await cartNames(page);
    check('сканер: точный штрихкод + Enter добавляет товар сразу («Лейла»)', ids.length === 2 && ids[1] === N[1], JSON.stringify(ids));
    await page.waitForTimeout(700);                       // дольше debounce (250 мс) и ответа поиска
    s = await state(page, 'productSearch', 'productResults');
    check('сканер: после добавления список НЕ открывается заново', !s.shown && s.value === '', JSON.stringify(s));

    await page.fill('#productSearch', 'Плат'); await waitList(page, 'productResults', 2);
    await page.keyboard.press('Enter'); await page.waitForTimeout(500);
    ids = await cartNames(page); s = await state(page, 'productSearch', 'productResults');
    check('несколько совпадений + Enter без выбора: ничего не добавлено, список остался', ids.length === 2 && s.shown && s.optRoles.length === 2, JSON.stringify({ ids, shown: s.shown, n: s.optRoles.length }));

    // --- Escape и ввод
    await page.keyboard.press('Escape'); await tick(page);
    s = await state(page, 'productSearch', 'productResults');
    check('Escape закрывает список, текст в поле остаётся', !s.shown && s.exp === 'false' && s.value === 'Плат', JSON.stringify(s));

    await page.fill('#productSearch', 'Пла'); await waitList(page, 'productResults', 2);
    await page.keyboard.press('ArrowDown'); await tick(page);
    s = await state(page, 'productSearch', 'productResults');
    check('(подготовка) выбрана строка перед вводом', activeIdx(s) === 0 && s.ad !== '', JSON.stringify(s));
    await page.keyboard.type('т'); await page.waitForTimeout(600);
    s = await state(page, 'productSearch', 'productResults');
    check('ввод текста сбрасывает выбор (aria-activedescendant пуст, нет aria-selected=true)', s.ad === '' && !s.sel.includes('true') && s.optRoles.length === 2, JSON.stringify(s));

    // --- мышь
    await page.fill('#productSearch', ''); await refocus(page, 'productSearch'); await waitList(page, 'productResults', 3);
    await page.click('#productResults .item:nth-child(3)');
    await waitRows(page, 3);
    ids = await cartNames(page);
    check('клик мышью по строке добавляет товар, как и раньше («Роза»)', ids.length === 3 && ids[2] === N[3], JSON.stringify(ids));

    // --- Enter по выбранной строке при НЕПУСТОМ тексте: обработчик стрелок обязан сработать раньше сканерного Enter,
    //     иначе тот запустит поиск по набранному и после выбора снова откроет список
    const qtyOfLeila = () => page.evaluate((sel) => {
      const tr = [...document.querySelectorAll(sel)].find((r) => (r.firstElementChild.querySelector('strong') || r.firstElementChild).textContent === 'Платье «Лейла»');
      return tr ? tr.querySelector('.qtyInput').value : null;
    }, ROWS);
    await page.fill('#productSearch', 'Плат'); await waitList(page, 'productResults', 2);
    await page.keyboard.press('ArrowDown'); await tick(page);
    await page.keyboard.press('Enter');
    await page.waitForFunction((sel) => { const tr = [...document.querySelectorAll(sel)].find((r) => (r.firstElementChild.querySelector('strong') || r.firstElementChild).textContent === 'Платье «Лейла»'); return tr && tr.querySelector('.qtyInput').value === '2'; }, ROWS, { timeout: 3000 }).catch(() => {});
    check('Enter по выбранной строке при непустом тексте добавляет её (количество «Лейла» стало 2)', (await qtyOfLeila()) === '2', 'количество: ' + (await qtyOfLeila()));
    await page.waitForTimeout(700);
    s = await state(page, 'productSearch', 'productResults');
    check('…список после этого не открывается заново, поле пустое', !s.shown && s.value === '', JSON.stringify(s));

    // --- клик по строке сразу после ввода символа: отложенный поиск ещё в очереди и не должен ожить на пустом поле
    await page.fill('#productSearch', 'Пла'); await waitList(page, 'productResults', 2);
    await page.keyboard.type('т');
    await page.click('#productResults .item:nth-child(1)');
    await page.waitForTimeout(700);
    s = await state(page, 'productSearch', 'productResults');
    check('клик по строке сразу после ввода символа: список не открывается заново', !s.shown && s.value === '', JSON.stringify(s));
    await ctx.close();
  }

  console.log('\nПоиск клиента:');
  {
    const { page, ctx } = await open(browser);
    let s = await state(page, 'clientSearch', 'clientResults');
    check('поле: role=combobox, aria-controls=clientResults, aria-expanded=false; список: role=listbox', s.role === 'combobox' && s.ctrl === 'clientResults' && s.exp === 'false' && s.boxRole === 'listbox', JSON.stringify(s));
    await refocus(page, 'clientSearch'); await waitList(page, 'clientResults', 2); await tick(page);
    s = await state(page, 'clientSearch', 'clientResults');
    check('2 клиента: role=option, уникальные id, aria-expanded=true', s.optRoles.length === 2 && s.optRoles.every((r) => r === 'option') && new Set(s.ids).size === 2 && s.exp === 'true', JSON.stringify(s));
    await page.keyboard.press('ArrowDown'); await page.keyboard.press('ArrowDown'); await tick(page);
    s = await state(page, 'clientSearch', 'clientResults');
    check('↓↓: активен второй клиент', activeIdx(s) === 1 && s.ad === s.ids[1], JSON.stringify(s));
    await page.keyboard.press('Enter'); await page.waitForTimeout(200);
    const got = await page.evaluate(() => ({ id: document.getElementById('clientIdInput').value, text: document.getElementById('selectedClient').textContent, url: location.pathname }));
    check('Enter выбирает клиента (id 8, «Иванов Рустам»), форма не отправлена', got.id === '8' && got.text.includes('Иванов Рустам') && got.url === '/p/x', JSON.stringify(got));
    s = await state(page, 'clientSearch', 'clientResults');
    check('после выбора клиента список закрыт, поле пустое', !s.shown && s.value === '' && s.exp === 'false', JSON.stringify(s));
    // Этап 3 (POS): выбранный клиент показан карточкой, поле поиска спрятано; «изменить» возвращает поле и сбрасывает выбор.
    const chip = await page.evaluate(() => ({ boxHidden: document.getElementById('clientSearchBox').hidden, link: !!document.getElementById('clearClient') }));
    check('выбранный клиент — карточкой, поле поиска скрыто, есть «изменить»', chip.boxHidden && chip.link, JSON.stringify(chip));
    await page.click('#clearClient'); await tick(page);
    const cleared = await page.evaluate(() => ({ boxHidden: document.getElementById('clientSearchBox').hidden, id: document.getElementById('clientIdInput').value }));
    check('«изменить»: поле поиска снова видно, выбор клиента сброшен', !cleared.boxHidden && cleared.id === '', JSON.stringify(cleared));
    await refocus(page, 'clientSearch'); await waitList(page, 'clientResults', 2);
    await page.keyboard.press('Escape'); await tick(page);
    s = await state(page, 'clientSearch', 'clientResults');
    check('Escape закрывает список клиентов', !s.shown && s.exp === 'false', JSON.stringify(s));

    // клик по клиенту сразу после ввода символа: отложенный поиск ещё в очереди и не должен ожить на пустом поле
    await page.fill('#clientSearch', 'Иван'); await waitList(page, 'clientResults', 2);
    await page.keyboard.type('о');
    await page.click('#clientResults .item:nth-child(1)');
    await page.waitForTimeout(700);
    s = await state(page, 'clientSearch', 'clientResults');
    check('клик по клиенту сразу после ввода символа: список не открывается заново', !s.shown && s.value === '', JSON.stringify(s));
    await ctx.close();
  }

  await browser.close();
  console.log(failed ? `\nПРОВАЛОВ: ${failed}` : '\nOK — списки поиска доступны с клавиатуры и скринридера, сканер работает как раньше');
  process.exit(failed ? 1 : 0);
})();
