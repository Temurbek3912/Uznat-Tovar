// Проверка страницы «Помощник» (frontend/assistant.js) без браузера: память вкладки и индикатор памяти.
// Запуск из корня проекта:  node tools/assistant_smoke_test.js
"use strict";
const assert = require("assert");
const path = require("path");
const Assistant = require(path.join(__dirname, "..", "frontend", "assistant.js"));

let passed = 0;
function test(name, fn) { try { fn(); passed++; } catch (err) { console.error("FAIL:", name); throw err; } }

// те же числа, что отдаёт GET /api/v1/assistant/status (app/services/assistant.py: MAX_HISTORY, MAX_HISTORY_CHARS, MAX_MESSAGE_CHARS)
const LIMITS = { max_messages: 8, max_chars: 3000, max_message_chars: 1500 };
const u = (content) => ({ role: "user", content, tools: [] });
const a = (content) => ({ role: "assistant", content, tools: [] });
const pairs = (n, size) => { const out = []; for (let i = 0; i < n; i++) out.push(u("в".repeat(size)), a("о".repeat(size))); return out; };

test("cleanLog оставляет только реплики user/assistant с текстом; toSend — последние 8 без tools", () => {
  const log = Assistant.cleanLog([u("привет"), { role: "system", content: "x" }, a("  "), null, a("здравствуйте")]);
  assert.deepStrictEqual(log.map((m) => m.role), ["user", "assistant"]);
  assert.deepStrictEqual(Assistant.toSend(pairs(6, 1)).length, 8);
  assert.deepStrictEqual(Object.keys(Assistant.toSend(log)[0]), ["role", "content"]);
  assert.deepStrictEqual(Assistant.cleanLog("мусор"), []);
});

test("пустой разговор (и после очистки истории) — 0 %, ничего не забыто; без лимитов от сервера — тоже 0", () => {
  assert.deepStrictEqual(Assistant.memory([], LIMITS), { percent: 0, full: false, forgotten: 0 });
  assert.deepStrictEqual(Assistant.memory(pairs(2, 10), null), { percent: 0, full: false, forgotten: 0 });
});

test("короткие реплики считаются по числу мест: 7 мест на прошлый разговор, восьмое — новому вопросу", () => {
  assert.deepStrictEqual(Assistant.memory(pairs(1, 10), LIMITS), { percent: 29, full: false, forgotten: 0 });   // 2 из 7
  assert.deepStrictEqual(Assistant.memory(pairs(2, 10), LIMITS), { percent: 57, full: false, forgotten: 0 });   // 4 из 7
  assert.strictEqual(Assistant.memory(pairs(3, 10), LIMITS).full, true);                                      // 6 из 7 = 86 %
});

test("длинные реплики считаются по символам (каждая не длиннее 1500, как на сервере)", () => {
  // место под прошлый разговор: 3000 − 100 (новому вопросу) = 2900 символов
  assert.deepStrictEqual(Assistant.memory([u("в".repeat(580)), a("о".repeat(580))], LIMITS), { percent: 40, full: false, forgotten: 0 });
  assert.strictEqual(Assistant.memory([u("в".repeat(5000))], LIMITS).percent, 52);                            // обрезана до 1500
});

test("переполнение — 100 %, старые реплики помечены забытыми; память начинается с вопроса, как на сервере", () => {
  const many = pairs(5, 10);                                    // 10 реплик: в 7 последних мест первая — ответ, он тоже уходит
  assert.deepStrictEqual(Assistant.memory(many, LIMITS), { percent: 100, full: true, forgotten: 4 });
  const long = pairs(3, 700);                                   // 6 × 700: свежие 4 реплики = 2800, пятая уже не влезает в 2900
  assert.deepStrictEqual(Assistant.memory(long, LIMITS), { percent: 100, full: true, forgotten: 2 });
});

