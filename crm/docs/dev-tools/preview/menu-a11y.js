'use strict';
/**
 * Выдвижное меню на телефоне/планшете и обычное меню на широком экране (быстро, ~20 с, без PHP):
 *   node docs/dev-tools/preview/menu-a11y.js [корень проекта]
 *
 * Зачем отдельно от render.js: тот рисует страницу с закрытым меню и не нажимает кнопки, а тут важно ПОВЕДЕНИЕ.
 * Проверяется:
 *  1) на ≤900 px закрытое меню не получает фокус с клавиатуры (Tab не заходит в невидимые ссылки) и скрыто от скринридеров
 *     (visibility: hidden), а кнопка «☰» сообщает состояние: aria-controls + aria-expanded;
 *  2) меню открывается кнопкой (ссылки видны и фокусируются, aria-expanded=true), закрывается кнопкой, кликом вне меню и
 *     клавишей Escape; после Escape фокус возвращается на кнопку «☰»; анимация не ломается: при открытии меню видно сразу,
 *     при закрытии остаётся видимым, пока уезжает (visibility переключается с задержкой только на закрытие);
 *  3) на низком окне телефона (390×600, 390×480) меню прокручивается: «Выйти» достижима прокруткой и фокусом; кнопка «☰» не
 *     перекрывает логотип открытого меню;
 *  4) на широком экране (>900 px) меню всегда видно и фокусируется — правило «скрыть закрытое» не должно протекать туда.
 * Код возврата 1 при любом провале.
 */
const fs = require('fs');
const path = require('path');
const ROOT = path.resolve(process.argv[2] || '.');
const { makeEnv, renderPage } = require('./runtime');
const { chromium } = require(process.env.PLAYWRIGHT_NODE || '/home/claude/.npm-global/lib/node_modules/playwright');

const SPEC = { name: 'dashboard', tpl: 'dashboard/home', uri: '/dashboard' };
let failed = 0;
const check = (name, ok, extra = '') => { if (!ok) failed++; console.log(`  ${ok ? '✓' : '✗'} ${name}${ok || !extra ? '' : '\n      ' + extra}`); };

