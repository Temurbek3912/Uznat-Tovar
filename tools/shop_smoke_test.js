// Страница покупателя (frontend/shop.js): чистые помощники и защита от подстановки разметки. node tools/shop_smoke_test.js
"use strict";
const assert = require("assert");
const fs = require("fs");
const path = require("path");
const Shop = require("../frontend/shop.js");
const src = fs.readFileSync(path.join(__dirname, "..", "frontend", "shop.js"), "utf8");
const html = fs.readFileSync(path.join(__dirname, "..", "frontend", "shop.html"), "utf8");
const H = Shop.helpers;
let passed = 0;
function test(name, fn) { fn(); passed++; console.log("ok  ", name); }

test("ответ сервера -> карточка: цена покупателя (price) попадает в поле карточки, служебных полей нет", () => {
  const v = H.toView({ status: "matched", by: "barcode", product: { name: "Кола", brand: "B", category: "Напитки", price: 9900 } });
  assert.deepStrictEqual(v, { state: "matched", product: { name: "Кола", brand: "B", category: "Напитки", details: {}, expected_price: 9900 } });
  const u = H.toView({ status: "uncertain", product: { name: "A", price: null }, candidates: [{ name: "A" }, { name: "B" }] });
  assert.strictEqual(u.state, "uncertain"); assert.deepStrictEqual(u.candidates.map((c) => c.name), ["A", "B"]);
  assert.deepStrictEqual(H.toView({ status: "unknown" }), { state: "unknown" });
  assert.deepStrictEqual(H.toView({ status: "not_in_catalog", guess: { name: "", brand: "", kind: "drink" } }),
    { state: "not_in_catalog", guess: { name: "", brand: "", kind: "drink" } });
  assert.deepStrictEqual(H.toView({ status: "not_in_catalog", guess: { name: "", kind: "" } }), { state: "unknown" });
  assert.deepStrictEqual(H.toView(null), { state: "unknown" });
  assert.deepStrictEqual(H.toView({ status: "matched", product: null }), { state: "unknown" });
});

