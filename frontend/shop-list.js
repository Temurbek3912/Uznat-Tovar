/* Страница покупателя «Товары магазина» (shop-list.html, шаг 3 владельца 2026-11-15): поиск, категории, фото; нажатие на товар —
   та же карточка, что после снимка (ticket.js), с полями, которые включил магазин (сервер отдаёт только их; срока годности нет
   никогда). Без входа и без персональных данных. Данные в разметку не подставляются строкой — только textContent и атрибуты.
   Чистые функции — ShopList.helpers (проверяются tools/shoplist_smoke_test.js). */
(function (root) {
  "use strict";

  var PAGE = 30;
  function catName(v) { var I = root.I18N; return I && I.category ? I.category(v) : v; }   // «Сладости» -> на языке человека
  var SEARCH_DELAY_MS = 300;
  var TRACK_DELAY_MS = 1500;      // поиск в журнал — когда человек перестал печатать (а не каждая буква)

  /** Адрес запроса списка: пустые параметры не отправляются. */
  function listUrl(q, category, offset) {
    var params = [];
    q = String(q || "").trim();
    if (q) params.push("q=" + encodeURIComponent(q.slice(0, 100)));
    if (category) params.push("category=" + encodeURIComponent(category));
    if (offset) params.push("offset=" + Math.max(0, Math.floor(offset)));
    params.push("limit=" + PAGE);
    return "/api/v1/public/products?" + params.join("&");
  }

  function photoUrl(ref) { return "/api/v1/public/photo/" + encodeURIComponent(String(ref || "")); }   // как Shop.helpers.photoUrl

  var SORTS = ["default", "price_asc", "price_desc", "name"];
  var GROUPS = ["none", "category", "brand"];
  var SORT_TEXT = { "default": "shoplist.sort_default", price_asc: "shoplist.sort_price_asc", price_desc: "shoplist.sort_price_desc",
                    name: "shoplist.sort_name" };
  var GROUP_TEXT = { none: "shoplist.group_none", category: "shoplist.group_category", brand: "shoplist.group_brand" };
  function priceOf(x) { var n = Number(x && x.price); return x && x.price !== null && x.price !== undefined && isFinite(n) ? n : null; }
  /** Загруженные товары -> группы [{key, items}] с учётом бренда, порядка и группировки (макет магазина 2026-12-17).
      brand "" — все; товары без цены при сортировке по цене — в конце; группа "" — «без категории/бренда» (в конце). */
  function arrange(items, opts) {
    opts = opts || {};
    var list = (Array.isArray(items) ? items : []).filter(function (x) { return !opts.brand || (x.brand || "") === opts.brand; });
    var sort = SORTS.indexOf(opts.sort) === -1 ? "default" : opts.sort;
    if (sort !== "default") {
      list = list.map(function (x, i) { return { x: x, i: i }; }).sort(function (a, b) {
        if (sort === "name") return String(a.x.name).localeCompare(String(b.x.name), undefined, { sensitivity: "base", numeric: true }) || a.i - b.i;
        var pa = priceOf(a.x), pb = priceOf(b.x);
        if (pa === null || pb === null) return (pa === null) - (pb === null) || a.i - b.i;
        return (sort === "price_asc" ? pa - pb : pb - pa) || a.i - b.i;
      }).map(function (w) { return w.x; });
    }
    var group = GROUPS.indexOf(opts.group) === -1 ? "none" : opts.group;
    if (group === "none") return [{ key: null, items: list }];
    var order = [], byKey = {};
    list.forEach(function (x) {
      var k = String((group === "brand" ? x.brand : x.category) || "");
      if (!Object.prototype.hasOwnProperty.call(byKey, k)) { byKey[k] = []; order.push(k); }
      byKey[k].push(x);
    });
    order.sort(function (a, b) { return (a === "") - (b === "") || a.localeCompare(b, undefined, { sensitivity: "base" }); });
    return order.map(function (k) { return { key: k, items: byKey[k] }; });
  }
  /** Бренды загруженных товаров — для списка «Бренд» (по алфавиту, без пустого). */
  function brandsOf(items) {
    var seen = {}, out = [];
    (Array.isArray(items) ? items : []).forEach(function (x) { var b = x && x.brand; if (b && !seen[b]) { seen[b] = true; out.push(b); } });
    return out.sort(function (a, b) { return a.localeCompare(b, undefined, { sensitivity: "base" }); });
  }

  /** Ответ сервера -> {items, total, next}. Испорченный ответ — пустой список, а не ошибка страницы. */
  function parseList(body) {
    var items = body && Array.isArray(body.items) ? body.items.filter(function (x) { return x && typeof x.name === "string"; }) : [];
    var total = body && isFinite(Number(body.total)) ? Number(body.total) : items.length;
    var next = body && typeof body.next_offset === "number" ? body.next_offset : null;
    return { items: items, total: total, next: next };
  }

  function start(win) {
    var doc = win.document, I18N = win.I18N, Ticket = win.Ticket, Icons = win.Icons, Shop = win.Shop;
    var $ = function (id) { return doc.getElementById(id); };
    var t = function (key, params) { return I18N.t(key, params); };
    var H = Shop.helpers;
    var state = { q: "", category: "", items: [], total: 0, next: null, loading: false, seq: 0, open: null, categories: [], timer: null, lastFocus: null,
                  trackTimer: null, tracked: "", related: null, brand: "", sort: "default", group: "none" };
    var cart = win.ShopCart && win.ShopCart.mountShell ? win.ShopCart.mountShell(win) : null;   // список покупок и нижнее меню

    function el(tag, cls, text) {
      var n = doc.createElement(tag);
      if (cls) n.className = cls;
      if (text !== undefined && text !== null) n.textContent = String(text);
      return n;
    }
    function clear(n) { while (n.firstChild) n.removeChild(n.firstChild); }

    function drawCategories() {
      var host = $("catHost");
      clear(host);
      var all = [{ name: "", label: t("shoplist.all") }].concat(state.categories.map(function (c) { return { name: c.name, label: catName(c.name) + " · " + c.count }; }));
      all.forEach(function (c) {
        var b = el("button", "chip chip--filter", c.label);
        b.setAttribute("type", "button");
        b.setAttribute("aria-pressed", state.category === c.name ? "true" : "false");
        b.addEventListener("click", function () { state.category = c.name; drawCategories(); reload(); });
        host.appendChild(b);
      });
      host.hidden = !state.categories.length;
    }

    function tile(item) { return H.tile(doc, item, t, Ticket, openCard); }

    function option(sel, value, label, current) {
      var o = el("option", "", label);
      o.setAttribute("value", value);
      if (value === current) o.setAttribute("selected", "");
      sel.appendChild(o);
    }
    function drawFilters() {
      var b = $("brandSelect"), s = $("sortSelect"), g = $("groupSelect");
      if (!b || !s || !g) return;
      var brands = brandsOf(state.items);
      if (state.brand && brands.indexOf(state.brand) === -1) brands.push(state.brand);
      clear(b); option(b, "", t("shoplist.all_brands"), state.brand);
      brands.forEach(function (x) { option(b, x, x, state.brand); });
      b.value = state.brand;
      clear(s); SORTS.forEach(function (x) { option(s, x, t(SORT_TEXT[x]), state.sort); }); s.value = state.sort;
      clear(g); GROUPS.forEach(function (x) { option(g, x, t(GROUP_TEXT[x]), state.group); }); g.value = state.group;
    }
    function drawList() {
      var host = $("listHost");
      clear(host);
      var shown = 0;
      arrange(state.items, { brand: state.brand, sort: state.sort, group: state.group }).forEach(function (grp) {
        if (grp.key !== null) {
          var head = el("li", "shoplist__ghead");
          var name = grp.key ? (state.group === "category" ? catName(grp.key) : grp.key)
                             : t(state.group === "category" ? "shoplist.no_category" : "shoplist.no_brand");
          head.appendChild(el("span", "shoplist__gname", name));
          head.appendChild(el("span", "shoplist__gcount", String(grp.items.length)));
          host.appendChild(head);
        }
        grp.items.forEach(function (item) { host.appendChild(tile(item)); shown++; });
      });
      drawFilters();
      var note = $("countNote");
      if (state.loading && !state.items.length) note.textContent = t("shoplist.loading");
      else if (!state.items.length) note.textContent = t(state.q || state.category ? "shoplist.nothing" : "shoplist.empty");
      else if (state.brand && !shown) note.textContent = t("shoplist.nothing");                       // у бренда среди загруженных нет
      else note.textContent = t("shoplist.count", { shown: state.brand ? shown : state.items.length, total: state.total });
      $("moreBtn").hidden = state.next === null;
      $("moreBtn").disabled = state.loading;
    }

    function fail(status) {
      var box = $("listError");
      box.textContent = t(status === 429 ? "shoplist.err_rate" : status === 0 ? "shop.err_network" : "shoplist.err_unavailable");
      box.hidden = false;
    }

    function load(offset) {
      var seq = ++state.seq;                         // ответ на устаревший запрос (человек печатает дальше) не рисуется
      state.loading = true;
      $("listError").hidden = true;
      drawList();
      return win.fetch(listUrl(state.q, state.category, offset), { credentials: "omit" }).then(function (res) {
        return res.json().catch(function () { return null; }).then(function (body) {
          if (seq !== state.seq) return;
          state.loading = false;
          if (!res.ok) { drawList(); fail(res.status); return; }
          var page = parseList(body);
          state.items = offset ? state.items.concat(page.items) : page.items;
          state.total = page.total; state.next = page.next;
          drawList();
        });
      }, function () {
        if (seq !== state.seq) return;
        state.loading = false; drawList(); fail(0);
      });
    }
    function reload() { state.items = []; state.next = null; return load(0); }

    function drawRecs() {
      var host = $("sheetRecs");
      if (!host) return;
      if (!state.open || !state.related || state.related.ref !== state.open.ref) { host.hidden = true; return; }
      H.renderRelated(doc, host, state.related, t, Ticket, function (item, source) {
        H.track(win, "rec", { ref: item.ref, source: source });
        openCard(item, state.lastFocus, true);
      });
    }
    function drawCard() {
      if (!state.open) return;
      var item = state.open;
      var card = Ticket.render(doc, $("ticketHost"), H.localize({ state: "matched", product: H.toProduct(item) }, t),
        { t: t, icons: Icons, maxSpecs: H.MAX_SPECS, browse: true });
      if (cart && card && item.ref) card.appendChild(win.ShopCart.addButton(doc, item, cart, t, Icons));   // «В список покупок»
      drawRecs();
    }
    function trackSearch() {
      win.clearTimeout(state.trackTimer);
      var q = String(state.q || "").trim();
      if (!q || q === state.tracked) return;
      state.tracked = q;
      H.track(win, "search", { query: q });
    }
    function openCard(item, opener, fromRec) {
      if (!fromRec) H.track(win, "card", { ref: item.ref });
      state.open = item; state.lastFocus = opener || null;
      state.related = null;
      var ref = item.ref;
      H.loadRelated(win, ref).then(function (related) {
        if (!state.open || state.open.ref !== ref) return;
        related.ref = ref;
        state.related = related;
        drawRecs();
      });
      var photo = $("sheetPhoto");
      if (item.has_photo && item.ref) { $("sheetImg").setAttribute("src", photoUrl(item.ref)); photo.hidden = false; }
      else { $("sheetImg").removeAttribute("src"); photo.hidden = true; }
      var credit = $("sheetCredit"), shown = Boolean(item.has_photo && item.ref && item.photo_credit);
      credit.textContent = shown ? t("common.photo_credit", { src: item.photo_credit }) : "";   // лицензия CC BY-SA: чьё фото
      credit.hidden = !shown;
      drawCard();
      $("sheet").hidden = false;
      doc.body.setAttribute("data-sheet", "open");
      $("sheetClose").focus();
      var box = $("sheet").firstElementChild || null;
      if (box && fromRec) box.scrollTop = 0;
    }
    function closeCard() {
      state.open = null;
      $("sheet").hidden = true;
      doc.body.removeAttribute("data-sheet");
      if (state.lastFocus && state.lastFocus.focus) state.lastFocus.focus();
    }

    Array.prototype.forEach.call(doc.querySelectorAll("[data-icon]"), function (host) {
      if (Icons) host.appendChild(Icons.make(doc, host.getAttribute("data-icon"), { size: 22 }));
    });
    I18N.mountSwitcher($("langHost"));
    I18N.apply();
    I18N.onChange(function () { drawCategories(); drawList(); drawCard(); });
    [["brandSelect", "brand"], ["sortSelect", "sort"], ["groupSelect", "group"]].forEach(function (pair) {
      var sel = $(pair[0]);
      if (sel) sel.addEventListener("change", function () { state[pair[1]] = sel.value; drawList(); });
    });
    // Пришли из «Найти» на странице сканера: shop-list.html?q=…
    try {
      var q0 = win.location && win.location.search && win.URLSearchParams ? new win.URLSearchParams(win.location.search).get("q") : "";
      if (q0) { state.q = String(q0).slice(0, 100); $("searchInput").value = state.q; }
    } catch (e) { /* без поиска из адреса */ }
    $("searchInput").addEventListener("input", function () {
      win.clearTimeout(state.timer);
      state.timer = win.setTimeout(function () { state.q = $("searchInput").value; reload(); }, SEARCH_DELAY_MS);
      win.clearTimeout(state.trackTimer);
      state.trackTimer = win.setTimeout(function () { state.q = $("searchInput").value; trackSearch(); }, TRACK_DELAY_MS);
    });
    $("searchInput").addEventListener("keydown", function (e) {
      if (e.key === "Enter") { win.clearTimeout(state.timer); state.q = $("searchInput").value; reload(); trackSearch(); }
    });
    $("moreBtn").addEventListener("click", function () { if (state.next !== null && !state.loading) load(state.next); });
    $("sheetClose").addEventListener("click", closeCard);
    $("sheet").addEventListener("click", function (e) { if (e.target === $("sheet")) closeCard(); });
    $("sheet").addEventListener("keydown", function (e) { if (e.key === "Escape" && state.open) closeCard(); });

    win.fetch("/api/v1/public/store", { credentials: "omit" }).then(function (res) { return res.ok ? res.json() : null; })
      .then(function (info) {
        if (info && info.name) { $("storeName").textContent = info.name; $("storeName").hidden = false; }
      }, function () { /* без названия магазина страница работает так же */ });
    win.fetch("/api/v1/public/categories", { credentials: "omit" }).then(function (res) { return res.ok ? res.json() : null; })
      .then(function (body) {
        state.categories = body && Array.isArray(body.items) ? body.items.filter(function (c) { return c && typeof c.name === "string" && c.name; }) : [];
        drawCategories();
      }, function () { drawCategories(); });
    drawCategories();
    H.track(win, "list");
    var done = reload();

    return { state: state, reload: reload, load: load, openCard: openCard, closeCard: closeCard, ready: done };
  }

  var api = { start: start, helpers: { listUrl: listUrl, photoUrl: photoUrl, parseList: parseList, arrange: arrange, brandsOf: brandsOf,
                                       SORTS: SORTS, GROUPS: GROUPS, PAGE: PAGE } };
  root.ShopList = api;
  if (typeof module !== "undefined" && module.exports) module.exports = api;
})(typeof window !== "undefined" ? window : globalThis);