async function open(browser, width, height = 900) {
  const c0 = { lang: 'ru', role: 'owner', userName: 'X' };
  const { html } = renderPage(ROOT, SPEC, makeEnv(ROOT, c0), c0);
  const ctx = await browser.newContext({ viewport: { width, height } });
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

const state = (page) => page.evaluate(() => {
  const sb = document.getElementById('sidebar');
  if (!sb) { return { error: 'меню не найдено (страница ушла по ссылке?) ' + location.href }; }
  const tg = document.getElementById('menuToggle');
  const ae = document.activeElement;
  return {
    open: sb.classList.contains('open'),
    visibility: getComputedStyle(sb).visibility,
    left: Math.round(sb.getBoundingClientRect().left),
    expanded: tg.getAttribute('aria-expanded'),
    controls: tg.getAttribute('aria-controls'),
    focusInSidebar: !!(ae && ae.closest && ae.closest('#sidebar')),
    focusIsToggle: ae === tg,
  };
});
const settle = (page) => page.waitForTimeout(450);   // transition 0.2 s + запас

(async () => {
  const browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL || undefined });

  for (const width of [390, 820]) {
    console.log(`\nМеню при ширине ${width} px (выдвижное):`);
    const { page, ctx } = await open(browser, width);

    // 1) закрытое меню
    let s = await state(page);
    check('закрыто: класс open снят, меню за левым краем', !s.open && s.left < 0, JSON.stringify(s));
    check('закрыто: visibility: hidden (скрыто от Tab и скринридера)', s.visibility === 'hidden', 'visibility=' + s.visibility);
    check('кнопка «☰»: aria-controls="sidebar" и aria-expanded="false"', s.controls === 'sidebar' && s.expanded === 'false', `controls=${s.controls} expanded=${s.expanded}`);

    let entered = 0, reachedMain = false;
    for (let i = 0; i < 45; i++) {
      await page.keyboard.press('Tab');
      const r = await page.evaluate(() => ({ sb: !!document.activeElement.closest('#sidebar'), main: !!document.activeElement.closest('main') }));
      if (r.sb) entered++;
      if (r.main) reachedMain = true;
    }
    check('закрыто: 45 нажатий Tab ни разу не попали в меню', entered === 0, `попаданий в меню: ${entered}`);
    check('Tab доходит до содержимого страницы (тест не «пустой»)', reachedMain);
    // Где остановился цикл Tab — зависит от тайминга; если на «Перейти к содержимому», эта ссылка при фокусе накрывает
    // кнопку «☰» и перехватывает клик. Сбрасываем фокус, чтобы дальнейшие шаги не зависели от того, где он закончился.
    await page.evaluate(() => { document.activeElement.blur(); window.scrollTo(0, 0); });

    // 2) открытие кнопкой
    await page.click('#menuToggle'); await page.waitForTimeout(60);
    s = await state(page);
    check('открытие: меню видно сразу, а не после анимации (visibility без задержки)', s.visibility === 'visible', 'visibility=' + s.visibility);
    await settle(page);
    s = await state(page);
    check('кнопка открывает: open, меню на экране (left ≥ 0), visibility: visible', s.open && s.left >= 0 && s.visibility === 'visible', JSON.stringify(s));
    check('открыто: aria-expanded="true"', s.expanded === 'true', 'expanded=' + s.expanded);
    await page.focus('#sidebar nav a');
    s = await state(page);
    check('открыто: ссылка меню получает фокус', s.focusInSidebar);
    const ov = await page.evaluate(() => ({ logoTop: Math.round(document.querySelector('#sidebar .brand img').getBoundingClientRect().top), toggleBottom: Math.round(document.getElementById('menuToggle').getBoundingClientRect().bottom) }));
    check('открыто: кнопка «☰» не перекрывает логотип в меню', ov.logoTop >= ov.toggleBottom, JSON.stringify(ov));

    // закрытие кнопкой
    await page.click('#menuToggle'); await page.waitForTimeout(60);
    s = await state(page);
    check('закрытие: пока меню уезжает, оно ещё видно (анимация не обрывается)', !s.open && s.visibility === 'visible', JSON.stringify(s));
    await settle(page);
    s = await state(page);
    check('кнопка закрывает: меню снова скрыто, aria-expanded="false"', !s.open && s.visibility === 'hidden' && s.expanded === 'false', JSON.stringify(s));

    // закрытие кликом вне меню (меню шириной 250 px, кликаем у правого края окна)
    await page.click('#menuToggle'); await settle(page);
    // точка вне меню (меню 250 px слева) и вне ссылок/кнопок: правая часть заголовка страницы
    const pt = await page.evaluate((w) => {
      const r = document.querySelector('main h1').getBoundingClientRect();
      const x = Math.max(w - 12, 0), y = r.top + r.height / 2;
      const el = document.elementFromPoint(x, y);
      return { x, y, ok: !!el && !el.closest('a, button, input, select, textarea, #sidebar') };
    }, width);
    check('есть безопасная точка клика вне меню', pt.ok, JSON.stringify(pt));
    await page.mouse.click(pt.x, pt.y); await settle(page);
    s = await state(page);
    check('клик вне меню закрывает его', !s.open && s.visibility === 'hidden' && s.expanded === 'false', JSON.stringify(s));

    // Escape + возврат фокуса
    await page.click('#menuToggle'); await settle(page);
    await page.focus('#sidebar nav a');
    await page.keyboard.press('Escape'); await settle(page);
    s = await state(page);
    check('Escape закрывает меню', !s.open && s.visibility === 'hidden' && s.expanded === 'false', JSON.stringify(s));
    check('после Escape фокус возвращается на кнопку «☰»', s.focusIsToggle, JSON.stringify(s));
    await ctx.close();
  }

  // Реальный телефон с панелью браузера даёт 560–780 px высоты; меню (~820 px содержимого) обязано прокручиваться,
  // иначе «Выйти» и всё, что ниже, недостижимы. Раньше проверялось только 844 px, где меню помещается впритык.
  for (const height of [600, 480]) {
    console.log(`\nНизкое окно 390×${height}, меню открыто:`);
    const { page, ctx } = await open(browser, 390, height);
    await page.click('#menuToggle'); await settle(page);
    const rect = () => page.evaluate(() => { const lo = document.querySelector('#sidebar .logout-link').getBoundingClientRect(); return { bottom: Math.round(lo.bottom), top: Math.round(lo.top), vh: innerHeight }; });
    // Именно колёсиком/жестом, а не scrollTop: программно прокручивается даже overflow: hidden, пользователю же такое меню не сдвинуть.
    await page.mouse.move(120, Math.round(height / 2));
    await page.mouse.wheel(0, 3000); await page.waitForTimeout(250);
    let r = await rect();
    check('«Выйти»: после прокрутки меню (колёсиком) кнопка целиком в окне', r.top >= 0 && r.bottom <= r.vh, JSON.stringify(r));
    await page.evaluate(() => { document.getElementById('sidebar').scrollTop = 0; });
    await page.focus('#sidebar .logout-link');
    r = await rect();
    check('«Выйти»: при фокусе с клавиатуры меню прокручивается к кнопке', r.top >= 0 && r.bottom <= r.vh, JSON.stringify(r));
    await ctx.close();
  }

  for (const width of [1280, 1440]) {
    console.log(`\nМеню при ширине ${width} px (всегда на экране):`);
    const { page, ctx } = await open(browser, width);
    let s = await state(page);
    check('меню видно (visibility: visible, left ≥ 0)', s.visibility === 'visible' && s.left >= 0, JSON.stringify(s));
    await page.focus('#sidebar nav a');
    s = await state(page);
    check('ссылка меню получает фокус', s.focusInSidebar);
    await page.keyboard.press('Escape');
    s = await state(page);
    check('Escape ничего не ломает: меню всё ещё видно', s.visibility === 'visible' && s.left >= 0, JSON.stringify(s));
    await ctx.close();
  }

  await browser.close();
  console.log(failed ? `\nПРОВАЛОВ: ${failed}` : '\nOK — меню доступно с клавиатуры и скринридера, поведение предсказуемо');
  process.exit(failed ? 1 : 0);
})();
