'use strict';
/**
 * Диалоги: семантика, клавиатура, фокус и оверлей камеры (быстро, ~40 с, без PHP):
 *   node docs/dev-tools/preview/dialog-a11y.js [корень проекта]
 *
 * modal-fit.js проверяет, что окна ДОСТИЖИМЫ на низком экране; здесь — что они ведут себя как диалоги:
 *  1) окна «Новый пароль» (settings) и штрихкод (products): role=dialog, aria-modal, aria-labelledby на заголовок;
 *     при открытии фокус уходит внутрь (в первое поле), Tab/Shift+Tab не выводят из окна, Escape, «×» и клик по подложке
 *     закрывают, а фокус возвращается на кнопку, открывшую окно; повторное открытие работает; ошибок в консоли нет;
 *  2) оверлей камеры (clients/create), с поддельной камерой Chromium: role=dialog + aria-modal + aria-label, фокус внутри,
 *     Tab не уходит, Escape и «Отмена» закрывают и ОСТАНАВЛИВАЮТ камеру (индикатор камеры гаснет), фокус возвращается на кнопку,
 *     «Снять фото» кладёт JPEG в поле файла; тексты (кнопки, aria-label, сообщения об ошибках) переведены: по-узбекски нет кириллицы.
 * Код возврата 1 при любом провале.
 */
const fs = require('fs');
const path = require('path');
const ROOT = path.resolve(process.argv[2] || '.');
const { makeEnv, renderPage } = require('./runtime');
const { chromium } = require(process.env.PLAYWRIGHT_NODE || '/home/claude/.npm-global/lib/node_modules/playwright');

const SPEC = {
  settings: { name: 'settings', tpl: 'settings/index', uri: '/settings' },
  products: { name: 'products', tpl: 'products/index', uri: '/products' },
  clientNew: { name: 'client-new', tpl: 'clients/create', uri: '/clients/create' },
};
const CYR = /[А-Яа-яЁё]/;
let failed = 0;
const check = (name, ok, extra = '') => { if (!ok) failed++; console.log(`  ${ok ? '✓' : '✗'} ${name}${ok || !extra ? '' : '\n      ' + extra}`); };

async function open(browser, spec, { lang = 'ru', width = 390, height = 700, permissions = [] } = {}) {
  const c0 = { lang, role: 'owner', userName: 'X' };
  const { html } = renderPage(ROOT, spec, makeEnv(ROOT, c0), c0);
  const ctx = await browser.newContext({ viewport: { width, height }, permissions });
  const page = await ctx.newPage();
  const errs = [];
  page.on('pageerror', (e) => errs.push(String(e.message || e)));
  await page.route('**/*', (r) => {
    const u = new URL(r.request().url());
    if (u.hostname !== 'app.local') return r.abort();
    if (u.pathname === '/p/x') return r.fulfill({ status: 200, contentType: 'text/html; charset=utf-8', body: html });
    const f = path.join(ROOT, 'public', u.pathname);
    return fs.existsSync(f) && fs.statSync(f).isFile() ? r.fulfill({ status: 200, path: f }) : r.fulfill({ status: 404, body: '' });
  });
  // https: на http-адресе (не localhost) navigator.mediaDevices не существует — камера доступна только в защищённом контексте
  await page.goto('https://app.local/p/x', { waitUntil: 'load' });
  await page.waitForTimeout(200);
  return { page, ctx, errs };
}
const settle = (page, ms = 150) => page.waitForTimeout(ms);

