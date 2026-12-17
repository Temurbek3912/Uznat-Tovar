// Список покупок покупателя (frontend/shopcart.js + shop-cart.html) и сортировка/группировка каталога (ShopList.helpers.arrange)
// без браузера: хранится только во вкладке, ±/очистить, сумма без товаров без цены, кнопка «В список покупок», страница списка на
// настоящей разметке, файлы открыты на входе покупателя, тексты на всех языках.
// Запуск из корня проекта:  node tools/shopcart_smoke_test.js
"use strict";
const assert = require("assert");
const fs = require("fs");
const path = require("path");
const { FakeDocument, parseHtml, makeStorage } = require("./fake_dom.js");
const FRONT = path.join(__dirname, "..", "frontend");
const I18N = require(path.join(FRONT, "i18n.js")), Icons = require(path.join(FRONT, "icons.js")), Ticket = require(path.join(FRONT, "ticket.js"));
const ShopCart = require(path.join(FRONT, "shopcart.js"));
const Shop = require(path.join(FRONT, "shop.js")), ShopList = require(path.join(FRONT, "shop-list.js"));
const SRC = fs.readFileSync(path.join(FRONT, "shopcart.js"), "utf-8");
const PAGES = ["shop.html", "shop-list.html", "shop-cart.html"].map((f) => [f, fs.readFileSync(path.join(FRONT, f), "utf-8")]);
const GATE = fs.readFileSync(path.join(__dirname, "..", "app", "core", "customer_gate.py"), "utf-8");

let passed = 0;
function test(name, fn) { try { fn(); passed++; console.log("ok  ", name); } catch (err) { console.error("FAIL:", name); throw err; } }
function i18n(doc) {
  const i = I18N.create({ localStorage: makeStorage(), navigator: { languages: ["ru"] }, document: doc || new FakeDocument() });
  for (const c of ["ru", "uz", "en"]) i.add(c, require(path.join(FRONT, `i18n.${c}.js`)));
  return i;
}
const COLA = { ref: "r1", name: "Кола 0,5 л", brand: "Coca-Cola", price: 9000, has_photo: true };
const BREAD = { ref: "r2", name: "Хлеб", brand: "", expected_price: 5000, price_demo: true };
const WATER = { ref: "r3", name: "Вода", brand: "", price: null };

test("список: добавить, ±1, до нуля — строка уходит; хранится во вкладке и переживает перезагрузку; мусор из хранилища не читается", () => {
  const store = makeStorage();
  const cart = ShopCart.create(store);
  assert.ok(cart.add(COLA) && cart.add(COLA) && cart.add(BREAD));
  assert.strictEqual(cart.count(), 3); assert.strictEqual(cart.qtyOf("r1"), 2);
  cart.change("r2", -1);
  assert.deepStrictEqual(cart.items().map((r) => r.ref), ["r1"]);
  const again = ShopCart.create(store);
  assert.strictEqual(again.qtyOf("r1"), 2, "после перезагрузки страницы список на месте");
  assert.ok(!cart.add({ name: "без номера" }) && !cart.add({ ref: "x" }), "без номера или названия в список не кладём");
  store.setItem(ShopCart.KEY, JSON.stringify([{ ref: "<b>", name: "ok", qty: 1e9 }, { name: 1 }, "x", null]));
  const dirty = ShopCart.create(store);
  assert.deepStrictEqual(dirty.items().map((r) => [r.ref, r.qty]), [["<b>", ShopCart.MAX_QTY]]);
  store.setItem(ShopCart.KEY, "{битый json");
  assert.strictEqual(ShopCart.create(store).count(), 0);
  const memory = ShopCart.create(null);                      // хранилище запрещено браузером — список живёт в памяти
  assert.ok(memory.add(COLA) && memory.count() === 1);
  cart.clear(); assert.strictEqual(store.getItem(ShopCart.KEY), null, "пустой список — ключ стёрт");
});

test("сумма: товары без цены в сумму не входят и считаются отдельно; примерная цена помечается", () => {
  const cart = ShopCart.create(makeStorage());
  cart.add(COLA); cart.add(COLA); cart.add(BREAD); cart.add(WATER);
  assert.deepStrictEqual(cart.total(), { sum: 23000, unpriced: 1, demo: true });
  for (let i = 0; i < 120; i++) cart.add(COLA);
  assert.strictEqual(cart.qtyOf("r1"), ShopCart.MAX_QTY, "не больше 99 штук одного товара");
});

test("кнопка «В список покупок»: добавляет и показывает, сколько уже в списке", () => {
  const doc = new FakeDocument(), t = (k, p) => i18n().t(k, p);
  const cart = ShopCart.create(makeStorage());
  const b = ShopCart.addButton(doc, COLA, cart, t, Icons);
  assert.ok(b.textContent.includes("В список покупок")); assert.strictEqual(b.getAttribute("aria-pressed"), "false");
  b.click(); b.click();
  assert.strictEqual(cart.qtyOf("r1"), 2);
  assert.ok(b.textContent.includes("2"), b.textContent); assert.strictEqual(b.getAttribute("aria-pressed"), "true");
});

