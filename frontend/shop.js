/* Страница покупателя «Узнать товар» (QR-код магазина, без входа; документ 04, §1). Сфотографировать товар -> карточка.
   Кадр никуда, кроме сервера магазина, не уходит и на телефоне не сохраняется: снимок уменьшается в памяти (canvas) и отправляется
   телом запроса в POST /api/v1/public/identify; предпросмотр — временная ссылка blob:, которая освобождается при следующем снимке.
   Данные в разметку не подставляются строкой: карточку рисует ticket.js (только textContent). Чистые функции — Shop.helpers
   (проверяются tools/shop_smoke_test.js). */
(function (root) {
  "use strict";

  var MAX_SIDE = 1600;            // длинная сторона снимка перед отправкой: штрихкод читается, а передача быстрая в Wi-Fi магазина
  var JPEG_QUALITY = 0.85;
  var MAX_SEND_BYTES = 9 * 1024 * 1024;   // сервер принимает до 10 МБ

  // Тексты карточки для покупателя: где карточка сотрудника говорит «добавьте в каталог», покупателю — «спросите сотрудника».
  var CUSTOMER_TEXT = {
    "ticket.not_found_title": "shop.not_found_title",
    "ticket.not_found_hint_readonly": "shop.not_found_hint",
    "ticket.empty_hint_readonly": "shop.not_found_hint",
    "ticket.idle_hint": "shop.idle_hint",
    "identify.show_to_camera": "shop.idle_title",
    "ticket.retake": "shop.retake",
    "ticket.wrong": "shop.wrong",
  };

  // Сведения карточки в порядке показа (app/services/shop_card.py: CARD_FIELDS без цены). Срока годности здесь нет никогда.
  var DETAIL_ORDER = ["net_content", "manufacturer", "country", "in_stock", "ingredients", "description"];
  var MAX_SPECS = DETAIL_ORDER.length;

  /** Публичная карточка сервера -> товар для ticket.js. Цена у покупателя — поле price (ключа нет — магазин цену не показывает:
      hide_price); сведения (details) остаются как есть, подписи подставляет withFields на языке страницы. */
  function toProduct(p) {
    if (!p) return null;
    var out = { name: p.name, brand: p.brand, category: p.category, details: p.details && typeof p.details === "object" ? p.details : {} };
    if (typeof p.ref === "string" && p.ref) out.ref = p.ref;           // номер товара — для «похожих» (GET /public/related)
    if (Object.prototype.hasOwnProperty.call(p, "price")) out.expected_price = p.price; else out.hide_price = true;
    if (p.price_demo) out.price_demo = true;                           // цена примерная: ценник подписывает её
    return out;
  }

  /** Товар -> копия с fields [{label, value}] для ticket.js: подписи и «есть / нет в наличии» — на языке страницы. */
  function withFields(product, t) {
    if (!product) return product;
    var details = product.details || {}, fields = [];
    DETAIL_ORDER.forEach(function (code) {
      if (!Object.prototype.hasOwnProperty.call(details, code)) return;
      var value = details[code];
      if (code === "in_stock") value = t(value ? "card.in_stock_yes" : "card.in_stock_no");
      else value = String(value === null || value === undefined ? "" : value).trim();
      if (value) fields.push({ label: t("card." + code), value: value });
    });
    var copy = {};
    Object.keys(product).forEach(function (k) { copy[k] = product[k]; });
    copy.fields = fields;
    return copy;
  }

  /** Вид карточки с подписями полей на языке страницы (для отрисовки). */
  function localize(view, t) {
    if (!view || (view.state !== "matched" && view.state !== "uncertain")) return view;
    var copy = {};
    Object.keys(view).forEach(function (k) { copy[k] = view[k]; });
    copy.product = withFields(view.product, t);
    return copy;
  }

  /** Добавить подсказку «снимите лицевую сторону», только если сервер её прислал. */
  function withHint(view, hint) { if (hint) view.hint = hint; return view; }

  /** Ответ сервера -> вид карточки ticket.js. */
  function toView(body) {
    var card = toProduct;
    var status = body && body.status;
    // «Снимите лицевую сторону»: сервер ставит это поле, когда не узнал и на кадре состав/обратная сторона/штрихкод крупно
    var hint = body && body.hint === "front_side" ? "front_side" : "";
    if (status === "matched" && body.product) return { state: "matched", product: card(body.product) };
    if (status === "uncertain" && body.product) {
      var list = (Array.isArray(body.candidates) && body.candidates.length ? body.candidates : [body.product]).map(card);
      return withHint({ state: "uncertain", product: card(body.product), candidates: list }, hint);
    }
    if (status === "not_in_catalog" && body.guess && (body.guess.name || body.guess.kind)) {
      // название товара вне базы или хотя бы его вид («Это напиток», документ 07, §10.7)
      return withHint({ state: "not_in_catalog",
                        guess: { name: String(body.guess.name || ""), brand: String(body.guess.brand || ""), kind: String(body.guess.kind || "") } }, hint);
    }
    return withHint({ state: "unknown" }, hint);
  }

  /** Ошибка ответа -> ключ текста (с параметрами). Технических подробностей покупателю не показываем. */
  function errorKey(status, body) {
    var code = body && typeof body.code === "string" ? body.code : "";
    if (status === 429 || code === "public_rate_limited") {
      var wait = body && body.params && Number(body.params.retry_after);
      return { key: "shop.err_rate", params: { seconds: wait > 0 ? Math.ceil(wait) : 30 } };
    }
    if (status === 413 || code === "frame_too_large") return { key: "shop.err_too_large" };
    if (status === 422 || status === 415) return { key: "shop.err_photo" };
    if (status === 0) return { key: "shop.err_network" };
    return { key: "shop.err_unavailable" };
  }

  /** Размер после уменьшения: длинная сторона не больше max, пропорции сохраняются, маленькие снимки не увеличиваются. */
  function fitSize(width, height, max) {
    var w = Math.max(1, Math.round(width || 1)), h = Math.max(1, Math.round(height || 1));
    var scale = Math.min(1, max / Math.max(w, h));
    return { width: Math.max(1, Math.round(w * scale)), height: Math.max(1, Math.round(h * scale)) };
  }

  // --- общее для обеих страниц покупателя: номер вкладки, действия покупателя, рекомендации -----------------------------------

  var VISIT_KEY = "uznat_visit";
  var VISIT_RE = /^[A-Za-z0-9]{8,24}$/;
  var ALPHABET = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789";

  /** Случайный номер вкладки (sessionStorage: живёт, пока вкладка открыта; общий у «Узнать товар» и списка товаров). Ничего о
      покупателе в нём нет — нужен только чтобы сказать «эти товары смотрели вместе». Нет хранилища — null. */
  function visitId(win) {
    try {
      var v = win.sessionStorage.getItem(VISIT_KEY);
      if (v && VISIT_RE.test(v)) return v;
      var bytes = win.crypto && win.crypto.getRandomValues ? win.crypto.getRandomValues(new Uint8Array(16)) : null;
      v = "";
      for (var i = 0; i < 16; i++) v += ALPHABET.charAt((bytes ? bytes[i] : Math.floor(Math.random() * 256)) % ALPHABET.length);
      win.sessionStorage.setItem(VISIT_KEY, v);
      return v;
    } catch (e) { return null; }
  }

  /** Тело события для POST /api/v1/public/event: только известные поля, пустые не отправляются. */
  function eventBody(kind, extra, lang, visit) {
    var body = { kind: kind };
    if (lang) body.lang = lang;
    if (visit) body.visit = visit;
    extra = extra || {};
    ["ref", "query", "source"].forEach(function (k) { if (extra[k]) body[k] = String(extra[k]).slice(0, k === "query" ? 100 : 64); });
    return body;
  }

  /** Отправить действие покупателя (обезличено). Ошибка сети — молча: покупателю журнал не мешает. */
  function track(win, kind, extra) {
    try {
      var lang = win.I18N && win.I18N.getLang ? win.I18N.getLang() : null;
      var p = win.fetch("/api/v1/public/event", { method: "POST", body: JSON.stringify(eventBody(kind, extra, lang, visitId(win))),
        headers: { "Content-Type": "application/json" }, credentials: "omit", keepalive: true });
      if (p && p.catch) p.catch(function () { /* без журнала */ });
    } catch (e) { /* без журнала */ }
  }

  function photoUrl(ref) { return "/api/v1/public/photo/" + encodeURIComponent(String(ref || "")); }

  /** Плитка товара (список товаров и рекомендации): фото, бренд, название, цена. Только textContent и атрибуты. */
  function tile(doc, item, t, Ticket, onClick) {
    var el = function (tag, cls, text) {
      var n = doc.createElement(tag);
      if (cls) n.className = cls;
      if (text !== undefined && text !== null) n.textContent = String(text);
      return n;
    };
    var li = el("li", "");
    var b = el("button", "shoplist__item");
    b.setAttribute("type", "button");
    var pic = el("span", "shoplist__pic");
    // Нет фото — крупная первая буква названия на фирменном фоне, а не пустой серый квадрат
    var initial = function () {
      var n = el("span", "shoplist__initial", String(item.name || "").trim().charAt(0) || "·");
      n.setAttribute("aria-hidden", "true");
      return n;
    };
    if (item.has_photo && item.ref) {
      var img = doc.createElement("img");
      img.setAttribute("src", photoUrl(item.ref));
      img.setAttribute("alt", "");
      img.setAttribute("loading", "lazy");
      img.setAttribute("decoding", "async");
      img.addEventListener("error", function () { if (img.parentNode) img.parentNode.removeChild(img); pic.appendChild(initial()); });
      pic.appendChild(img);
    } else pic.appendChild(initial());
    b.appendChild(pic);
    var text = el("span", "shoplist__text");
    if (item.brand) text.appendChild(el("span", "shoplist__brand", item.brand));
    text.appendChild(el("span", "shoplist__name", item.name));
    if (Object.prototype.hasOwnProperty.call(item, "price")) {
      var price = Ticket.formatPrice(item.price);
      // Нет цены — на плитке ничего не пишем (редизайн 2026-11-15: «Цена не указана» на каждой плитке только мешала искать товар).
      if (price) {
        var line = price + " " + t("ticket.price_unit");
        // Примерную цену подписываем и на плитке: «12 000 сум (примерная)»
        if (item.price_demo) line += " (" + t("shop.price_demo") + ")";
        text.appendChild(el("span", "shoplist__price", line));
      }
    }
    b.appendChild(text);
    b.addEventListener("click", function () { onClick(item, b); });
    li.appendChild(b);
    return li;
  }

  /** Ответ GET /public/related -> {similar: [...], together: [...]} (только плитки с названием и номером). */
  function parseRelated(body) {
    var ok = function (list) {
      return Array.isArray(list) ? list.filter(function (x) { return x && typeof x.name === "string" && typeof x.ref === "string"; }) : [];
    };
    return { similar: ok(body && body.similar), together: ok(body && body.together) };
  }

  /** Рекомендации под карточкой: «С этим смотрят» (когда данных хватает) и «Похожие товары». onPick(item, source). */
  function renderRelated(doc, host, related, t, Ticket, onPick) {
    while (host.firstChild) host.removeChild(host.firstChild);
    var shown = false;
    [["together", "shop.recs_together"], ["similar", "shop.recs_similar"]].forEach(function (group) {
      var items = related && related[group[0]] || [];
      if (!items.length) return;
      shown = true;
      var title = doc.createElement("h2");
      title.className = "recs__title";
      title.textContent = t(group[1]);
      host.appendChild(title);
      var list = doc.createElement("ul");
      list.className = "recs__grid";
      list.setAttribute("role", "list");
      items.forEach(function (item) { list.appendChild(tile(doc, item, t, Ticket, function (it) { onPick(it, group[0]); })); });
      host.appendChild(list);
    });
    host.hidden = !shown;
    return shown;
  }

  /** Загрузить рекомендации для товара ref. seq — чтобы ответ на устаревший запрос не рисовался. */
  function loadRelated(win, ref) {
    if (!ref) return Promise.resolve({ similar: [], together: [] });
    return win.fetch("/api/v1/public/related/" + encodeURIComponent(ref), { credentials: "omit" })
      .then(function (res) { return res.ok ? res.json().catch(function () { return null; }) : null; })
      .then(parseRelated, function () { return parseRelated(null); });
  }

  function start(win) {
    var doc = win.document, I18N = win.I18N, Ticket = win.Ticket, Icons = win.Icons;
    var $ = function (id) { return doc.getElementById(id); };
    var t = function (key, params) {
      var mapped = CUSTOMER_TEXT[key];
      return I18N.t(mapped && I18N.has(mapped) ? mapped : key, params);
    };
    var state = { view: { state: "idle" }, busy: false, previewUrl: null, lastFile: null, recsFor: null, related: null };
    // Список покупок, счётчик в нижнем меню, кнопка темы (shopcart.js; страницы без него работают как раньше)
    var cart = win.ShopCart && win.ShopCart.mountShell ? win.ShopCart.mountShell(win) : null;

    // Рекомендации под карточкой узнанного товара: «с этим смотрят» и «похожие» (GET /api/v1/public/related).
    function drawRecs() {
      var host = $("recsHost");
      if (!host) return;
      var product = state.view && state.view.state === "matched" ? state.view.product : null;
      if (!product || !product.ref || state.recsFor !== product.ref || !state.related) { host.hidden = true; return; }
      renderRelated(doc, host, state.related, t, Ticket, function (item, source) {
        track(win, "rec", { ref: item.ref, source: source });
        showProduct(toProduct(item));
        var box = $("ticketHost");
        if (box && box.scrollIntoView) box.scrollIntoView({ behavior: "smooth", block: "start" });
      });
    }
    function loadRecs() {
      var product = state.view && state.view.state === "matched" ? state.view.product : null;
      var ref = product && product.ref;
      if (!ref || state.recsFor === ref) { drawRecs(); return Promise.resolve(); }
      state.recsFor = ref; state.related = null;
      drawRecs();
      return loadRelated(win, ref).then(function (related) {
        if (state.recsFor !== ref) return;
        state.related = related;
        drawRecs();
      });
    }
    function showProduct(product) {
      state.view = { state: "matched", product: product };
      draw();
      return loadRecs();
    }

    function draw() {
      var card = Ticket.render(doc, $("ticketHost"), localize(state.view, t), {
        t: t, icons: Icons, maxSpecs: MAX_SPECS,
        onPick: function (c) { if (c && c.ref) track(win, "card", { ref: c.ref }); showProduct(c); },
        onRetry: function () { $("cameraInput").click(); },
        onPhoto: function () { $("cameraInput").click(); },
        onWrong: function () { state.view = { state: "unknown" }; draw(); },
      });
      var found = state.view && state.view.state === "matched" ? state.view.product : null;
      if (cart && card && found && found.ref) card.appendChild(win.ShopCart.addButton(doc, found, cart, t, Icons));   // «В список покупок»
      drawRecs();
    }

    function showPreview(file) {
      if (state.previewUrl && win.URL && win.URL.revokeObjectURL) win.URL.revokeObjectURL(state.previewUrl);
      state.previewUrl = win.URL && win.URL.createObjectURL ? win.URL.createObjectURL(file) : null;
      if (state.previewUrl) { $("preview").src = state.previewUrl; $("previewBox").hidden = false; }
    }

    // Уменьшение в памяти: canvas -> JPEG Blob. Не получилось (старый браузер, необычный формат) — отправляем как есть.
    function shrink(file) {
      return new Promise(function (resolve) {
        if (!win.createImageBitmap || !doc.createElement("canvas").toBlob) { resolve(file); return; }
        win.createImageBitmap(file, { imageOrientation: "from-image" }).then(function (bitmap) {
          var size = fitSize(bitmap.width, bitmap.height, MAX_SIDE);
          var canvas = doc.createElement("canvas");
          canvas.width = size.width; canvas.height = size.height;
          canvas.getContext("2d").drawImage(bitmap, 0, 0, size.width, size.height);
          if (bitmap.close) bitmap.close();
          canvas.toBlob(function (blob) { resolve(blob || file); }, "image/jpeg", JPEG_QUALITY);
        }).catch(function () { resolve(file); });
      });
    }

    function fail(err) {
      state.view = { state: "error", message: t(err.key, err.params) };
      draw();
    }

    function send(file) {
      if (state.busy || !file) return Promise.resolve();
      state.busy = true;
      state.lastFile = file;
      showPreview(file);
      state.view = { state: "searching" };
      draw();
      return shrink(file).then(function (blob) {
        if (blob.size > MAX_SEND_BYTES) { fail({ key: "shop.err_too_large" }); return; }
        var lang = I18N.getLang ? I18N.getLang() : "ru";
        var visit = visitId(win);
        return win.fetch("/api/v1/public/identify?lang=" + encodeURIComponent(lang) + (visit ? "&visit=" + visit : ""), {
          method: "POST", body: blob, headers: { "Content-Type": blob.type || "image/jpeg" }, credentials: "omit", cache: "no-store",
        }).then(function (res) {
          return res.json().catch(function () { return null; }).then(function (body) {
            if (!res.ok) { fail(errorKey(res.status, body)); return; }
            state.view = toView(body);
            draw();
            return loadRecs();
          });
        }, function () { fail(errorKey(0, null)); });
      }).then(function () { state.busy = false; }, function () { state.busy = false; fail(errorKey(0, null)); });
    }

    function onChosen(input) {
      var file = input.files && input.files[0];
      input.value = "";                                  // тот же снимок можно выбрать снова
      return send(file);
    }

    Array.prototype.forEach.call(doc.querySelectorAll("[data-icon]"), function (host) {
      if (Icons) host.appendChild(Icons.make(doc, host.getAttribute("data-icon"), { size: 22 }));
    });
    I18N.mountSwitcher($("langHost"));
    I18N.apply();
    I18N.onChange(function () { draw(); });
    track(win, "open");
    $("cameraInput").addEventListener("change", function () { onChosen($("cameraInput")); });
    $("fileInput").addEventListener("change", function () { onChosen($("fileInput")); });
    draw();

    win.fetch("/api/v1/public/store", { credentials: "omit" }).then(function (res) { return res.ok ? res.json() : null; })
      .then(function (info) {
        if (info && info.name) { $("storeName").textContent = info.name; $("storeName").hidden = false; }
      }, function () { /* без названия магазина страница работает так же */ });

    return { send: send, state: state, draw: draw, showProduct: showProduct };
  }

  var api = { start: start, helpers: { toView: toView, toProduct: toProduct, withFields: withFields, localize: localize,
                                        errorKey: errorKey, fitSize: fitSize, CUSTOMER_TEXT: CUSTOMER_TEXT, MAX_SPECS: MAX_SPECS,
                                        visitId: visitId, eventBody: eventBody, track: track, photoUrl: photoUrl, tile: tile,
                                        parseRelated: parseRelated, renderRelated: renderRelated, loadRelated: loadRelated } };
  root.Shop = api;
  if (typeof module !== "undefined" && module.exports) module.exports = api;
})(typeof window !== "undefined" ? window : globalThis);
