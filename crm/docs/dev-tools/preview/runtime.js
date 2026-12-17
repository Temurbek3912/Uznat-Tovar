'use strict';
const fs = require('fs');
const path = require('path');
const { compileTemplate } = require('./php2js');

// ----------------------------------------------------------------------------- языковые файлы
const ENTRY = /'([A-Za-z0-9_.]+)'\s*=>\s*('(?:[^'\\]|\\.)*'|"(?:[^"\\]|\\.)*")\s*,/g;
function decodePhp(lit) {
  const body = lit.slice(1, -1);
  if (lit[0] === "'") return body.replace(/\\([\\'])/g, '$1');
  return body.replace(/\\(.)/g, (m, c) => ({ n: '\n', t: '\t', '"': '"', '\\': '\\', $: '$' }[c] ?? '\\' + c));
}
function loadLang(root, lang) {
  const src = fs.readFileSync(path.join(root, 'lang', lang + '.php'), 'utf8');
  const out = {};
  let m;
  while ((m = ENTRY.exec(src))) out[m[1]] = decodePhp(m[2]);
  ENTRY.lastIndex = 0;
  return out;
}
function loadIcons(root) {
  const src = fs.readFileSync(path.join(root, 'app/Core/Icon.php'), 'utf8');
  const icons = {};
  const re = /'([a-z0-9-]+)'\s*=>\s*'((?:[^'\\]|\\.)*)'/g;
  let m;
  while ((m = re.exec(src))) icons[m[1]] = m[2].replace(/\\'/g, "'");
  return icons;
}

// ----------------------------------------------------------------------------- данные-«заглушки»
const NAMES = ['Dilnoza Karimova', 'Sardor Yusupov', 'Madina Rakhimova', 'Jasur Tursunov', 'Nigora Abdullayeva', 'Bobur Aliyev', 'Zarina Hasanova'];
const PRODUCTS = ['Платье «Лейла»', 'Блузка шёлковая', 'Юбка миди', 'Костюм классический', 'Пальто шерстяное', 'Шарф кашемировый', 'Брюки палаццо'];
const MONEY = [1250000, 480000, 2300000, 150000, 890000, 3150000, 620000];
const STATUSES = ['active', 'overdue', 'paid', 'active', 'completed', 'overdue'];

function prim(key, i) {
  const k = String(key).toLowerCase();
  const pick = (arr) => arr[i % arr.length];
  if (/^id$|_id$/.test(k)) return i + 1;
  if (/(^|_)count$/.test(k)) return 1 + ((i * 3) % 8);   // до правила «product»: иначе product_count получал название товара (→ NaN)
  if (/full_name|client_name|customer|debtor|owner_name|user_name|staff/.test(k)) return pick(NAMES);
  if (/^name$|model|product|title|label_name/.test(k)) return pick(PRODUCTS);
  if (/phone/.test(k)) return '+998 90 123 45 6' + (i % 10);
  if (/address/.test(k)) return 'Ташкент, Юнусабад, 12-квартал';
  if (/passport/.test(k)) return 'AB 123456' + (i % 10);
  if (/note|comment|description/.test(k)) return i % 2 ? '' : 'Постоянный клиент, предпочитает звонки после 18:00';
  if (/photo|image|logo|avatar/.test(k)) return '';
  if (/email/.test(k)) return 'client' + i + '@example.uz';
  if (/username/.test(k)) return ['nishonova', 'dilnoza', 'sardor'][i % 3];
  if (/^role$/.test(k)) return ['owner', 'manager', 'cashier'][i % 3];
  if (/language|lang/.test(k)) return i % 2 ? 'uz' : 'ru';
  if (/payment_method|method/.test(k)) return ['installment', 'cash', 'card'][i % 3];
  if (/^type$|sale_type/.test(k)) return ['installment', 'cash', 'mixed'][i % 3];
  if (/status|state/.test(k)) return STATUSES[i % STATUSES.length];
  if (/barcode|sku|code|receipt|number|^no$/.test(k)) return /receipt|number/.test(k) ? 'R-' + String(2400 + i) : '200000000' + String(1000 + i) + '5';
  if (/date|_at$|created|updated|due|next_payment|last_/.test(k)) return '2026-10-' + String(3 + ((i * 4) % 24)).padStart(2, '0') + ' 1' + (i % 9) + ':30';
  if (/month/.test(k)) return ['Янв', 'Фев', 'Мар', 'Апр', 'Май', 'Июн'][i % 6];
  if (/percent|pct|margin|share/.test(k)) return 8 + ((i * 7) % 40);
  if (/days|overdue_days/.test(k)) return 3 + ((i * 11) % 38);
  if (/qty|quantity|stock|count|copies|returned|pieces|items_count|num/.test(k)) return 1 + ((i * 3) % 8);
  if (/amount|total|price|cost|sum|debt|remaining|paid|profit|revenue|balance|value|payment|down|installment|income|margin|purchase/.test(k)) return pick(MONEY);
  if (/^is_|^has_|^can_|active|enabled|linked|configured/.test(k)) return i % 3 !== 0;
  if (/url|link|href/.test(k)) return 'https://t.me/MadeInModaClientBot?start=' + (i + 1);
  if (/color|gradient/.test(k)) return '#8f4478';
  if (/size|width|height|offset|limit|page/.test(k)) return 10;
  return undefined;
}
const COLLECTION = /(s|list|rows|items|data|series|labels|values|history|log|payments|sales|clients|products|plans|debtors|categories|users|returns|staff|top\w*|low\w*|recent\w*)$/i;

function mock(pathArr, idx = 0, forceScalar = false) {
  const key = pathArr[pathArr.length - 1] ?? 'value';
  const N = 6;
  const handler = {
    get(_t, k) {
      if (k === '__mock') return true;     // метка «я заглушка» — иначе isMock() не узнаёт прокси
      if (k === Symbol.toPrimitive) {
        return (hint) => {
          const v = prim(key, idx);
          if (hint === 'number') return typeof v === 'number' ? v : (Number(v) || 0);
          return v === undefined ? 'Значение' : String(v);
        };
      }
      if (k === Symbol.iterator) return function* () { for (let i = 0; i < N; i++) yield mock(pathArr.concat('[' + i + ']'), i); };
      if (k === 'length') return N;
      if (typeof k === 'symbol' || k === 'then' || k === 'toJSON') return undefined;
      if (k === 'toString') return () => String(prim(key, idx) ?? 'Значение');
      if (k === 'valueOf') return () => prim(key, idx) ?? 0;
      const sub = pathArr.concat(String(k));
      const p = prim(k, idx);
      if (p !== undefined) return p;
      if (/^\d+$/.test(String(k))) return mock(sub, Number(k));
      return mock(sub, idx, !COLLECTION.test(String(k)));
    },
    has() { return true; },
    ownKeys() { return []; },
    getOwnPropertyDescriptor() { return { configurable: true, enumerable: false }; },
  };
  const target = function () {};
  target.__mock = true;
  return new Proxy(target, { ...handler, apply: () => '' });
}
const isMock = (v) => typeof v === 'function' && v && v.__mock === true;

// ----------------------------------------------------------------------------- PHP-подобные хелперы
const he = (s) => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#039;');
function toStr(v) {
  if (v === null || v === undefined || v === false) return '';
  if (v === true) return '1';
  if (isMock(v)) return String(v);
  if (typeof v === 'object') return '';
  return String(v);
}
function numberFormat(n, dec = 0, dp = '.', ts = ',') {
  const num = Number(isMock(n) ? Number(n) : n) || 0;
  const fixed = Math.abs(num).toFixed(dec);
  let [ip, fp] = fixed.split('.');
  ip = ip.replace(/\B(?=(\d{3})+(?!\d))/g, ts);
  return (num < 0 ? '-' : '') + ip + (fp ? dp + fp : '');
}
function crc32(str) {
  let c, crc = 0xFFFFFFFF;
  const bytes = Buffer.from(str, 'utf8');
  for (const b of bytes) { c = (crc ^ b) & 0xFF; for (let k = 0; k < 8; k++) c = c & 1 ? (c >>> 1) ^ 0xEDB88320 : c >>> 1; crc = (crc >>> 8) ^ c; }
  return (crc ^ 0xFFFFFFFF) >>> 0;
}
function iter(x) {
  if (x === null || x === undefined || x === false) return [];
  if (Array.isArray(x)) return x;
  if (isMock(x)) return [...x];
  if (typeof x === 'object') return Object.values(x);
  return [];
}
function pairs(x) {
  if (Array.isArray(x)) return x.map((v, i) => [i, v]);
  if (isMock(x)) return [...x].map((v, i) => [i, v]);
  if (x && typeof x === 'object') return Object.entries(x);
  return [];
}
function plain(v, depth = 0) {   // для json_encode: моки превращаем в обычные значения
  if (depth > 4) return null;
  if (isMock(v)) { const s = String(v); return isNaN(Number(s)) ? s : Number(s); }
  if (Array.isArray(v)) return v.map((x) => plain(x, depth + 1));
  if (v && typeof v === 'object') return Object.fromEntries(Object.entries(v).map(([k, x]) => [k, plain(x, depth + 1)]));
  return v;
}
const looseEmpty = (v) => v === null || v === undefined || v === false || v === 0 || v === '' || v === '0' || (Array.isArray(v) && v.length === 0)
  || (v && typeof v === 'object' && !isMock(v) && Object.keys(v).length === 0);

function makeEnv(root, ctx) {
  const langs = { ru: loadLang(root, 'ru'), uz: loadLang(root, 'uz') };
  const icons = loadIcons(root);
  const missing = new Set();

  const t = (key, params = {}) => {
    let s = langs[ctx.lang][key] ?? langs.ru[key];
    if (s === undefined) { missing.add('t:' + key); return key; }
    for (const [k, v] of Object.entries(params || {})) s = s.split('{' + k + '}').join(toStr(v));
    return s;
  };
  const View = {
    e: (v) => he(toStr(v)),
    data: (id, d) => '<script type="application/json" id="' + he(toStr(id)) + '">' + (JSON.stringify(plain(d)) ?? 'null').replace(/</g, '\\u003C').replace(/&/g, '\\u0026') + '</script>',
    emptyState: (icon, text, href = null, label = null, hint = null) => '<div class="empty-state"><div class="empty-icon">' + Icon.svg(icon) + '</div><p class="empty-title">' + he(toStr(text)) + '</p>'
      + (hint ? '<p class="empty-hint">' + he(toStr(hint)) + '</p>' : '')
      + (href != null && label != null ? '<a class="btn btn-primary" href="' + he(toStr(href)) + '">' + Icon.svg('plus') + ' ' + he(toStr(label)) + '</a>' : '') + '</div>',
    moneyInput: (v, blankZero = false) => { const n = Number(isMock(v) ? Number(v) : v) || 0; return blankZero && Math.abs(n) < 0.005 ? '' : numberFormat(n, Math.abs(n - Math.round(n)) >= 0.005 ? 2 : 0, ',', ' '); },
    money: (v) => numberFormat(v, 0, '.', ' ') + ' ' + t('common.currency'),
    initials: (name, count = 1) => {
      const words = toStr(name).trim().split(/\s+/).filter(Boolean).slice(0, count);
      const l = words.map((w) => [...w][0].toUpperCase()).join('');
      return l || '?';
    },
    avatarGradient: (seed) => {
      const pal = [['#8f4478', '#5c2350'], ['#4c7188', '#2e4a5c'], ['#b9783a', '#8a5726'], ['#4f7d5f', '#2f5540'], ['#a45a53', '#7a3c37'], ['#6d6088', '#443b5c']];
      const [from, to] = pal[crc32(toStr(seed)) % pal.length];
      return `linear-gradient(145deg, ${from} 0%, ${to} 100%)`;
    },
    delta: (cur, prev) => {
      cur = Number(cur); prev = Number(prev);
      if (!prev) return null;
      const pct = Math.round(((cur - prev) / prev) * 100);
      if (pct === 0) return `<span style="font-size:12px; color:var(--ink-secondary);">${t('delta.same')}</span>`;
      const tone = pct > 0 ? 'success' : 'danger';
      return `<span style="font-size:12px; color:var(--${tone});">${pct > 0 ? '↑' : '↓'} ${t('delta.vs_prev', { pct: Math.abs(pct) })}</span>`;
    },
  };
  const Icon = {
    svg: (name, cls = '', sw = 0) => {
      const body = icons[name] ?? icons.sparkle;
      const c = cls ? ` class="${he(cls)}"` : '';
      return `<svg${c} viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="${sw > 0 ? sw : 1.8}" stroke-linecap="round" stroke-linejoin="round" xmlns="http://www.w3.org/2000/svg">${body}</svg>`;
    },
  };
  const Csrf = { field: () => '<input type="hidden" name="_csrf" value="preview-token">', token: () => 'preview-token' };
  // Матрица прав — из app/Core/Permissions.php (как в PHP: Auth::can → Permissions::allows).
  const permSrc = fs.existsSync(path.join(root, 'app/Core/Permissions.php')) ? fs.readFileSync(path.join(root, 'app/Core/Permissions.php'), 'utf8') : '';
  const matrix = {};
  for (const m of permSrc.matchAll(/'([a-z_.]+)'\s*=>\s*\[([^\]]*)\]/g)) matrix[m[1]] = [...m[2].matchAll(/'(\w+)'/g)].map((x) => x[1]);
  const Auth = {
    role: () => ctx.role, fullName: () => ctx.userName, check: () => true, userId: () => 1, branchId: () => 1,
    can: (ability) => ctx.role != null && (matrix[ability] || []).includes(ctx.role),
    idleTimeoutSeconds: () => 1800,
  };
  const I18n = {
    AVAILABLE: { ru: 'Русский', uz: "O'zbekcha" }, DEFAULT: 'ru',
    lang: () => ctx.lang, normalize: (x) => (x === 'ru' || x === 'uz' ? x : 'ru'), t,
  };

  const fns = {
    t, View, Icon, Csrf, Auth, I18n,
    htmlspecialchars: (s) => he(toStr(s)),
    addslashes: (s) => toStr(s).replace(/([\\'"])/g, '\\$1'),
    json_encode: (v) => (JSON.stringify(plain(v)) ?? 'null').replace(/\//g, '\\/'),
    count: (a) => (isMock(a) ? 6 : Array.isArray(a) ? a.length : a && typeof a === 'object' ? Object.keys(a).length : 0),
    in_array: (n, arr) => iter(arr).some((x) => toStr(x) === toStr(n)),
    date: (fmt, ts) => {
      const d = ts ? new Date(ts * 1000) : new Date('2026-10-09T10:30:00');
      const p = (x, n = 2) => String(x).padStart(n, '0');
      const map = { Y: d.getFullYear(), m: p(d.getMonth() + 1), d: p(d.getDate()), G: d.getHours(), H: p(d.getHours()), i: p(d.getMinutes()), s: p(d.getSeconds()), j: d.getDate(), n: d.getMonth() + 1, N: d.getDay() || 7 };
      return String(fmt).replace(/[YmdGHisjnN]/g, (c) => map[c]);
    },
    number_format: numberFormat,
    strval: (x) => toStr(x),
    rawurlencode: (s) => encodeURIComponent(toStr(s)),
    urlencode: (s) => encodeURIComponent(toStr(s)).replace(/%20/g, '+'),
    http_build_query: (a) => pairs(a).map(([k, v]) => encodeURIComponent(k) + '=' + encodeURIComponent(toStr(v)).replace(/%20/g, '+')).join('&'),
    array_merge: (...arrs) => arrs.some((a) => Array.isArray(a)) && arrs.every((a) => Array.isArray(a)) ? [].concat(...arrs) : Object.assign({}, ...arrs.map((a) => Object.fromEntries(pairs(a)))),
    strtotime: (s) => { const d = new Date(String(toStr(s)).replace(' ', 'T')); return isNaN(d) ? Math.floor(Date.now() / 1000) : Math.floor(d.getTime() / 1000); },
    preg_replace: (re, rep, s) => { const m = String(re).match(/^\/(.*)\/([a-z]*)$/s); if (!m) return toStr(s); return toStr(s).replace(new RegExp(m[1], 'g' + m[2].replace(/[^imsu]/g, '')), rep); },
    JSON_UNESCAPED_UNICODE: 256,
    str_starts_with: (h, n) => toStr(h).startsWith(toStr(n)),
    trim: (s) => toStr(s).trim(),
  // Строковые функции, на которых layout.php строит заголовок вкладки из <h1> страницы (семантика PHP: strpos → false, если не найдено).
  strpos: (h, n, o) => { const i = toStr(h).indexOf(toStr(n), o || 0); return i < 0 ? false : i; },
  substr: (s, a, l) => { s = toStr(s); if (a < 0) a = Math.max(0, s.length + a); return l === undefined || l === null ? s.slice(a) : (l >= 0 ? s.slice(a, a + l) : s.slice(a, s.length + l)); },
  strip_tags: (s) => toStr(s).replace(/<[^>]*>/g, ''),
  html_entity_decode: (s) => toStr(s).replace(/&quot;/g, '"').replace(/&#0*39;|&#x0*27;/g, "'").replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&amp;/g, '&'),
    explode: (d, s) => toStr(s).split(d),
    implode: (g, a) => iter(a).map(toStr).join(g),
    nl2br: (s) => toStr(s).replace(/\n/g, '<br>\n'),
    ctype_digit: (s) => /^\d+$/.test(toStr(s)),
    parse_url: (u, comp) => { try { return comp === 6 ? new URL(u, 'http://x').pathname : new URL(u, 'http://x').href; } catch { return '/'; } },
    array_sum: (a) => iter(a).reduce((s, x) => s + (Number(isMock(x) ? Number(x) : x) || 0), 0),
    array_column: (a, k) => iter(a).map((r) => r[k]),
    array_filter: (a, f) => iter(a).filter((x) => (f ? f(x) : !looseEmpty(x))),
    array_map: (f, a) => iter(a).map((x) => (typeof f === 'string' ? fns[f] : f)(x)),
    array_keys: (a) => pairs(a).map(([k]) => k),
    array_slice: (a, o, l) => iter(a).slice(o, l === undefined ? undefined : o + l),
    max: (...a) => Math.max(...a.flat().map(Number)), min: (...a) => Math.min(...a.flat().map(Number)),
    round: (n, d = 0) => { const f = 10 ** d; return Math.round(Number(n) * f) / f; },
    floor: Math.floor, ceil: Math.ceil, abs: Math.abs, intval: (x) => parseInt(toStr(x), 10) || 0,
    strlen: (s) => toStr(s).length, mb_strlen: (s) => [...toStr(s)].length,
    mb_strtoupper: (s) => toStr(s).toUpperCase(), strtoupper: (s) => toStr(s).toUpperCase(), strtolower: (s) => toStr(s).toLowerCase(),
    mb_substr: (s, a, l) => [...toStr(s)].slice(a, l === undefined ? undefined : a + l).join(''),
    ucfirst: (s) => { s = toStr(s); return s.charAt(0).toUpperCase() + s.slice(1); },
    str_replace: (a, b, s) => toStr(s).split(toStr(a)).join(toStr(b)),
    sprintf: (f, ...a) => { let i = 0; return String(f).replace(/%[sd]/g, () => toStr(a[i++])); },
    is_array: (x) => Array.isArray(x) || isMock(x), is_numeric: (x) => !isNaN(Number(toStr(x))) && toStr(x) !== '',
    PHP_URL_PATH: 6, ENT_QUOTES: 3, PHP_EOL: '\n',
    __s: toStr, __iter: iter, __pairs: pairs,
    __isset: (f) => { try { const v = f(); return v !== null && v !== undefined; } catch { return false; } },
    __empty: (f) => { try { return looseEmpty(f()); } catch { return true; } },
  };
  return { fns, missing, t, langs };
}

// ----------------------------------------------------------------------------- рендер шаблонов
function scopeProxy(vars, fns, missingVars) {
  return new Proxy(vars, {
    // `__out` и `__scope` — параметры функции шаблона: их прокси перехватывать нельзя.
    has(_t, k) { return typeof k === 'string' && k !== '__out' && k !== '__scope'; },
    get(t, k) {
      if (typeof k === 'symbol') return undefined;
      if (k in t) return t[k];
      if (k in fns) return fns[k];
      if (k.startsWith('$')) { missingVars.add(k); return undefined; }
      if (k in globalThis) return globalThis[k];
      // неизвестная «функция»: не падаем, но запоминаем
      missingVars.add('fn:' + k);
      return () => '';
    },
    set(t, k, v) { t[k] = v; return true; },
    deleteProperty(t, k) { delete t[k]; return true; },
  });
}

function docblockVars(src) {
  const out = [];
  const re = /@var\s+([^\s]+)\s+\$(\w+)/g;
  let m;
  while ((m = re.exec(src))) out.push({ type: m[1], name: m[2] });
  return out;
}
function defaultFor(name, type) {
  const n = name.toLowerCase();
  if (/^errors?$/.test(n)) return n === 'error' ? null : [];
  if (n === 'old') return {};
  if (/^q$|query|search/.test(n)) return '';
  if (/filter/.test(n)) return 'all';
  if (/^from$|prevfrom/i.test(name)) return '2026-10-01';
  if (/^to$|prevto/i.test(name)) return '2026-10-31';
  if (n === 'copies') return 4;
  // «Новая продажа» из карточки клиента (?client=ID) — в обычном открытии страницы клиента нет.
  if (/^initial/i.test(name)) return null;
  if (/^is[A-Z]/.test(name) || type === 'bool') return true;
  if (type === 'int') return 1;
  if (type === 'float') return 1250000;
  if (type === 'string') return '';
  if (/string\|null|null\|string/.test(type)) return null;
  return mock([name]);
}

function renderPage(root, spec, env, ctx) {
  const missingVars = new Set();
  const inline = (src, dir, depth = 0) => src.replace(/<\?php\s+require\s+__DIR__\s*\.\s*'([^']+)'\s*;\s*\?>/g, (m, rel) => {
    if (depth > 3) return '';
    const file = path.join(dir, rel);
    return inline(fs.readFileSync(file, 'utf8'), path.dirname(file), depth + 1);
  });
  const read = (rel) => {
    const file = path.join(root, 'app/Views', rel + '.php');
    return inline(fs.readFileSync(file, 'utf8'), path.dirname(file));
  };
  const viewSrc = read(spec.tpl);
  const vars = {};
  for (const { type, name } of docblockVars(viewSrc)) vars['$' + name] = defaultFor(name, type);
  for (const [k, v] of Object.entries(spec.vars || {})) vars['$' + k] = v;
  vars.$_SESSION = { ...(spec.session || {}) };
  vars.$_SERVER = { REQUEST_URI: spec.uri || '/' + spec.tpl.split('/')[0] };
  vars.$_GET = {}; vars.$_POST = {};

  const scope = scopeProxy(vars, env.fns, missingVars);
  const run = (src, name) => {
    const body = compileTemplate(src, name);
    const out = [];
    const fn = new Function('__scope', '__out', 'with (__scope) {\n' + body + '\n}');
    fn(scope, (s) => out.push(s));
    return out.join('');
  };
  const content = run(viewSrc, spec.tpl);
  if (spec.noLayout) return { html: content, missingVars };
  vars.$content = content;
  const html = run(read('layout'), 'layout');
  return { html, missingVars };
}

module.exports = { makeEnv, renderPage, mock, docblockVars };