// ------------------------------------------------------------------ модальные окна страниц
async function runDialog(browser, label, spec, openJs, modalId, firstFocusSel) {
  console.log(`\n${label}:`);
  const { page, ctx, errs } = await open(browser, spec);
  await page.evaluate(() => { const b = document.createElement('button'); b.id = 't-opener'; b.type = 'button'; b.textContent = 'opener'; document.body.prepend(b); });
  const info = () => page.evaluate((id) => {
    const m = document.getElementById(id), box = m.querySelector('.modal-box'), ae = document.activeElement;
    const lab = box.getAttribute('aria-labelledby');
    return {
      role: box.getAttribute('role'), modal: box.getAttribute('aria-modal'), lab,
      labText: lab && document.getElementById(lab) ? document.getElementById(lab).textContent.trim() : '',
      inside: !!(ae && box.contains(ae)), aeIsOpener: !!(ae && ae.id === 't-opener'), open: getComputedStyle(m).display !== 'none',
    };
  }, modalId);
  const openFromOpener = async () => { await page.focus('#t-opener'); await page.evaluate(openJs); await settle(page); };

  let s = await info();
  check('окно размечено: role=dialog и aria-modal=true', s.role === 'dialog' && s.modal === 'true', JSON.stringify(s));
  check('aria-labelledby указывает на заголовок окна', !!s.lab && s.labText !== '', JSON.stringify(s));

  await openFromOpener(); s = await info();
  check('при открытии фокус переходит внутрь окна', s.open && s.inside, JSON.stringify(s));
  check('…и именно на ' + (firstFocusSel === '.modal-close' ? 'кнопку «×»' : 'первое поле'), await page.evaluate((sel) => document.activeElement.matches(sel), firstFocusSel));

  for (const [key, name] of [['Tab', 'Tab'], ['Shift+Tab', 'Shift+Tab']]) {
    let out = 0;
    for (let i = 0; i < 12; i++) { await page.keyboard.press(key); if (!(await info()).inside) out++; }
    check(`${name} ×12 не выводит фокус из окна`, out === 0, 'вышел раз: ' + out);
  }

  await page.keyboard.press('Escape'); await settle(page); s = await info();
  check('Escape закрывает окно', !s.open, JSON.stringify(s));
  check('после Escape окно закрыто и фокус вернулся на кнопку, открывшую его', !s.open && s.aeIsOpener, JSON.stringify(s));   // !open обязательно: иначе проходит вхолостую, пока фокус и не покидал кнопку

  await openFromOpener(); await page.click(`#${modalId} .modal-close`); await settle(page); s = await info();
  check('«×» закрывает окно, фокус возвращается на кнопку, открывшую его', !s.open && s.aeIsOpener, JSON.stringify(s));

  await openFromOpener(); await page.mouse.click(4, 350); await settle(page); s = await info();
  check('клик по подложке закрывает окно, фокус возвращается', !s.open && s.aeIsOpener, JSON.stringify(s));

  await openFromOpener(); s = await info();
  check('повторное открытие снова переводит фокус в окно', s.open && s.inside, JSON.stringify(s));
  await page.keyboard.press('Escape'); await settle(page);
  await page.keyboard.press('Escape'); await settle(page);       // Escape при закрытом окне ничего не ломает
  check('ошибок JavaScript в консоли нет', errs.length === 0, errs.join(' | '));
  await ctx.close();
}

