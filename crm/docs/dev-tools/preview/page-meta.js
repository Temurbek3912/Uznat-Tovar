'use strict';
/**
 * Заголовки вкладок, язык страницы и роли сообщений (очень быстро, ~3 с, без браузера и без PHP):
 *   node docs/dev-tools/preview/page-meta.js [корень проекта]
 *
 * Страницы рисуются превью-движком (как в render.js), HTML разбирается здесь — независимо от кода layout.php.
 *  1) <title> каждой страницы = её заголовок (первый <h1>; у главной — название пункта меню, т.к. там <h1> — приветствие) + « — Made in Moda»;
 *     общий заголовок остаётся только у страниц без <h1>.
 *     Раньше title был один на все страницы, и скринридер/история браузера их не различали (WCAG 2.4.2);
 *  2) заголовки разных страниц различаются; при смене языка меняется и заголовок вкладки;
 *  3) <html lang> совпадает с языком интерфейса (скринридер выбирает по нему произношение);
 *  4) сообщения-флеши объявляются скринридером: успех — role="status", ошибка — role="alert".
 * Список страниц берётся из render.js. Код возврата 1 при любом провале.
 */
const fs = require('fs');
const path = require('path');
const ROOT = path.resolve(process.argv[2] || '.');
const { makeEnv, renderPage } = require('./runtime');

const renderSrc = fs.readFileSync(path.join(__dirname, 'render.js'), 'utf8');
// Строки вида `{ name: 'x', tpl: 'y', uri: '/z' },` внутри `const PAGES = [ … ];` — вычисляем как литералы объектов (файл свой, локальный).
const pagesBlock = renderSrc.slice(renderSrc.indexOf('const PAGES = ['), renderSrc.indexOf('];', renderSrc.indexOf('const PAGES = [')));
const SPECS = pagesBlock.split('\n').filter((l) => /^\s*\{.*\},?\s*$/.test(l)).map((l) => new Function('return ' + l.trim().replace(/,$/, ''))());

let failed = 0;
const check = (name, ok, extra = '') => { if (!ok) failed++; console.log(`  ${ok ? '✓' : '✗'} ${name}${ok || !extra ? '' : '\n      ' + extra}`); };

const decode = (s) => s.replace(/&quot;/g, '"').replace(/&#0*39;|&#x0*27;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&');
const norm = (s) => decode(s).replace(/\s+/g, ' ').trim();
const titleOf = (html) => { const m = html.match(/<title>([\s\S]*?)<\/title>/); return m ? norm(m[1]) : null; };
// заголовок страницы для вкладки: у главной <h1> — приветствие с именем и временем суток, поэтому берётся название пункта меню «Главная»
const navHomeOf = (html) => { const m = html.match(/<a href="\/dashboard"[^>]*>([\s\S]*?)<\/a>/); return m ? norm(m[1].replace(/<[^>]*>/g, '')) : null; };
const h1Of = (html) => { const m = html.match(/<h1\b[^>]*>([\s\S]*?)<\/h1>/); return m ? norm(m[1].replace(/<[^>]*>/g, '')) : null; };

function render(spec, lang, extra = {}) {
  const c0 = { lang, role: spec.role === null ? null : 'owner', userName: 'X' };
  return renderPage(ROOT, { ...spec, ...extra }, makeEnv(ROOT, c0), c0).html;
}

if (SPECS.length < 15) { console.log(`✗ из render.js прочитано только ${SPECS.length} страниц — список изменился?`); process.exit(1); }
console.log(`Страниц: ${SPECS.length}\n`);

const titles = { ru: {}, uz: {} };
for (const lang of ['ru', 'uz']) {
  console.log(`Язык ${lang}:`);
  const bad = [], noH1 = [], langBad = [], emptyTitle = [];
  for (const spec of SPECS) {
    const html = render(spec, lang);
    const title = titleOf(html), h1 = spec.uri === '/dashboard' ? navHomeOf(html) : h1Of(html);
    titles[lang][spec.name] = title;
    const lm = html.match(/<html[^>]*\blang="([^"]*)"/);
    if (!lm || lm[1] !== lang) langBad.push(`${spec.name}: ${lm ? lm[1] : 'нет'}`);
    if (!title) emptyTitle.push(spec.name);
    if (spec.noLayout) { noH1.push(spec.name + ' (отдельный документ)'); continue; }   // свой шаблон без layout: проверяем только непустой title
    if (h1) { if (title !== `${h1} — Made in Moda`) bad.push(`${spec.name}: title=«${title}», ожидалось «${h1} — Made in Moda»`); }
    else noH1.push(spec.name);
  }
  check('title страницы = её заголовок (<h1>) + « — Made in Moda»', bad.length === 0, bad.slice(0, 5).join('\n      '));
  check('у каждой страницы (и у отдельных документов без layout) есть непустой <title>', emptyTitle.length === 0, emptyTitle.join(', '));
  check('<html lang> совпадает с языком интерфейса на всех страницах', langBad.length === 0, langBad.join('; '));
  const vals = Object.entries(titles[lang]);
  const dup = {}; for (const [n, t] of vals) (dup[t] = dup[t] || []).push(n);
  const dups = Object.entries(dup).filter(([, ns]) => ns.length > 1).map(([t, ns]) => `«${t}»: ${ns.join(', ')}`);
  check('заголовки разных страниц различаются', dups.length === 0, dups.slice(0, 5).join('\n      '));
  if (noH1.length) console.log(`  (без <h1>, общий заголовок допустим: ${noH1.join(', ')})`);
}
console.log('\nЯзыки:');
const same = SPECS.filter((s) => titles.ru[s.name] === titles.uz[s.name]).map((s) => s.name);
check('при смене языка меняется и заголовок вкладки', same.length < SPECS.length / 2, 'одинаковы на обоих языках: ' + same.join(', '));

