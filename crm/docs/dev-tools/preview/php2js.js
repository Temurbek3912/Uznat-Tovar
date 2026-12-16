'use strict';
/**
 * Превращает PHP-шаблон (views проекта) в JavaScript-функцию, чтобы можно было отрисовать страницы
 * БЕЗ PHP — для просмотра интерфейса в браузере (Playwright) и автоматической проверки вёрстки.
 *
 * Это не полноценный PHP: поддержано ровно то подмножество, которое используют шаблоны проекта
 * (переменные, массивы, if/foreach в обычном и альтернативном синтаксисе, замыкания, стрелочные
 * функции, приведения типов, isset/empty/unset, интерполяция в двойных кавычках, `?:`/`??`).
 * Незнакомая конструкция даёт понятную ошибку, а не молчаливо неверный результат.
 */

const CAST_TYPES = { int: '+', integer: '+', float: '+', double: '+', bool: '!!', boolean: '!!', string: "''+" };
const END_KEYWORDS = new Set(['endif', 'endforeach', 'endfor', 'endwhile', 'endswitch']);
const OPS = ['===', '!==', '<=>', '??=', '**=', '...', '?->', '==', '!=', '<>', '<=', '>=', '&&', '||', '??', '->', '=>', '::',
  '++', '--', '+=', '-=', '*=', '/=', '.=', '%=', '**', '<<', '>>'];

function tokenize(src) {
  const toks = [];
  let i = 0;
  const n = src.length;
  while (i < n) {
    const c = src[i];
    if (/\s/.test(c)) { i++; continue; }
    if ((c === '/' && src[i + 1] === '/') || c === '#') {
      while (i < n && src[i] !== '\n') i++;
      continue;
    }
    if (c === '/' && src[i + 1] === '*') {
      const j = src.indexOf('*/', i + 2);
      i = j === -1 ? n : j + 2;
      continue;
    }
    if (c === "'") {
      let j = i + 1, out = '';
      while (j < n && src[j] !== "'") {
        if (src[j] === '\\' && (src[j + 1] === "'" || src[j + 1] === '\\')) { out += src[j + 1]; j += 2; continue; }
        out += src[j++];
      }
      toks.push({ t: 'str', v: out });
      i = j + 1;
      continue;
    }
    if (c === '"') {
      let j = i + 1, depth = 0;
      while (j < n) {
        if (src[j] === '\\') { j += 2; continue; }
        if (src[j] === '{' && src[j + 1] === '$') depth++;
        if (src[j] === '}' && depth > 0) depth--;
        if (src[j] === '"' && depth === 0) break;
        j++;
      }
      toks.push({ t: 'dstr', v: src.slice(i + 1, j) });
      i = j + 1;
      continue;
    }
    if (c === '$' && /[A-Za-z_]/.test(src[i + 1] || '')) {
      let j = i + 1;
      while (j < n && /[A-Za-z0-9_]/.test(src[j])) j++;
      toks.push({ t: 'var', v: src.slice(i, j) });
      i = j;
      continue;
    }
    if (/[0-9]/.test(c)) {
      const m = /^[0-9]+(\.[0-9]+)?([eE][+-]?[0-9]+)?/.exec(src.slice(i));
      toks.push({ t: 'num', v: m[0] });
      i += m[0].length;
      continue;
    }
    if (/[A-Za-z_\\]/.test(c)) {
      let j = i;
      while (j < n && /[A-Za-z0-9_\\]/.test(src[j])) j++;
      toks.push({ t: 'id', v: src.slice(i, j) });
      i = j;
      continue;
    }
    let matched = null;
    for (const op of OPS) if (src.startsWith(op, i)) { matched = op; break; }
    if (!matched) matched = c;
    toks.push({ t: 'op', v: matched });
    i += matched.length;
  }
  return toks;
}

/** Группирует скобки в дерево: (…) […] {…} становятся узлами {t:'grp', open, items}. */
function group(tokens) {
  const root = [];
  const stack = [{ items: root }];
  const close = { ')': '(', ']': '[', '}': '{' };
  for (const tk of tokens) {
    if (tk.t === 'op' && (tk.v === '(' || tk.v === '[' || tk.v === '{')) {
      const g = { t: 'grp', open: tk.v, items: [] };
      stack[stack.length - 1].items.push(g);
      stack.push(g);
    } else if (tk.t === 'op' && close[tk.v]) {
      if (stack.length === 1) throw new Error('Лишняя закрывающая скобка ' + tk.v);
      stack.pop();
    } else {
      stack[stack.length - 1].items.push(tk);
    }
  }
  if (stack.length !== 1) throw new Error('Не закрыта скобка ' + stack[stack.length - 1].open);
  return root;
}

const isT = (tk, t, v) => tk && tk.t === t && (v === undefined || tk.v === v);
const lastSeg = (id) => id.replace(/^\\+/, '').split('\\').pop();