test("поля карточки магазина: нет ключа price — блока цены нет; сведения — с подписями на языке страницы, по порядку", () => {
  const t = (k) => ({ "card.net_content": "Объём", "card.country": "Страна", "card.in_stock": "Наличие", "card.in_stock_yes": "Есть",
                      "card.in_stock_no": "Нет", "card.ingredients": "Состав" })[k] || k;
  const noPrice = H.toProduct({ name: "A", brand: "", category: "", details: {} });
  assert.strictEqual(noPrice.hide_price, true); assert.ok(!("expected_price" in noPrice));
  const withNullPrice = H.toProduct({ name: "A", price: null, details: {} });
  assert.strictEqual(withNullPrice.hide_price, undefined); assert.strictEqual(withNullPrice.expected_price, null);
  const p = H.withFields(H.toProduct({ name: "A", price: 1, details: { ingredients: "вода", country: "Узбекистан", in_stock: false, net_content: " 0,5 л " } }), t);
  assert.deepStrictEqual(p.fields, [{ label: "Объём", value: "0,5 л" }, { label: "Страна", value: "Узбекистан" },
    { label: "Наличие", value: "Нет" }, { label: "Состав", value: "вода" }]);
  const unknownKey = H.withFields(H.toProduct({ name: "A", details: { expiry_date: "2027-01-01" } }), t);
  assert.deepStrictEqual(unknownKey.fields, [], "срок годности (и любое неизвестное поле) не показывается, даже если пришёл");
  const v = H.localize({ state: "matched", product: H.toProduct({ name: "A", details: { country: "UZ" } }) }, t);
  assert.deepStrictEqual(v.product.fields, [{ label: "Страна", value: "UZ" }]);
  assert.deepStrictEqual(H.localize({ state: "unknown" }, t), { state: "unknown" });
  assert.ok(!/expir|srok|годност/i.test(src.replace(/\/\*[\s\S]*?\*\//g, "").replace(/\/\/.*$/gm, "")), "shop.js: срока годности нет в коде показа");
});

test("ошибки — понятными словами: частота с секундами, размер, фото, связь, прочее", () => {
  assert.deepStrictEqual(H.errorKey(429, { code: "public_rate_limited", params: { retry_after: 41 } }), { key: "shop.err_rate", params: { seconds: 41 } });
  assert.deepStrictEqual(H.errorKey(429, null), { key: "shop.err_rate", params: { seconds: 30 } });
  assert.strictEqual(H.errorKey(413, null).key, "shop.err_too_large");
  assert.strictEqual(H.errorKey(422, { code: "photo_not_image" }).key, "shop.err_photo");
  assert.strictEqual(H.errorKey(415, null).key, "shop.err_photo");
  assert.strictEqual(H.errorKey(0, null).key, "shop.err_network");
  assert.strictEqual(H.errorKey(503, { code: "public_unavailable" }).key, "shop.err_unavailable");
  assert.strictEqual(H.errorKey(500, null).key, "shop.err_unavailable");
});

test("действия покупателя: только известные поля, пустые не уходят; номер вкладки — случайный, из 16 букв и цифр, один на вкладку", () => {
  assert.deepStrictEqual(H.eventBody("open", null, "uz", "abcDEF1234567890"), { kind: "open", lang: "uz", visit: "abcDEF1234567890" });
  assert.deepStrictEqual(H.eventBody("search", { query: "x".repeat(300), ip: "1.2.3.4", ref: "" }, null, null), { kind: "search", query: "x".repeat(100) });
  const store = {}; const win = { sessionStorage: { getItem: (k) => store[k] || null, setItem: (k, v) => { store[k] = v; } },
    crypto: { getRandomValues: (a) => { for (let i = 0; i < a.length; i++) a[i] = i * 7; return a; } } };
  const v = H.visitId(win);
  assert.ok(/^[A-Za-z0-9]{16}$/.test(v)); assert.strictEqual(H.visitId(win), v);
  assert.strictEqual(H.visitId({}), null, "нет хранилища — без номера, страница работает");
  const sent = []; const w2 = { I18N: { getLang: () => "en" }, sessionStorage: win.sessionStorage,
    fetch: (url, o) => { sent.push([url, o]); return Promise.reject(new Error("offline")); } };
  H.track(w2, "card", { ref: "r1" });
  assert.strictEqual(sent[0][0], "/api/v1/public/event");
  assert.deepStrictEqual(JSON.parse(sent[0][1].body), { kind: "card", lang: "en", visit: v, ref: "r1" });
  assert.strictEqual(sent[0][1].credentials, "omit");
  H.track({ fetch: () => { throw new Error("x"); } }, "open");            // ошибка журнала не ломает страницу
});

test("рекомендации: из ответа — только плитки с названием и номером; номер товара переходит в карточку", () => {
  assert.deepStrictEqual(H.parseRelated(null), { similar: [], together: [] });
  const r = H.parseRelated({ similar: [{ name: "A", ref: "a" }, { name: "B" }, null], together: "x" });
  assert.deepStrictEqual(r, { similar: [{ name: "A", ref: "a" }], together: [] });
  assert.strictEqual(H.toProduct({ name: "A", ref: "r7", details: {} }).ref, "r7");
  assert.strictEqual(H.toProduct({ name: "A", ref: 5, details: {} }).ref, undefined);
  assert.ok(html.includes('id="recsHost"'));
});

test("примерная цена: price_demo переходит в карточку и подписывается на плитке", () => {
  assert.strictEqual(H.toProduct({ name: "A", price: 9900, price_demo: true, details: {} }).price_demo, true);
  assert.strictEqual(H.toProduct({ name: "A", price: 9900, details: {} }).price_demo, undefined);
  const Ticket = require(path.join(__dirname, "..", "frontend", "ticket.js"));
  const doc = new (require("./fake_dom.js").FakeDocument)();
  const t = (k) => ({ "ticket.price_unit": "сум", "shop.price_demo": "примерная" })[k] || k;
  const demo = H.tile(doc, { name: "A", ref: "r1", price: 9900, price_demo: true }, t, Ticket, () => {});
  assert.ok(demo.byClass("shoplist__price")[0].textContent.includes("примерная"));
  const own = H.tile(doc, { name: "A", ref: "r2", price: 9900 }, t, Ticket, () => {});
  assert.ok(!own.byClass("shoplist__price")[0].textContent.includes("примерная"));
});

test("уменьшение снимка: длинная сторона не больше предела, пропорции сохраняются, мелкие не увеличиваются", () => {
  assert.deepStrictEqual(H.fitSize(4000, 3000, 1600), { width: 1600, height: 1200 });
  assert.deepStrictEqual(H.fitSize(3000, 4000, 1600), { width: 1200, height: 1600 });
  assert.deepStrictEqual(H.fitSize(800, 600, 1600), { width: 800, height: 600 });
  assert.deepStrictEqual(H.fitSize(0, 0, 1600), { width: 1, height: 1 });
});

test("тексты покупателя есть на всех четырёх языках; подмены карточки ведут на существующие ключи", () => {
  const keys = new Set();
  for (const m of html.matchAll(/data-i18n="([^"]+)"/g)) keys.add(m[1]);
  for (const m of src.matchAll(/"((?:shop|card)\.[a-z_]+)"/g)) keys.add(m[1]);
  ["net_content", "manufacturer", "country", "in_stock", "ingredients", "description", "price"].forEach((c) => keys.add("card." + c));
  Object.values(H.CUSTOMER_TEXT).forEach((k) => keys.add(k));
  for (const lang of ["ru", "uz", "uz-cyrl", "en"]) {
    const dict = fs.readFileSync(path.join(__dirname, "..", "frontend", `i18n.${lang}.js`), "utf8");
    for (const k of keys) assert.ok(dict.includes(`"${k}"`), `${lang}: нет ${k}`);
  }
});

test("без innerHTML/eval; снимок уходит только на свой сервер, без cookies; на странице нет форм входа и встроенных скриптов", () => {
  for (const bad of ["innerHTML", "outerHTML", "insertAdjacentHTML", "document.write", "eval(", "new Function", "localStorage"]) {
    assert.ok(!src.includes(bad), `shop.js: найдено ${bad}`);
  }
  assert.ok(src.includes('win.fetch("/api/v1/public/identify?lang="') && src.includes('credentials: "omit"'));
  assert.ok(!/https?:\/\//.test(src.replace(/\/\*[\s\S]*?\*\//g, "")), "shop.js: внешний адрес");
  assert.ok(!/<script>(?!<\/script>)/.test(html) && !html.includes("password") && !html.includes("auth.js"));
  assert.ok(html.includes('capture="environment"'), "камера телефона по <input capture> — работает без HTTPS");
  assert.ok(html.includes('href="shop-list.html"'), "со страницы снимка — ссылка на список товаров магазина");
});

console.log(`\n${passed} passed`);