test("сверка с сервером: забытые реплики — ровно те, что clean_history отбросит при следующем вопросе обычной длины", () => {
  // повтор правил app/services/assistant.py:clean_history (последние 8, свежие важнее, не больше 3000, начало — с вопроса)
  function server(messages) {
    const out = messages.slice(-LIMITS.max_messages).map((m) => ({ role: m.role, content: m.content.trim().slice(0, LIMITS.max_message_chars) }));
    let total = 0; const kept = [];
    for (let i = out.length - 1; i >= 0; i--) { total += out[i].content.length; if (kept.length && total > LIMITS.max_chars) break; kept.unshift(out[i]); }
    while (kept.length && kept[0].role !== "user") kept.shift();
    return kept.length;
  }
  for (const size of [1, 50, 300, 700, 1200, 1450, 1500, 2000]) {
    for (let n = 1; n <= 8; n++) {
      const log = pairs(n, size);
      const mem = Assistant.memory(log, LIMITS);
      const remembered = server(log.concat([u("?".repeat(Assistant.QUESTION_RESERVE))])) - 1;
      assert.strictEqual(log.length - mem.forgotten, remembered, `пар ${n} по ${size} символов`);
      if (mem.forgotten) assert.strictEqual(mem.percent, 100);
    }
  }
});

// --- этап A2: карточка «Помощник предлагает» ---------------------------------------------------------------------------------
const RU = {};
const ruSrc = require("fs").readFileSync(path.join(__dirname, "..", "frontend", "i18n.ru.js"), "utf8");
for (const m of ruSrc.matchAll(/^\s*"([^"]+)": (".*?"),?$/gm)) RU[m[1]] = JSON.parse(m[2]);
const tr = (key, params) => {
  assert.ok(key in RU, "нет перевода: " + key);
  return RU[key].replace(/\{(\w+)\}/g, (_, k) => String((params || {})[k]));
};

test("карточка изменения: было → стало, пусто — «не указано», наличие словами, штрихкод без «было»", () => {
  const lines = Assistant.describe({ kind: "update", name: "Кока-кола", sku: "COLA", changes: { price: 15000, in_stock: false,
    description: null, add_barcode: "4780001234579" }, before: { price: null, in_stock: true, description: "Старое" } }, tr);
  assert.deepStrictEqual(lines, ["Товар «Кока-кола» (артикул COLA)", "Цена: не указано → 15000", "В наличии: да → нет",
                                 "Описание: Старое → не указано", "Добавить штрихкод: 4780001234579"]);
});

test("карточки архива и нового товара; у каждого поля, которое может предложить сервер, есть подпись", () => {
  assert.ok(Assistant.describe({ kind: "status", status: "archived", name: "Хлеб", sku: "BREAD" }, tr)[0].startsWith("Убрать в архив: «Хлеб»"));
  assert.ok(Assistant.describe({ kind: "status", status: "active", name: "Хлеб", sku: "BREAD" }, tr)[0].startsWith("Вернуть из архива"));
  const add = Assistant.describe({ kind: "add", name: "Сок", price: 12000, brand: "Не указан", category: "Без категории", barcode: null }, tr);
  assert.deepStrictEqual(add.slice(0, 3), ["Добавить новый товар:", "Название: Сок", "Цена: 12000"]);
  // тот же список, что EDIT_FIELDS в app/services/assistant_actions.py
  for (const f of ["name", "price", "brand", "category", "in_stock", "add_barcode", "remove_barcode", "net_content", "manufacturer",
                   "country", "ingredients", "description"]) tr("assistant.field." + f);
  assert.deepStrictEqual(Assistant.describe(null, tr), []);
});

test("память вкладки хранит карточку и смену языка/фона; «выполняется» после перезагрузки — снова вопрос; мусор отбрасывается", () => {
  const log = Assistant.cleanLog([
    u("цена"),
    { role: "assistant", content: "Предлагаю", tools: ["propose_update"], card: { action: { kind: "update", changes: {} }, state: "working" },
      ui: [{ kind: "theme", value: "dark" }, { kind: "sql", value: "x" }] },
    { role: "assistant", content: "x", card: { action: { kind: "delete" }, state: "ask" } },
    { role: "user", content: "y", card: { action: { kind: "update" }, state: "ask" } },
  ]);
  assert.strictEqual(log[1].card.state, "ask");
  assert.deepStrictEqual(log[1].ui, [{ kind: "theme", value: "dark" }]);
  assert.ok(!("card" in log[2]) && !("card" in log[3]));        // неизвестное действие и карточка у вопроса — отброшены
  assert.deepStrictEqual(Object.keys(Assistant.toSend(log)[1]), ["role", "content"]);   // на сервер карточка не уходит
});