/** Режет список токенов по верхнеуровневому разделителю (по умолчанию — запятая). */
function splitTop(items, sep = ',') {
  const parts = [[]];
  for (const tk of items) {
    if (tk.t === 'op' && tk.v === sep) parts.push([]);
    else parts[parts.length - 1].push(tk);
  }
  return parts.filter((p) => p.length);
}

function interpolate(raw) {
  const parts = [];
  let buf = '';
  let i = 0;
  const flush = () => { if (buf) { parts.push(JSON.stringify(buf)); buf = ''; } };
  while (i < raw.length) {
    const c = raw[i];
    if (c === '\\') {
      const nx = raw[i + 1];
      const map = { n: '\n', t: '\t', r: '\r', '"': '"', '\\': '\\', $: '$' };
      buf += nx in map ? map[nx] : '\\' + nx;
      i += 2;
      continue;
    }
    if (c === '{' && raw[i + 1] === '$') {
      let depth = 1, j = i + 1;
      while (j < raw.length && depth > 0) {
        j++;
        if (raw[j] === '{') depth++;
        if (raw[j] === '}') depth--;
      }
      flush();
      parts.push('__s(' + emit(group(tokenize(raw.slice(i + 1, j)))) + ')');
      i = j + 1;
      continue;
    }
    if (c === '$' && /[A-Za-z_]/.test(raw[i + 1] || '')) {
      let j = i + 1;
      while (j < raw.length && /[A-Za-z0-9_]/.test(raw[j])) j++;
      flush();
      parts.push('__s(' + raw.slice(i, j) + ')');
      i = j;
      continue;
    }
    buf += c;
    i++;
  }
  flush();
  return parts.length ? '(' + parts.join(' + ') + ')' : '""';
}

function stripParamTypes(items) {
  // (string $a, ?int $b = 5) -> ($a, $b = 5)
  const out = [];
  for (const part of splitTop(items)) {
    const kept = [];
    for (let k = 0; k < part.length; k++) {
      const tk = part[k];
      const nxt = part[k + 1];
      if ((tk.t === 'id' || (tk.t === 'op' && tk.v === '?')) && (nxt && (nxt.t === 'var' || (nxt.t === 'id') || (nxt.t === 'op' && nxt.v === '&')))) continue;
      if (tk.t === 'op' && tk.v === '&') continue;
      kept.push(tk);
    }
    out.push(emit(kept));
  }
  return out.join(', ');
}

