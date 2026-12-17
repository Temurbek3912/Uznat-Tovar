// Браузерный прогон основных сценариев ShopBase (этап 6) — то, что smoke.sh (curl) проверить не может: JavaScript.
//
//   cd tests/e2e && npm install        (один раз; ставится только playwright-core, браузеры НЕ скачиваются)
//   node tests/e2e/browser_test.mjs [адрес]     по умолчанию http://localhost:8080 (Docker с демо-данными)
//
// Использует установленный Microsoft Edge (или Chrome: QARZ_E2E_CHANNEL=chrome). Только читает и щёлкает:
// тестовые продажи и права убираются в конце прогона (см. ниже).
// Проверяет: вход (название магазина в заголовке и шапке, свой favicon), что на основных страницах нет ошибок JS
// и нарушений CSP, глобальный поиск Ctrl+K, корзину POS (поиск товара → строка в корзине → итог), переключение
// периода на графике «Доходов», вкладки настроек, мобильное меню и выход.
// Этап 7.1: браузер «в тёмной теме Windows» (colorScheme: 'dark') — программа всё равно светлая; «луна» в меню
// включает тёмную, она держится после перезагрузки, чек остаётся светлым; в конце тема возвращается на светлую.
// /dev/ui (образец компонентов, только в режиме разработки): обе темы, степпер, фильтр, панель справа и Esc.
// Этап 7.2: меню из 8 разделов — каждый открывается за один клик, вкладки раздела, старые адреса ведут в новые места,
// F2 — «Продать», меню пользователя; на телефоне — нижняя панель из 5 кнопок и «Ещё» со всеми разделами.
// Этап 7.8: владелец выдаёт кассиру «Возвраты» на экране «Сотрудники» → кассир (уже в программе) делает возврат;
// владелец сбрасывает права к набору → у кассира нет кнопки, адрес — 403. Для этого создаётся одна тестовая продажа,
// в конце она убирается tests/purge_test_traces.php (вместе с возвратом), записи журнала о правах — тоже.
// Этап 7.4 «Продать»: через экран проводятся 4 продажи — наличные и карта без клиента (чек без имени, в «Чеках» —
// «Без клиента»), рассрочка с клиентом из окна выбора (без клиента «Оформить» не уходит) и смешанная; убираются в конце.
// Этап 7.5 «Клиенты и долги»: вкладки и сортировка, панель клиента, платёж 1 000 из панели и из карточки (оба убираются
// в конце), окно «Сменить фото», на телефоне панель поверх списка.
// Этап 7.6 «Товары»: новый товар в панели справа — фото (тестовый снимок 4000×3000), «+ новая категория» из списка,
// размеры S·2, M·3 (один товар, остаток 5); категория с фото; приход сканером (было / пришло / станет, закупка, поставщик);
// на телефоне страницы не шире экрана. Всё созданное (и файлы фото) убирается в конце.
// Этап 7.11 «Штрихкоды»: фильтры, галочки, «по 1» / вручную, предпросмотр, размер запоминается; «Печать» 3 товаров
// × 2 наклейки — у всех наклеек верх полос и верх цены на одной высоте (±0,2 мм), цифры → цена ≥ 2 мм, полосы
// EAN-13 расшифровываются обратно в код товара; «Создать код»; на телефоне — итог и «Печать» внизу экрана.
// Этап 7.12 «Принтер и наклейки»: бумага по умолчанию из настроек → чек открывается на ней, выбор на чеке запоминается
// до смены умолчания; тестовые страницы: линейка 200 мм, квадрат 20 × 20 мм, штрихкод, рамка и образец наклейки.
// Этап 7.13 «Вход»: плитки «Владелец / Сотрудник», владелец задаёт кассиру PIN, кассир входит плиткой по PIN, набирает
// корзину, «Сменить пользователя» → владелец (корзина пуста) → снова кассир (корзина вернулась), выход; PIN убирается.
// Просто ушли со страницы или обновили её — корзина не возвращается; нажали «Оформить» после конца сеанса — вернётся.
// Этап 7.14 «Доступ с телефона»: владелец включает доступ (адрес и QR), «телефон» (375 px) видит 4 цифры ожидания, окно
// заявки приходит владельцу прямо в «Продать» и корзину не сбивает, «Разрешить» → на телефоне сам открывается вход без
// имён → продажа с телефона → «Отключить» → доступа сразу нет. Телефон — это имя phone.test, которое браузер ведёт на
// 127.0.0.1: для программы адрес в Host не localhost, значит, это не её компьютер. Порт в сеть не открывается.
// Этап 7.15 «понятно ли ребёнку»: 4 задания (продать, принять платёж, напечатать наклейки, скрыть суммы) — каждое
// за ≤ 2 нажатия с главной, у владельца и у кассира, на 1366 и 375 px; плюс замеры ui_audit.mjs: контраст текста
// ≥ 4.5:1 в обеих темах, область нажатия ≥ 44 px на телефоне (≥ 32 на десктопе) и целые подписи.
// Исключения и причины — в docs/AUDIT_PLAN.md, пункт 7.15.
import { chromium } from 'playwright-core';
import { lowContrast, smallTargets, clippedText } from './ui_audit.mjs';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import path from 'node:path';
import { writeFileSync, unlinkSync, existsSync, readFileSync, mkdirSync, statSync } from 'node:fs';

const BASE = process.argv[2] || process.env.QARZ_E2E_BASE || 'http://localhost:8080';
const LOGIN = process.env.QARZ_SMOKE_USER || 'nishonova';
const PASS = process.env.QARZ_SMOKE_PASS || '543210';
const CHANNEL = process.env.QARZ_E2E_CHANNEL || 'msedge';
// Поиск ищет от 2 букв; «пл» есть в демо-товарах («платье»). На другой базе задайте QARZ_E2E_QUERY.
const QUERY = process.env.QARZ_E2E_QUERY || 'пл';
const CASH_LOGIN = process.env.QARZ_SMOKE_CASHIER || 'sardor';
// Поиск клиента для задания «Принять платёж» (7.15): от 2 букв; в демо-базе есть «Aziza», «Nazarov» и др.
const CLIENT_QUERY = process.env.QARZ_E2E_CLIENT || 'az';
const CASH_PASS = process.env.QARZ_SMOKE_CASHIER_PASS || 'demo1234';
const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', '..');
// SQL и уборка — через Docker (как в smoke.sh).
const sql = (q) => execFileSync('docker', ['compose', 'exec', '-T', 'db', 'mariadb', '-uqarz', '-pqarz', 'qarz_pro', '-N', '-e', q],
  { cwd: ROOT, encoding: 'utf8' }).trim();
let testSaleId = null;
const uiSales = [];   // продажи этапа 7.4 через экран «Продать» — убираются в конце
let logFrom = null;
const testPayments = [];   // платежи этапа 7.5 (из панели и из карточки) — убираются в конце
let payLogFrom = null;
let goods76 = null;   // этап 7.6: тестовые товар, категории, приход и файлы фото — убираются в конце
let stock77 = null;   // этап 7.7: тестовый товар «только на складе» и его перемещения — убираются в конце
let sizes717 = null;  // этап 7.17: тестовый товар с размерами — убирается в конце
let bc711 = null;     // этап 7.11: три тестовых товара (короткое, длинное название, без кода) и настройки наклейки
let pinCashier = null;   // этап 7.13: кому задан тестовый PIN — убирается в конце
let lan714 = null;    // этап 7.14: устройства, выключатель, журнал и net/*.json до прогона
let pr712 = null;     // этап 7.12: бумага по умолчанию (что было до прогона) и журнал

// Исключения из правила «область нажатия ≥ 44 px» (этап 7.15; причины — в docs/AUDIT_PLAN.md):
//   .home-who / .cl-who__t — имя и телефон стоят друг под другом в одной строке списка: раздвинуть обоих
//     до 44 px нельзя — они перекроют друг друга; нажимается сама строка (она выше 44 px);
//   .settings-notice, .alert, dd, p — ссылка внутри обычного текста абзаца: увеличенная область накрыла бы соседние строки;
//   .print-bar — кнопка сама 44 px, но сверху её на 5 px перекрывает соседний ряд полоски печати.
const TAP_SKIP = ['.home-who', '.cl-who__t', '.tl-title', '.settings-notice', '.alert', '.info-list', '.print-bar'];
// На десктопе мышь точнее пальца: мерим только кнопки, поля и галочки (порог 32 px),
// ссылки-подписи в строках и абзацах — исключение (WCAG AA их тоже не считает).
const DESK_ONLY = 'button, summary, select, textarea, input:not([type=hidden]), [role=button], [role=tab], label:has(input[type=checkbox], input[type=radio], input[type=file])';
let passed = 0;
let failed = 0;
const ok = (title, cond, details = '') => {
  if (cond) { passed++; console.log(`  [OK]  ${title}`); } else { failed++; console.log(`  [FAIL] ${title} ${details}`); }
};

const browser = await chromium.launch({ channel: CHANNEL, headless: true, args: ['--host-resolver-rules=MAP phone.test 127.0.0.1'] });
const context = await browser.newContext({ viewport: { width: 1366, height: 840 }, locale: 'ru-RU', colorScheme: 'dark' });
const page = await context.newPage();
const jsErrors = [];
page.on('pageerror', (e) => jsErrors.push(`${page.url()}: ${e.message}`));
page.on('console', (m) => {
  if (m.type() === 'error') jsErrors.push(`${page.url()}: ${m.text()}`);
});