test("предупреждения «ничего не изменилось» и «не предложено» сохраняются только у ответов помощника и только известные", () => {
  const log = Assistant.cleanLog([
    u("удали"), { role: "assistant", content: "Убран в архив", warn: "no_card" },
    u("цена"), { role: "assistant", content: "Нажмите", warn: "failed", why: "Цена — это число" },
    { role: "assistant", content: "x", warn: "hack" }, { role: "user", content: "y", warn: "no_card" },
  ]);
  assert.strictEqual(log[1].warn, "no_card");
  assert.deepStrictEqual([log[3].warn, log[3].why], ["failed", "Цена — это число"]);
  assert.ok(!("warn" in log[4]) && !("warn" in log[5]));
  tr("assistant.no_card"); tr("assistant.proposal_failed", { why: "x" }); tr("assistant.proposal_not_made");
});

test("сводка сканов сверху страницы: числа и советы на языке страницы, без модели; пусто и «ещё не считали» — словами", () => {
  const rep = {
    days: 30, scans: 30, started: true, counts: { matched: 13, uncertain: 7, not_in_catalog: 6, unknown: 4 },
    weak_total: 9, weak: [{ sku: "COLA", name: "Кока-кола", scans: 5, unsure: 3, photos: 1, tips: ["more_photos", "add_barcode", "hack"] }],
    missing_total: 2, missing: [{ name: "Pepsi 1 л", kind: null, times: 2 }, { name: null, kind: "drink", times: 1 }],
    many_unknown: false,
  };
  const sum = Assistant.scanSummary(rep, tr);
  assert.strictEqual(sum.line, "Сканов за 30 дн.: 30. Узнал уверенно — 13, неуверенно — 7; товара нет в каталоге — 6; не понял, что на фото, — 4.");
  assert.strictEqual(sum.weak.title, "Узнаются плохо — товаров: 9");
  assert.strictEqual(sum.weak.more, "Показаны первые 1 из 9.");
  assert.strictEqual(sum.weak.rows[0].text, "«Кока-кола» (артикул COLA): сканов 5, из них неуверенно 3; фото — 1");
  assert.deepStrictEqual(sum.weak.rows[0].tips, [tr("assistant.tip_code.more_photos"), tr("assistant.tip_code.add_barcode")]);
  assert.deepStrictEqual(sum.missing.rows.map((r) => r.text), ["Pepsi 1 л — раз: 2", "без названия (Напиток) — раз: 1"]);
  assert.strictEqual(sum.missing.more, "");
  assert.deepStrictEqual(sum.notes, []);
  const good = Assistant.scanSummary({ ...rep, weak: [], weak_total: 0, missing: [], many_unknown: true }, tr);
  assert.deepStrictEqual(good.notes, [tr("assistant.scans_all_good"), tr("assistant.scans_many_unknown")]);
  assert.deepStrictEqual(Assistant.scanSummary({ started: false, scans: 0 }, tr).notes, [tr("assistant.scans_not_started")]);
  assert.deepStrictEqual(Assistant.scanSummary({ started: true, scans: 0, days: 7 }, tr).notes, [tr("assistant.scans_none")]);
  assert.strictEqual(Assistant.scanSummary(null, tr).line, "");
  ["no_photo", "check_photos"].forEach((k) => tr("assistant.tip_code." + k));
  ["title", "days", "period", "missing_tip", "error"].forEach((k) => tr("assistant.scans_" + k, { n: 1 }));
});