function emit(items) {
  let out = '';
  let prev = null;
  let overridePrev;
  for (let k = 0; k < items.length; k++) {
    const tk = items[k];
    const nxt = items[k + 1];
    const add = (s) => { out += s + ' '; };

    if (tk.t === 'str') { add(JSON.stringify(tk.v)); }
    else if (tk.t === 'dstr') { add(interpolate(tk.v)); }
    else if (tk.t === 'var' || tk.t === 'num') { add(tk.v); }
    else if (tk.t === 'id') {
      const lower = tk.v.toLowerCase();
      if (lower === 'true' || lower === 'false' || lower === 'null') add(lower);
      else if (lower === 'and') add('&&');
      else if (lower === 'or') add('||');
      else if (lower === 'new') add('new');
      else if (lower === 'echo' || lower === 'print') {
        let j = k + 1;
        while (j < items.length && !isT(items[j], 'op', ';')) j++;
        add('__out(__s(' + emit(items.slice(k + 1, j)) + '))');
        k = j - 1;
      }
      else if ((lower === 'isset' || lower === 'empty') && nxt && nxt.t === 'grp' && nxt.open === '(') {
        add('__' + lower + '(() => (' + emit(nxt.items) + '))');
        k++;
      }
      else if (lower === 'unset' && nxt && nxt.t === 'grp' && nxt.open === '(') {
        add('delete ' + emit(nxt.items));
        k++;
      }
      else if (lower === 'use' && (prev === null || isT(prev, 'op', ';') || isT(prev, 'grp'))) {
        while (k < items.length && !isT(items[k], 'op', ';')) k++;   // use Namespace\Class; — не нужен
        overridePrev = items[k] || null;                              // «предыдущий» токен — это `;`
      }
      else if (lower === 'function' && nxt && nxt.t === 'grp' && nxt.open === '(') {
        let j = k + 2;
        let params = stripParamTypes(nxt.items);
        if (isT(items[j], 'id', 'use') && items[j + 1] && items[j + 1].t === 'grp') j += 2;   // use ($path)
        if (isT(items[j], 'op', ':')) { while (items[j] && !(items[j].t === 'grp' && items[j].open === '{')) j++; } // : string
        add('function (' + params + ')');
        k = j - 1;
      }
      else if (lower === 'fn' && nxt && nxt.t === 'grp' && nxt.open === '(') {
        add('(' + stripParamTypes(nxt.items) + ')');
        k++;
      }
      else if ((lower === 'if' || lower === 'elseif' || lower === 'while' || lower === 'for' || lower === 'foreach' || lower === 'switch')
               && nxt && nxt.t === 'grp' && nxt.open === '(') {
        const alt = isT(items[k + 2], 'op', ':');
        const head = lower === 'elseif' ? (alt ? '} else if' : 'else if') : lower;
        if (lower === 'foreach') {
          const sides = [[], []];
          let side = 0;
          for (const t2 of nxt.items) {
            if (side === 0 && isT(t2, 'id', 'as')) { side = 1; continue; }
            sides[side].push(t2);
          }
          const target = sides[1].filter((t2) => !isT(t2, 'op', '&'));
          const pair = splitTop(target, '=>');
          if (pair.length === 2) add('for (const [' + emit(pair[0]) + ', ' + emit(pair[1]) + '] of __pairs(' + emit(sides[0]) + '))');
          else add('for (const ' + emit(target) + ' of __iter(' + emit(sides[0]) + '))');
        } else {
          add(head + ' (' + emit(nxt.items) + ')');
        }
        k++;
        if (alt) { add('{'); k++; }
      }
      else if (lower === 'else' && isT(nxt, 'op', ':')) { add('} else {'); k++; }
      else if (END_KEYWORDS.has(lower)) {
        add('}');
        if (isT(nxt, 'op', ';')) k++;
      }
      else if (lower === 'else' && isT(nxt, 'id', 'if')) { add('else'); }
      else { add(lastSeg(tk.v)); }
    }
    else if (tk.t === 'grp') {
      if (tk.open === '(') {
        const castKind = tk.items.length === 1 && tk.items[0].t === 'id' ? CAST_TYPES[tk.items[0].v.toLowerCase()] : undefined;
        const afterValue = prev && (prev.t === 'var' || prev.t === 'id' || prev.t === 'grp' || prev.t === 'str' || prev.t === 'num');
        if (castKind !== undefined && !afterValue) add(castKind);
        else out = out.replace(/\s+$/, '') + ' (' + emit(tk.items) + ') ';
      } else if (tk.open === '[') {
        const afterValue = prev && (prev.t === 'var' || (prev.t === 'id' && !/^(return|echo|print|in|as|and|or)$/i.test(prev.v))
                                    || prev.t === 'grp' || prev.t === 'str' || prev.t === 'dstr');
        if (afterValue) {
          out = out.replace(/\s+$/, '') + '[' + emit(tk.items) + '] ';
        } else {
          const entries = splitTop(tk.items);
          const hasKeys = entries.some((e) => e.some((t2) => isT(t2, 'op', '=>')));
          if (hasKeys) {
            let auto = 0;
            const body = entries.map((e) => {
              const pair = splitTop(e, '=>');
              if (pair.length === 2) return '[' + emit(pair[0]) + ']: ' + emit(pair[1]);
              return '[' + (auto++) + ']: ' + emit(e);
            });
            add('{' + body.join(', ') + '}');
          } else {
            add('[' + entries.map((e) => emit(e)).join(', ') + ']');
          }
        }
      } else {
        add('{ ' + emit(tk.items) + ' }');
      }
    }
    else if (tk.t === 'op') {
      const v = tk.v;
      if (v === '.') add('+');
      else if (v === '.=') add('+=');
      else if (v === '->') out = out.replace(/\s+$/, '') + '.';
      else if (v === '?->') out = out.replace(/\s+$/, '') + '?.';
      else if (v === '::') out = out.replace(/\s+$/, '') + '.';
      else if (v === '<>') add('!=');
      else if (v === '?' && isT(nxt, 'op', ':')) { add('||'); k++; }
      else if (v === ';') { out = out.replace(/\s+$/, '') + ';\n'; }
      else if (v === '&' && prev && prev.t === 'op') { /* ссылка в foreach — пропускаем */ }
      else add(v);
    }
    prev = overridePrev !== undefined ? overridePrev : tk;
    overridePrev = undefined;
  }
  return out;
}

/** Превращает весь шаблон (HTML + <?php ?> + <?= ?>) в тело JS-функции. */
function compileTemplate(source, name = 'template') {
  let body = '';
  const re = /<\?(php|=)([\s\S]*?)\?>(\r?\n)?/g;
  let last = 0, m;
  while ((m = re.exec(source))) {
    const html = source.slice(last, m.index);
    if (html) body += '__out(' + JSON.stringify(html) + ');\n';
    let code = m[2];
    try {
      const js = emit(group(tokenize(code)));
      if (m[1] === '=') body += '__out(__s(' + js.replace(/;\s*$/, '') + '));\n';
      else body += js + '\n;\n';
    } catch (e) {
      const line = source.slice(0, m.index).split('\n').length;
      throw new Error(`${name}:${line}: не удалось разобрать PHP-блок: ${e.message}\n--- блок ---\n${code.trim().slice(0, 300)}`);
    }
    last = m.index + m[0].length;
  }
  const tail = source.slice(last);
  if (tail) body += '__out(' + JSON.stringify(tail) + ');\n';
  return body;
}

module.exports = { compileTemplate, tokenize, group, emit };
