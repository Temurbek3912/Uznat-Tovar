// Измерения для этапа 7.15 (ими пользуется browser_test.mjs): контраст текста, область нажатия, обрезанные подписи.
//
// Контраст — по настоящему фону: текст на странице делается прозрачным, снимается скриншот и из него берутся точки
//   под буквами. Поэтому градиенты, фото, полупрозрачные слои и тени учитываются сами. Цвет текста — вычисленный
//   (с учётом opacity всех родителей). Норма: 4.5:1, для крупного текста (≥ 24 px или ≥ 18.66 px жирного) — 3:1.
//   Неактивные элементы (disabled) не считаются — так же, как в WCAG.
// Область нажатия — не размер рамки, а то, куда действительно можно попасть: от центра элемента в четыре стороны
//   идём по точкам, пока elementFromPoint попадает в него (или в его label). Так считаются и увеличенные ::after,
//   и случай, когда элемент закрыт другим.
// Скрипты страницы с eval запрещены CSP — здесь только page.evaluate, он CSP не нарушает.

const HIDE_TEXT = '*, *::before, *::after, ::placeholder { -webkit-text-fill-color: transparent !important; text-shadow: none !important;'
  + ' caret-color: transparent !important; transition: none !important; animation: none !important; }';

/** Весь экран без прокрутки: окно по высоте страницы, чтобы закреплённые панели стояли внизу, а не поверх текста. */
async function tall(page, fn) {
  const vp = page.viewportSize();
  const h = await page.evaluate(() => Math.max(document.documentElement.scrollHeight, document.body.scrollHeight));
  const height = Math.min(6000, Math.max(vp.height, h));
  if (height !== vp.height) { await page.setViewportSize({ width: vp.width, height }); }
  await page.waitForTimeout(60);
  try { return await fn(); } finally { if (height !== vp.height) { await page.setViewportSize(vp); } }
}