// Граничные случаи заголовка — на временных шаблонах (имя клиента с апострофом и &, теги и иконка внутри <h1>, многострочный <h1>)
console.log('\nГраничные случаи заголовка:');
{
  const os = require('os');
  const tmp = fs.mkdtempSync(path.join(os.tmpdir(), 'pm-'));
  fs.mkdirSync(path.join(tmp, 'app/Views/_t'), { recursive: true });
  fs.copyFileSync(path.join(ROOT, 'app/Views/layout.php'), path.join(tmp, 'app/Views/layout.php'));
  const view = (n, src) => fs.writeFileSync(path.join(tmp, 'app/Views/_t', n + '.php'), src);
  view('entities', "<h1><svg width=\"1\" height=\"1\"><path d=\"M0\"/></svg> Rustam O&#039;g&#039;li &amp; <span>«Sons»</span> &lt;b&gt;X&lt;/b&gt;</h1><p>text</p>");
  view('multiline', "<h2>Выше</h2>\n<h1 class=\"page-title\">\n    Заказ\n    №5\n</h1>");
  view('two', "<h1>Первый</h1><h1>Второй</h1>");
  view('none', "<p>Страница без заголовка</p>");
  const html = (n) => renderPage(tmp, { name: n, tpl: '_t/' + n, uri: '/x' }, makeEnv(ROOT, { lang: 'ru', role: 'owner', userName: 'X' }), { lang: 'ru', role: 'owner', userName: 'X' }).html;
  let h = html('entities'); const raw = (h.match(/<title>([\s\S]*?)<\/title>/) || [])[1] || '';
  check("имя с апострофом и &: в заголовке вкладки ровно один раз раскодировано (O'g'li & «Sons»)", titleOf(h) === "Rustam O'g'li & «Sons» <b>X</b> — Made in Moda", 'title: ' + titleOf(h));
  check('в исходном <title> спецсимволы экранированы (нет сырого <b>, нет двойного &amp;amp;)', !/<b>/.test(raw) && /&lt;b&gt;X&lt;\/b&gt;/.test(raw) && !/&amp;amp;|&amp;#039;/.test(raw), raw);
  check('теги и иконка внутри <h1> в заголовок не попадают', !/<|svg|span/.test(titleOf(h).replace(/<b>X<\/b>/, '')), 'title: ' + titleOf(h));
  h = html('multiline');
  check('многострочный <h1> с отступами → «Заказ №5 — Made in Moda» (берётся именно <h1>, не <h2>)', titleOf(h) === 'Заказ №5 — Made in Moda', 'title: ' + titleOf(h));
  h = html('two');
  check('два <h1>: берётся первый', titleOf(h) === 'Первый — Made in Moda', 'title: ' + titleOf(h));
  h = html('none');
  check('страница без <h1>: прежний общий заголовок «Made in Moda — …»', /^Made in Moda — \S/.test(titleOf(h) || ''), 'title: ' + titleOf(h));
  fs.rmSync(tmp, { recursive: true, force: true });
}

console.log('\nСообщения-флеши (страница с сообщениями в сессии):');
{
  const html = render(SPECS.find((x) => !x.noLayout), 'ru', { session: { flash_success: 'Готово: клиент сохранён', flash_error: 'Не удалось сохранить' } });
  const succ = html.match(/<div[^>]*class="alert alert-success"[^>]*>/), err = html.match(/<div[^>]*class="alert alert-danger"[^>]*>/);
  check('сообщение об успехе найдено на странице', !!succ);
  check('успех объявляется скринридером: role="status"', !!succ && /role="status"/.test(succ[0]), succ ? succ[0] : '');
  check('сообщение об ошибке найдено на странице', !!err);
  check('ошибка объявляется скринридером: role="alert"', !!err && /role="alert"/.test(err[0]), err ? err[0] : '');
}

console.log(failed ? `\nПРОВАЛОВ: ${failed}` : '\nOK — у каждой страницы свой заголовок вкладки, язык указан верно, флеши объявляются');
process.exit(failed ? 1 : 0);