test("сводка «Что делают покупатели»: посещения, языки, что ищут и чего нет, чему нужны фото и цена; пусто — словами", () => {
  const rep = {
    days: 30, started: true, visits: 12, kinds: { open: 10, list: 5, photo: 7, barcode: 2, search: 6, card: 9, rec: 3 }, searches: 6,
    langs: { ru: 8, uz: 3, hack: 5 }, not_found_total: 1, not_found: [{ query: "айран", times: 3 }],
    searched: [{ query: "кола", times: 2, found: 4 }], viewed: [{ sku: "COLA", name: "Кола", views: 5 }],
    needs_total: 1, needs: [{ sku: "COLA", name: "Кола", views: 5, tips: ["no_photo", "no_price", "hack"] }],
  };
  const sum = Assistant.shopperSummary(rep, tr);
  assert.strictEqual(sum.line, "За 30 дн. страницу покупателя открывали 12 раз. Сняли фото — 7, штрихкод — 2, искали в списке — 6, открыли карточку — 9, нажали рекомендацию — 3.");
  assert.strictEqual(sum.langs, "Языки страницы: Русский — 8, Oʻzbekcha — 3.");
  assert.deepStrictEqual(sum.groups.map((g) => g.title), ["Искали, а в каталоге нет: 1", "Часто смотрят, а нет фото или цены: 1", "Что ищут чаще всего", "Что смотрят чаще всего"]);
  assert.deepStrictEqual(sum.groups[0].rows, ["«айран» — раз: 3"]);
  assert.strictEqual(sum.groups[1].rows[0], "«Кола» (артикул COLA) — просмотров: 5 — добавьте фото; укажите цену");
  assert.deepStrictEqual(sum.groups[2].rows, ["«кола» — раз: 2, нашлось товаров: 4"]);
  assert.deepStrictEqual(Assistant.shopperSummary({ started: false }, tr).notes, [tr("assistant.shoppers_not_started")]);
  assert.deepStrictEqual(Assistant.shopperSummary({ started: true, visits: 0, kinds: {}, searches: 0 }, tr).notes, [tr("assistant.shoppers_none")]);
  assert.strictEqual(Assistant.shopperSummary(null, tr).line, "");
  ["title", "error"].forEach((k) => tr("assistant.shoppers_" + k));
  ["searched_missing", "viewed_needs"].forEach((k) => tr("assistant.hint." + k, { n: 1, days: 30 }));
  tr("assistant.example_shoppers");
});

test("массовое изменение: заголовок с числом и знаком, строки «было → станет», пропущенные и «всё вместе»; в архив — без «было»", () => {
  const action = { kind: "bulk", field: "price", change: "price_percent", value: 10, skipped: 1, where: "category", query: "Напитки",
                   rows: [{ sku: "COLA", name: "Кока-кола", before: 9000, after: 9900 }, { sku: "FANTA", name: "Фанта", before: 8000, after: 8800 }] };
  const lines = Assistant.describe(action, tr);
  assert.strictEqual(lines[0], "Изменить сразу несколько товаров (2): цена +10 %");
  assert.deepStrictEqual(lines.slice(1), ["«Кока-кола» (COLA): 9000 → 9900", "«Фанта» (FANTA): 8000 → 8800"]);
  assert.deepStrictEqual(Assistant.describeBulk(action, tr).notes, ["Выбраны товары, у которых в категории есть «Напитки».",
    tr("assistant.bulk_skipped", { n: 1 }), tr("assistant.bulk_together")]);
  assert.strictEqual(Assistant.describeBulk({ ...action, where: "sql" }, tr).notes.length, 2);       // неизвестный отбор не показывается
  const arch = Assistant.describe({ kind: "bulk", field: "status", change: "archive", rows: [{ sku: "A", name: "Хлеб", before: "active", after: "archived" }] }, tr);
  assert.deepStrictEqual(arch, ["Изменить сразу несколько товаров (1): убрать в архив (вернуть можно в любой момент)", "«Хлеб» (A)"]);
  assert.ok(Assistant.describe({ kind: "bulk", change: "price_add", value: -500, rows: [] }, tr)[0].endsWith("цена -500 сум"));
  assert.strictEqual(Assistant.describe({ kind: "bulk", change: "drop_table", rows: "x" }, tr)[0], "Изменить сразу несколько товаров (0): ");
  const kept = Assistant.cleanLog([u("цены"), { role: "assistant", content: "ok", card: { action, state: "done", undo: { kind: "bulk", rows: [] } } }]);
  assert.strictEqual(kept[1].card.action.kind, "bulk");                 // карточка переживает перезагрузку вкладки
  ["price_set", "category", "brand", "in_stock", "restore"].forEach((k) => tr("assistant.bulk." + k, { value: 1 }));
  tr("assistant.undo_all"); tr("assistant.tool.propose_bulk");
});