/** Текст, у которого контраст с настоящим фоном ниже нормы. `lab` — пустая вкладка для разбора скриншота. */
export async function lowContrast(page, lab) {
  return tall(page, async () => {
    const style = await page.addStyleTag({ content: '*, *::before, *::after { transition: none !important; animation: none !important; }' });
    await page.waitForTimeout(60);
    const texts = await page.evaluate(() => {
      const out = [];
      const parse = (c) => {
        const m = /rgba?\(([^)]+)\)/.exec(c);
        if (m) { const p = m[1].split(/[\s,/]+/).map(Number); return [p[0], p[1], p[2], p.length > 3 ? p[3] : 1]; }
        const s = /color\(srgb ([^)]+)\)/.exec(c);
        if (s) { const p = s[1].split(/[\s/]+/).map(Number); return [p[0] * 255, p[1] * 255, p[2] * 255, p.length > 3 ? p[3] : 1]; }
        return null;
      };
      const alpha = (el) => { let a = 1; for (let e = el; e; e = e.parentElement) { a *= Number(getComputedStyle(e).opacity); } return a; };
      // Видимая часть: то, что не срезано прокруткой, `overflow: hidden` или `clip` (так прячут подписи для
      // скринридеров). Без этого аудит мерил бы строки, уехавшие из списка, по цветам того, что нарисовано на их месте.
      const clipOf = (el) => {
        let x1 = 0, y1 = 0, x2 = innerWidth, y2 = innerHeight;
        for (let p = el; p && p.nodeType === 1; p = p.parentElement) {
          const st = getComputedStyle(p);
          if (st.overflowX === 'visible' && st.overflowY === 'visible' && st.clipPath === 'none' && (!st.clip || st.clip === 'auto')) { continue; }
          const r = p.getBoundingClientRect();
          x1 = Math.max(x1, r.left); y1 = Math.max(y1, r.top);
          x2 = Math.min(x2, r.right); y2 = Math.min(y2, r.bottom);
          if (st.position === 'fixed') { break; }
        }
        return [x1, y1, x2, y2];
      };
      const name = (el) => {
        const cls = typeof el.className === 'string' && el.className ? '.' + el.className.trim().split(/\s+/).slice(0, 2).join('.') : '';
        const up = el.parentElement;
        const pc = up && typeof up.className === 'string' && up.className ? up.tagName.toLowerCase() + '.' + up.className.trim().split(/\s+/)[0] + ' > ' : '';
        return pc + el.tagName.toLowerCase() + cls;
      };
      const add = (el, rects, text, style, at) => {
        if (el.closest('[disabled], [aria-disabled=true], fieldset[disabled], option')) { return; }
        const color = parse(style.color);
        if (!color) { out.push({ who: name(el), text, error: style.color }); return; }
        const size = parseFloat(style.fontSize);
        const bold = Number(style.fontWeight) >= 700;
        const a = color[3] * alpha(el);
        if (a < 0.05) { return; }
        const boxes = [];
        const [cx1, cy1, cx2, cy2] = clipOf(at);
        for (const r of rects) {
          const x = Math.max(r.left, cx1, 0);
          const y = Math.max(r.top, cy1, 0);
          const w = Math.min(r.right, cx2, innerWidth) - x;
          const h = Math.min(r.bottom, cy2, innerHeight) - y;
          if (w < 2 || h < 2) { continue; }
          const top = document.elementFromPoint(x + w / 2, y + h / 2);
          if (!top || !(at.contains(top) || top.contains(at)) ) { continue; }   // закрыто другим слоем
          boxes.push([x, y, w, h]);
        }
        if (boxes.length) { out.push({ who: name(el), text: text.slice(0, 40), color, a, need: size >= 24 || (size >= 18.66 && bold) ? 3 : 4.5, boxes }); }
      };
      const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
      for (let n = walker.nextNode(); n; n = walker.nextNode()) {
        const text = n.textContent.trim();
        const el = n.parentElement;
        if (!text || !el || !el.checkVisibility({ checkVisibilityCSS: true, checkOpacity: true }) || ['SCRIPT', 'STYLE', 'OPTION', 'NOSCRIPT'].includes(el.tagName)) { continue; }
        const range = document.createRange();
        range.selectNodeContents(n);
        add(el, [...range.getClientRects()], text, getComputedStyle(el), el);
      }
      for (const f of document.querySelectorAll('input:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=file]):not([type=color]), select, textarea')) {
        if (!f.checkVisibility({ checkVisibilityCSS: true, checkOpacity: true })) { continue; }
        // Выделенный текст рисуется на цвете выделения — это цвет браузера, а не наш; такое поле не меряем.
        let picked = false;
        try { picked = f === document.activeElement && f.selectionStart !== null && f.selectionStart !== f.selectionEnd; } catch (e) { picked = false; }
        if (picked) { continue; }
        const r = f.getBoundingClientRect();
        if (r.width < 8 || r.height < 8) { continue; }
        const inner = [new DOMRect(r.left + 4, r.top + 4, Math.min(r.width - 8, 120), r.height - 8)];
        const value = f.tagName === 'SELECT' ? (f.selectedOptions[0]?.textContent || '') : f.value;
        if (value) { add(f, inner, value, getComputedStyle(f), f); }
        else if (f.placeholder) {
          const ph = getComputedStyle(f, '::placeholder');
          const c = parse(ph.color);
          if (c) { add(f, inner, f.placeholder, { color: `rgba(${c[0]}, ${c[1]}, ${c[2]}, ${c[3] * Number(ph.opacity || 1)})`, fontSize: ph.fontSize, fontWeight: ph.fontWeight }, f); }
        }
      }
      return out;
    });
    const hide = await page.addStyleTag({ content: HIDE_TEXT });
    await page.waitForTimeout(60);
    const png = (await page.screenshot({ animations: 'disabled' })).toString('base64');
    await hide.evaluate((s) => s.remove());
    await style.evaluate((s) => s.remove());
    const width = page.viewportSize().width;
    return lab.evaluate(async ({ png, texts, width }) => {
      const img = new Image();
      img.src = 'data:image/png;base64,' + png;
      await img.decode();
      const c = document.createElement('canvas');
      c.width = img.width; c.height = img.height;
      const g = c.getContext('2d', { willReadFrequently: true });
      g.drawImage(img, 0, 0);
      const k = img.width / width;
      const lin = (v) => { const s = v / 255; return s <= 0.04045 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4; };
      const lum = (r, gr, b) => 0.2126 * lin(r) + 0.7152 * lin(gr) + 0.0722 * lin(b);
      const bad = [];
      for (const t of texts) {
        if (t.error) { bad.push(`${t.who} «${t.text}»: не понял цвет ${t.error}`); continue; }
        const ratios = [];
        for (const [x, y, w, h] of t.boxes) {
          // Точки внутри строки; края не берём — там рамки и скругления.
          for (let i = 1; i < 12; i++) {
            for (const j of [0.3, 0.5, 0.7]) {
              const d = g.getImageData(Math.round((x + (w * i) / 12) * k), Math.round((y + h * j) * k), 1, 1).data;
              const fg = [0, 1, 2].map((q) => t.color[q] * t.a + d[q] * (1 - t.a));
              const [l1, l2] = [lum(...fg), lum(d[0], d[1], d[2])];
              ratios.push((Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05));
            }
          }
        }
        ratios.sort((p, q) => p - q);
        // Худшие 5 % точек отбрасываем: в строку может попасть край значка или подчёркивание.
        const worst = ratios[Math.floor(ratios.length * 0.05)];
        if (worst < t.need - 0.005) { bad.push(`${t.who} «${t.text}» ${worst.toFixed(2)} < ${t.need}`); }
      }
      return { checked: texts.length, bad: [...new Set(bad)] };
    }, { png, texts, width });
  });
}