test("страница «Список» на настоящей разметке: строки, сумма, счётчик в нижнем меню, ±, очистить", () => {
  const doc = new FakeDocument(); parseHtml(doc, PAGES[2][1]);
  const session = makeStorage();
  ShopCart.create(session).add(COLA); ShopCart.create(session).add(BREAD);
  const win = { document: doc, sessionStorage: session, I18N: i18n(doc), Icons, Ticket, confirm: () => true };
  const app = ShopCart.start(win);
  const $ = (id) => doc.getElementById(id);
  assert.strictEqual($("navCartCount").textContent, "2"); assert.ok(!$("navCartCount").hasAttribute("hidden"));
  assert.strictEqual($("cartHost").byClass("cart__row").length, 2);
  assert.ok(/14[\s\u00a0\u202f]?000/.test($("cartHost").byClass("cart__sum")[0].textContent), $("cartHost").byClass("cart__sum")[0].textContent);
  $("cartHost").byClass("cart__qbtn")[1].click();          // «+» у колы
  assert.strictEqual(app.cart.qtyOf("r1"), 2); assert.strictEqual($("navCartCount").textContent, "3");
  $("cartClear").click();
  assert.strictEqual(app.cart.count(), 0); assert.ok($("navCartCount").hasAttribute("hidden"));
  assert.ok($("cartHost").byClass("cart__empty").length === 1);
  assert.strictEqual($("cartHost").querySelector("a").getAttribute("href"), "shop-list.html");
});

test("каталог: бренд, сортировка по цене (без цены — в конце) и названию, группы по категории и бренду", () => {
  const A = ShopList.helpers.arrange, items = [
    { ref: "1", name: "Вода", brand: "", category: "Напитки", price: null },
    { ref: "2", name: "Кола", brand: "Coca-Cola", category: "Напитки", price: 9000 },
    { ref: "3", name: "Батон", brand: "Нон", category: "Хлеб", price: 4000 },
    { ref: "4", name: "Спрайт", brand: "Coca-Cola", category: "", price: 8000 },
  ];
  const refs = (groups) => groups.map((g) => [g.key, g.items.map((x) => x.ref)]);
  assert.deepStrictEqual(refs(A(items, {})), [[null, ["1", "2", "3", "4"]]]);
  assert.deepStrictEqual(refs(A(items, { sort: "price_asc" })), [[null, ["3", "4", "2", "1"]]]);
  assert.deepStrictEqual(refs(A(items, { sort: "price_desc" })), [[null, ["2", "4", "3", "1"]]]);
  assert.deepStrictEqual(refs(A(items, { sort: "name" })), [[null, ["3", "1", "2", "4"]]]);
  assert.deepStrictEqual(refs(A(items, { brand: "Coca-Cola" })), [[null, ["2", "4"]]]);
  assert.deepStrictEqual(refs(A(items, { group: "category" })), [["Напитки", ["1", "2"]], ["Хлеб", ["3"]], ["", ["4"]]]);
  const byBrand = refs(A(items, { group: "brand", sort: "price_asc" }));      // порядок брендов — по алфавиту языка системы
  assert.deepStrictEqual(byBrand.slice(0, 2).sort(), [["Coca-Cola", ["4", "2"]], ["Нон", ["3"]]]);
  assert.deepStrictEqual(byBrand[2], ["", ["1"]], "без бренда — в конце");
  assert.deepStrictEqual(refs(A(items, { sort: "evil", group: "evil" })), [[null, ["1", "2", "3", "4"]]]);
  assert.deepStrictEqual(ShopList.helpers.brandsOf(items).sort(), ["Coca-Cola", "Нон"]);
});

test("без innerHTML/eval и внешних адресов; файлы открыты на входе покупателя; нижнее меню на всех трёх страницах; тексты на всех языках", () => {
  for (const bad of ["innerHTML", "insertAdjacentHTML", "eval(", "new Function", "document.write", "localStorage"]) assert.ok(!SRC.includes(bad), `shopcart.js: ${bad}`);
  assert.ok(!/https?:\/\//.test(SRC.replace(/\/\*[\s\S]*?\*\//g, "")), "shopcart.js: внешний адрес");
  assert.ok(GATE.includes('"shop-cart.html"') && GATE.includes('"shopcart.js"'));
  const keys = new Set();
  for (const [name, html] of PAGES) {
    for (const href of ["shop.html", "shop-list.html", "shop-cart.html"]) assert.ok(html.includes(`href="${href}"`), `${name}: нет вкладки ${href}`);
    assert.strictEqual((html.match(/aria-current="page"/g) || []).length, 1, `${name}: одна текущая вкладка`);
    assert.ok(html.includes('id="navCartCount"') && html.includes('src="shopcart.js"') && html.includes('data-skin="shop"'), name);
    for (const m of html.matchAll(/data-i18n="([^"]+)"/g)) keys.add(m[1]);
    for (const m of html.matchAll(/data-i18n-attr="([^"]+)"/g)) m[1].split(";").forEach((pair) => keys.add(pair.split(":")[1]));
  }
  for (const m of SRC.matchAll(/"((?:cart|shop|shoplist|ticket|theme)\.[a-z_]+)"/g)) keys.add(m[1]);
  for (const lang of ["ru", "uz", "uz-cyrl", "en"]) {
    const dict = fs.readFileSync(path.join(FRONT, `i18n.${lang}.js`), "utf8");
    for (const k of keys) assert.ok(dict.includes(`"${k}"`), `${lang}: нет ${k}`);
  }
});

console.log(`\n${passed} passed`);