test("категория по-узбекски: карточка называет категории каталога, которые выбрала программа", () => {
  const action = { kind: "bulk", field: "status", change: "archive", where: "category", query: "gazak", categories: ["Снеки", 5, ""],
                   rows: [{ sku: "P", name: "Pringles", before: "active", after: "archived" }] };
  assert.deepStrictEqual(Assistant.describeBulk(action, tr).notes, ["Выбраны товары категорий: Снеки (по слову «gazak»)."]);
  assert.strictEqual(Assistant.describeBulk({ ...action, categories: [] }, tr).notes[0],
    "Выбраны товары, у которых в категории есть «gazak».");                 // старые карточки без списка — как раньше
  assert.strictEqual(Assistant.describeBulk({ ...action, where: "brand" }, tr).notes[0], "Выбраны товары, у которых в бренде есть «gazak».");
});

test("список «товар — цена»: строки «было → станет», нет в каталоге, ошибки по строкам; менять нечего — свой заголовок", () => {
  const action = { kind: "bulk", field: "price", change: "price_list", value: null, where: "list", query: "", skipped: 1, cut: 3,
                   rows: [{ sku: "F", name: "Fanta", before: 9000, after: 9500 }],
                   new: [{ line: "Sprite — 9000", name: "Sprite" }, "мусор"],
                   errors: [{ line: "Печенье 12000", code: "many", names: ["Oreo", "Prince"], more: 2 }, { line: "Хлеб", code: "rm -rf" }] };
  const lines = Assistant.describe(action, tr);
  assert.deepStrictEqual(lines, ["Изменить сразу несколько товаров (1): цены по вашему списку", "«Fanta» (F): 9000 → 9500"]);
  assert.deepStrictEqual(Assistant.describeBulk(action, tr).notes, [
    tr("assistant.list_new", { n: 1, list: "Sprite" }),
    "Строка «Печенье 12000»: подходит несколько товаров (Oreo, Prince, и ещё 2) — напишите название точнее или артикул.",
    tr("assistant.list_error.no_price", { line: "Хлеб" }),               // неизвестный код — как «нет цены»
    "Цена уже такая: 1.", tr("assistant.list_cut", { n: 3, max: 50 })]);
  assert.ok(!Assistant.describeBulk(action, tr).notes.includes(tr("assistant.bulk_skipped", { n: 1 })));
  assert.strictEqual(Assistant.describe({ ...action, rows: [] }, tr)[0], "По вашему списку менять в каталоге нечего.");
  ["bad_price", "archived", "repeat"].forEach((k) => tr("assistant.list_error." + k, { line: "x", list: "y" }));
  tr("assistant.list_hint");
});

test("нет в каталоге: кнопки «Добавить с фото» — карточка нового товара с названием и ценой из строки", () => {
  const action = { kind: "bulk", change: "price_list", rows: [],
                   new: [{ line: "Sprite 0,5 — 9000", name: " Sprite 0,5 ", price: 9000 }, "мусор", { name: "" },
                         { line: "Хлеб 0", name: "Хлеб", price: -5 }, { name: "x".repeat(300), price: 1 }] };
  const items = Assistant.newItems(action);
  assert.deepStrictEqual(items.map((i) => [i.index, i.name.length, i.price]), [[0, 10, 9000], [3, 4, null], [4, 120, 1]]);
  assert.deepStrictEqual(Assistant.addAction(items[0]),
    { kind: "add", name: "Sprite 0,5", price: 9000, brand: "", category: "", barcode: "" });
  assert.deepStrictEqual(Assistant.newItems({ ...action, change: "price_set" }), []);        // только список цен
  assert.deepStrictEqual(Assistant.newItems({ ...action, undo: true }), []);                 // обратное действие — без кнопок
  assert.deepStrictEqual(Assistant.newItems(null), []);
  // какие кнопки уже нажаты — помнит карточка (память вкладки), мусор отбрасывается
  assert.deepStrictEqual(Assistant.cleanCard({ action, state: "ask", opened: [0, "1", -1, 2.5, 3] }).opened, [0, 3]);
  assert.deepStrictEqual(Assistant.cleanCard({ action, state: "ask" }).opened, []);
  assert.deepStrictEqual(Assistant.describe(Assistant.addAction(items[0]), tr),
    ["Добавить новый товар:", "Название: Sprite 0,5", "Цена: 9000", "Бренд: не указано", "Категория: не указано"]);
  assert.strictEqual(tr("assistant.list_add", { name: "Sprite" }), "Добавить «Sprite» с фото");
  tr("assistant.list_add_reply", { name: "Sprite" });
});