/**
 * Элементы, в которые трудно попасть: область нажатия меньше `min` по ширине или высоте.
 * `skip` — селекторы исключений (причины записаны в docs/AUDIT_PLAN.md, пункт 7.15).
 */
export async function smallTargets(page, { min = 44, only = null, skip = [] } = {}) {
  return tall(page, () => page.evaluate(({ min, only, skip }) => {
    const bad = [];
    let checked = 0;
    const sel = only || 'a[href], button, summary, select, textarea, input:not([type=hidden]), [role=button], [role=tab], label:has(input[type=checkbox], input[type=radio], input[type=file])';
    const seen = new Set();
    for (const el of document.querySelectorAll(sel)) {
      if (el.disabled || el.closest('[inert]') || (skip.length && el.closest(skip.join(',')))) { continue; }
      if (!el.checkVisibility({ checkVisibilityCSS: true })) { continue; }
      // Галочка и переключатель нажимаются через подпись — меряем подпись.
      // (В поле выбора файла нажимают саму кнопку браузера, а не подпись, — его и меряем.)
      const label = el.matches('input[type=checkbox], input[type=radio]') ? el.closest('label') || (el.id && document.querySelector(`label[for="${el.id}"]`)) : null;
      const target = label || el;
      if (seen.has(target)) { continue; }
      seen.add(target);
      const r = target.getBoundingClientRect();
      if (r.width < 2 || r.height < 2 || r.right <= 0 || r.bottom <= 0 || r.left >= innerWidth || r.top >= innerHeight) { continue; }
      // Частично за краем прокручиваемой полосы — не меряем.
      if (r.left < -1 || r.right > innerWidth + 1) { continue; }
      const own = (x, y) => {
        const t = document.elementFromPoint(x, y);
        return !!t && (t === target || target.contains(t) || (target !== el && t === el) || (t.closest('label') && t.closest('label').control === el));
      };
      // Строка ссылки может быть в две линии — берём первую.
      const b = target.getClientRects()[0] || r;
      const cx = b.left + b.width / 2;
      const cy = b.top + b.height / 2;
      if (!own(cx, cy)) { continue; }   // закрыт или обрезан прокруткой
      // Шаг в пол-пикселя: ровно 44 px, стоящие не по целым точкам, иначе считались бы как 43.
      const far = (dx, dy) => { let n = 0; while (n < 120 && own(cx + dx * (n + 1) / 2, cy + dy * (n + 1) / 2)) { n++; } return n / 2; };
      const w = far(-1, 0) + far(1, 0) + 0.5;
      const h = far(0, -1) + far(0, 1) + 0.5;
      checked++;
      if (w < min - 0.5 || h < min - 0.5) {
        const cls = typeof target.className === 'string' ? target.className.trim().split(/\s+/).slice(0, 2).join('.') : '';
        const up = target.parentElement;
        const pc = up && typeof up.className === 'string' && up.className ? up.tagName.toLowerCase() + '.' + up.className.trim().split(/\s+/)[0] + ' > ' : '';
        bad.push(`${pc}${target.tagName.toLowerCase()}${cls ? '.' + cls : ''} «${(target.getAttribute('aria-label') || target.textContent || target.value || '').trim().replace(/\s+/g, ' ').slice(0, 24)}» ${w}×${h}`);
      }
    }
    return { checked, bad: [...new Set(bad)] };
  }, { min, only, skip }));
}

