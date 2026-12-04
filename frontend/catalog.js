/* Список товаров: поиск, фильтры, группы, сортировка и счётчики у вариантов — чистые функции без DOM (проверяются без браузера).
   Работает над товарами, которые уже загружены со страницы /api/v1/catalog/products (ProductSummary: sku, name, brand, category, expected_price,
   photo_count, reference_count, barcodes). Для каталога в сотни–тысячи SKU этого достаточно и работает без сети; серверные фильтры — следующий шаг (см. docs/ROADMAP.md).
   Поиск не различает регистр, «е/ё» и виды апострофа (oʻzbek = o'zbek = ozbek); все слова запроса должны найтись среди названия, бренда, категории,
   артикула и штрих-кодов. Счётчики у вариантов считаются «как если бы вы добавили этот вариант»: остальные фильтры учитываются, свой — нет. */
(function (root, factory) {
  "use strict";
  var api = factory();
  if (typeof module === "object" && module.exports) module.exports = api;
  else root.Catalog = api;
})(typeof window !== "undefined" ? window : globalThis, function () {
  "use strict";

  // Группы категорий (этап 2 плана, согласованы владельцем 2026-11-28): 8 групп сверху, внутри — 25 категорий программы.
  // Тот же список, что app/services/categories.py, GROUPS (сверяет tests/test_category_groups.py).
  var CATEGORY_GROUPS = {"food": ["Молочные продукты", "Бакалея", "Соусы и специи", "Заморозка", "Консервы", "Хлеб и выпечка", "Мясо и рыба", "Овощи и фрукты"], "drinks": ["Напитки", "Чай и кофе"], "sweets": ["Сладости", "Снеки"], "kids": ["Детские товары", "Игрушки"], "beauty": ["Косметика и гигиена", "Лекарства"], "household": ["Бытовая химия", "Товары для дома", "Товары для животных"], "fashion": ["Одежда", "Обувь", "Сумки", "Аксессуары"], "other": ["Электроника", "Канцтовары"]};
  var GROUP_CODES = Object.keys(CATEGORY_GROUPS), OTHER_GROUP = "other", NO_CATEGORY = "Без категории";
  var GROUP_BY_CATEGORY = {};
  GROUP_CODES.forEach(function (code) { CATEGORY_GROUPS[code].forEach(function (name) { GROUP_BY_CATEGORY[name] = code; }); });
  function has(obj, key) { return Object.prototype.hasOwnProperty.call(obj, key); }

  /** Категория владельца, а не из списка программы: для неё можно выбрать группу. «Без категории» — не категория. */
  function isOwnCategory(category) {
    var name = String(category || "").trim();
    return !!name && name !== NO_CATEGORY && !has(GROUP_BY_CATEGORY, name);
  }
  /** Код группы: «Бакалея» -> "food"; своя категория — по выбору владельца (own: {категория: код}), иначе «Прочее»; без категории -> "". */
  function groupOf(category, own) {
    var name = String(category || "").trim();
    if (!name || name === NO_CATEGORY) return "";
    if (has(GROUP_BY_CATEGORY, name)) return GROUP_BY_CATEGORY[name];
    return own && has(own, name) && has(CATEGORY_GROUPS, own[name]) ? own[name] : OTHER_GROUP;
  }
  /** Варианты категорий -> дерево для фильтра: [{code, count, options}] в порядке групп; товары без категории — последними (code ""). */
  function categoryTree(options, own) {
    return GROUP_CODES.concat("").map(function (code) {
      var inside = (options || []).filter(function (o) { return groupOf(o.value, own) === code; });
      return { code: code, options: inside, count: inside.reduce(function (sum, o) { return sum + o.count; }, 0) };
    }).filter(function (g) { return g.options.length; });
  }
  /** Свои категории владельца среди товаров: [{value, count}] по алфавиту. */
  function ownCategories(items, lang) {
    return facetCounts((items || []).filter(function (p) { return isOwnCategory(p.category); }), null, "category", "", lang)
      .sort(function (a, b) { return collator(lang).compare(a.value, b.value); });
  }

  function norm(value) {
    return String(value == null ? "" : value).toLocaleLowerCase("ru").replace(/ё/g, "е")
      .replace(/[\u02BB\u02BC\u2018\u2019'`\u00B4]/g, "").replace(/\s+/g, " ").trim();
  }
  function emptyFilters() {
    return { q: "", categories: [], brands: [], priceMin: null, priceMax: null, onlyWithPrice: false, onlyWithPhoto: false, onlyWithBarcode: false,
             missingPrice: false, missingPhoto: false, missingBarcode: false, fewPhotos: false };
  }
  /* Сколько фото у товара участвует в распознавании (активные эталоны). reference_count не пришёл (фото ещё не перенесены
     воркером в базу) — считаем по всем фото товара, как и остальная страница. */
  function referenceCount(p) {
    var n = p && p.reference_count;
    if (typeof n === "number" && isFinite(n)) return n;
    return Number(p && p.photo_count) > 0 ? Number(p.photo_count) : 0;
  }
  /* «Мало фото» — меньше 3 эталонов. Порог замерен 2026-12-05 (docs/benchmark/photo_coverage_2026-12-05.md): второе фото
     даёт +10,8 процентных пункта «узнан верно» (интервал [+6,2; +16,1]), третье +3,2 ([+0,0; +6,6]), четвёртое +1,5 —
     уже в пределах разброса. Поэтому доснимать стоит до трёх. */
  var FEW_PHOTOS = 3;
  function hasFewPhotos(p) { return referenceCount(p) < FEW_PHOTOS; }
  /** Сколько товаров в каждой группе по числу эталонных фото: {none, one, two, few, enough} (few = none + one + two). */
  function photoCounts(items) {
    var out = { none: 0, one: 0, two: 0, few: 0, enough: 0 };
    (items || []).forEach(function (p) {
      var n = referenceCount(p);
      if (n >= FEW_PHOTOS) { out.enough++; return; }
      out.few++;
      out[n === 0 ? "none" : n === 1 ? "one" : "two"]++;
    });
    return out;
  }
  function num(v) { return v === null || v === undefined || v === "" || !isFinite(Number(v)) ? null : Number(v); }
  function hasPrice(p) { return num(p.expected_price) !== null; }

  function haystack(p) {
    return norm([p.name, p.brand, p.category, p.sku].concat(p.barcodes || []).join(" "));
  }
  function matchesQuery(p, q) {
    var words = norm(q).split(" ").filter(Boolean);
    if (!words.length) return true;
    var hay = haystack(p);
    return words.every(function (w) { return hay.indexOf(w) !== -1; });
  }
  function inList(list, value) { return !list || !list.length || list.indexOf(value || "") !== -1; }

  /** Пропустить товары через фильтры. skip — имя измерения, которое не учитывать ("categories" | "brands" | "price"): нужно для счётчиков. */
  function filterProducts(items, f, skip) {
    f = Object.assign(emptyFilters(), f || {});
    var lo = num(f.priceMin), hi = num(f.priceMax);
    return (items || []).filter(function (p) {
      if (!matchesQuery(p, f.q)) return false;
      if (skip !== "categories" && !inList(f.categories, p.category)) return false;
      if (skip !== "brands" && !inList(f.brands, p.brand)) return false;
      var price = num(p.expected_price);
      if (skip !== "price" && (lo !== null || hi !== null)) {
        if (price === null) return false;                      // цена задана в фильтре — товары без цены не подходят
        if (lo !== null && price < lo) return false;
        if (hi !== null && price > hi) return false;
      }
      if (f.onlyWithPrice && price === null) return false;
      if (f.onlyWithPhoto && !(Number(p.photo_count) > 0)) return false;
      if (f.onlyWithBarcode && !((p.barcodes || []).length > 0)) return false;
      if (f.missingPrice && price !== null) return false;     // «без цены / фото / штрих-кода» — что надо дозаполнить (ссылки из подсказок помощника)
      if (f.missingPhoto && Number(p.photo_count) > 0) return false;
      if (f.missingBarcode && (p.barcodes || []).length > 0) return false;
      if (f.fewPhotos && !hasFewPhotos(p)) return false;      // «мало фото» — что стоит доснять с телефона
      return true;
    });
  }

  function collator(lang) {
    try { return new Intl.Collator(lang || "ru", { sensitivity: "base", numeric: true }); } catch (e) { return { compare: function (a, b) { return a < b ? -1 : a > b ? 1 : 0; } }; }
  }

  /** Варианты для чипов и чекбоксов: [{value, count}] — больше товаров выше, при равенстве по алфавиту. */
  function facetCounts(items, f, field, skipName, lang) {
    var counts = {};
    filterProducts(items, f, skipName).forEach(function (p) { var v = p[field] || ""; counts[v] = (counts[v] || 0) + 1; });
    var c = collator(lang);
    return Object.keys(counts).map(function (v) { return { value: v, count: counts[v] }; })
      .sort(function (a, b) { return b.count - a.count || c.compare(a.value, b.value); });
  }
  function facets(items, f, lang) {
    var prices = filterProducts(items, f, "price").map(function (p) { return num(p.expected_price); }).filter(function (v) { return v !== null; });
    return {
      categories: facetCounts(items, f, "category", "categories", lang),
      brands: facetCounts(items, f, "brand", "brands", lang),
      price: prices.length ? { min: Math.min.apply(null, prices), max: Math.max.apply(null, prices) } : null,
      total: filterProducts(items, f).length
    };
  }

  /** Сортировка копии списка: name | price_asc | price_desc | new (порядок как пришёл с сервера). Товары без цены всегда в конце. */
  function sortProducts(items, mode, lang) {
    var c = collator(lang);
    var indexed = (items || []).map(function (p, i) { return { p: p, i: i }; });
    indexed.sort(function (a, b) {
      var pa = num(a.p.expected_price), pb = num(b.p.expected_price), r = 0;
      if (mode === "name") r = c.compare(a.p.name || "", b.p.name || "");
      else if (mode === "price_asc" || mode === "price_desc") {
        if (pa === null || pb === null) return pa === pb ? a.i - b.i : (pa === null ? 1 : -1);
        r = mode === "price_asc" ? pa - pb : pb - pa;
      }
      return r || a.i - b.i;
    });
    return indexed.map(function (x) { return x.p; });
  }

  /** Разделы списка: by = "catgroup" | "category" | "brand" | "none". Группы категорий — в своём порядке, остальное по алфавиту, «без значения» — последним.
      Внутри раздела порядок сохраняется. own — группы своих категорий ({категория: код}). */
  function groupProducts(items, by, lang, own) {
    if (by === "catgroup") {
      return GROUP_CODES.concat("").map(function (code) {
        return { key: code, items: (items || []).filter(function (p) { return groupOf(p.category, own) === code; }) };
      }).filter(function (g) { return g.items.length; });
    }
    if (by !== "category" && by !== "brand") return [{ key: "", items: (items || []).slice() }];
    var map = {}, keys = [];
    (items || []).forEach(function (p) {
      var k = p[by] || "";
      if (!(k in map)) { map[k] = []; keys.push(k); }
      map[k].push(p);
    });
    var c = collator(lang);
    keys.sort(function (a, b) { return a === "" ? 1 : b === "" ? -1 : c.compare(a, b); });
    return keys.map(function (k) { return { key: k, items: map[k] }; });
  }

  /** Сколько фильтров включено (для значка «Фильтры (3)»). Строка поиска не считается. */
  function activeCount(f) {
    f = Object.assign(emptyFilters(), f || {});
    return (f.categories.length ? 1 : 0) + (f.brands.length ? 1 : 0) + ((num(f.priceMin) !== null || num(f.priceMax) !== null) ? 1 : 0)
      + (f.onlyWithPrice ? 1 : 0) + (f.onlyWithPhoto ? 1 : 0) + (f.onlyWithBarcode ? 1 : 0)
      + (f.missingPrice ? 1 : 0) + (f.missingPhoto ? 1 : 0) + (f.missingBarcode ? 1 : 0) + (f.fewPhotos ? 1 : 0);
  }

  /** Фильтр «без …» из адреса страницы «Товары» (?missing=photo | price | barcode | few_photos) -> имя поля фильтра или "" (остальное — мусор). */
  var MISSING = { photo: "missingPhoto", price: "missingPrice", barcode: "missingBarcode", few_photos: "fewPhotos" };
  function missingFromSearch(search) {
    var v;
    try { v = new URLSearchParams(search || "").get("missing"); } catch (e) { return ""; }
    return v && Object.prototype.hasOwnProperty.call(MISSING, v) ? MISSING[v] : "";
  }

  return { norm: norm, emptyFilters: emptyFilters, filterProducts: filterProducts, facets: facets, sortProducts: sortProducts, groupProducts: groupProducts, activeCount: activeCount, missingFromSearch: missingFromSearch,
    referenceCount: referenceCount, hasFewPhotos: hasFewPhotos, photoCounts: photoCounts, FEW_PHOTOS: FEW_PHOTOS,
    CATEGORY_GROUPS: CATEGORY_GROUPS, GROUP_CODES: GROUP_CODES, groupOf: groupOf, isOwnCategory: isOwnCategory, categoryTree: categoryTree, ownCategories: ownCategories };
});