test("тексты страницы хранятся ключом: после смены языка переводятся, и модели уходят на языке нового вопроса", () => {
  const log = Assistant.cleanLog([
    u("Sprite — 9000"),
    { role: "assistant", content: "Добавьте фото «Sprite»", say: { key: "assistant.list_add_reply", name: "Sprite" },
      card: { action: { kind: "add", name: "Sprite" }, state: "done", note: "", say: { key: "assistant.add_done", name: "Sprite" } } },
    { role: "assistant", content: "старый текст", say: { key: "system.hack" }, card: { action: { kind: "add" }, state: "done",
      note: "Ошибка сервера", say: "мусор" } },
  ]);
  assert.deepStrictEqual(log[1].say, { key: "assistant.list_add_reply", name: "Sprite" });
  assert.deepStrictEqual(log[1].card.say, { key: "assistant.add_done", name: "Sprite" });
  assert.ok(!("say" in log[2]) && !("say" in log[2].card));               // чужой ключ и мусор — отброшены
  const uz = (key, params) => "UZ:" + key + ":" + ((params || {}).name || "");
  assert.strictEqual(Assistant.sayText(log[1].say, log[1].content, uz), "UZ:assistant.list_add_reply:Sprite");
  assert.strictEqual(Assistant.sayText(log[1].card.say, log[1].card.note, uz), "UZ:assistant.add_done:Sprite");
  assert.strictEqual(Assistant.sayText(log[2].card.say, log[2].card.note, uz), "Ошибка сервера");    // текст сервера — как есть
  assert.deepStrictEqual(Assistant.toSend(log, uz).map((m) => m.content),
    ["Sprite — 9000", "UZ:assistant.list_add_reply:Sprite", "старый текст"]);
  assert.strictEqual(Assistant.toSend(log)[1].content, "Добавьте фото «Sprite»");          // без перевода — как сохранено
  ["assistant.list_reply", "assistant.proposal_default", "assistant.ui_default", "assistant.proposal_not_made",
   "assistant.empty_reply", "assistant.add_done", "assistant.add_queued", "error.generic"].forEach((k) => tr(k, { name: "x" }));
});

test("подсказки сверху страницы: текст с числом, первые названия и «ещё N»; кнопка-вопрос только при модели; мусор отбрасывается", () => {
  const rep = { active: 6, days: 30, hints: [
    { code: "no_photo", n: 5, names: ["Fanta", "Sprite", "Pepsi"] },
    { code: "same_name", n: 1, names: ["Coca-Cola"] },
    { code: "missing", n: 2, names: [] },
    { code: "hack", n: 1, names: ["x"] }, null,
  ] };
  const res = Assistant.hintList(rep, tr, true);
  assert.deepStrictEqual(res.rows.map((r) => r.code), ["no_photo", "same_name", "missing"]);
  assert.strictEqual(res.rows[0].text, tr("assistant.hint.no_photo", { n: 5 }));
  assert.ok(res.rows[0].text.indexOf("5") !== -1);
  assert.strictEqual(res.rows[0].names, "«Fanta», «Sprite», «Pepsi» " + tr("assistant.hint_more", { n: 2 }));
  assert.strictEqual(res.rows[1].names, "«Coca-Cola»");
  assert.strictEqual(res.rows[2].names, "");
  assert.ok(res.rows[2].text.indexOf("30") !== -1);
  assert.deepStrictEqual(res.rows.map((r) => r.ask), ["assistant.hint_ask.no_photo", "assistant.example_dupes", "assistant.example_scans"]);
  assert.strictEqual(res.none, "");
  assert.deepStrictEqual(res.rows.map((r) => r.open), ["products.html?missing=photo", "products.html", "products.html"]);   // «Открыть товары» — сразу с фильтром «без …»
  assert.deepStrictEqual(Assistant.hintList({ active: 6, hints: [{ code: "no_price", n: 1, names: [] }, { code: "no_barcode", n: 1, names: [] }, { code: "empty", n: 0, names: [] }] }, tr, false).rows.map((r) => r.open),
    ["products.html?missing=price", "products.html?missing=barcode", "products.html"]);
  assert.ok(Assistant.hintList(rep, tr, false).rows.every((r) => r.ask === ""));   // модели нет — только «Открыть «Товары»»
  assert.strictEqual(Assistant.hintList({ active: 6, hints: [] }, tr, true).none, tr("assistant.hints_none"));
  assert.deepStrictEqual(Assistant.hintList({ active: 0, hints: [{ code: "empty", n: 0, names: [] }] }, tr, true).rows[0].ask, "");
  assert.deepStrictEqual(Assistant.hintList(null, tr, true), { rows: [], none: "" });
  ["empty", "no_photo", "no_price", "no_barcode", "same_name", "weak", "missing"].forEach((k) => tr("assistant.hint." + k, { n: 1, days: 30 }));
  ["assistant.hints_title", "assistant.hint_ask", "assistant.hint_open", "assistant.hint_ask.no_barcode", "assistant.example_price"]
    .forEach((k) => tr(k));
});