/** Подписи, которые не помещаются: обрезаны краем своего блока (многоточие тоже считается) или вылезли за экран. */
export async function clippedText(page, { skip = [] } = {}) {
  return tall(page, () => page.evaluate((skip) => {
    const bad = [];
    const sel = 'button, a, summary, label, h1, h2, h3, th, legend, .ui-chip, .ui-kpi > span, .ui-act b, .ui-act small, small, option';
    for (const el of document.querySelectorAll(sel)) {
      if (!el.checkVisibility({ checkVisibilityCSS: true }) || (skip.length && el.closest(skip.join(','))) || el.closest('.sr-only, .skip-link')) { continue; }
      // На телефоне таблица рисуется карточками, а шапка уезжает за экран — она остаётся только для скринридеров.
      if (el.tagName === 'TH' && el.closest('table.is-stacked')) { continue; }
      // У кнопки «Заменить» внутри спрятан input[type=file] — он шире подписи, но не виден.
      if (el.tagName === 'LABEL' && el.querySelector('input[type=file]')) { continue; }
      const st = getComputedStyle(el);
      const text = el.textContent.trim().replace(/\s+/g, ' ');
      if (!text) { continue; }
      const cut = (st.overflowX !== 'visible' && st.overflowX !== 'auto' && st.overflowX !== 'scroll' && el.scrollWidth > el.clientWidth + 1 && el.clientWidth > 1)
        || (st.overflowY !== 'visible' && st.overflowY !== 'auto' && st.overflowY !== 'scroll' && el.scrollHeight > el.clientHeight + 2 && el.clientHeight > 1);
      const inScroll = (() => { for (let p = el.parentElement; p && p !== document.body; p = p.parentElement) { if (/auto|scroll/.test(getComputedStyle(p).overflowX) && p.scrollWidth > p.clientWidth) { return true; } } return false; })();
      const r = el.getBoundingClientRect();
      const out = !inScroll && r.width > 0 && (r.right > innerWidth + 1 || r.left < -1) && getComputedStyle(el).position !== 'fixed';
      // Подпись шире своей кнопки (кнопка не растёт, текст вылезает наружу).
      const spill = /^(BUTTON|SUMMARY)$/.test(el.tagName) && el.scrollWidth > el.clientWidth + 2;
      if (cut || out || spill) { bad.push(`${el.tagName.toLowerCase()}.${String(el.className).split(' ')[0]} «${text.slice(0, 50)}»${out ? ' за экраном' : spill && !cut ? ' не помещается' : ''}`); }
    }
    return [...new Set(bad)];
  }, skip));
}