try {
  console.log('== Вход');
  await page.goto(`${BASE}/login`);
  const loginTitle = await page.title();
  const shop = (await page.locator('.login-brand .brand-name').textContent())?.trim() || '';
  ok(`название магазина на странице входа: «${shop}»`, shop !== '' && loginTitle.endsWith(shop), loginTitle);
  ok('шаг 1: две большие плитки, без имён и пароля', (await page.locator('.login-role').count()) === 2
    && (await page.locator('.login-person, input[type=password]').count()) === 0);
  await Promise.all([page.waitForURL(/as=owner/), page.click('.login-role[href="/login?as=owner"]')]);
  await page.fill('#username', LOGIN);
  await page.fill('#password', PASS);
  await Promise.all([page.waitForURL(/\/dashboard/), page.click('form[action="/login"] button[type=submit]')]);
  ok('вход владельца → главная', page.url().includes('/dashboard'));
  ok('меню: название магазина', ((await page.locator('.sidebar .brand-name').textContent()) || '').trim() === shop);
  const icon = await page.locator('link[rel=icon]').getAttribute('href');
  const iconResp = await page.request.get(BASE + icon);
  ok(`favicon магазина отдаётся (${icon})`, iconResp.ok() && /^image\//.test(iconResp.headers()['content-type'] || ''));

  console.log('== Главная и режим скрытности (7.3): всегда скрыта после входа, F8, вкладки, автоскрытие');
  const amounts = (p = page) => p.evaluate(() => document.body.getAttribute('data-amounts'));
  const f8 = async (p = page) => { await Promise.all([p.waitForEvent('load'), p.keyboard.press('F8')]); await p.waitForLoadState('networkidle'); };
  await page.goto(`${BASE}/dashboard`);
  ok('после входа главная скрыта: «Суммы и долги скрыты», должников нет, суммы «• • •»', (await amounts()) === 'hidden'
    && await page.locator('main .ui-veil').isVisible() && (await page.locator('.home-row').count()) === 0
    && (await page.locator('.ui-kpi .ui-mask').count()) >= 3);
  ok('рабочие кнопки на месте: «Продать» и ещё 4 плитки', (await page.locator('.home-acts .ui-act').count()) === 5);
  await f8();
  ok('F8 → суммы показаны, «Кто должен заплатить» со строками', (await amounts()) === 'shown'
    && (await page.locator('.home-due .home-row').count()) > 0 && (await page.locator('.ui-kpi .ui-mask').count()) === 0);
  await page.click('#dueTab-week');
  ok('вкладка «На неделе» переключает список', await page.locator('#duePanel-week').isVisible() && !(await page.locator('#duePanel-late').isVisible())
    && (await page.locator('#dueTab-week').getAttribute('aria-selected')) === 'true');
  await page.reload();
  ok('перезагрузка не меняет состояние (оно в сеансе)', (await amounts()) === 'shown');
  const tab2 = await context.newPage();
  await tab2.goto(`${BASE}/clients/debts`);
  ok('другая вкладка: «Долги» тоже показаны', (await amounts(tab2)) === 'shown' && (await tab2.locator('main .ui-veil').count()) === 0);
  await Promise.all([page.waitForEvent('load'), page.click('.shell-top [data-privacy-toggle]')]);
  ok('кнопка-глаз «Скрыть» в шапке → снова скрыто', (await amounts()) === 'hidden' && await page.locator('main .ui-veil').isVisible());
  await tab2.reload();
  ok('другая вкладка после перезагрузки тоже скрыта', (await amounts(tab2)) === 'hidden' && await tab2.locator('main .ui-veil').isVisible());
  await tab2.close();
  // Автоскрытие: часы новой вкладки ускоряем — 2 минуты без мыши и клавиатуры (по умолчанию) → суммы прячутся сами.
  await f8();
  const idle = await context.newPage();
  await idle.clock.install();
  await idle.goto(`${BASE}/dashboard`);
  ok('перед простоем суммы показаны', (await amounts(idle)) === 'shown');
  const reloaded = idle.waitForEvent('load', { timeout: 15000 }).then(() => true).catch(() => false);
  await idle.clock.fastForward('02:10');
  const autoHidden = await reloaded;
  await idle.waitForLoadState('networkidle').catch(() => {});
  ok('2 минуты простоя → страница спрятала суммы сама', autoHidden && (await amounts(idle)) === 'hidden' && (await idle.locator('main .ui-veil').count()) === 1);
  await idle.close();
  await page.reload();
  ok('после автоскрытия главная скрыта и в основной вкладке', (await amounts()) === 'hidden');
  await f8();   // дальше — страницы с суммами (график «Доходов» и др.)

  console.log('== Страницы без ошибок JavaScript и CSP');
  for (const p of ['/dashboard', '/reports/income', '/clients', '/clients/1', '/products', '/products/categories', '/reports/sales',
                   '/sales/create', '/clients/debts', '/barcodes', '/cash', '/reports', '/reports/returns', '/settings', '/sales/1/receipt',
                   // 7.9b: остальные формы в новом стиле
                   '/clients/create', '/clients/1/edit', '/broadcast', '/debts/mass', '/products/1/edit', '/sales/2/return']) {
    const before = jsErrors.length;
    const resp = await page.goto(BASE + p);
    await page.waitForLoadState('networkidle');
    ok(`${p}: ${resp?.status()}, без ошибок в консоли`, resp?.status() === 200 && jsErrors.length === before, jsErrors.slice(before).join(' | '));
    const old = await page.locator('main .topbar, main .card, main .metric-card, main .btn:not(.empty-state .btn), main .badge:not(.grade)').count();
    ok(`${p}: нет старых .topbar/.card/.btn/.badge (7.9b)`, old === 0, String(old));
  }

  console.log('== Меню из 8 разделов (7.2): каждый раздел за один клик');
  const SECTIONS = [['home', /\/dashboard$/], ['sell', /\/sales\/create$/], ['clients', /\/clients$/], ['goods', /\/products$/],
    ['codes', /\/barcodes$/], ['cash', /\/cash$/], ['reports', /\/reports\/income$/], ['settings', /\/settings$/]];
  await page.goto(`${BASE}/dashboard`);
  ok('в меню ровно 8 разделов', (await page.locator('.sidebar .snav').count()) === 8);
  for (const [key, re] of SECTIONS) {
    await Promise.all([page.waitForURL(re), page.click(`.sidebar .snav--${key}`)]);
    ok(`«${key}» → ${new URL(page.url()).pathname}, пункт подсвечен`,
      re.test(new URL(page.url()).pathname) && (await page.locator(`.sidebar .snav--${key}`).getAttribute('aria-current')) === 'page');
  }
  await page.goto(`${BASE}/reports/sales`);
  ok('вкладки «Отчётов»: Деньги, Чеки, Возвраты, Товары и клиенты; «Чеки» выбраны',
    (await page.locator('.ui-tabs a').count()) === 4 && (await page.locator('.ui-tabs a[aria-current=page]').getAttribute('href')) === '/reports/sales');
  await Promise.all([page.waitForURL(/\/reports\/returns$/), page.click('.ui-tabs a[href="/reports/returns"]')]);
  ok('вкладка «Возвраты» открывается', (await page.locator('.ui-tabs a[aria-current=page]').getAttribute('href')) === '/reports/returns');
  for (const [from, to] of [['/debts?status=overdue', '/clients/debts?status=overdue'], ['/dashboard/overview', '/reports/income'],
                            ['/sales', '/reports/sales'], ['/returns', '/reports/returns'], ['/categories', '/products/categories']]) {
    await page.goto(BASE + from);
    const u = new URL(page.url());
    ok(`старый адрес ${from} → ${to}`, u.pathname + u.search === to, u.pathname + u.search);
  }
  await page.goto(`${BASE}/clients`);
  await page.waitForLoadState('networkidle');
  await Promise.all([page.waitForURL(/\/sales\/create$/), page.keyboard.press('F2')]);
  ok('F2 → «Продать»', page.url().endsWith('/sales/create'));
  await page.goto(`${BASE}/dashboard`);
  await page.click('.shell-user > summary');
  ok('меню пользователя открывается: профиль, язык, сменить пользователя, выйти',
    await page.locator('.shell-user .ui-drop__menu a[href="/settings"]').first().isVisible()
    && (await page.locator('.shell-user__lang button').count()) === 2 && await page.locator('.shell-user .logout-link').isVisible());
  await page.keyboard.press('Escape');
  ok('Esc закрывает меню пользователя', !(await page.locator('.shell-user').evaluate((d) => d.open)));
  ok('чип смены ведёт в «Кассу»', (await page.locator('.shell-shift').getAttribute('href')) === '/cash');

  console.log('== Глобальный поиск (Ctrl+K)');
  await page.goto(`${BASE}/dashboard`);
  await page.waitForLoadState('networkidle');
  await page.keyboard.press('Control+K');
  await page.locator('#spInput').waitFor({ state: 'visible' });
  await page.fill('#spInput', QUERY);
  const spItem = await page.locator('#spResults .sp-item').first().waitFor({ state: 'visible', timeout: 8000 })
    .then(() => true).catch(() => false);
  ok('Ctrl+K открывает поиск и показывает результаты', spItem, await page.locator('#spResults').innerText().catch(() => ''));
  await page.keyboard.press('Escape');

  console.log('== Касса: товар в корзину (без проведения продажи)');
  await page.goto(`${BASE}/sales/create`);
  await page.fill('#productSearch', QUERY);
  const first = page.locator('#productResults .item:not(.muted)').first();
  await first.waitFor({ state: 'visible', timeout: 5000 }).catch(() => {});
  if (await first.count()) {
    await first.click();
    await page.waitForFunction(() => !document.getElementById('cartEmptyRow') || document.getElementById('cartEmptyRow').offsetParent === null
      || document.querySelectorAll('#cartBody tr').length > 1, null, { timeout: 5000 }).catch(() => {});
    const total = ((await page.locator('#totalPreview').textContent()) || '').replace(/\D/g, '');
    ok(`товар добавлен, итог посчитан: ${total}`, Number(total) > 0);
  } else {
    ok('поиск товара в кассе показывает результаты', false);
  }

  console.log('== «Продать» (7.4): нал и карта без клиента, рассрочка с клиентом из окна, смешанная');
  {
    const codeA = sql('SELECT barcode FROM products WHERE id = 4');
    const codeB = sql('SELECT barcode FROM products WHERE id = 1');
    const clientName = sql('SELECT full_name FROM clients WHERE id = 1');
    const saleIdFrom = (url) => (url.match(/sales\/(\d+)\/receipt/) || [])[1] || null;
    // waitForFunction здесь не годится: строгий CSP (без eval) его блокирует — опрашиваем сами.
    const pieces = () => page.evaluate(() => Array.from(document.querySelectorAll('#cartBody .qtyInput')).reduce((s, i) => s + Number(i.value), 0));
    const scan = async (code) => {
      const before = await pieces();
      await page.fill('#productSearch', code);
      await page.press('#productSearch', 'Enter');
      for (let t = 0; t < 50 && (await pieces()) <= before; t++) { await page.waitForTimeout(100); }
    };
    const submit = async () => {
      await Promise.all([page.waitForURL(/\/sales\/\d+\/receipt/, { timeout: 10000 }), page.keyboard.press('F9')]);
      const id = saleIdFrom(page.url());
      if (id) { uiSales.push(id); }
      return id;
    };
    const receiptText = async () => (await page.locator('body').innerText()).replace(/\s+/g, ' ');

    // Наличные без клиента: «Без клиента» по умолчанию, быстрая сумма «Покупатель дал» и сдача.
    await page.goto(`${BASE}/sales/create`);
    ok('продажа открывается «Без клиента», «Наличные» нажата', (await page.locator('#clientBox .sell-client--none').count()) === 1
      && (await page.locator('.sell-pay3 [data-pay=cash]').getAttribute('aria-pressed')) === 'true' && (await page.inputValue('#clientIdInput')) === '');
    await scan(codeA);
    await scan(codeA);
    ok('скан дважды — одна строка, 2 шт.', (await page.locator('#cartBody .qtyInput').count()) === 1 && (await page.inputValue('#cartBody .qtyInput')) === '2');
    const quick = page.locator('#givenQuick button');
    ok('«Покупатель дал»: 4 быстрые суммы', (await quick.count()) === 4);
    await quick.nth(1).click();
    const total = Number(((await page.textContent('#totalPreview')) || '').replace(/\D/g, ''));
    const given = Number(((await quick.nth(1).getAttribute('data-given')) || '0'));
    const change = Number(((await page.textContent('#changePreview')) || '').replace(/\D/g, ''));
    ok(`сдача: ${given} − ${total} = ${change}`, given > total && change === given - total && await page.locator('#changeBox').isVisible());
    const cashId = await submit();
    let rt = await receiptText();
    ok(`наличные без клиента → чек №${cashId} без имени, «Наличными»`, !!cashId && !rt.includes('Клиент:') && rt.includes('Наличными'));

    // Карта без клиента: «Покупатель дал» не нужен.
    await page.goto(`${BASE}/sales/create`);
    await scan(codeB);
    await page.click('.sell-pay3 [data-pay=card]');
    ok('«Карта»: «Покупатель дал» спрятан, окно клиента не открылось', !(await page.locator('#givenBox').isVisible())
      && !(await page.locator('#clientModal').isVisible()));
    const cardId = await submit();
    rt = await receiptText();
    ok(`карта без клиента → чек №${cardId} без имени, «Картой»`, !!cardId && !rt.includes('Клиент:') && rt.includes('Картой')
      && sql(`SELECT CONCAT(IFNULL(client_id,'null'),'|',sale_type,'|',cash_payment_method) FROM sales WHERE id = ${cardId}`) === 'null|cash|card');

    // Рассрочка без клиента: сразу окно выбора; закрыли — F9 не оформляет, а снова просит клиента.
    await page.goto(`${BASE}/sales/create`);
    await scan(codeB);
    await page.click('.sell-pay3 [data-pay=credit]');
    await page.locator('#clientModal').waitFor({ state: 'visible', timeout: 3000 }).catch(() => {});
    ok('«Рассрочка» без клиента → окно «Кто покупает в рассрочку?»', await page.locator('#clientModal').isVisible());
    await page.keyboard.press('Escape');
    await page.locator('#clientModal').waitFor({ state: 'hidden', timeout: 3000 }).catch(() => {});
    ok('без клиента — жёлтая подсказка «выберите клиента»', (await page.locator('#clientBox .sell-client--need').count()) === 1);
    await page.click('#saleSubmit');
    await page.locator('#clientModal').waitFor({ state: 'visible', timeout: 3000 }).catch(() => {});
    ok('«Оформить» без клиента не уходит, а открывает окно клиента', page.url().endsWith('/sales/create') && await page.locator('#clientModal').isVisible());
    await page.fill('#clientSearch', clientName.split(' ')[0]);
    const citem = page.locator('#clientResults .sell-citem', { hasText: clientName }).first();
    await citem.waitFor({ state: 'visible', timeout: 5000 }).catch(() => {});
    ok('в окне у клиента видны долг/надёжность', (await citem.locator('.ui-chip').count()) > 0);
    await citem.click();
    ok('клиент выбран, окно закрыто', (await page.inputValue('#clientIdInput')) === '1' && !(await page.locator('#clientModal').isVisible()));
    await page.click('.sell-terms [data-months="6"]');
    ok('срок 6 мес., «Каждый месяц» посчитан', (await page.inputValue('#months')) === '6' && /\d/.test((await page.textContent('#monthlyPreview')) || ''));
    const creditId = await submit();
    rt = await receiptText();
    ok(`рассрочка → чек №${creditId} с клиентом, 6 мес.`, !!creditId && rt.includes(clientName) && /6 мес/.test(rt)
      && sql(`SELECT CONCAT(client_id,'|',sale_type) FROM sales WHERE id = ${creditId}`) === '1|installment');

    // Смешанная: два товара, у одного сняли «В долг»; взнос — картой.
    await page.goto(`${BASE}/sales/create?client=1`);
    ok('/sales/create?client=1 — клиент уже выбран', (await page.inputValue('#clientIdInput')) === '1');
    await scan(codeA);
    await scan(codeB);
    await page.click('.sell-pay3 [data-pay=credit]');
    ok('«Рассрочка» с выбранным клиентом — окно не открывается, колонка «В долг» видна',
      !(await page.locator('#clientModal').isVisible()) && await page.locator('#cartBody .creditCheck').first().isVisible());
    await page.locator('#cartBody .creditCheck').nth(1).uncheck();
    await page.fill('#down_payment', '10000');
    await page.click('.sell-seg2 [data-now=card]');
    ok('«Сейчас» и «В долг» посчитаны', await page.locator('#splitPreview').isVisible() && (await page.inputValue('#cashMethodInput')) === 'card');
    const mixedId = await submit();
    ok(`смешанная → чек №${mixedId}: mixed, картой`, !!mixedId
      && sql(`SELECT CONCAT(sale_type,'|',cash_payment_method) FROM sales WHERE id = ${mixedId}`) === 'mixed|card');

    // В отчёте «Чеки» продажа без клиента — «Без клиента».
    await page.goto(`${BASE}/reports/sales`);
    if ((await amounts()) === 'hidden') { await f8(); }
    const row = page.locator('tr', { hasText: `MM-${String(cashId).padStart(5, '0')}` }).first();
    ok('в «Чеках» продажа без клиента — «Без клиента»', ((await row.innerText().catch(() => '')) || '').includes('Без клиента'));
    // Суммы оставляем показанными, как до блока: дальше «Доходы» ждут график.

    // Телефон: экран «Продать» не шире 375 px.
    await page.setViewportSize({ width: 375, height: 812 });
    await page.goto(`${BASE}/sales/create`);
    await scan(codeA);
    ok('телефон: «Продать» с товаром не шире экрана', await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
    await page.setViewportSize({ width: 1366, height: 840 });
  }

  console.log('== «Клиенты и долги» (7.5): вкладки, фильтр, панель клиента, платёж из панели и из карточки');
  {
    payLogFrom = Number(sql('SELECT COALESCE(MAX(id), 0) FROM activity_log'));
    const payFrom = Number(sql('SELECT COALESCE(MAX(id), 0) FROM installment_payments'));
    await page.goto(`${BASE}/clients`);
    if ((await amounts()) === 'hidden') { await f8(); }
    const rowsAll = await page.locator('tr[data-client]').count();
    ok(`«Все клиенты»: ${rowsAll} строк, по одной на клиента`, rowsAll === Number(sql('SELECT COUNT(*) FROM clients WHERE branch_id = 1')));
    ok('на широком экране панель справа сразу показывает первого клиента', await page.locator('#clientPanel').isVisible()
      && (await page.locator('#cpName').textContent()) === (await page.locator('tr[data-client] [data-client-open] b').first().textContent()));
    await Promise.all([page.waitForURL(/tab=overdue/), page.click('.cl-tabs a[data-tab=overdue]')]);
    const lateRows = await page.locator('tr[data-client]').count();
    ok(`вкладка «Просрочили»: ${lateRows} клиентов, счётчик совпадает`, lateRows > 0
      && Number(await page.locator('.cl-tabs a[data-tab=overdue] i').textContent()) === lateRows);
    await page.click('details[data-drop=sort] > summary');
    await Promise.all([page.waitForURL(/sort=name/), page.click('details[data-drop=sort] .ui-drop__menu a[href*="sort=name"]')]);
    const names = await page.locator('tr[data-client] [data-client-open] b').allTextContents();
    ok('сортировка «по имени» из выпадающего списка', names.length === lateRows && names.join('|') === [...names].sort((a, b) => a.localeCompare(b)).join('|'));
    await page.goto(`${BASE}/clients?tab=overdue`);

    // Платёж из панели: строка → панель → «Принять платёж» → окно → 1 000.
    const row = page.locator('tr[data-client]').nth(1);
    const cid = await row.getAttribute('data-client');
    const cname = await row.locator('[data-client-open] b').textContent();
    await row.locator('[data-client-open]').click();
    ok('щелчок по имени → панель этого клиента, адрес ?c=', (await page.locator('#cpName').textContent()) === cname && page.url().includes(`c=${cid}`)
      && (await page.locator('#clientPanel .cl-sched li').count()) > 0 && await page.locator('#clientPanel [data-panel-pay]').isVisible());
    await page.click('#clientPanel [data-panel-pay]');
    await page.locator('#payModal').waitFor({ state: 'visible', timeout: 3000 });
    ok('«Принять платёж» в панели открывает окно платежа для этого клиента', (await page.locator('#payModalClient').textContent()) === cname);
    await page.fill('#payAmount', '1000');
    await Promise.all([page.waitForNavigation(), page.click('#payForm button[type=submit]')]);
    const p1 = sql(`SELECT CONCAT(p.id, '|', ip.client_id, '|', ROUND(p.amount)) FROM installment_payments p JOIN installment_plans ip ON ip.id = p.plan_id WHERE p.id > ${payFrom} ORDER BY p.id LIMIT 1`);
    if (p1) { testPayments.push(Number(p1.split('|')[0])); }
    ok('платёж из панели записан: 1 000 по плану этого клиента', p1.endsWith(`|${cid}|1000`), p1);
    await page.waitForLoadState('load');
    ok('после платежа — тот же список, панель на том же клиенте', page.url().includes('tab=overdue') && page.url().includes(`c=${cid}`)
      && (await page.locator('#cpName').textContent()) === cname);

    // Платёж из карточки клиента.
    await page.click('#clientPanel [data-panel-history]');
    await page.waitForURL(new RegExp(`/clients/${cid}$`));
    ok('«Вся история клиента» → карточка с фото/инициалами и «Сменить фото»', await page.locator('.cl-card-head .cl-panel__photo').isVisible()
      && await page.locator('.cl-card-head [data-photo-open]').isVisible());
    await page.click('.cl-card-acts [data-pay-plans]');
    await page.locator('#payModal').waitFor({ state: 'visible', timeout: 3000 });
    await page.fill('#payAmount', '1000');
    await Promise.all([page.waitForNavigation(), page.click('#payForm button[type=submit]')]);
    const p2 = sql(`SELECT CONCAT(p.id, '|', ip.client_id, '|', ROUND(p.amount)) FROM installment_payments p JOIN installment_plans ip ON ip.id = p.plan_id WHERE p.id > ${testPayments[0] || payFrom} ORDER BY p.id LIMIT 1`);
    if (p2) { testPayments.push(Number(p2.split('|')[0])); }
    ok('платёж из карточки записан и вернул в карточку', p2.endsWith(`|${cid}|1000`) && new URL(page.url()).pathname === `/clients/${cid}`, p2);
    await page.click('.cl-card-head [data-photo-open]');
    ok('«Сменить фото»: окно с файлом и камерой', await page.locator('#photoModal').isVisible() && await page.locator('#photoCam').isVisible()
      && (await page.locator('#photoForm').getAttribute('action')) === `/clients/${cid}/photo`);
    await page.keyboard.press('Escape');

    // Телефон: панель поверх списка, «×» закрывает.
    await page.setViewportSize({ width: 375, height: 812 });
    await page.goto(`${BASE}/clients?tab=overdue`);
    ok('телефон: панель не видна, пока не выбрали клиента; страница не шире экрана', !(await page.locator('#clientPanel').isVisible())
      && await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
    await page.locator('tr[data-client] [data-client-open]').first().click();
    ok('телефон: панель на весь экран', await page.locator('#clientPanel.is-open').isVisible()
      && Math.round((await page.locator('#clientPanel').boundingBox()).width) === 375);
    await page.click('#clientPanel [data-panel-close]');
    ok('телефон: «×» закрывает панель', !(await page.locator('#clientPanel').isVisible()));
    await page.setViewportSize({ width: 1366, height: 840 });
  }

  console.log('== «Товары» (7.6): новый товар с фото и размерами, категория с фото, приход');
  goods76 = { p: Number(sql('SELECT COALESCE(MAX(id), 0) FROM products')), c: Number(sql('SELECT COALESCE(MAX(id), 0) FROM categories')),
    r: Number(sql('SELECT COALESCE(MAX(id), 0) FROM stock_receipts')), log: Number(sql('SELECT COALESCE(MAX(id), 0) FROM activity_log')), files: [] };
  const photoPath = path.join(ROOT, 'tests', 'e2e', `photo76_${process.pid}.jpg`);
  writeFileSync(photoPath, execFileSync('docker', ['compose', 'exec', '-T', 'app', 'php', 'tests/make_test_photo.php'], { cwd: ROOT, maxBuffer: 64 * 1024 * 1024 }));
  goods76.tmp = photoPath;
  const waitFor = async (fn, ms = 5000) => {   // без page.waitForFunction: CSP без eval
    const end = Date.now() + ms;
    while (Date.now() < end) { if (await fn()) { return true; } await page.waitForTimeout(100); }
    return false;
  };
  const before76 = jsErrors.length;
  await page.goto(`${BASE}/products`);
  ok('«Товары»: вкладки Товары / Приход / Склад / Категории', (await page.locator('.ui-tabs a').allTextContents()).map((s) => s.trim()).join('|')
    === 'Товары|Приход|Склад|Категории');
  await page.click('.gd-ph [data-drawer-open="productDrawer"]');
  await page.locator('#productDrawer').waitFor({ state: 'visible', timeout: 3000 }).catch(() => {});
  ok('«Новый товар» — панель справа, список виден за ней', await page.locator('#productDrawer').isVisible() && await page.locator('.gd-table').isVisible());
  await page.setInputFiles('#productPhoto', photoPath);
  ok('фото выбрано — превью в панели', await waitFor(() => page.locator('#productPhotoPreview img').count().then((n) => n === 1)));
  await page.fill('#productForm input[name=model]', 'E2E 7.6 платье');
  await page.click('#productForm [data-new-cat]');
  await page.fill('#newCatName', 'E2E 7.6 категория');
  await page.click('#newCatAdd');
  ok('«+ новая категория» прямо из списка — создана и выбрана', await waitFor(async () => (await page.inputValue('#productCat')) !== ''
    && /E2E 7.6 категория/.test(await page.locator('#productCat option:checked').textContent())));
  await page.fill('#productForm input[name=sale_price]', '350000');
  await page.fill('#productForm input[name=purchase_price]', '220000');
  const size = (s) => page.locator('#sizesPick [data-size]', { has: page.locator(`button:text-is("${s}")`) });
  await size('S').locator('button').click();
  await size('S').locator('input[type=number]').fill('2');
  await size('M').locator('button').click();
  await size('M').locator('input[type=number]').fill('3');
  ok('размеры S·2, M·3 → «Всего: 5», поле «Сколько пришло» спрятано, «напечатать 5 наклеек»',
    /5/.test(await page.locator('#sizesHint').textContent()) && !(await page.locator('#qtyField').isVisible())
    && /5/.test(await page.locator('#printLabel').textContent()));
  await page.click('#productForm label.ui-switch:has(input[name=print_labels])');
  ok('«Сразу напечатать» выключено щелчком по переключателю', !(await page.isChecked('#productForm input[name=print_labels]')));
  await Promise.all([page.waitForURL(/\/products$/), page.click('#productForm button[type=submit]')]);
  const p76 = sql("SELECT CONCAT_WS('|', p.id, p.qty_in_stock, p.sizes, ROUND(p.purchase_price), c.name, p.photo, p.barcode) FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.model = 'E2E 7.6 платье'").split('|');
  ok('товар создан: остаток 5, размеры «S, M», закупка, новая категория, фото', p76[1] === '5' && p76[2] === 'S, M' && p76[3] === '220000'
    && p76[4] === 'E2E 7.6 категория' && /^\/uploads\/products\/\w+\.(webp|jpg)$/.test(p76[5] || ''), p76.join('|'));
  if (p76[5]) { goods76.files.push(p76[5]); }
  const thumb76 = (p76[5] || '').replace(/\.(\w+)$/, '_t.$1');
  const tr = await page.request.get(BASE + thumb76);
  const full = await page.request.get(BASE + (p76[5] || '/x'));
  ok('фото ≤ 400 КБ, маленькая копия отдаётся и стоит в списке', full.ok() && (await full.body()).length <= 400 * 1024 && tr.ok()
    && (await page.locator(`tr[data-product="${p76[0]}"] img.gd-thumb`).getAttribute('src')) === thumb76);
  ok('в строке: метка категории и остаток у каждого размера (7.17), «Изменить» и «Наклейки»', await page.locator(`tr[data-product="${p76[0]}"] .gd-tag`).isVisible()
    && (await page.locator(`tr[data-product="${p76[0]}"] .gd-vsize`).allTextContents()).map((t) => t.replace(/\s+/g, ' ').trim()).join('|') === 'S 2|M 3'
    && (await page.locator(`tr[data-product="${p76[0]}"] a[href="/products/${p76[0]}/edit"]`).count()) === 1
    && (await page.locator(`tr[data-product="${p76[0]}"] a[href="/barcodes?pick=${p76[0]}"]`).count()) === 1);
  await page.goto(`${BASE}/products?view=grid`);
  ok('вид «плитка»', (await page.locator('.gd-card').count()) > 0);
  await page.goto(`${BASE}/products?view=table`);

  // Категория с фото.
  await page.goto(`${BASE}/products/categories`);
  await page.click('[data-cat-new]');
  await page.fill('#catName', 'E2E 7.6 фото');
  // Щёлкаем по видимым подписям, как человек (само поле — невидимое, 1 px).
  await page.click('#catForm .gd-swatch.c-clients');
  await page.click('#catForm .gd-opt2 label:has(input[value=photo])');
  ok('окно «Новая категория»: «Фото» → выбор файла, значки спрятаны', await page.locator('#catForm [data-look-pane=photo]').isVisible()
    && !(await page.locator('#catForm [data-look-pane=icon]').isVisible()));
  await page.setInputFiles('#catPhoto', photoPath);
  ok('фото категории — превью', await waitFor(() => page.locator('#catPhotoPreview img').count().then((n) => n === 1)));
  await Promise.all([page.waitForURL(/\/products\/categories$/), page.click('#catSubmit')]);
  const c76 = sql("SELECT CONCAT_WS('|', id, color, photo, quick) FROM categories WHERE name = 'E2E 7.6 фото'").split('|');
  if (c76[2]) { goods76.files.push(c76[2]); }
  ok('категория с фото создана: цвет, фото, «в Продать»', c76[1] === 'clients' && /^\/uploads\/categories\//.test(c76[2] || '') && c76[3] === '1', c76.join('|'));
  ok('плитка категории с фото', await page.locator(`.gd-cat[data-cat-id="${c76[0]}"] img.gd-cat__photo`).isVisible());

  // Приход: сканер → строка «было / пришло / станет» → провести.
  await page.goto(`${BASE}/products/receive`);
  await page.fill('#rcvSearch', p76[6] || '');
  await page.keyboard.press('Enter');
  // У товара есть размеры (этап 7.17): скан кода товара ставит строку на каждый размер.
  ok('сканер: код товара + Enter → строка на каждый размер',
    await waitFor(() => page.locator(`#rcvBody tr[data-rcv-product="${p76[0]}"]`).count().then((n) => n === 2)));
  const vS76 = Number(sql(`SELECT id FROM product_variants WHERE product_id = ${Number(p76[0]) || 0} AND name = 'S'`));
  const rowSel = `#rcvBody tr[data-rcv-variant="${vS76}"]`;
  await page.locator(`${rowSel} button[data-step="1"]`).click();
  await page.locator(`${rowSel} .rcv-cost`).fill('210000');
  ok('у размера S: «было 2 / пришло 1 / станет 3», сумма 210 000', (await page.locator(`${rowSel} td:nth-child(2)`).textContent()).trim() === '2'
    && (await page.locator(`${rowSel} .rcv-will`).textContent()).trim() === '3'
    && (await page.locator('#rcvSumMoney').textContent()).replace(/\s/g, '') === '210000');
  await page.fill('#receiveForm input[name=supplier]', 'E2E поставщик');
  await page.click('#receiveForm label.ui-switch:has(input[name=print_labels])');
  await Promise.all([page.waitForURL(/\/products\/receive\?done=\d+/), page.click('#rcvSubmit')]);
  const r76 = sql(`SELECT CONCAT_WS('|', p.qty_in_stock, ROUND(p.purchase_price), r.supplier, i.qty_before, i.qty) FROM stock_receipt_items i JOIN stock_receipts r ON r.id = i.receipt_id JOIN products p ON p.id = i.product_id WHERE i.product_id = ${Number(p76[0]) || 0}`);
  ok('приход проведён: остаток 6, закупка 210 000, журнал «было 5 + 1»', r76 === '6|210000|E2E поставщик|5|1', r76);
  ok('размер S вырос до 3, M остался 3, сумма размеров = остаток товара',
    sql(`SELECT GROUP_CONCAT(name, ':', qty ORDER BY sort) FROM product_variants WHERE product_id = ${Number(p76[0]) || 0}`) === 'S:3,M:3');
  ok('итог прихода в «Последних приходах»', await page.locator('.rcv-recent li.is-new').isVisible());

  // Телефон.
  await page.setViewportSize({ width: 375, height: 812 });
  for (const u of ['/products', '/products/receive', '/products/categories']) {
    await page.goto(BASE + u);
    ok(`телефон: ${u} не шире экрана`, await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
  }
  await page.goto(`${BASE}/products?new=1`);
  ok('телефон: «Новый товар» на весь экран', await waitFor(async () => Math.round(((await page.locator('#productDrawer .gd-drawer').boundingBox()) || {}).width || 0) === 375));
  await page.setViewportSize({ width: 1366, height: 840 });
  ok('«Товары» 7.6 без ошибок JavaScript', jsErrors.length === before76, jsErrors.slice(before76).join(' | '));

  console.log('== «Склад» (7.7): товар только на складе → «перенесите в магазин» → склад → магазин → продажа');
  {
    const before77 = jsErrors.length;
    stock77 = { p: Number(sql('SELECT COALESCE(MAX(id), 0) FROM products')), mv: Number(sql('SELECT COALESCE(MAX(id), 0) FROM stock_moves')),
      log: Number(sql('SELECT COALESCE(MAX(id), 0) FROM activity_log')) };
    const code77 = '2999999977007';
    sql(`INSERT INTO products (branch_id, model, barcode, purchase_price, sale_price, qty_in_stock, min_stock_alert, created_at)
         VALUES (1, 'E2E склад 7.7', '${code77}', 50000, 120000, 3, 1, NOW())`);
    const id77 = Number(sql(`SELECT id FROM products WHERE barcode = '${code77}'`));
    sql(`INSERT INTO product_stock (product_id, variant_id, location, qty) VALUES (${id77}, 0, 'warehouse', 3)`);
    const place = () => sql(`SELECT CONCAT(p.qty_in_stock, '/', COALESCE(ws.qty, 0)) FROM products p LEFT JOIN product_stock ws ON ws.product_id = p.id WHERE p.id = ${id77}`);
    const pieces = () => page.evaluate(() => Array.from(document.querySelectorAll('#cartBody .qtyInput')).reduce((n, i) => n + Number(i.value), 0));
    const scan77 = async () => {
      await page.fill('#productSearch', code77);
      await page.press('#productSearch', 'Enter');
    };

    // 1) «Продать»: весь товар на складе — в корзину не попадает, подсказка «перенесите в магазин».
    await page.goto(`${BASE}/sales/create`);
    await scan77();
    const note = page.locator('#productResults [role=alert]');
    ok('«Продать»: товар только на складе не добавляется, подсказка «перенесите в магазин»',
      await waitFor(async () => /перенесите в магазин/.test((await note.textContent().catch(() => '')) || '')) && (await pieces()) === 0,
      await note.textContent().catch(() => ''));

    // 2) «Склад»: отметить, «сколько» 2, «Склад → Магазин».
    await page.goto(`${BASE}/products/stock`);
    const row = page.locator(`[data-stock-row][data-id="${id77}"]`);
    ok('«Склад»: товар в списке «На складе»: в магазине нет, на складе 3', await row.isVisible()
      && (await row.locator('.st-wh').textContent()).includes('3'));
    ok('направление по умолчанию «Склад → Магазин», кнопка неактивна, пока ничего не отмечено',
      await page.locator('input[name="to"][value="shop"]').isChecked() && await page.locator('#stSubmit').isDisabled());
    await row.locator('.st-box').click();
    await row.locator('button[data-step="1"]').click();
    ok('в панели: «склад 3 → 1 · магазин 0 → 2», кнопка «Переместить 2 шт. в магазин»',
      await waitFor(async () => ((await page.locator('#stPicked .st-mv small').first().textContent().catch(() => '')) || '').includes('склад 3 → 1 · магазин 0 → 2'))
      && ((await page.locator('#stSubmit').textContent()) || '').includes('2'),
      await page.locator('#stPicked').textContent());
    ok('«сколько» не больше, чем на складе (max = 3)', (await row.locator('input[type=number]').getAttribute('max')) === '3');
    await Promise.all([page.waitForURL(/\/products\/stock\?.*done=\d+|\/products\/stock\?done=\d+/), page.click('#stSubmit')]);
    ok('перемещено: общий 3, на складе 1 (в магазине 2)', place() === '3/1', place());
    ok('«Последние перемещения»: новая строка «Склад → Магазин · 2»', await page.locator('.st-recent li.is-new').isVisible()
      && ((await page.locator('.st-recent li.is-new b').textContent()) || '').includes('2'));

    // 3) Теперь продаётся: скан → корзина, F9 → чек; склад не тронут.
    await page.goto(`${BASE}/sales/create`);
    await scan77();
    ok('после перемещения товар добавляется в корзину', await waitFor(async () => (await pieces()) === 1));
    await Promise.all([page.waitForURL(/\/sales\/\d+\/receipt/, { timeout: 10000 }), page.keyboard.press('F9')]);
    const sid77 = (page.url().match(/sales\/(\d+)\/receipt/) || [])[1] || null;
    if (sid77) { uiSales.push(sid77); }
    ok(`продажа №${sid77}: из магазина ушла 1 шт., склад прежний (общий 2, склад 1)`, !!sid77 && place() === '2/1', place());

    // 4) Телефон: страница не шире экрана, кнопка «Переместить» прилипает к низу при отметке.
    await page.setViewportSize({ width: 375, height: 812 });
    await page.goto(`${BASE}/products/stock?show=all`);
    ok('телефон: /products/stock не шире экрана', await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
    await page.locator(`[data-stock-row][data-id="${id77}"] .st-box`).click();
    const box = await page.locator('#stSubmit').boundingBox();
    ok('телефон: отметили товар — кнопка «Переместить» видна внизу экрана', !!box && box.y > 500 && box.y + box.height <= 812, JSON.stringify(box));
    await page.setViewportSize({ width: 1366, height: 840 });
    // Продажа снова прячет суммы (7.3) — дальше идут «Доходы» с графиком: показать, как было до блока.
    await page.goto(`${BASE}/dashboard`);
    if ((await amounts()) === 'hidden') { await f8(); }
    ok('«Склад» 7.7 без ошибок JavaScript', jsErrors.length === before77, jsErrors.slice(before77).join(' | '));
  }

  console.log('== «Размеры» (7.17): товар S·2, M·3 → продали M → M·2');
  {
    const before717 = jsErrors.length;
    sizes717 = { p: Number(sql('SELECT COALESCE(MAX(id), 0) FROM products')), log: Number(sql('SELECT COALESCE(MAX(id), 0) FROM activity_log')) };
    const code717 = '2999999917007';
    const codeM = '2019999917002';
    sql(`INSERT INTO products (branch_id, model, barcode, sizes, purchase_price, sale_price, qty_in_stock, min_stock_alert, created_at)
         VALUES (1, 'E2E размеры 7.17', '${code717}', 'S, M', 40000, 90000, 5, 1, NOW())`);
    const id717 = Number(sql(`SELECT id FROM products WHERE barcode = '${code717}'`));
    sql(`INSERT INTO product_variants (product_id, name, barcode, qty, sort, created_at) VALUES
         (${id717}, 'S', '2019999917001', 2, 0, NOW()), (${id717}, 'M', '${codeM}', 3, 1, NOW())`);
    const vM = Number(sql(`SELECT id FROM product_variants WHERE product_id = ${id717} AND name = 'M'`));
    const sizeState = () => sql(`SELECT CONCAT((SELECT GROUP_CONCAT(name, ':', qty ORDER BY sort) FROM product_variants WHERE product_id = ${id717}), '/', p.qty_in_stock) FROM products p WHERE p.id = ${id717}`);
    const pieces = () => page.evaluate(() => Array.from(document.querySelectorAll('#cartBody .qtyInput')).reduce((n, i) => n + Number(i.value), 0));

    // 1) «Товары»: у каждого размера свой остаток.
    await page.goto(`${BASE}/products?q=E2E+%D1%80%D0%B0%D0%B7%D0%BC%D0%B5%D1%80%D1%8B`);
    const chips = (await page.locator(`tr[data-product="${id717}"] .gd-vsize`).allTextContents()).map((t) => t.replace(/\s+/g, ' ').trim());
    ok('«Товары»: у размеров свой остаток — «S 2», «M 3»', chips.join('|') === 'S 2|M 3', chips.join('|'));

    // 1а) «Продать» МЫШЬЮ: пикнули товар в списке — плитки размеров остаются на экране. Путь отдельный
    //     от сканера: обработчик пункта перерисовывает список, и общий обработчик «клик мимо» не должен его закрыть.
    await page.goto(`${BASE}/sales/create`);
    await page.fill('#productSearch', 'E2E размеры');
    await waitFor(async () => (await page.locator('#productResults .sell-pitem').count()) > 0);
    await page.locator('#productResults .sell-pitem').first().click();
    ok('«Продать»: товар с размерами пикнули мышью — плитки размеров видны',
      await waitFor(async () => (await page.locator('.sell-size').count()) === 2 && await page.locator('.sell-size').first().isVisible()));

    // 2) «Продать»: скан кода товара → плитки размеров, выбрали M.
    await page.goto(`${BASE}/sales/create`);
    await page.fill('#productSearch', code717);
    await page.press('#productSearch', 'Enter');
    ok('«Продать»: у товара с размерами — выбор размера плитками', await waitFor(async () => (await page.locator('.sell-size').count()) === 2)
      && (await page.locator('.sell-size').allTextContents()).join('|').includes('S'));
    await page.locator('.sell-size', { has: page.locator('b:text-is("M")') }).click();
    ok('выбрали размер M — в корзине 1 шт. и виден размер', await waitFor(async () => (await pieces()) === 1)
      && (await page.locator('#cartBody .gd-vsize').textContent()).trim() === 'M');
    await Promise.all([page.waitForURL(/\/sales\/\d+\/receipt/, { timeout: 10000 }), page.keyboard.press('F9')]);
    const sid717 = (page.url().match(/sales\/(\d+)\/receipt/) || [])[1] || null;
    if (sid717) { uiSales.push(sid717); }
    ok(`продажа №${sid717}: M 3 → 2, S не тронут, остаток товара 4`, !!sid717 && sizeState() === 'S:2,M:2/4', sizeState());
    ok('на чеке виден размер', /E2E размеры 7.17 · M/.test(await page.locator('.rc-items, table, body').first().innerText()));

    // 3) Сканер по штрихкоду размера добавляет сразу этот размер, без выбора плиткой.
    await page.goto(`${BASE}/sales/create`);
    await page.fill('#productSearch', codeM);
    await page.press('#productSearch', 'Enter');
    ok('скан штрихкода размера — размер сразу в корзине, плиток нет', await waitFor(async () => (await pieces()) === 1)
      && (await page.locator('.sell-size').count()) === 0
      && (await page.locator('#cartBody .gd-vsize').textContent()).trim() === 'M');

    // 4) Размера нет — плитка не нажимается.
    sql(`UPDATE product_variants SET qty = 0 WHERE id = ${vM}`);
    sql(`UPDATE products SET qty_in_stock = 2 WHERE id = ${id717}`);
    await page.goto(`${BASE}/sales/create`);
    await page.fill('#productSearch', code717);
    await page.press('#productSearch', 'Enter');
    await waitFor(async () => (await page.locator('.sell-size').count()) === 2);
    ok('размера нет — его плитка не нажимается, другой размер берётся',
      await page.locator('.sell-size', { has: page.locator('b:text-is("M")') }).isDisabled()
      && !(await page.locator('.sell-size', { has: page.locator('b:text-is("S")') }).isDisabled()));
    sql(`UPDATE product_variants SET qty = 2 WHERE id = ${vM}`);
    sql(`UPDATE products SET qty_in_stock = 4 WHERE id = ${id717}`);

    // 5) «Приход»: строка на каждый размер, «было / пришло / станет» у размера.
    await page.goto(`${BASE}/products/receive`);
    await page.fill('#rcvSearch', code717);
    await page.keyboard.press('Enter');
    ok('«Приход»: скан товара с размерами → строка на каждый размер',
      await waitFor(async () => (await page.locator(`#rcvBody tr[data-rcv-product="${id717}"]`).count()) === 2));
    const rowM = page.locator(`#rcvBody tr[data-rcv-variant="${vM}"]`);
    await rowM.locator('button[data-step="1"]').click();
    ok('у размера M: «было 2 / пришло 1 / станет 3»', (await rowM.locator('td:nth-child(2)').textContent()).trim() === '2'
      && (await rowM.locator('.rcv-will').textContent()).trim() === '3');
    await page.click('#receiveForm label.ui-switch:has(input[name=print_labels])');
    await Promise.all([page.waitForURL(/\/products\/receive\?done=\d+/), page.click('#rcvSubmit')]);
    ok('приход на размер M: M 2 → 3, S 2, остаток товара 5', sizeState() === 'S:2,M:3/5', sizeState());

    // 6) Возврат возвращает штуку в тот же размер.
    if (sid717) {
      await page.goto(`${BASE}/sales/${sid717}/return`);
      const retForm = page.locator(`form[action="/sales/${sid717}/return"]`);
      ok('в возврате виден размер', /· M/.test(await retForm.locator('#sale_item_id').innerText()));
      await retForm.locator('#reason').fill('E2E 7.17');
      await Promise.all([page.waitForURL(/\/sales\/\d+\/receipt|\/reports\/returns/, { timeout: 15000 }), retForm.locator('button[type=submit]').click()]);
      ok('возврат вернул штуку в размер M: M 3 → 4, остаток товара 6', sizeState() === 'S:2,M:4/6', sizeState());
    }

    // 7) Телефон: плитки размеров не шире экрана.
    await page.setViewportSize({ width: 375, height: 812 });
    await page.goto(`${BASE}/sales/create`);
    await page.fill('#productSearch', code717);
    await page.press('#productSearch', 'Enter');
    await waitFor(async () => (await page.locator('.sell-size').count()) === 2);
    const tile = await page.locator('.sell-size').first().boundingBox();
    ok('телефон: плитки размеров видны и не шире экрана, высота ≥ 44 px',
      await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth) && !!tile && tile.height >= 44, JSON.stringify(tile));
    await page.setViewportSize({ width: 1366, height: 840 });
    await page.goto(`${BASE}/dashboard`);
    if ((await amounts()) === 'hidden') { await f8(); }
    ok('«Размеры» 7.17 без ошибок JavaScript', jsErrors.length === before717, jsErrors.slice(before717).join(' | '));
  }

  console.log('== «Отчёты» (7.9): период, 4 цифры, столбики, «Чеки», «Возвраты», «Товары и клиенты»');
  await page.goto(`${BASE}/reports/income`);
  if ((await amounts()) === 'hidden') { await f8(); }
  ok('«Деньги»: 4 цифры, «Месяц» выбран, есть «Печать» и «Excel»', (await page.locator('.rp-kpis .ui-kpi').count()) === 4
    && (await page.locator('.rp-seg a[aria-current=page]').innerText()).trim() === 'Месяц'
    && await page.locator('.rp-ph [data-print]').isVisible() && await page.locator('.rp-ph a[href^="/reports/export.csv"]').isVisible());
  await Promise.all([page.waitForURL(/from=\d{4}-01-01/), page.locator('.rp-seg a').nth(3).click()]);
  const barsN = await page.locator('.rp-bar').count();
  ok(`«Год»: столбики по месяцам (${barsN}), «Как платили», «Лучше всего продаётся»`, barsN >= 1 && barsN <= 12
    && (await page.locator('#rpChartH').innerText()).includes('месяц') && (await page.locator('.rp-split i').count()) >= 1
    && (await page.locator('.rp-rows li').count()) >= 1);
  const yearQuery = new URL(page.url()).search;
  await page.locator('.rp-custom > summary').click();
  await page.fill('#rpFrom', '2025-01-01');
  await Promise.all([page.waitForURL(/from=2025-01-01/), page.locator('.rp-custom__form button[type=submit]').click()]);
  ok('«Свой период»: даты в адресе, кнопка подсвечена', await page.locator('.rp-custom.is-on').count() === 1);
  await page.goto(`${BASE}/reports/sales${yearQuery}`);
  const firstReceipt = (await page.locator('.rp-table tbody tr td:first-child b').first().innerText()).trim();
  await page.fill('.rp-filters input[name=q]', firstReceipt);
  await Promise.all([page.waitForURL(/q=/), page.press('.rp-filters input[name=q]', 'Enter')]);
  ok(`«Чеки»: поиск «${firstReceipt}» находит чек, есть «Чек» (печать заново)`, (await page.locator('.rp-table tbody tr').count()) >= 1
    && ((await page.locator('.rp-table tbody tr').first().innerText()) || '').includes(firstReceipt)
    && (await page.locator('.rp-table tbody tr').first().locator('a[href$="/receipt"]').count()) >= 1);
  await page.goto(`${BASE}/reports/returns?from=2025-01-01`);
  ok('«Возвраты»: 3 цифры и список за период', (await page.locator('.rp-kpis .ui-kpi').count()) === 3 && (await page.locator('.rp-table tbody tr').count()) >= 1);
  await page.goto(`${BASE}/reports${yearQuery}`);
  ok('«Товары и клиенты»: оба списка и сравнение', (await page.locator('.rp-rows').count()) === 2 && (await page.locator('.rp-table').count()) === 1);
  const old = await page.goto(`${BASE}/reports?day=2026-01-05`);
  ok('старый адрес «Касса за день» /reports?day= → «Деньги»', old?.status() === 200 && /\/reports\/income\?.*day=2026-01-05/.test(page.url())
    && (await page.inputValue('#cashDay')) === '2026-01-05');

  console.log('== Настройки (7.9): разделы слева, один раздел на странице');
  await page.goto(`${BASE}/settings`);
  ok('9 разделов слева у владельца', (await page.locator('.set-nav a').count()) === 9);
  await Promise.all([page.waitForURL(/tab=shop/), page.click('.set-nav a[data-tab=shop]')]);
  ok('«Магазин и логотип» открывается, есть загрузка логотипа, других разделов в HTML нет',
    await page.locator('.bf-file').isVisible() && (await page.locator('#shop_logo').count()) === 1 && (await page.locator('.set-pane').count()) === 1 && (await page.locator('#current_password').count()) === 0);

  console.log('== «Магазин и логотип» (7.10): предпросмотр меняется на лету (ничего не сохраняем)');
  const bpTexts = () => page.locator('.bp [data-bp-text]').allTextContents();
  ok('предпросмотр: меню, окно, рабочий стол со значком у часов, наклейка', (await page.locator('.bp .bp-card').count()) === 4
    && (await bpTexts()).every((t) => t.trim() === shop));
  await page.fill('#shop_name', 'Лавка «Ромашка»');
  ok('ввели название — оно сразу в меню, окне, ярлыке, подсказке у часов и на наклейке', (await bpTexts()).length >= 5
    && (await bpTexts()).every((t) => t.trim() === 'Лавка «Ромашка»'));
  const hadLogo = (await page.locator('.bf-remove').count()) === 1;
  if (hadLogo) {
    await page.click('.bf-remove');
    ok('«Убрать» логотип → везде квадрат с инициалами «ЛР»', (await page.locator('[data-bp-mark] img').count()) === 0
      && (await page.locator('[data-bp-mark] .bp-ini').allTextContents()).every((t) => t === 'ЛР'));
  } else {
    ok('без логотипа — квадрат с инициалами «ЛР»', (await page.locator('[data-bp-mark] .bp-ini').allTextContents()).every((t) => t === 'ЛР'));
  }
  await page.setInputFiles('#shop_logo', { name: 'logo.png', mimeType: 'image/png',
    buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64') });
  ok('выбрали файл логотипа — предпросмотр с картинкой и имя файла', (await page.locator('.bp [data-bp-mark] img').count()) === 5
    && ((await page.locator('[data-bp-file]').textContent()) || '').trim() === 'logo.png');
  await page.goto(`${BASE}/settings?tab=shop`);
  ok('без «Сохранить» ничего не поменялось', ((await page.locator('#shop_name').inputValue()) || (await page.locator('#shop_name').getAttribute('placeholder'))) === shop);
  await Promise.all([page.waitForURL(/tab=system/), page.click('.set-nav a[data-tab=system]')]);
  ok('«О программе» открывается', (await page.locator('.set-nav a[aria-current=page]').getAttribute('data-tab')) === 'system');
  // После аудита, совет 3: номер версии — первая строка таблицы. В Docker version.txt нет: «не из установщика».
  ok('«О программе»: версия программы первой строкой',
    (await page.locator('.set-pane table.data tbody tr').first().locator('td').allTextContents())
      .map((x) => x.trim()).join('|') === 'Версия программы|не из установщика');
  // После аудита, совет 5: «Собрать отчёт для поддержки».
  {
    const supCsrf = await page.locator('form[action="/settings/support-report"] input[name=_csrf]').getAttribute('value');
    ok('«О программе»: кнопка «Собрать отчёт для поддержки» на месте',
      await page.locator('[data-support-report]').isVisible() && !!supCsrf);
    // Отправляем ту же форму из самой страницы (fetch), а не кликом: клик Playwright превращает в скачивание,
    // и незавершённый переход такой страницы валит прогон в самом конце. То же через page.request держало
    // открытым сокет и занимало единственный процесс php -S в Docker — следующие страницы отваливались по
    // тайм-ауту. Живое нажатие по кнопке проверено в tests/smoke.sh.
    const supRes = await page.evaluate(async (csrf) => {
      const r = await fetch('/settings/support-report', {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: '_csrf=' + encodeURIComponent(csrf),
      });
      const buf = new Uint8Array(await r.arrayBuffer());
      return { status: r.status, type: r.headers.get('content-type'),
               disposition: r.headers.get('content-disposition'),
               head: String.fromCharCode(buf[0], buf[1]), size: buf.length };
    }, supCsrf);
    ok('«Собрать отчёт для поддержки» — отдаётся zip с именем shopbase-support-….zip',
      supRes.status === 200 && supRes.type === 'application/zip'
      && /filename="shopbase-support-\d{4}-\d{2}-\d{2}_\d{2}-\d{2}\.zip"/.test(supRes.disposition || '')
      && supRes.head === 'PK' && supRes.size > 500,
      `${supRes.status} ${supRes.disposition || ''} ${supRes.size} байт`);
    await page.goto(`${BASE}/settings/activity`);
    ok('сбор отчёта виден в журнале действий',
      ((await page.locator('table').first().textContent()) || '').includes('Собран отчёт для поддержки'));
  }
  await page.goto(`${BASE}/settings?tab=notify`);
  ok('старое имя вкладки ?tab=notify → «Telegram»', (await page.locator('.set-nav a[aria-current=page]').getAttribute('data-tab')) === 'telegram');

  console.log('== «Штрихкоды» (7.11): фильтры, выбор, число наклеек, предпросмотр, печать 3 × 2, ровная раскладка');
  {
    const ean = (c12) => { let sum = 0; for (let i = 0; i < 12; i++) { sum += Number(c12[i]) * (i % 2 ? 3 : 1); } return c12 + ((10 - (sum % 10)) % 10); };
    const codeShort = ean('200000071101');
    const codeLong = ean('200000071102');
    bc711 = { p: Number(sql('SELECT MAX(id) FROM products')), log: Number(sql('SELECT COALESCE(MAX(id), 0) FROM activity_log')) };
    sql(`INSERT INTO products (branch_id, model, barcode, purchase_price, sale_price, qty_in_stock, min_stock_alert) VALUES
      (1, 'Юбка', '${codeShort}', 0, 250000, 1, 0), (1, 'Кожаная куртка мужская на меху с капюшоном', '${codeLong}', 0, 690000, 2, 0),
      (1, 'E2E 7.11 без кода', NULL, 0, 1000, 1, 0)`);
    const idShort = sql(`SELECT id FROM products WHERE barcode = '${codeShort}'`);
    const idLong = sql(`SELECT id FROM products WHERE barcode = '${codeLong}'`);
    const idNone = sql("SELECT id FROM products WHERE model = 'E2E 7.11 без кода'");
    const bp = await context.newPage();
    const bcErrors = [];
    bp.on('pageerror', (e) => bcErrors.push(String(e)));
    bp.on('console', (m) => { if (m.type() === 'error') { bcErrors.push(m.text()); } });
    // Окно печати в headless не нужно: считаем вызовы window.print.
    await bp.addInitScript(() => { window.print = () => { window.__printed = (window.__printed || 0) + 1; }; });
    await bp.goto(`${BASE}/barcodes`);
    await bp.evaluate(() => { try { sessionStorage.clear(); } catch (e) { /* */ } });
    await bp.goto(`${BASE}/barcodes`);
    const tile = (id) => bp.locator(`.bc-tile[data-id="${id}"]`);
    ok('плитки товаров; у товара без кода галочка выключена и кнопка «Создать код»', (await bp.locator('.bc-tile').count()) >= 23
      && await tile(idNone).locator('input[data-pick]').isDisabled() && await tile(idNone).locator('form[action="/barcodes/generate"] button').isVisible());
    await bp.fill('#bcSearch', 'юбка');
    ok('поиск «юбка» — только юбки', await waitFor(async () => (await bp.locator('.bc-tile:visible').count()) === 2));
    await bp.fill('#bcSearch', '');
    await bp.click('.ui-drop[data-f="came"] > summary');
    await bp.click('.ui-drop[data-f="came"] button[data-v="today"]');
    ok('«Пришли: сегодня» — новые товары видны, старые демо скрыты', await tile(idShort).isVisible() && !(await tile(1).isVisible()));
    await bp.click('.ui-drop[data-f="came"] > summary');
    await bp.click('.ui-drop[data-f="came"] button[data-v=""]');
    await bp.click('[data-f-nocode]');
    ok('«Без штрихкода» — только товары без кода', await waitFor(async () => (await bp.locator('.bc-tile:visible').count()) === 1) && await tile(idNone).isVisible());
    await bp.click('[data-f-nocode]');
    // Выбор: щелчок по плитке и по галочке; «по 1», потом степпер → «вручную».
    await tile(idShort).locator('.bc-tile__name').click();
    await tile(idLong).locator('.bc-check').click();
    await tile(4).locator('.bc-check').click();
    await bp.click('[data-mode="one"]');
    ok('3 товара «по 1» → «Товаров: 3 · наклеек: 3»', /3\D+3/.test(await bp.textContent('#bcSum')));
    for (const id of [idShort, idLong, 4]) { await tile(id).locator('button[data-step="1"]').click(); }
    ok('степпер +1 у каждого → «вручную», 3 × 2 = 6 наклеек, лента 0,2 м', /3\D+6/.test(await bp.textContent('#bcSum'))
      && (await bp.getAttribute('[data-mode="manual"]', 'aria-pressed')) === 'true' && (await bp.textContent('#bcSumTape')).startsWith('0,2'));
    ok('предпросмотр — первая отмеченная («Кожаная куртка…» или «Юбка»), шаги 1-2-3', /Юбка|Кожаная/.test(await bp.textContent('#bcPreview .lbl__name'))
      && await bp.locator('[data-bc-step="1"].is-done').count() === 1 && /6/.test(await bp.textContent('[data-bc-sub="3"]')));
    await bp.click('.bc-sizes label:has(input[value="58x40"])');
    ok('размер 58 × 40: предпросмотр шире и запомнен в настройках магазина', await waitFor(async () => sql("SELECT setting_value FROM app_settings WHERE setting_key = 'label_size'") === '58x40')
      && Math.abs(await bp.evaluate(() => document.querySelector('#bcPreview .lbl').offsetWidth) - 58 * 96 / 25.4) < 1);
    await bp.click('.bc-sizes label:has(input[value="50x30"])');
    ok('обратно 50 × 30 — запомнено', await waitFor(async () => sql("SELECT setting_value FROM app_settings WHERE setting_key = 'label_size'") === '50x30'));
    // «Печать» → печатная страница, окно печати само, 6 наклеек.
    await Promise.all([bp.waitForURL(/\/barcodes\/print\?/), bp.click('#bcPrint')]);
    await bp.waitForSelector('body[data-ready]');
    ok('«Печать» → печатная страница, окно печати открылось само один раз', await waitFor(async () => (await bp.evaluate(() => window.__printed || 0)) === 1)
      && (await bp.locator('.lbl').count()) === 6);
    await bp.emulateMedia({ media: 'print' });
    const geo = await bp.evaluate(() => [...document.querySelectorAll('.lbl')].map((l) => {
      const mm = 96 / 25.4; const r = l.getBoundingClientRect();
      const box = (sel) => l.querySelector(sel).getBoundingClientRect();
      const name = l.querySelector('.lbl__name span');
      return { code: l.getAttribute('data-code'), bits: l.querySelector('.lbl__bars').getAttribute('data-bits'),
        bars: (box('.lbl__bars').top - r.top) / mm, barsH: box('.lbl__bars').height / mm, price: (box('.lbl__price').top - r.top) / mm,
        gap: (box('.lbl__price').top - box('.lbl__digits').bottom) / mm, w: r.width / mm, h: r.height / mm, module: Number(l.getAttribute('data-module-mm')),
        fs: parseFloat(getComputedStyle(name).fontSize), nameH: name.getBoundingClientRect().height, boxH: box('.lbl__name').height,
        print: getComputedStyle(l).breakAfter };
    }));
    await bp.emulateMedia({ media: 'screen' });
    const spread = (k) => Math.max(...geo.map((g) => g[k])) - Math.min(...geo.map((g) => g[k]));
    ok('наклейка 50 × 30 мм, каждая — своя страница печати', geo.every((g) => Math.abs(g.w - 50) < 0.1 && Math.abs(g.h - 30) < 0.1)
      && geo.slice(0, -1).every((g) => g.print === 'page'), JSON.stringify(geo.map((g) => [g.w, g.h, g.print])));
    ok(`верх полос и верх цены на одной высоте у всех (разброс ${spread('bars').toFixed(2)} / ${spread('price').toFixed(2)} мм)`, spread('bars') <= 0.2 && spread('price') <= 0.2);
    ok(`цифры → цена ≥ 2 мм (${Math.min(...geo.map((g) => g.gap)).toFixed(2)}), полосы ≥ 9 мм, модуль ≥ 0,33 мм`,
      geo.every((g) => g.gap >= 1.99 && g.barsH >= 9 && g.module >= 0.33));
    const gs = geo.find((g) => g.code === codeShort); const gl = geo.find((g) => g.code === codeLong);
    ok('короткое название крупнее длинного, длинное — в двух строках внутри блока', gs && gl && gs.fs > gl.fs && gl.nameH <= gl.boxH + 0.5);
    // Расшифровать полосы EAN-13 (как сканер): 95 модулей, ограничители, L/G/R-таблицы, контрольная цифра.
    const L = ['0001101', '0011001', '0010011', '0111101', '0100011', '0110001', '0101111', '0111011', '0110111', '0001011'];
    const R = L.map((c) => c.replace(/./g, (b) => (b === '0' ? '1' : '0')));
    const G = R.map((c) => c.split('').reverse().join(''));
    const PAR = ['LLLLLL', 'LLGLGG', 'LLGGLG', 'LLGGGL', 'LGLLGG', 'LGGLLG', 'LGGGLL', 'LGLGLG', 'LGLGGL', 'LGGLGL'];
    const decode = (bits) => {
      if (!bits || bits.length !== 95 || bits.slice(0, 3) !== '101' || bits.slice(45, 50) !== '01010' || bits.slice(92) !== '101') { return null; }
      let par = ''; let left = ''; let right = '';
      for (let i = 0; i < 6; i++) {
        const c = bits.substr(3 + i * 7, 7);
        if (L.includes(c)) { par += 'L'; left += L.indexOf(c); } else if (G.includes(c)) { par += 'G'; left += G.indexOf(c); } else { return null; }
        const r = bits.substr(50 + i * 7, 7);
        if (!R.includes(r)) { return null; }
        right += R.indexOf(r);
      }
      const code = PAR.indexOf(par) + left + right;
      return ean(code.slice(0, 12)) === code ? code : null;
    };
    ok('полосы расшифровываются обратно в код товара, контрольная цифра верна (эмуляция сканера)', geo.every((g) => decode(g.bits) === g.code), JSON.stringify(geo.map((g) => [g.code, decode(g.bits)])));
    ok('на наклейке только чёрный и белый', await bp.evaluate(() => [...document.querySelectorAll('.lbl, .lbl *')].every((e) => {
      const c = getComputedStyle(e).color; return c === 'rgb(0, 0, 0)' || c === 'rgb(255, 255, 255)'; })));
    // «Назад» — выбор цел (sessionStorage).
    await Promise.all([bp.waitForURL(/\/barcodes$/), bp.click('.lbl-bar a[href="/barcodes"]')]);
    ok('«Назад» с печати — выбор и число наклеек на месте', /3\D+6/.test(await bp.textContent('#bcSum')));
    // «Создать код» у товара без кода → код EAN-13, товар отмечен.
    await Promise.all([bp.waitForURL(/\/barcodes\?pick=/), tile(idNone).locator('form button').click()]);
    const made = sql(`SELECT barcode FROM products WHERE id = ${idNone}`);
    ok(`«Создать код» → ${made}, товар отмечен`, /^200\d{10}$/.test(made) && ean(made.slice(0, 12)) === made && await tile(idNone).locator('input[data-pick]').isChecked());
    await bp.setViewportSize({ width: 375, height: 812 });
    await bp.goto(`${BASE}/barcodes?pick=1,4`);
    ok('телефон: не шире экрана, внизу итог и «Печать»', await bp.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)
      && await bp.locator('#bcFloatPrint').isVisible() && await bp.locator('#bcFloatPrint').isEnabled());
    await bp.close();
    ok('«Штрихкоды» без ошибок JavaScript', bcErrors.length === 0, bcErrors.join(' | '));
  }

  console.log('== «Принтер и наклейки» (7.12): бумага по умолчанию, проверка принтера');
  {
    pr712 = { log: Number(sql('SELECT COALESCE(MAX(id), 0) FROM activity_log')),
      keep: sql("SELECT CONCAT(setting_key, '=', setting_value) FROM app_settings WHERE setting_key LIKE 'paper\\_%'").split('\n').filter(Boolean) };
    sql("DELETE FROM app_settings WHERE setting_key LIKE 'paper\\_%'");
    const pp = await context.newPage();
    const prErrors = [];
    pp.on('pageerror', (e) => prErrors.push(String(e)));
    pp.on('console', (m) => { if (m.type() === 'error') { prErrors.push(m.text()); } });
    await pp.addInitScript(() => { window.print = () => { window.__printed = (window.__printed || 0) + 1; }; });
    await pp.goto(`${BASE}/settings?tab=printer`);
    ok('«Принтер и наклейки»: бумага, наклейки и проверка на одной странице', await pp.locator('#prPaper input[name="paper[receipt]"][value=auto]').isChecked()
      && await pp.locator('#prPaper input[name="paper[contract]"][value=a4]').isChecked() && await pp.locator('#prLabels').isVisible()
      && (await pp.locator('#prTest a[href^="/settings/printer/test"]').count()) === 2);
    await pp.click('#prPaper input[name="paper[receipt]"][value="80"] + span');
    await Promise.all([pp.waitForNavigation(), pp.click('#prPaper button[type=submit]')]);
    ok('чек по умолчанию 80 мм — сохранено для магазина', await waitFor(async () => sql("SELECT setting_value FROM app_settings WHERE setting_key = 'paper_receipt'") === '80')
      && await waitFor(async () => pp.locator('#prPaper input[name="paper[receipt]"][value="80"]').isChecked()),
      `${sql("SELECT setting_value FROM app_settings WHERE setting_key = 'paper_receipt'")} ${pp.url()} ${await pp.locator('#prPaper input:checked').evaluateAll((a) => a.map((i) => i.name + '=' + i.value).join(','))}`);
    const paper = () => pp.evaluate(() => document.documentElement.getAttribute('data-paper'));
    const docW = () => pp.locator('.print-doc').evaluate((el) => el.getBoundingClientRect().width * 25.4 / 96);
    await pp.goto(`${BASE}/sales/1/receipt`);
    ok('чек открывается на 80 мм (ширина документа 80 мм)', (await paper()) === '80' && Math.abs((await docW()) - 80) < 0.5, String(await docW()));
    await pp.click('.print-bar label:has(input[value="58"])');
    await pp.reload();
    ok('выбор 58 на самом чеке запоминается на этом компьютере', (await paper()) === '58');
    await pp.goto(`${BASE}/settings?tab=printer`);
    await pp.click('#prPaper input[name="paper[receipt]"][value="a4"] + span');
    await Promise.all([pp.waitForNavigation(), pp.click('#prPaper button[type=submit]')]);
    await pp.goto(`${BASE}/sales/1/receipt`);
    ok('умолчание поменяли на A4 — чек сразу на A4 (старый выбор компьютера не мешает)', (await paper()) === 'a4');
    await pp.goto(`${BASE}/settings?tab=printer`);
    await pp.click('#prPaper input[name="paper[receipt]"][value="80"] + span');
    await Promise.all([pp.waitForNavigation(), pp.click('#prPaper button[type=submit]')]);

    // Тестовая страница чекового принтера: всё в настоящих миллиметрах. Бумага — как у чека на этом компьютере;
    // выбор 58 выше запомнен при умолчании 80 — сбрасываем, чтобы увидеть умолчание магазина.
    await pp.evaluate(() => { try { localStorage.removeItem('qarz.paper.receipt.80'); } catch (e) { /* */ } });
    await pp.goto(`${BASE}/settings/printer/test?kind=receipt`);
    const ready = async () => waitFor(async () => (await pp.evaluate(() => document.body.dataset.ready)) === '1');
    ok('проверка чекового принтера готова', await ready());
    const geo = await pp.evaluate(() => {
      const mm = (px) => px * 25.4 / 96;
      const r = (sel) => document.querySelector(sel).getBoundingClientRect();
      const bars = document.querySelector('.pt-bars');
      return { ruler: mm(r('.pt-ruler__svg').width), sq: [mm(r('.pt-square').width), mm(r('.pt-square').height)],
        bars: bars.getAttribute('data-bits') || '', barsW: mm(bars.getBoundingClientRect().width), barsH: mm(bars.getBoundingClientRect().height),
        paper: document.documentElement.getAttribute('data-paper'), label: document.querySelector('[data-pt-paper]').textContent.trim(),
        logo: !!document.querySelector('.pt-doc img.doc-logo'), dark: document.documentElement.hasAttribute('data-theme') };
    });
    ok('линейка 200 мм, квадрат 20 × 20 мм', Math.abs(geo.ruler - 200) < 0.3 && geo.sq.every((v) => Math.abs(v - 20) < 0.3), JSON.stringify(geo));
    ok('штрихкод EAN-13: 95 модулей + поля, модуль 0,33 мм, высота 10 мм', geo.bars.length === 95 && Math.abs(geo.barsW - 113 * 0.33) < 0.3 && Math.abs(geo.barsH - 10) < 0.3, JSON.stringify(geo));
    ok('бумага — из настроек (80 мм), логотип на месте, страница светлая', geo.paper === '80' && /80/.test(geo.label) && geo.logo && !geo.dark, JSON.stringify(geo));
    ok('на тестовой странице только чёрный и белый', await pp.evaluate(() => [...document.querySelectorAll('.pt-doc *:not(img)')].every((e) => {
      const c = getComputedStyle(e).color; return c === 'rgb(0, 0, 0)' || c === 'rgb(17, 17, 17)'; })));
    await pp.click('.print-bar [data-print]');
    ok('«Печать» открывает окно печати', (await pp.evaluate(() => window.__printed || 0)) === 1);

    // Тестовая страница принтера наклеек: рамка ровно по наклейке и образец.
    await pp.goto(`${BASE}/settings/printer/test?kind=label`);
    ok('проверка принтера наклеек готова', await ready());
    await pp.emulateMedia({ media: 'print' });
    const lg = await pp.evaluate(() => {
      const mm = (px) => Math.round(px * 25.4 / 96 * 100) / 100;
      const f = document.querySelector('.pt-frame').getBoundingClientRect();
      const l = document.querySelector('.lbl');
      return { frame: [mm(f.width), mm(f.height)], lbl: [mm(l.getBoundingClientRect().width), mm(l.getBoundingClientRect().height)],
        type: l.getAttribute('data-type'), brk: getComputedStyle(document.querySelector('.pt-frame')).breakAfter, bar: getComputedStyle(document.querySelector('.lbl-bar')).display };
    });
    await pp.emulateMedia({ media: 'screen' });
    ok('рамка и образец 50 × 30 мм, каждая — своя страница, панель не печатается', lg.frame[0] === 50 && lg.frame[1] === 30 && lg.lbl[0] === 50 && lg.lbl[1] === 30
      && lg.type === 'ean13' && lg.brk === 'page' && lg.bar === 'none', JSON.stringify(lg));
    await pp.click('.lbl-bar [data-print]');
    ok('«Печать» на наклейке открывает окно печати', await waitFor(async () => (await pp.evaluate(() => window.__printed || 0)) === 1));

    await pp.setViewportSize({ width: 375, height: 812 });
    await pp.goto(`${BASE}/settings?tab=printer`);
    ok('телефон: «Принтер и наклейки» не шире экрана', await pp.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
    await pp.close();
    ok('«Принтер и наклейки» без ошибок JavaScript', prErrors.length === 0, prErrors.join(' | '));
  }

  console.log('== Тема: светлая по умолчанию, «луна» в шапке, печать светлая (7.1, 7.2)');
  const bodyBg = () => page.evaluate(() => getComputedStyle(document.body).backgroundColor);
  const isLight = (rgb) => { const n = (rgb.match(/\d+/g) || []).map(Number); return n.length >= 3 && (n[0] + n[1] + n[2]) / 3 > 200; };
  const htmlTheme = () => page.evaluate(() => document.documentElement.getAttribute('data-theme'));
  // Кнопка темы отправляет форму и возвращает на ту же страницу — ждём саму перезагрузку, а не адрес.
  const setTheme = async (t) => {
    await Promise.all([page.waitForEvent('load'), page.click(`.shell-top .ui-mode button[value=${t}]`)]);
    await page.waitForLoadState('networkidle');
  };
  await page.goto(`${BASE}/dashboard`);
  ok('Windows в тёмной теме, а у пользователя светлая: нет data-theme, фон светлый', (await htmlTheme()) === null && isLight(await bodyBg()), await bodyBg());
  await setTheme('dark');
  ok('«луна» → data-theme="dark", фон тёмный', (await htmlTheme()) === 'dark' && !isLight(await bodyBg()), await bodyBg());
  await page.reload();
  ok('тёмная тема держится после перезагрузки', (await htmlTheme()) === 'dark'
    && (await page.locator('.ui-mode button[value=dark]').getAttribute('aria-pressed')) === 'true');
  await page.goto(`${BASE}/sales/1/receipt`);
  ok('чек в тёмной теме остаётся светлым', (await htmlTheme()) === null && isLight(await bodyBg()), await bodyBg());

  console.log('== /dev/ui: образец компонентов');
  const devBefore = jsErrors.length;
  const devResp = await page.goto(`${BASE}/dev/ui`);
  await page.waitForLoadState('networkidle');
  if (devResp?.status() === 404) {
    ok('/dev/ui — 404 (режим разработки выключен), проверка пропущена', true);
  } else {
    ok('/dev/ui: 200, обе темы на странице', devResp?.status() === 200
      && (await page.locator('[data-sheet=light]').count()) === 1 && (await page.locator('[data-sheet=dark]').count()) === 1);
    const sheetBg = (t) => page.locator(`[data-sheet=${t}]`).evaluate((el) => getComputedStyle(el).backgroundColor);
    ok('светлый лист светлый, тёмный — тёмный', isLight(await sheetBg('light')) && !isLight(await sheetBg('dark')));
    const step = page.locator('[data-sheet=light] [data-ui-step]').first();
    const qty = step.locator('input');
    const q0 = Number(await qty.inputValue());
    await step.locator('button[data-step="1"]').click();
    await step.locator('button[data-step="1"]').click();
    await step.locator('button[data-step="-1"]').click();
    ok(`степпер: ${q0} → +1 +1 −1 = ${q0 + 1}`, Number(await qty.inputValue()) === q0 + 1);
    await qty.fill('0');
    await qty.dispatchEvent('input');
    ok('степпер: на минимуме «−» выключена', await step.locator('button[data-step="-1"]').isDisabled());
    const drop = page.locator('[data-sheet=light] details.ui-drop').first();
    await drop.locator('summary').click();
    ok('выпадающий фильтр открывается', await drop.evaluate((d) => d.open));
    await page.keyboard.press('Escape');
    ok('Esc закрывает фильтр', !(await drop.evaluate((d) => d.open)));
    await drop.locator('summary').click();
    await page.locator('[data-sheet=light] h2').first().click();
    ok('щелчок вне фильтра закрывает его', !(await drop.evaluate((d) => d.open)));
    const opener = page.locator('[data-sheet=light] [data-drawer-open]').first();
    const drawer = page.locator('#' + (await opener.getAttribute('data-drawer-open')));
    await opener.click();
    ok('панель справа открывается', await drawer.isVisible() && (await opener.getAttribute('aria-expanded')) === 'true');
    await page.keyboard.press('Escape');
    await drawer.waitFor({ state: 'hidden', timeout: 3000 }).catch(() => {});
    ok('Esc закрывает панель справа', !(await drawer.isVisible()) && (await opener.getAttribute('aria-expanded')) === 'false');
    ok('/dev/ui без ошибок JavaScript', jsErrors.length === devBefore, jsErrors.slice(devBefore).join(' | '));
  }

  console.log('== Тема: обратно светлая');
  await page.goto(`${BASE}/dashboard`);
  await setTheme('light');
  ok('«солнце» → снова светлая (демо-база без следов)', (await htmlTheme()) === null && isLight(await bodyBg()));

  console.log('== Права: владелец выдал кассиру «Возвраты» → кассир делает возврат; отозвал → нет кнопки, 403 (этап 7.8)');
  logFrom = sql('SELECT COALESCE(MAX(id), 0) FROM activity_log');
  const cashId = sql(`SELECT id FROM users WHERE username = '${CASH_LOGIN}'`);
  // Тестовая продажа в долг от владельца (как в smoke.sh) — её и вернёт кассир.
  await page.goto(`${BASE}/sales/create`);
  const csrf = await page.locator('input[name=_csrf]').first().getAttribute('value');
  const price = sql('SELECT sale_price FROM products WHERE id = 1');
  const sold = await page.request.post(`${BASE}/sales`, { maxRedirects: 0, form: { _csrf: csrf, client_id: '1', months: '3', down_payment: '0',
    cart_json: JSON.stringify([{ product_id: 1, quantity: 1, unit_price: price, payment_method: 'installment' }]) } });
  testSaleId = ((sold.headers().location || '').match(/sales\/(\d+)/) || [])[1] || null;
  ok(`тестовая продажа №${testSaleId}`, !!testSaleId, sold.headers().location || sold.status());

  const cashCtx = await browser.newContext({ viewport: { width: 1366, height: 840 }, locale: 'ru-RU' });
  const cash = await cashCtx.newPage();
  cash.on('pageerror', (e) => jsErrors.push(`кассир ${cash.url()}: ${e.message}`));
  await cash.goto(`${BASE}/login?as=staff&u=other`);
  await cash.fill('#username', CASH_LOGIN);
  await cash.fill('#password', CASH_PASS);
  await Promise.all([cash.waitForURL(/\/dashboard/), cash.click('form[action="/login"] button[type=submit]')]);
  await cash.goto(`${BASE}/sales/${testSaleId}/receipt`);
  ok('до выдачи: у кассира на чеке нет «Возврат»', (await cash.locator(`a[href="/sales/${testSaleId}/return"]`).count()) === 0);

  await page.goto(`${BASE}/settings?tab=staff&user=${cashId}`);
  const form = page.locator('form[data-staff-perms]');
  ok('«Сотрудники»: форма «Что может …» видна', await form.isVisible());
  const sw = form.locator('label.ui-switch', { has: page.locator('input[value="returns.manage"]') });
  ok('«Возвраты» у кассира выключены', !(await sw.locator('input').isChecked()));
  await sw.click();
  ok('включили «Возвраты» → набор «Своё»', await form.locator('input[name=preset][value=custom]').isChecked()
    && (await form.locator('.staff-seg label.is-on').count()) === 1);
  await Promise.all([page.waitForNavigation(), form.locator('button[type=submit]:not([name])').click()]);
  ok('права сохранены (сообщение и отметка «своё» в списке)', await page.locator('.alert-success').isVisible()
    && /своё/.test((await page.locator(`.staff-row[href*="user=${cashId}"] small`).textContent()) || ''));

  // Кассир не перезаходит: право действует со следующего запроса.
  await cash.reload();
  const retLink = cash.locator(`a[href="/sales/${testSaleId}/return"]`);
  ok('кассир (без повторного входа) видит «Возврат» на чеке', (await retLink.count()) === 1);
  await Promise.all([cash.waitForURL(/\/return$/), retLink.click()]);
  await cash.fill('#reason', 'e2e 7.8');
  await Promise.all([cash.waitForURL(/\/receipt/), cash.locator(`form[action="/sales/${testSaleId}/return"] button[type=submit]`).click()]);
  const returned = sql(`SELECT COUNT(*) FROM returns r JOIN sale_items si ON si.id = r.sale_item_id WHERE si.sale_id = ${testSaleId}`);
  ok('кассир оформил возврат', returned === '1', returned);

  await page.goto(`${BASE}/settings?tab=staff&user=${cashId}`);
  await Promise.all([page.waitForNavigation(), page.locator('form[data-staff-perms] [data-staff-reset]').click()]);
  ok('«Сбросить к набору» — отличий в базе нет', sql(`SELECT COUNT(*) FROM user_permissions WHERE user_id = ${cashId}`) === '0');
  await cash.reload();
  ok('отозвали — у кассира нет кнопки «Возврат»', (await cash.locator(`a[href="/sales/${testSaleId}/return"]`).count()) === 0);
  const forbidden = await cash.goto(`${BASE}/sales/${testSaleId}/return`);
  ok('отозвали — адрес возврата 403', forbidden?.status() === 403, forbidden?.status());
  await cashCtx.close();

  console.log('== Вход и быстрая смена (7.13): PIN, плитка, корзина ждёт хозяина, выход');
  pinCashier = cashId;
  await page.goto(`${BASE}/settings?tab=staff&user=${cashId}`);
  await page.fill('#staffPinInput', '1234');
  await Promise.all([page.waitForNavigation(), page.click('.staff-pin__form button[type=submit]')]);
  ok('простой PIN 1234 не принят', await page.locator('.alert-danger').isVisible() && sql(`SELECT pin_hash IS NULL FROM users WHERE id = ${cashId}`) === '1');
  await page.fill('#staffPinInput', '2580');
  await Promise.all([page.waitForNavigation(), page.click('.staff-pin__form button[type=submit]')]);
  ok('владелец задал кассиру PIN', await page.locator('.alert-success').isVisible() && (await page.locator('#staffPin .ui-chip--ok').count()) === 1);

  const swCtx = await browser.newContext({ viewport: { width: 1366, height: 840 }, locale: 'ru-RU' });
  const sw13 = await swCtx.newPage();
  sw13.on('pageerror', (e) => jsErrors.push(`смена ${sw13.url()}: ${e.message}`));
  await sw13.goto(`${BASE}/login`);
  await Promise.all([sw13.waitForURL(/\/login\?as=staff$/), sw13.click('.login-role[href="/login?as=staff"]')]);
  const tile = `.login-person[href$="&u=${cashId}"]`;
  const html13 = await sw13.content();
  ok('«Сотрудник»: плитки с именами и «Другой»; владельца и логинов на странице нет', (await sw13.locator(tile).count()) === 1
    && (await sw13.locator('.login-person[href$="u=other"]').count()) === 1 && !html13.includes(`"${CASH_LOGIN}"`) && !html13.toLowerCase().includes(LOGIN.toLowerCase()));
  await Promise.all([sw13.waitForURL(new RegExp(`u=${cashId}$`)), sw13.click(tile)]);
  ok('плитка выбрана, поле PIN в фокусе', (await sw13.locator(`${tile}.is-on`).count()) === 1
    && (await sw13.evaluate(() => document.activeElement.id)) === 'pin');
  await Promise.all([sw13.waitForURL(/lang|login/), sw13.waitForNavigation(), sw13.click('form[action="/lang/uz"] button')]);
  ok('язык на входе: узбекский, шаг не сбросился', (await sw13.locator('html').getAttribute('lang')) === 'uz' && sw13.url().endsWith(`u=${cashId}`)
    && (await sw13.locator('form[action="/lang/uz"] button[aria-pressed=true]').count()) === 1);
  await Promise.all([sw13.waitForNavigation(), sw13.click('form[action="/lang/ru"] button')]);
  await sw13.fill('#pin', '9999');
  await Promise.all([sw13.waitForNavigation(), sw13.press('#pin', 'Enter')]);
  ok('неверный PIN — сообщение, тот же сотрудник выбран', await sw13.locator('.alert-danger').isVisible() && (await sw13.locator(`${tile}.is-on`).count()) === 1);
  await Promise.all([sw13.waitForNavigation(), sw13.click('.login-alt')]);
  ok('«Войти по паролю» — поле пароля', await sw13.locator('#password').isVisible() && (await sw13.locator('#pin').count()) === 0);
  await Promise.all([sw13.waitForNavigation(), sw13.click('.login-alt')]);
  const pinLogin = async () => {
    await sw13.goto(`${BASE}/login?as=staff&u=${cashId}`);
    await sw13.fill('#pin', '2580');
    await Promise.all([sw13.waitForURL(/\/dashboard/), sw13.click('form[action="/login"] button[type=submit]')]);
  };
  await pinLogin();
  const cashName = sql(`SELECT full_name FROM users WHERE id = ${cashId}`);
  const who13 = async () => ((await sw13.locator('.shell-user .user-name').textContent()) || '').trim();
  ok('кассир вошёл плиткой по PIN, суммы скрыты, настроек владельца нет', (await who13()) === cashName && (await amounts(sw13)) === 'hidden'
    && (await sw13.goto(`${BASE}/settings/activity`))?.status() === 403);

  const switchUser = async () => {
    await sw13.click('.shell-user > summary');
    await Promise.all([sw13.waitForURL(/\/login$/), sw13.click('.shell-user .switch-user')]);
  };
  const qty13 = () => sw13.locator('#cartBody .qtyInput').evaluateAll((els) => els.map((e) => Number(e.value)));
  const restored13 = () => sw13.locator('#draftNote').waitFor({ state: 'visible', timeout: 5000 }).then(() => true, () => false);
  await sw13.goto(`${BASE}/sales/create`);
  const pick13 = sql("SELECT p.barcode FROM products p LEFT JOIN product_stock s ON s.product_id = p.id WHERE p.is_active = 1 AND p.barcode <> '' AND p.qty_in_stock - COALESCE(s.qty, 0) >= 3 ORDER BY p.id LIMIT 2").split(/\s+/);
  for (let i = 0; i < pick13.length; i++) {
    await sw13.fill('#productSearch', pick13[i]);
    await sw13.press('#productSearch', 'Enter');
    await sw13.locator('#cartBody .qtyInput').nth(i).waitFor({ timeout: 5000 });
  }
  await sw13.locator('.qtyStep[data-d="1"]').first().click();
  const before13 = await qty13();
  const total13 = await sw13.locator('#totalPreview').textContent();
  ok('корзина кассира: 2 товара, 3 штуки', JSON.stringify(before13) === '[2,1]', JSON.stringify(before13));
  await switchUser();
  ok('«Сменить пользователя» → тот же экран входа, сеанс закрыт', (await sw13.locator('.login-role').count()) === 2
    && (await sw13.request.get(`${BASE}/sales/create`, { maxRedirects: 0 })).status() === 302);
  await sw13.click('.login-role[href="/login?as=owner"]');
  await sw13.fill('#username', LOGIN);
  await sw13.fill('#password', PASS);
  await Promise.all([sw13.waitForURL(/\/dashboard/), sw13.click('form[action="/login"] button[type=submit]')]);
  ok('смена на владельца: главная скрыта', (await who13()) !== cashName && (await amounts(sw13)) === 'hidden');
  await sw13.goto(`${BASE}/sales/create`);
  await sw13.waitForTimeout(700);
  ok('владельцу корзина кассира не показывается', (await qty13()).length === 0 && !(await sw13.locator('#draftNote').isVisible()));
  await switchUser();
  await pinLogin();
  await sw13.goto(`${BASE}/sales/create`);
  ok('кассиру корзина вернулась: те же товары, количество и сумма', (await restored13()) && JSON.stringify(await qty13()) === JSON.stringify(before13)
    && (await sw13.locator('#totalPreview').textContent()) === total13, JSON.stringify(await qty13()));
  // Сервер отказал (пустая корзина в запросе) — на этой же странице корзина возвращается.
  await sw13.evaluate(() => document.getElementById('saleForm').addEventListener('formdata', (e) => e.formData.set('cart_json', '[]')));
  await Promise.all([sw13.waitForNavigation(), sw13.click('#saleSubmit')]);
  ok('сервер отказал в продаже — корзина на месте', (await sw13.locator('.alert-danger').count()) === 1 && (await restored13())
    && JSON.stringify(await qty13()) === JSON.stringify(before13));
  // Без нового входа корзина не возвращается: ни после обновления страницы, ни после ухода на другую.
  const draft13 = () => sw13.evaluate((k) => sessionStorage.getItem(k), `qarz.cart.${cashId}`);
  const empty13 = async () => {
    await sw13.goto(`${BASE}/sales/create`);
    await sw13.waitForTimeout(700);
    return (await qty13()).length === 0 && !(await sw13.locator('#draftNote').isVisible()) && (await draft13()) === null;
  };
  const add13 = async () => {
    await sw13.fill('#productSearch', pick13[0]);
    await sw13.press('#productSearch', 'Enter');
    await sw13.locator('#cartBody .qtyInput').first().waitFor({ timeout: 5000 });
  };
  await sw13.reload();
  await sw13.waitForTimeout(700);
  ok('обновили страницу — корзина пустая', (await empty13()));
  await add13();
  await sw13.goto(`${BASE}/clients`);
  ok('обычный уход со страницы корзину не возвращает', (await draft13()) !== null && (await empty13()));
  // Сеанс закончился (выход в соседней вкладке), а кассир нажал «Оформить»: продажи нет — корзина вернётся после входа.
  await add13();
  const sales13 = sql('SELECT COUNT(*) FROM sales');
  const csrf13 = await sw13.locator('input[name=_csrf]').first().getAttribute('value');
  await sw13.request.post(`${BASE}/logout`, { form: { _csrf: csrf13 } });
  await Promise.all([sw13.waitForURL(/\/login/), sw13.click('#saleSubmit')]);
  await pinLogin();
  await sw13.goto(`${BASE}/sales/create`);
  ok('«Оформить» после конца сеанса: продажи нет, после входа корзина на месте', (await restored13())
    && JSON.stringify(await qty13()) === '[1]' && sql('SELECT COUNT(*) FROM sales') === sales13);
  // Отправленная корзина без отказа считается проданной — не появляется даже после нового входа.
  await sw13.evaluate((k) => { const d = JSON.parse(sessionStorage.getItem(k)); d.sent = true; sessionStorage.setItem(k, JSON.stringify(d)); }, `qarz.cart.${cashId}`);
  await switchUser();
  await pinLogin();
  ok('отправленная корзина второй раз не возвращается', (await draft13()) !== null && (await empty13()));
  await add13();
  await switchUser();
  await pinLogin();
  await sw13.goto(`${BASE}/sales/create`);
  const back13 = await restored13();
  await sw13.click('#draftClear');
  ok('«Очистить корзину» — пусто, запись стёрта', back13 && (await qty13()).length === 0 && (await draft13()) === null);
  await switchUser();
  await pinLogin();
  ok('очищенная корзина не возвращается и после нового входа', (await empty13()));
  await sw13.click('.shell-user > summary');
  await Promise.all([sw13.waitForURL(/\/login$/), sw13.click('.shell-user .logout-link')]);
  ok('кассир вышел → экран входа', (await sw13.locator('.login-role').count()) === 2);
  // С 7.14 такой запрос не доходит и до входа (доступ по сети выключен). Что имён нет и у разрешённого устройства — smoke 7.13.
  const spoofed = await sw13.request.get(`${BASE}/login?as=staff`, { headers: { 'X-Forwarded-For': '127.0.0.1', Accept: 'text/html' } });
  const spoofedHtml = await spoofed.text();
  ok('через посредника — 403 «Доступ выключен»: ни имён, ни входа', spoofed.status() === 403 && spoofedHtml.includes('data-device-state="off"')
    && !spoofedHtml.includes('login-person') && !spoofedHtml.includes(cashName) && !spoofedHtml.includes('id="username"'));
  await sw13.setViewportSize({ width: 375, height: 812 });
  const fits13 = [];
  for (const q of ['', '?as=owner', '?as=staff', `?as=staff&u=${cashId}`, '?as=staff&u=other']) {
    await sw13.goto(`${BASE}/login${q}`);
    const bad = await sw13.evaluate(() => (document.documentElement.scrollWidth > window.innerWidth ? ['вбок'] : [])
      .concat([...document.querySelectorAll('.login-panel a, .login-panel button, .login-panel input:not([type=hidden])')].filter((e) => e.getBoundingClientRect().height < 40).map((e) => e.outerHTML.slice(0, 60))));
    if (bad.length) { fits13.push(`${q}: ${bad.join(', ')}`); }
  }
  ok('экраны входа на 375 px: без прокрутки вбок, всё нажимается пальцем', fits13.length === 0, fits13.join(' | '));
  await swCtx.close();
  await page.goto(`${BASE}/settings?tab=staff&user=${cashId}`);
  page.once('dialog', (d) => d.accept());
  await Promise.all([page.waitForNavigation(), page.click('.staff-pin__row form:has(input[name=remove]) button')]);
  ok('владелец убрал PIN', sql(`SELECT pin_hash IS NULL FROM users WHERE id = ${cashId}`) === '1' && await page.locator('.alert-success').isVisible());

  console.log('== Доступ с телефона (7.14): включить, заявка, «Разрешить», вход и продажа с телефона, «Отключить»');
  {
    const NET = path.join(ROOT, 'storage', 'net');
    const keepFile = (f) => (existsSync(path.join(NET, f)) ? readFileSync(path.join(NET, f)) : null);
    lan714 = {
      from: sql('SELECT COALESCE(MAX(id), 0) FROM devices'), log: sql('SELECT COALESCE(MAX(id), 0) FROM activity_log'),
      was: sql("SELECT COALESCE(MAX(setting_value), '') FROM app_settings WHERE setting_key = 'lan_enabled'"),
      net: NET, files: { 'lan.json': keepFile('lan.json'), 'status.json': keepFile('status.json') },
    };
    mkdirSync(NET, { recursive: true });
    const launcherSays = (v) => writeFileSync(path.join(NET, 'status.json'), JSON.stringify({ version: 1, ...v }));
    const PHONE = BASE.replace(/\/\/[^:/]+/, '//phone.test');
    const phoneCtx = await browser.newContext({ viewport: { width: 375, height: 812 }, locale: 'ru-RU', hasTouch: true,
      userAgent: 'Mozilla/5.0 (Linux; Android 13; SM-A515F) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36' });
    const phone = await phoneCtx.newPage();
    phone.on('pageerror', (e) => jsErrors.push(`телефон ${phone.url()}: ${e.message}`));
    const until = async (fn, ms = 12000) => { for (let t = 0; t < ms; t += 200) { if (await fn()) { return true; } await page.waitForTimeout(200); } return false; };
    const wide = (p) => p.evaluate(() => document.documentElement.scrollWidth > window.innerWidth);

    let r14 = await phone.goto(`${PHONE}/login`);
    ok('доступ выключен: на телефоне 403 «Доступ с телефона выключен», входа нет', r14?.status() === 403
      && (await phone.locator('[data-device-state=off]').count()) === 1 && (await phone.locator('input').count()) === 0);
    await page.goto(`${BASE}/settings?tab=phone`);
    ok('настройки: доступ выключен, адреса и окна заявок нет', (await page.locator('#lanQr').count()) === 0 && (await page.locator('#deviceAsk').count()) === 0);
    await Promise.all([page.waitForNavigation(), page.click('.net-toggle button[name=on][value="1"]')]);
    ok('включили: состояние и lan.json для лаунчера', await page.locator('.net-toggle.is-on').isVisible()
      && JSON.parse(readFileSync(path.join(NET, 'lan.json'), 'utf8')).enabled === true);
    launcherSays({ listening: false, port: 0, addresses: [], firewall: 'unknown', error: '' });
    await page.reload();
    ok('лаунчер ещё не слушает сеть — «Включаем доступ», QR нет', (await page.locator('.net-wait').count()) === 1 && (await page.locator('#lanQr').count()) === 0);
    // 7.14b: сеть ещё не слушаем, но причина известна — страница обновляется сама, без «Включаем доступ».
    launcherSays({ listening: false, port: 8000, addresses: [{ ip: '192.168.1.50', name: 'Wi-Fi', network: 'public' }], firewall: 'missing', error: '' });
    // Страница может перезагрузиться прямо во время проверки — тогда смотрим ещё раз.
    const shown = (fn) => until(() => fn().catch(() => false));
    const paneText = async () => (await page.locator('.net-pane').textContent()) || '';
    ok('лаунчер ждёт разрешения: страница обновилась сама, причины вместо «Включаем»', await shown(async () => (await page.locator('.net-checks .ui-chip--bad').count()) === 2
      && (await page.locator('.net-wait').count()) === 0 && (await page.locator('#lanQr').count()) === 0));
    launcherSays({ listening: false, port: 8000, addresses: [{ ip: '192.168.1.50', name: 'Wi-Fi', network: 'private' }], firewall: 'ok', error: 'port_busy' });
    ok('ошибка лаунчера — понятный текст, а не код', await shown(async () => /Порт нашей программы занят/.test(await paneText())
      && !(await paneText()).includes('port_busy') && (await page.locator('.net-wait').count()) === 0));
    launcherSays({ listening: false, port: 8000, addresses: [], firewall: 'ok', error: 'no_network' });
    ok('компьютер без сети — так и написано', await shown(async () => /не подключён к сети/.test(await paneText())));
    await page.waitForLoadState('networkidle');   // дальше страницу обновляет сам тест
    launcherSays({ listening: true, port: 8000, addresses: [{ ip: '192.168.1.50', name: 'Wi-Fi', network: 'public' }], firewall: 'missing', error: '' });
    await page.reload();
    ok('сеть общедоступная и брандмауэр закрыт — два предупреждения', (await page.locator('.net-checks .ui-chip--bad').count()) === 2);
    launcherSays({ listening: true, port: 8000, addresses: [{ ip: '192.168.1.50', name: 'Wi-Fi', network: 'private' }], firewall: 'ok', error: '' });
    await page.reload();
    ok('адрес крупно и QR на той же странице', (await page.locator('#lanAddress').textContent()) === '192.168.1.50:8000'
      && await page.locator('#lanQr svg').isVisible() && (await page.locator('#lanQr').getAttribute('data-qr')) === 'http://192.168.1.50:8000/');
    ok('«Частная сеть» и «Брандмауэр разрешает» — зелёные, про шифрование предупреждение есть',
      (await page.locator('.net-checks .ui-chip--ok').count()) === 2 && (await page.locator('.net-checks .ui-chip--warn').count()) === 1);

    // Владелец в это время продаёт: окно заявки не должно сбить корзину.
    await page.goto(`${BASE}/sales/create`);
    await page.fill('#productSearch', sql('SELECT barcode FROM products WHERE id = 4'));
    await page.press('#productSearch', 'Enter');
    await page.locator('#cartBody .qtyInput').first().waitFor({ timeout: 5000 });
    r14 = await phone.goto(`${PHONE}/`);
    const code14 = ((await phone.locator('#deviceCode').textContent()) || '').trim();
    const html14 = await phone.content();
    ok('новый телефон: 403, «Ждём разрешения владельца» и 4 цифры; названия магазина и входа нет', r14?.status() === 403 && /^\d{4}$/.test(code14)
      && !html14.includes(shop) && (await phone.locator('input[type=password]').count()) === 0 && !(await wide(phone)));
    await phone.reload();
    ok('обновили страницу — те же цифры, вторая заявка не появилась', ((await phone.locator('#deviceCode').textContent()) || '').trim() === code14
      && sql(`SELECT COUNT(*) FROM devices WHERE id > ${lan714.from}`) === '1');
    ok('ключ телефона недоступен скриптам (HttpOnly)', !(await phone.evaluate(() => document.cookie)).includes('device_key'));
    ok('у владельца в «Продать» появилось окно с именем и теми же цифрами', await until(() => page.locator('#deviceAsk').isVisible())
      && ((await page.locator('[data-ask-code]').textContent()) || '').trim() === code14
      && ((await page.locator('[data-ask-name]').textContent()) || '').includes('SM-A515F'));
    // Окно появляется само: оно не должно закрывать поиск и «Оформить», а «Позже» прячет его только до новой заявки.
    const free14 = await page.evaluate(() => ['#productSearch', '#saleSubmit', '#cartBody .qtyInput'].filter((s) => {
      const r = document.querySelector(s).getBoundingClientRect();
      return !!document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2)?.closest('#deviceAsk');
    }));
    ok('окно не закрывает поиск, корзину и «Оформить», фокус остался в поиске', free14.length === 0
      && (await page.evaluate(() => document.activeElement?.id)) === 'productSearch', free14.join(', '));
    await page.reload();
    await page.locator('#deviceAsk').waitFor({ state: 'visible', timeout: 12000 });
    ok('только что появившееся окно первую секунду не нажимается', await page.locator('#deviceAsk button[data-ask-do=allow]').isDisabled()
      && await until(() => page.locator('#deviceAsk button[data-ask-do=allow]').isEnabled(), 3000));
    await page.click('#deviceAsk [data-ask-later]');
    await page.waitForTimeout(6000);
    ok('«Позже»: окно спряталось и не возвращается, заявка ждёт', !(await page.locator('#deviceAsk').isVisible())
      && sql(`SELECT COUNT(*) FROM devices WHERE id > ${lan714.from} AND status = 'pending'`) === '1');
    await page.evaluate(() => sessionStorage.removeItem('qarz.device_later'));
    await page.reload();
    await page.fill('#productSearch', sql('SELECT barcode FROM products WHERE id = 4'));
    await page.press('#productSearch', 'Enter');
    await page.locator('#cartBody .qtyInput').first().waitFor({ timeout: 5000 });
    await page.locator('#deviceAsk').waitFor({ state: 'visible', timeout: 12000 });
    await page.click('#deviceAsk button[data-ask-do=allow]');
    ok('«Разрешить»: окно закрылось, сообщение есть, корзина на месте', await until(() => page.locator('.toast-stack .alert-success').isVisible())
      && !(await page.locator('#deviceAsk').isVisible()) && page.url().endsWith('/sales/create') && (await page.locator('#cartBody .qtyInput').count()) === 1);
    ok('на телефоне сам открылся вход: логин и пароль, без имён и плиток', await until(async () => /\/login$/.test(phone.url()) && (await phone.locator('#username').count()) === 1)
      && (await phone.locator('.login-person, .login-role').count()) === 0);
    await phone.goto(`${PHONE}/login?as=staff`);
    ok('и по прямому адресу имён нет', (await phone.locator('.login-person, .login-role').count()) === 0 && await phone.locator('#username').isVisible());
    await phone.fill('#username', CASH_LOGIN);
    await phone.fill('#password', CASH_PASS);
    await Promise.all([phone.waitForURL(/\/dashboard/), phone.click('form[action="/login"] button[type=submit]')]);
    ok('кассир вошёл с телефона, суммы скрыты, окна заявок у него нет', (await amounts(phone)) === 'hidden' && (await phone.locator('#deviceAsk').count()) === 0);
    await phone.goto(`${PHONE}/sales/create`);
    await phone.fill('#productSearch', sql('SELECT barcode FROM products WHERE id = 4'));
    await phone.press('#productSearch', 'Enter');
    await phone.locator('#cartBody .qtyInput').first().waitFor({ timeout: 5000 });
    await Promise.all([phone.waitForURL(/\/sales\/\d+\/receipt/, { timeout: 10000 }), phone.click('#saleSubmit')]);
    const sale14 = (phone.url().match(/sales\/(\d+)\/receipt/) || [])[1] || null;
    if (sale14) { uiSales.push(sale14); }
    ok('продажа с телефона проведена — чек открылся', sale14 !== null && sql(`SELECT COUNT(*) FROM sales WHERE id = ${Number(sale14)}`) === '1');

    const id14 = sql(`SELECT MAX(id) FROM devices`);
    await page.goto(`${BASE}/settings?tab=phone`);
    const row14 = page.locator(`[data-device="${id14}"]`);
    await row14.locator('.dev-rename > summary').click();
    await page.fill(`#devName${id14}`, 'Телефон <b>кассы</b>');
    await Promise.all([page.waitForNavigation(), page.press(`#devName${id14}`, 'Enter')]);
    ok('устройство в списке «работает» и переименовано (теги — не разметка)', (await row14.locator('.ui-chip--ok').count()) === 1
      && ((await row14.locator('.dev-row__t b').textContent()) || '').startsWith('Телефон b кассы') && (await row14.locator('.dev-row__t b b').count()) === 0);
    await page.setViewportSize({ width: 375, height: 812 });
    const small14 = await page.evaluate(() => [...document.querySelectorAll('.net-pane button, .net-pane summary')].filter((e) => e.offsetParent && e.getBoundingClientRect().height < 32).map((e) => e.textContent.trim()));
    ok('«Доступ с телефона» на 375 px: без прокрутки вбок, кнопки не мелкие', !(await wide(page)) && small14.length === 0, small14.join(', '));
    await page.setViewportSize({ width: 1366, height: 840 });
    page.once('dialog', (d) => d.accept());
    await Promise.all([page.waitForNavigation(), row14.locator('form[action$="/block"] button').click()]);
    r14 = await phone.goto(`${PHONE}/dashboard`);
    ok('«Отключить»: вошедший телефон сразу видит «Доступа нет»', r14?.status() === 403 && (await phone.locator('[data-device-state=blocked]').count()) === 1
      && (await phone.locator('form').count()) === 0);
    sql(`UPDATE devices SET decided_at = NOW() - INTERVAL 11 MINUTE WHERE id = ${id14}`);
    await phone.reload();
    await Promise.all([phone.waitForNavigation(), phone.click('form[action="/device/request"] button')]);
    const again14 = ((await phone.locator('#deviceCode').textContent()) || '').trim();
    ok('через 10 минут можно попросить снова — новая заявка', /^\d{4}$/.test(again14) && sql(`SELECT CONCAT(status, claimed) FROM devices WHERE id = ${id14}`) === 'pending0');
    ok('окно пришло и в «Настройки»', await until(() => page.locator('#deviceAsk').isVisible()));
    await Promise.all([page.waitForNavigation(), page.click('#deviceAsk button[data-ask-do=block]')]);
    ok('«Отклонить»: список обновился, телефон сам увидел отказ', (await page.locator(`[data-device="${id14}"].dev-row--blocked`).count()) === 1
      && await until(() => phone.locator('[data-device-state=blocked]').count().then((n) => n === 1).catch(() => false)));
    await Promise.all([page.waitForNavigation(), page.click('.net-toggle button[name=on][value="0"]')]);
    r14 = await phone.goto(`${PHONE}/`);
    ok('выключили: на телефоне снова «выключено», на компьютере всё работает', (await phone.locator('[data-device-state=off]').count()) === 1
      && (await page.goto(`${BASE}/dashboard`))?.status() === 200);
    await phoneCtx.close();
  }


  console.log('== 4 задания «понятно ли ребёнку» (7.15): каждое за ≤ 2 нажатия с главной');
  // Нажатие — это нажатие мышью или пальцем; набор текста и скан не считаются. Задание засчитано, когда
  // открыт экран, где дело можно довести до конца: продать — поле скана в фокусе и «Оформить» на месте;
  // платёж — окно «Принять платёж» нужного клиента с подставленной суммой; наклейки — товар отмечен и «Печать»
  // доступна; скрыть — суммы скрыты. Деньги нигде не проводятся — только открываются экраны, потом Escape.
  const fourTasks = async (p, who, width) => {
    const tag = `${who}, ${width} px`;
    const amountsOf = () => p.evaluate(() => document.body.getAttribute('data-amounts'));
    const home = async () => { await p.goto(`${BASE}/dashboard`); await p.waitForLoadState('networkidle'); };
    const show = async () => { if ((await amountsOf()) !== 'shown') { await Promise.all([p.waitForEvent('load'), p.click('.shell-top [data-privacy-toggle]')]); } };

    // 1. Продать: плитка «Продать» (1 нажатие).
    await home(); await show(); await home();
    await Promise.all([p.waitForURL(/\/sales\/create$/), p.click('.home-acts .ui-act--big')]);
    await p.waitForLoadState('networkidle');
    ok(`${tag}: «Продать» — 1 нажатие, поле скана в фокусе, «Оформить» на экране`,
      (await p.evaluate(() => document.activeElement && document.activeElement.id === 'productSearch'))
      && await p.locator('#saleSubmit').isVisible(), p.url());

    // 2. Принять платёж: плитка (1) → клиент из списка (2).
    await home();
    await p.click('.home-acts [data-open-search="pay"]');
    await p.locator('#searchPalette').waitFor({ state: 'visible' });
    const payPh = await p.locator('#spInput').getAttribute('placeholder');
    await p.fill('#spInput', CLIENT_QUERY);
    await p.locator('#spResults a.sp-item').first().waitFor({ timeout: 5000 });
    const onlyClients = await p.locator('#spResults a.sp-item').evaluateAll((a) => a.every((x) => /\/clients\/\d+#pay$/.test(x.getAttribute('href'))));
    await Promise.all([p.waitForURL(/\/clients\/\d+/), p.locator('#spResults a.sp-item').first().click()]);
    await p.locator('#payModal').waitFor({ state: 'visible', timeout: 5000 }).catch(() => {});
    const paySum = await p.locator('#payAmount').inputValue().catch(() => '');
    ok(`${tag}: «Принять платёж» — 2 нажатия, окно платежа с суммой открылось само`,
      (payPh || '').length > 0 && onlyClients && await p.locator('#payModal').isVisible() && paySum !== '' && paySum !== '0',
      `${payPh} | ${paySum} | ${p.url()}`);
    ok(`${tag}: в адресе не осталось #pay — обновление не откроет окно заново`, !p.url().includes('#pay'), p.url());
    await p.keyboard.press('Escape');

    // 3. Напечатать наклейки: плитка (1) → галочка у товара (2) → «Печать» стала доступна.
    await home();
    await Promise.all([p.waitForURL(/\/barcodes$/), p.click('.home-acts .c-codes')]);
    await p.waitForLoadState('networkidle');
    const printBtn = width === 375 ? '#bcFloatPrint' : '#bcPrint';   // на телефоне кнопка внизу экрана
    const offBefore = await p.locator(printBtn).isDisabled();
    await p.locator('.bc-check input[data-pick]:not([disabled])').first().click();
    await p.waitForTimeout(250);
    ok(`${tag}: «Печать наклеек» — 2 нажатия, «Печать» стала доступна`,
      offBefore && !(await p.locator(printBtn).isDisabled()) && await p.locator(printBtn).isVisible());
    await p.locator('.bc-check input[data-pick]:checked').first().click();   // убрали за собой

    // 4. Скрыть суммы: глаз в шапке (1).
    await home(); await show(); await home();
    const eyeText = (await p.locator('.shell-hide__t').first().textContent() || '').trim();
    const eyeBox = await p.locator('.shell-hide').first().boundingBox();
    await Promise.all([p.waitForEvent('load'), p.click('.shell-top [data-privacy-toggle]')]);
    ok(`${tag}: «Скрыть» — 1 нажатие, суммы скрыты`, (await amountsOf()) === 'hidden'
      && await p.locator('main .ui-veil').isVisible());
    ok(`${tag}: у глаза видна подпись «${eyeText}» и кнопка не меньше 44 px`,
      eyeText !== '' && !!eyeBox && eyeBox.width >= 43.5 && eyeBox.height >= 43.5, JSON.stringify(eyeBox));
    await show();
  };

  for (const w of [1366, 375]) {
    await page.setViewportSize({ width: w, height: w === 375 ? 812 : 840 });
    await fourTasks(page, 'владелец', w);
  }
  await page.setViewportSize({ width: 1366, height: 840 });

  // Те же 4 задания кассиром: права набора «кассир» (продажа, платёж, наклейки есть; скрыть может кто угодно).
  for (const w of [1366, 375]) {
    const cashCtx = await browser.newContext({ viewport: { width: w, height: w === 375 ? 812 : 840 }, locale: 'ru-RU', hasTouch: w === 375, isMobile: w === 375 });
    const cash = await cashCtx.newPage();
    cash.on('pageerror', (e) => jsErrors.push(`${cash.url()}: ${e.message}`));
    await cash.goto(`${BASE}/login?as=owner`);
    await cash.fill('#username', CASH_LOGIN);
    await cash.fill('#password', CASH_PASS);
    await Promise.all([cash.waitForURL(/\/dashboard/), cash.click('form[action="/login"] button[type=submit]')]);
    ok(`кассир, ${w} px: на главной есть все три плитки заданий`,
      (await cash.locator('.home-acts .ui-act--big').count()) === 1
      && (await cash.locator('.home-acts [data-open-search="pay"]').count()) === 1
      && (await cash.locator('.home-acts .c-codes').count()) === 1);
    await fourTasks(cash, 'кассир', w);
    await cashCtx.close();
  }

  console.log('== Замеры 7.15: контраст, область нажатия, целые подписи');
  const lab = await (await browser.newContext()).newPage();
  const setTheme715 = (p, t) => p.evaluate((x) => { if (x === 'dark') { document.documentElement.setAttribute('data-theme', x); } else { document.documentElement.removeAttribute('data-theme'); } }, t);
  const AUDIT_PAGES = ['/dashboard', '/sales/create', '/clients', '/clients/1', '/products', '/barcodes', '/cash', '/settings?tab=shop'];
  for (const w of [1366, 375]) {
    await page.setViewportSize({ width: w, height: w === 375 ? 812 : 840 });
    const badContrast = [];
    const badTap = [];
    const badClip = [];
    for (const path of AUDIT_PAGES) {
      const r = await page.goto(BASE + path);
      if (r.status() !== 200) { continue; }
      await page.waitForLoadState('networkidle');
      if ((await page.evaluate(() => document.body.getAttribute('data-amounts'))) === 'hidden') {
        await Promise.all([page.waitForEvent('load'), page.click('.shell-top [data-privacy-toggle]')]);
        await page.goto(BASE + path); await page.waitForLoadState('networkidle');
      }
      for (const t of ['light', 'dark']) {
        await setTheme715(page, t);
        await page.waitForTimeout(200);
        (await lowContrast(page, lab)).bad.forEach((m) => badContrast.push(`${path} ${t}: ${m}`));
      }
      await setTheme715(page, 'light');
      await page.waitForTimeout(150);
      (await smallTargets(page, w === 375 ? { min: 44, skip: TAP_SKIP } : { min: 32, only: DESK_ONLY, skip: TAP_SKIP })).bad.forEach((m) => badTap.push(`${path}: ${m}`));
      (await clippedText(page)).forEach((m) => badClip.push(`${path}: ${m}`));
    }
    ok(`${w} px: весь текст читаем в обеих темах (≥ 4.5:1)`, badContrast.length === 0, badContrast.slice(0, 6).join(' | '));
    ok(`${w} px: область нажатия ≥ ${w === 375 ? 44 : 32} px`, badTap.length === 0, badTap.slice(0, 6).join(' | '));
    ok(`${w} px: подписи помещаются целиком`, badClip.length === 0, badClip.slice(0, 6).join(' | '));
  }
  await lab.context().close();
  await page.setViewportSize({ width: 1366, height: 840 });

  console.log('== Телефон (375 px): нижняя панель, «Ещё», выход');
  await page.setViewportSize({ width: 375, height: 812 });
  await page.goto(`${BASE}/dashboard`);
  ok('страница не шире экрана телефона', await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
  if ((await amounts()) === 'hidden') { await Promise.all([page.waitForEvent('load'), page.click('.shell-top [data-privacy-toggle]')]); }
  ok('телефон: главная с суммами и должниками не шире экрана', (await amounts()) === 'shown'
    && await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth));
  await Promise.all([page.waitForEvent('load'), page.click('.shell-top [data-privacy-toggle]')]);
  ok('телефон: кнопка-глаз прячет суммы', (await amounts()) === 'hidden');
  ok('боковое меню спрятано, внизу 5 кнопок', !(await page.locator('.sidebar').isVisible())
    && (await page.locator('.phone-bar .phone-bar__btn').count()) === 5 && await page.locator('.phone-bar').isVisible());
  await Promise.all([page.waitForURL(/\/sales\/create$/), page.click('.phone-bar__btn--sell')]);
  ok('«Продать» внизу → касса', page.url().endsWith('/sales/create'));
  await Promise.all([page.waitForURL(/\/clients$/), page.click('.phone-bar__btn--clients')]);
  ok('«Клиенты» внизу → клиенты', page.url().endsWith('/clients'));
  await page.click('#menuToggle');
  await page.locator('.sidebar .snav--codes').waitFor({ state: 'visible', timeout: 3000 }).catch(() => {});
  ok('«Ещё» открывает все разделы', (await page.locator('#menuToggle').getAttribute('aria-expanded')) === 'true'
    && await page.locator('.sidebar .snav--codes').isVisible());
  await Promise.all([page.waitForURL(/\/barcodes$/), page.click('.sidebar .snav--codes')]);
  ok('из «Ещё» → «Штрихкоды»', page.url().endsWith('/barcodes'));
  await page.click('.shell-user > summary');
  await Promise.all([page.waitForURL(/\/login/), page.click('.shell-user .logout-link')]);
  ok('выход → страница входа', page.url().includes('/login'));
  ok('за прогон ни одной ошибки JavaScript', jsErrors.length === 0, jsErrors.join(' | '));
} catch (e) {
  ok('прогон без исключений', false, String(e));
  // Если прогон оборвался в тёмной теме — вернуть светлую, чтобы демо-база осталась как была.
  await page.goto(`${BASE}/dashboard`).catch(() => {});
  const back = page.locator('.shell-top .ui-mode button[value=light][aria-pressed=false]');
  if (await back.count().catch(() => 0)) { await back.click().catch(() => {}); await page.waitForLoadState().catch(() => {}); }
} finally {
  // Уборка 7.8: тестовая продажа с возвратом, права кассира — к набору, записи журнала о правах.
  try {
    const toPurge = [testSaleId, ...uiSales].filter(Boolean);
    if (toPurge.length) {
      const out = execFileSync('docker', ['compose', 'exec', '-T', 'app', 'php', 'tests/purge_test_traces.php', `--sales=${toPurge.join(',')}`, '--apply'],
        { cwd: ROOT, encoding: 'utf8' });
      ok(`уборка: продажи №${toPurge.join(', ')} удалены, база сходится`, /Удалено/.test(out), out);
    }
    if (testPayments.length) {
      const out = execFileSync('docker', ['compose', 'exec', '-T', 'app', 'php', 'tests/purge_test_traces.php', `--payments=${testPayments.join(',')}`, '--apply'],
        { cwd: ROOT, encoding: 'utf8' });
      ok(`уборка: платежи №${testPayments.join(', ')} удалены, база сходится`, /Удалено/.test(out), out);
    }
    if (payLogFrom !== null) {
      sql(`DELETE FROM activity_log WHERE id > ${payLogFrom} AND action = 'payment'`);
    }
    if (goods76) {
      sql(`DELETE FROM stock_receipts WHERE id > ${goods76.r}`);
      sql(`DELETE FROM products WHERE id > ${goods76.p}`);
      sql(`DELETE FROM categories WHERE id > ${goods76.c}`);
      sql(`DELETE FROM activity_log WHERE id > ${goods76.log} AND entity_type IN ('product', 'category', 'stock_receipt')`);
      sql('ALTER TABLE products AUTO_INCREMENT = 1; ALTER TABLE categories AUTO_INCREMENT = 1; ALTER TABLE stock_receipts AUTO_INCREMENT = 1; ALTER TABLE stock_receipt_items AUTO_INCREMENT = 1');
      for (const url of goods76.files) {
        for (const f of [url, url.replace(/\.(\w+)$/, '_t.$1')]) {
          const full = path.join(ROOT, 'public', f);
          if (/^\/uploads\/(products|categories)\/\w+\.(webp|jpg|png)$/.test(f) && existsSync(full)) { unlinkSync(full); }
        }
      }
      if (goods76.tmp && existsSync(goods76.tmp)) { unlinkSync(goods76.tmp); }
      ok('уборка 7.6: тестовые товар, категории, приход и фото удалены', sql(`SELECT COUNT(*) FROM products WHERE id > ${goods76.p}`) === '0'
        && sql(`SELECT COUNT(*) FROM categories WHERE id > ${goods76.c}`) === '0');
    }
    if (stock77) {
      sql(`DELETE FROM stock_moves WHERE id > ${stock77.mv}`);
      sql(`DELETE FROM products WHERE id > ${stock77.p}`);
      sql(`DELETE FROM activity_log WHERE id > ${stock77.log} AND entity_type IN ('product', 'stock_receipt')`);
      sql('ALTER TABLE products AUTO_INCREMENT = 1; ALTER TABLE stock_moves AUTO_INCREMENT = 1');
      ok('уборка 7.7: тестовый товар и перемещения удалены', sql(`SELECT COUNT(*) FROM products WHERE id > ${stock77.p}`) === '0'
        && sql(`SELECT COUNT(*) FROM stock_moves WHERE id > ${stock77.mv}`) === '0');
    }
    if (sizes717) {
      sql(`DELETE FROM products WHERE id > ${sizes717.p}`);
      sql(`DELETE FROM activity_log WHERE id > ${sizes717.log} AND entity_type IN ('product', 'stock_receipt')`);
      sql('ALTER TABLE products AUTO_INCREMENT = 1; ALTER TABLE product_variants AUTO_INCREMENT = 1; ALTER TABLE stock_receipts AUTO_INCREMENT = 1; ALTER TABLE stock_receipt_items AUTO_INCREMENT = 1');
      ok('уборка 7.17: тестовый товар с размерами удалён', sql(`SELECT COUNT(*) FROM products WHERE id > ${sizes717.p}`) === '0'
        && sql('SELECT COUNT(*) FROM product_variants') === '0');
    }
    if (bc711) {
      sql(`DELETE FROM products WHERE id > ${bc711.p}`);
      sql(`DELETE FROM activity_log WHERE id > ${bc711.log} AND entity_type = 'product'`);
      sql("DELETE FROM app_settings WHERE setting_key IN ('label_size', 'label_fields')");
      sql('ALTER TABLE products AUTO_INCREMENT = 1; ALTER TABLE activity_log AUTO_INCREMENT = 1');
      ok('уборка 7.11: тестовые товары и настройки наклейки удалены', sql(`SELECT COUNT(*) FROM products WHERE id > ${bc711.p}`) === '0');
    }
    if (pr712) {
      sql("DELETE FROM app_settings WHERE setting_key LIKE 'paper\\_%'");
      for (const kv of pr712.keep) {
        const [k, v] = [kv.slice(0, kv.indexOf('=')), kv.slice(kv.indexOf('=') + 1)];
        if (/^paper_[a-z]+$/.test(k) && /^[a-z0-9]+$/.test(v)) { sql(`INSERT INTO app_settings (setting_key, setting_value) VALUES ('${k}', '${v}')`); }
      }
      sql(`DELETE FROM activity_log WHERE id > ${pr712.log} AND entity_type = 'settings'`);
      sql('ALTER TABLE activity_log AUTO_INCREMENT = 1');
      ok('уборка 7.12: бумага по умолчанию как до прогона', sql("SELECT COUNT(*) FROM app_settings WHERE setting_key LIKE 'paper\\_%'") === String(pr712.keep.length));
    }
    if (pinCashier) {
      sql(`UPDATE users SET pin_hash = NULL, pin_failed = 0, pin_locked_until = NULL WHERE id = ${Number(pinCashier)}`);
      sql(`DELETE FROM activity_log WHERE id > ${logFrom} AND action IN ('pin_set', 'pin_removed', 'pin_locked')`);
      ok('уборка 7.13: тестового PIN нет', sql('SELECT COUNT(*) FROM users WHERE pin_hash IS NOT NULL OR pin_failed > 0') === '0');
    }
    if (lan714) {
      sql(`DELETE FROM devices WHERE id > ${Number(lan714.from)}`);
      sql('ALTER TABLE devices AUTO_INCREMENT = 1');
      sql("DELETE FROM app_settings WHERE setting_key = 'lan_enabled'");
      if (lan714.was === '1') { sql("INSERT INTO app_settings (setting_key, setting_value) VALUES ('lan_enabled', '1')"); }
      sql(`DELETE FROM activity_log WHERE id > ${Number(lan714.log)} AND (action IN ('lan_on', 'lan_off') OR action LIKE 'device\\_%')`);
      for (const [f, was] of Object.entries(lan714.files)) {
        const full = path.join(lan714.net, f);
        if (was !== null) { writeFileSync(full, was); } else if (existsSync(full)) { unlinkSync(full); }
      }
      ok('уборка 7.14: тестовых устройств нет, выключатель и net/*.json как были', sql(`SELECT COUNT(*) FROM devices WHERE id > ${Number(lan714.from)}`) === '0'
        && sql("SELECT COALESCE(MAX(setting_value), '') FROM app_settings WHERE setting_key = 'lan_enabled'") === lan714.was);
    }
    if (logFrom !== null) {
      sql(`DELETE FROM user_permissions WHERE user_id = (SELECT id FROM users WHERE username = '${CASH_LOGIN}')`);
      sql(`DELETE FROM activity_log WHERE id > ${logFrom} AND action = 'permissions_change'`);
    }
  } catch (e) {
    ok('уборка после 7.8', false, String(e));
  }
  await browser.close();
}

console.log(`\nПройдено: ${passed}, упало: ${failed}`);
process.exit(failed ? 1 : 0);