test("выдвижная панель «Подсказки»: кнопка со счётчиком только когда есть что показать; Esc, крестик, затемнение; фокус туда и обратно", () => {
  const { FakeDocument, parseHtml } = require("./fake_dom.js");
  const html = require("fs").readFileSync(path.join(__dirname, "..", "frontend", "assistant.html"), "utf8");
  const doc = new FakeDocument();
  parseHtml(doc, html);
  const keys = [];
  doc.addEventListener = (type, fn) => { if (type === "keydown") keys.push(fn); };
  const $ = (id) => doc.getElementById(id);
  for (const id of ["hints", "scans", "shoppers"]) assert.ok($("insights").querySelector("#" + id), `${id} — внутри панели`);
  assert.ok(!$("chatArea").parentNode.matches("#insights"), "переписка — не в панели");
  const d = Assistant.drawer(doc, { label: (n) => "подсказок: " + n });
  const hidden = (id) => $(id).hasAttribute("hidden");
  assert.ok(hidden("insightsBtn") && hidden("insights") && hidden("insightsBackdrop"), "сначала показывать нечего — кнопки нет");
  $("hints").removeAttribute("hidden"); d.sync(3);
  assert.ok(!hidden("insightsBtn"));
  assert.strictEqual($("insightsCount").textContent, "3"); assert.ok(!hidden("insightsCount"));
  assert.strictEqual($("insightsBtn").getAttribute("title"), "подсказок: 3");
  $("insightsBtn").click();
  assert.ok(d.isOpen() && !hidden("insights") && !hidden("insightsBackdrop"));
  assert.strictEqual($("insightsBtn").getAttribute("aria-expanded"), "true");
  assert.strictEqual(doc.activeElement, $("insightsTitle"), "фокус — на заголовок панели");
  assert.strictEqual(doc.body.getAttribute("data-drawer"), "open");
  keys.forEach((fn) => fn({ key: "Escape" }));
  assert.ok(!d.isOpen() && hidden("insights")); assert.strictEqual(doc.activeElement, $("insightsBtn"), "фокус вернулся на кнопку");
  $("insightsBtn").click(); $("insightsBackdrop").click(); assert.ok(!d.isOpen(), "клик по затемнению закрывает");
  $("insightsBtn").click(); $("insightsClose").click(); assert.ok(!d.isOpen(), "крестик закрывает");
  d.sync(0); assert.ok(hidden("insightsCount"), "нет подсказок — нет счётчика"); assert.ok(!hidden("insightsBtn"), "сводки остаются — кнопка остаётся");
  d.sync(250); assert.strictEqual($("insightsCount").textContent, "99+");
  $("insightsBtn").click(); $("hints").setAttribute("hidden", ""); d.sync();
  assert.ok(hidden("insightsBtn") && !d.isOpen(), "всё скрыто — кнопки нет, панель закрыта");
  for (const k of ["insights_btn", "insights_title", "insights_lead", "insights_close", "insights_count"]) assert.ok(ruSrc.includes(`"assistant.${k}"`), k);
});

console.log(`\n${passed} passed`);
