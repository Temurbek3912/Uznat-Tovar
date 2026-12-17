/* Список покупок покупателя (страницы shop.html, shop-list.html, shop-cart.html; макет магазина 2026-12-17).
   Хранится только в этой вкладке (sessionStorage) и на сервер не уходит: регистрации нет, сведений о покупателе нет.
   В списке — то, что покупатель уже видел на карточке: номер товара (ref), название, бренд, цена, «цена примерная», есть ли фото.
   Данные в разметку не подставляются строкой — только textContent и атрибуты. Чистые функции — ShopCart (tools/shopcart_smoke_test.js). */
(function (root, factory) {
  "use strict";
  var api = factory();
  if (typeof module === "object" && module.exports) module.exports = api;
  else root.ShopCart = api;
})(typeof window !== "undefined" ? window : globalThis, function () {
  "use strict";

  var KEY = "shop_cart_v1";
  var MAX_ITEMS = 100;        // разных товаров в списке
  var MAX_QTY = 99;           // штук одного товара

  function num(v) { var n = Number(v); return isFinite(n) && n > 0 ? n : null; }
  function str(v, max) { return typeof v === "string" ? v.slice(0, max) : ""; }

  /** Строка списка из товара карточки/плитки; без номера (ref) или названия — null (такой товар в список не кладём). */
  function rowOf(p, qty) {
    if (!p || typeof p.ref !== "string" || !p.ref || typeof p.name !== "string" || !p.name) return null;
    var price = num(p.price !== undefined ? p.price : p.expected_price);
    var q = Math.min(MAX_QTY, Math.max(1, Math.floor(Number(qty) || 1)));
    return { ref: p.ref.slice(0, 64), name: str(p.name, 200), brand: str(p.brand, 120), price: price,
             price_demo: !!p.price_demo, has_photo: !!p.has_photo, qty: q };
  }

  /** Список поверх хранилища вкладки. storage: {getItem, setItem, removeItem}; без него (запрещено браузером) — только в памяти. */
  function create(storage) {
    var rows = [];
    try {
      var saved = storage ? JSON.parse(storage.getItem(KEY) || "[]") : [];
      if (Array.isArray(saved)) saved.forEach(function (r) { var x = rowOf(r, r && r.qty); if (x && rows.length < MAX_ITEMS) rows.push(x); });
    } catch (e) { rows = []; }
    var listeners = [];
    function save() {
      try { if (storage) { if (rows.length) storage.setItem(KEY, JSON.stringify(rows)); else storage.removeItem(KEY); } } catch (e) { /* без запоминания */ }
      listeners.slice().forEach(function (fn) { fn(); });
    }
    function find(ref) { for (var i = 0; i < rows.length; i++) if (rows[i].ref === ref) return i; return -1; }
    return {
      items: function () { return rows.map(function (r) { return Object.assign({}, r); }); },
      qtyOf: function (ref) { var i = find(ref); return i === -1 ? 0 : rows[i].qty; },
      /** Добавить одну штуку; true — добавлено. */
      add: function (p) {
        var row = rowOf(p, 1);
        if (!row) return false;
        var i = find(row.ref);
        if (i !== -1) { if (rows[i].qty >= MAX_QTY) return false; rows[i].qty += 1; }
        else { if (rows.length >= MAX_ITEMS) return false; rows.push(row); }
        save();
        return true;
      },
      /** ±1 штука; до нуля — строка убирается. */
      change: function (ref, delta) {
        var i = find(ref);
        if (i === -1) return;
        rows[i].qty = Math.min(MAX_QTY, rows[i].qty + (delta > 0 ? 1 : -1));
        if (rows[i].qty <= 0) rows.splice(i, 1);
        save();
      },
      remove: function (ref) { var i = find(ref); if (i !== -1) { rows.splice(i, 1); save(); } },
      clear: function () { rows = []; save(); },
      count: function () { return rows.reduce(function (s, r) { return s + r.qty; }, 0); },
      /** Сумма по товарам с ценой; unpriced — сколько строк без цены (их в сумму не включить). */
      total: function () {
        var sum = 0, unpriced = 0, demo = false;
        rows.forEach(function (r) { if (r.price === null) unpriced++; else { sum += r.price * r.qty; if (r.price_demo) demo = true; } });
        return { sum: sum, unpriced: unpriced, demo: demo };
      },
      onChange: function (fn) { listeners.push(fn); },
    };
  }

  /** Счётчик на вкладке «Список» нижнего меню (#navCartCount). */
  function syncBadge(doc, cart) {
    var b = doc.getElementById("navCartCount");
    if (!b) return;
    var n = cart.count();
    b.textContent = n > 99 ? "99+" : String(n);
    if (n) b.removeAttribute("hidden"); else b.setAttribute("hidden", "");
  }

  /** Кнопка «В список покупок» под карточкой товара; после нажатия — «В списке: N шт · ещё +1». */
  function addButton(doc, product, cart, t, Icons) {
    var b = doc.createElement("button");
    b.setAttribute("type", "button");
    b.className = "btn btn--primary cart-add";
    function label() {
      while (b.firstChild) b.removeChild(b.firstChild);
      var q = cart.qtyOf(product.ref);
      if (Icons) b.appendChild(Icons.make(doc, q ? "check" : "plus", { size: 20 }));
      var s = doc.createElement("span");
      s.textContent = q ? t("cart.in_list", { n: q }) : t("cart.add");
      b.appendChild(s);
      b.setAttribute("aria-pressed", q ? "true" : "false");
    }
    b.addEventListener("click", function () { cart.add(product); label(); });
    label();
    return b;
  }

  /** Страница «Список покупок» (shop-cart.html). */
  function renderList(doc, host, cart, t, Ticket) {
    while (host.firstChild) host.removeChild(host.firstChild);
    var el = function (tag, cls, text) { var n = doc.createElement(tag); if (cls) n.className = cls; if (text !== undefined) n.textContent = String(text); return n; };
    var rows = cart.items();
    var tot = cart.total();
    var head = el("div", "cart__head");
    var titles = el("div", "cart__titles");
    titles.appendChild(el("h2", "cart__title", t("cart.title")));
    titles.appendChild(el("p", "cart__note", t("cart.session_note")));
    head.appendChild(titles);
    var sum = Ticket.formatPrice(tot.sum) || "0";
    head.appendChild(el("div", "cart__sum", sum + " " + t("ticket.price_unit")));
    host.appendChild(head);
    var bar = el("div", "cart__bar");
    bar.appendChild(el("span", "cart__count", t("cart.count", { n: cart.count() })));
    if (rows.length) {
      var clear = el("button", "btn btn--secondary cart__clear", t("cart.clear"));
      clear.setAttribute("type", "button");
      clear.setAttribute("id", "cartClear");
      bar.appendChild(clear);
    }
    host.appendChild(bar);
    if (tot.unpriced) host.appendChild(el("p", "cart__warn", t("cart.unpriced", { n: tot.unpriced })));
    if (tot.demo) host.appendChild(el("p", "cart__warn", t("cart.demo")));
    if (!rows.length) {
      var empty = el("div", "cart__empty");
      empty.appendChild(el("p", "", t("cart.empty")));
      var go = el("a", "btn btn--secondary", t("cart.to_catalog"));
      go.setAttribute("href", "shop-list.html");
      empty.appendChild(go);
      host.appendChild(empty);
      return;
    }
    var list = el("ul", "cart__list");
    list.setAttribute("role", "list");
    rows.forEach(function (r) {
      var li = el("li", "cart__row");
      var pic = el("span", "cart__pic");
      if (r.has_photo) {
        var img = doc.createElement("img");
        img.setAttribute("src", "/api/v1/public/photo/" + encodeURIComponent(r.ref));
        img.setAttribute("alt", "");
        img.setAttribute("loading", "lazy");
        img.addEventListener("error", function () { if (img.parentNode) img.parentNode.removeChild(img); pic.textContent = r.name.charAt(0); });
        pic.appendChild(img);
      } else pic.textContent = r.name.charAt(0);
      pic.setAttribute("aria-hidden", "true");
      li.appendChild(pic);
      var text = el("div", "cart__text");
      if (r.brand) text.appendChild(el("span", "cart__brand", r.brand));
      text.appendChild(el("span", "cart__name", r.name));
      var price = r.price === null ? t("ticket.no_price") : Ticket.formatPrice(r.price) + " " + t("ticket.price_unit") + (r.price_demo ? " (" + t("shop.price_demo") + ")" : "");
      text.appendChild(el("span", "cart__price", price));
      li.appendChild(text);
      var qty = el("div", "cart__qty");
      var minus = el("button", "cart__qbtn", "−");
      minus.setAttribute("type", "button");
      minus.setAttribute("aria-label", t("cart.less", { name: r.name }));
      minus.addEventListener("click", function () { cart.change(r.ref, -1); });
      var val = el("span", "cart__qval", String(r.qty));
      var plus = el("button", "cart__qbtn", "+");
      plus.setAttribute("type", "button");
      plus.setAttribute("aria-label", t("cart.more", { name: r.name }));
      plus.addEventListener("click", function () { cart.change(r.ref, 1); });
      qty.appendChild(minus); qty.appendChild(val); qty.appendChild(plus);
      li.appendChild(qty);
      list.appendChild(li);
    });
    host.appendChild(list);
  }

  /** Тема страницы покупателя: кнопка луна/солнце (#themeBtn), выбор запоминается (theme.js). */
  function mountTheme(doc, Theme, Icons, t) {
    var b = doc.getElementById("themeBtn");
    if (!b || !Theme) return;
    function draw() {
      while (b.firstChild) b.removeChild(b.firstChild);
      var dark = Theme.get && Theme.get() === "dark";
      if (Icons) b.appendChild(Icons.make(doc, dark ? "sun" : "moon", { size: 20 }));
      var label = t("theme.label", { mode: t(dark ? "theme.dark" : "theme.light") });   // как у сотрудников: «Тема: тёмная»
      b.setAttribute("aria-label", label);
      b.setAttribute("title", label);
    }
    b.addEventListener("click", function () { if (Theme.next) Theme.next(); draw(); });
    draw();
    return draw;
  }

  /** Общее для трёх страниц покупателя: список, счётчик в нижнем меню, кнопка темы. */
  function mountShell(win) {
    var doc = win.document;
    var storage = null;
    try { storage = win.sessionStorage || null; } catch (e) { storage = null; }
    var cart = create(storage);
    var t = function (k, p) { return win.I18N ? win.I18N.t(k, p) : k; };
    syncBadge(doc, cart);
    cart.onChange(function () { syncBadge(doc, cart); });
    var redrawTheme = mountTheme(doc, win.Theme, win.Icons, t);
    if (win.I18N && win.I18N.onChange && redrawTheme) win.I18N.onChange(redrawTheme);
    return cart;
  }

  /** Страница shop-cart.html. */
  function start(win) {
    var doc = win.document, I18N = win.I18N;
    var cart = mountShell(win);
    var t = function (k, p) { return I18N.t(k, p); };
    var host = doc.getElementById("cartHost");
    function draw() {
      renderList(doc, host, cart, t, win.Ticket);
      var c = doc.getElementById("cartClear");
      if (c) c.addEventListener("click", function () {
        if (cart.count() > 1 && win.confirm && !win.confirm(t("cart.clear_confirm"))) return;
        cart.clear();
      });
    }
    Array.prototype.forEach.call(doc.querySelectorAll("[data-icon]"), function (h) {
      if (win.Icons) h.appendChild(win.Icons.make(doc, h.getAttribute("data-icon"), { size: 22 }));
    });
    I18N.mountSwitcher(doc.getElementById("langHost"));
    I18N.apply();
    I18N.onChange(draw);
    cart.onChange(draw);
    draw();
    return { cart: cart, draw: draw };
  }

  return { create: create, rowOf: rowOf, syncBadge: syncBadge, addButton: addButton, renderList: renderList, mountShell: mountShell,
           mountTheme: mountTheme, start: start, KEY: KEY, MAX_QTY: MAX_QTY, MAX_ITEMS: MAX_ITEMS };
});