// ------------------------------------------------------------------ оверлей камеры
async function runCamera(browser, lang) {
  console.log(`\nОверлей камеры (язык ${lang}):`);
  const { page, ctx, errs } = await open(browser, SPEC.clientNew, { lang, permissions: ['camera'] });
  const overlayInfo = () => page.evaluate(() => {
    const v = document.querySelector('video'); if (!v) return { present: false };
    const ov = v.parentElement, ae = document.activeElement, btns = [...ov.querySelectorAll('button')];
    return {
      present: true, role: ov.getAttribute('role'), modal: ov.getAttribute('aria-modal'), label: ov.getAttribute('aria-label') || '',
      inside: !!(ae && ov.contains(ae)), btnTexts: btns.map((b) => b.textContent.trim()), isWebcamBtn: !!(ae && ae.id === 'webcamBtn'),
    };
  });
  // если предыдущий шаг не закрыл оверлей (провал), убираем его, иначе он перекроет кнопку и оборвёт весь прогон
  const resetOverlay = () => page.evaluate(() => { const v = document.querySelector('video'); if (v) { if (v.srcObject) v.srcObject.getTracks().forEach((t) => t.stop()); v.parentElement.remove(); } });
  const clickWebcam = async () => { await resetOverlay(); await page.click('#webcamBtn'); await page.waitForSelector('video', { state: 'attached', timeout: 5000 }); await page.waitForFunction(() => { const v = document.querySelector('video'); return v && v.readyState >= 2 && v.videoWidth > 0; }, null, { timeout: 8000 }).catch(() => {}); await settle(page, 120); };

  await clickWebcam();
  let s = await overlayInfo();
  check('оверлей: role=dialog, aria-modal=true и непустой aria-label', s.present && s.role === 'dialog' && s.modal === 'true' && s.label.trim() !== '', JSON.stringify(s));
  check('при открытии фокус внутри оверлея', s.present && s.inside, JSON.stringify(s));
  const cyr = [s.label, ...(s.btnTexts || [])].some((x) => CYR.test(x));
  check(lang === 'uz' ? 'тексты оверлея (кнопки, aria-label) переведены: кириллицы нет' : 'тексты оверлея по-русски', lang === 'uz' ? !cyr : (s.btnTexts || []).every((x) => CYR.test(x)), JSON.stringify(s));

  // сериями в ОДНУ сторону: если чередовать Tab и Shift+Tab, фокус просто ходит между двумя кнопками и до края не доходит
  for (const key of ['Tab', 'Shift+Tab']) {
    let out = 0;
    for (let i = 0; i < 6; i++) { await page.keyboard.press(key); if (!(await overlayInfo()).inside) out++; }
    check(`${key} ×6 не выводит фокус из оверлея`, out === 0, 'вышел раз: ' + out);
  }

  // съёмка
  await page.evaluate(() => { window.__tracks = document.querySelector('video').srcObject.getTracks(); });
  await page.evaluate(() => [...document.querySelectorAll('video')[0].parentElement.querySelectorAll('button')][0].click());
  await page.waitForFunction(() => !document.querySelector('video') && document.getElementById('photo').files.length === 1, null, { timeout: 5000 }).catch(() => {});
  const shot = await page.evaluate(() => { const f = document.getElementById('photo').files[0]; return { n: document.getElementById('photo').files.length, type: f && f.type, size: f && f.size, gone: !document.querySelector('video'), tracksEnded: window.__tracks.every((t) => t.readyState === 'ended'), previewImg: !!document.querySelector('#webcamPreview img') }; });
  check('«Снять фото»: JPEG попал в поле файла, оверлей закрыт, превью показано', shot.n === 1 && shot.type === 'image/jpeg' && shot.size > 0 && shot.gone && shot.previewImg, JSON.stringify(shot));
  check('после съёмки камера остановлена (индикатор камеры гаснет)', shot.tracksEnded, JSON.stringify(shot));
  check('после съёмки фокус возвращается на кнопку камеры', (await overlayInfo()).present === false && await page.evaluate(() => document.activeElement.id === 'webcamBtn'));

  // Escape
  await clickWebcam();
  await page.evaluate(() => { window.__tracks = document.querySelector('video').srcObject.getTracks(); });
  await page.keyboard.press('Escape'); await settle(page, 200);
  s = await overlayInfo();
  const ended = await page.evaluate(() => window.__tracks.every((t) => t.readyState === 'ended'));
  check('Escape закрывает оверлей', s.present === false, JSON.stringify(s));
  check('Escape останавливает камеру', ended);
  check('после Escape оверлей закрыт и фокус вернулся на кнопку камеры', s.present === false && await page.evaluate(() => document.activeElement.id === 'webcamBtn'));

  // «Отмена»
  await clickWebcam();
  await page.evaluate(() => { window.__tracks = document.querySelector('video').srcObject.getTracks(); });
  await page.evaluate(() => [...document.querySelector('video').parentElement.querySelectorAll('button')][1].click()); await settle(page, 200);
  check('«Отмена» закрывает оверлей и останавливает камеру', !(await overlayInfo()).present && await page.evaluate(() => window.__tracks.every((t) => t.readyState === 'ended')));

  // гонка: оверлей закрыли раньше, чем камера включилась (ждём разрешения) — включившийся поток обязан быть выключен,
  // иначе камера горит без всякого окна
  await resetOverlay();
  await page.evaluate(() => {
    window.__streams = []; const md = navigator.mediaDevices, orig = md.getUserMedia.bind(md);
    md.getUserMedia = async (c) => { await new Promise((r) => setTimeout(r, 300)); const st = await orig(c); window.__streams.push(st); return st; };
  });
  await page.click('#webcamBtn'); await page.waitForSelector('video', { state: 'attached', timeout: 5000 });
  await page.keyboard.press('Escape');                       // сразу, до ответа камеры
  await settle(page, 1000);
  const race = await page.evaluate(() => ({ streams: window.__streams.length, live: window.__streams.flatMap((x) => x.getTracks()).filter((t) => t.readyState === 'live').length, gone: !document.querySelector('video') }));
  check('закрыли оверлей до включения камеры: камера потом не остаётся включённой', race.streams === 1 && race.live === 0 && race.gone, JSON.stringify(race));

  // ошибки: сообщения переведены, оверлей не остаётся висеть
  await resetOverlay();
  const alerts = [];
  page.on('dialog', async (d) => { alerts.push(d.message()); await d.dismiss(); });
  await page.evaluate(() => { navigator.mediaDevices.getUserMedia = () => Promise.reject(new Error('denied')); });
  await page.click('#webcamBtn'); await settle(page, 300);
  check('запрет камеры: сообщение показано' + (lang === 'uz' ? ' без кириллицы' : ' по-русски'), alerts.length === 1 && (lang === 'uz' ? !CYR.test(alerts[0]) : CYR.test(alerts[0])), JSON.stringify(alerts));
  check('запрет камеры: оверлей не остался на экране, фокус на кнопке камеры', !(await overlayInfo()).present && await page.evaluate(() => document.activeElement.id === 'webcamBtn'));
  await page.evaluate(() => { Object.defineProperty(navigator, 'mediaDevices', { value: undefined, configurable: true }); });
  await page.click('#webcamBtn'); await settle(page, 200);
  check('камеры нет в браузере: сообщение показано' + (lang === 'uz' ? ' без кириллицы' : ' по-русски'), alerts.length === 2 && (lang === 'uz' ? !CYR.test(alerts[1]) : CYR.test(alerts[1])), JSON.stringify(alerts));
  check('ошибок JavaScript в консоли нет', errs.length === 0, errs.join(' | '));
  await ctx.close();
}

(async () => {
  const browser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL || undefined });
  await runDialog(browser, 'Окно «Новый пароль»', SPEC.settings, "(() => { const b = document.createElement('button'); b.type = 'button'; b.setAttribute('data-reset-password', '1'); b.setAttribute('data-name', 'Иванов Иван'); document.body.appendChild(b); b.click(); b.remove(); })()", 'resetPwdModal', '#reset_new_password');
  await runDialog(browser, 'Окно штрихкода', SPEC.products, "(() => { const b = document.createElement('button'); b.type = 'button'; b.setAttribute('data-show-barcode', '4600000000001'); b.setAttribute('data-name', 'Платье'); document.body.appendChild(b); b.click(); b.remove(); })()", 'barcodeModal', '.modal-close');
  await browser.close();

  const camBrowser = await chromium.launch({ channel: process.env.PLAYWRIGHT_CHANNEL || undefined, args: ['--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream'] });
  await runCamera(camBrowser, 'ru');
  await runCamera(camBrowser, 'uz');
  await camBrowser.close();

  console.log(failed ? `\nПРОВАЛОВ: ${failed}` : '\nOK — окна и оверлей камеры ведут себя как диалоги, камера выключается, тексты переведены');
  process.exit(failed ? 1 : 0);
})();
