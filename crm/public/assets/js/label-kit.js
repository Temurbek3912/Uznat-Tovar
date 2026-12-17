/**
 * Наклейки (этап 7.11): рисует то, что нельзя сделать одним CSS, — общий для печатной страницы и предпросмотра.
 *
 * LabelKit.paint(sheet) — для всех .lbl внутри .lbl-sheet:
 *   - полосы штрихкода по data-code (BarcodeRender.encode: EAN-13, иначе Code 128) шириной модуля data-module (мм)
 *     с родителя; Code 128, который так не влезает, сжимается до ширины наклейки;
 *   - цифры под полосами обычным текстом (EAN-13 — группами 1 · 6 · 6 под своими половинами, как на упаковках);
 *   - длинное название: шрифт уменьшается шагом 0,1 мм до data-name-min, не влезло и так — «…» на второй строке;
 *   - свой логотип → чёрно-белый (порог Оцу по яркости, без серого: термопечать серый не передаёт).
 * Возвращает Promise — печать ждёт, пока логотип переведён и шрифты загружены.
 * LabelKit.vars(spec, fields) — CSS-переменные --l-* (то же, что LabelSettings::cssVars на сервере) для предпросмотра.
 */
(function (window, document) {
    'use strict';

    var PX_MM = 96 / 25.4;
    var bwCache = {};

    function mm(v) { return (Math.round(v * 100) / 100) + 'mm'; }

    function vars(s, fields) {
        var on = function (f) { return fields.indexOf(f) !== -1; };
        var head = on('logo') ? s.head : 0;
        var name = on('name') ? s.name : 0;
        var bottom = (on('price') || on('category') || on('size')) ? s.price : 0;
        return {
            '--l-w': mm(s.w), '--l-h': mm(s.h), '--l-pad': mm(s.pad), '--l-padx': mm(s.padx),
            '--l-head': mm(head), '--l-gap1': mm(head > 0 ? s.gap : 0), '--l-name': mm(name), '--l-gap2': mm(name > 0 ? s.gap : 0),
            '--l-digits': mm(s.digits), '--l-air': mm(bottom > 0 ? s.air : 0), '--l-price': mm(bottom),
            '--l-shop-fs': mm(s.shop_fs), '--l-name-fs': mm(s.name_fs), '--l-price-fs': mm(s.price_fs), '--l-small-fs': mm(s.small_fs)
        };
    }

    function drawCode(lbl, baseModule, widthMm) {
        var code = lbl.getAttribute('data-code') || '';
        var svg = lbl.querySelector('.lbl__bars');
        var digits = lbl.querySelector('.lbl__digits');
        var enc = window.BarcodeRender ? window.BarcodeRender.encode(code) : null;
        if (!svg || !digits) { return; }
        if (!enc) {
            lbl.classList.add('is-nocode');
            return;
        }
        var total = enc.quietL + enc.bits.length + enc.quietR;
        var module = enc.type === 'ean13' ? baseModule : Math.min(baseModule, (widthMm - 1) / total);
        window.BarcodeRender.drawBars(svg, enc, { module: module });
        svg.removeAttribute('height');
        lbl.setAttribute('data-type', enc.type);
        lbl.setAttribute('data-module-mm', module.toFixed(3));
        digits.style.width = (total * module).toFixed(3) + 'mm';
        digits.textContent = '';
        if (enc.type === 'ean13') {
            digits.className = 'lbl__digits lbl__digits--ean';
            // Колонки по модулям: поле 11 (первая цифра) · guard 3 · 42 · центр 5 · 42 · guard 3 + поле 7.
            [enc.groups[0], '', enc.groups[1], '', enc.groups[2], ''].forEach(function (g) {
                var span = document.createElement('span');
                for (var i = 0; i < g.length; i++) {
                    var d = document.createElement('i');
                    d.textContent = g.charAt(i);
                    span.appendChild(d);
                }
                digits.appendChild(span);
            });
        } else {
            digits.className = 'lbl__digits lbl__digits--text';
            digits.textContent = enc.text;
        }
    }

    function fitName(box, maxMm, minMm, cache) {
        var span = box.firstElementChild;
        if (!span) { return; }
        var key = span.textContent;
        if (cache[key] !== undefined) {
            span.style.fontSize = cache[key];
            box.classList.toggle('is-clamped', cache[key + '\u0000c'] === true);
            return;
        }
        box.classList.add('is-measure');
        var limit = box.clientHeight + 0.5;
        var fs = maxMm;
        span.style.fontSize = mm(fs);
        while (span.scrollHeight > limit && fs - 0.1 >= minMm - 0.001) {
            fs -= 0.1;
            span.style.fontSize = mm(fs);
        }
        var clamped = span.scrollHeight > limit;
        box.classList.remove('is-measure');
        box.classList.toggle('is-clamped', clamped);
        cache[key] = span.style.fontSize;
        cache[key + '\u0000c'] = clamped;
    }

    /** Чёрно-белая копия картинки: порог Оцу по яркости поверх белого фона; прозрачное остаётся белым. */
    function toBw(src) {
        if (bwCache[src]) { return bwCache[src]; }
        bwCache[src] = new Promise(function (resolve) {
            var img = new Image();
            img.onload = function () {
                try {
                    var h = Math.min(160, img.naturalHeight || 160);
                    var w = Math.max(1, Math.round((img.naturalWidth || h) * h / (img.naturalHeight || h)));
                    var c = document.createElement('canvas');
                    c.width = w;
                    c.height = h;
                    var ctx = c.getContext('2d');
                    ctx.fillStyle = '#fff';
                    ctx.fillRect(0, 0, w, h);
                    ctx.drawImage(img, 0, 0, w, h);
                    var data = ctx.getImageData(0, 0, w, h);
                    var px = data.data;
                    var hist = new Array(256).fill(0);
                    var lum = new Uint8Array(w * h);
                    for (var i = 0, j = 0; i < px.length; i += 4, j++) {
                        lum[j] = Math.round(0.299 * px[i] + 0.587 * px[i + 1] + 0.114 * px[i + 2]);
                        hist[lum[j]]++;
                    }
                    var t = otsu(hist, w * h);
                    for (var k = 0, m = 0; k < px.length; k += 4, m++) {
                        var v = lum[m] <= t ? 0 : 255;
                        px[k] = px[k + 1] = px[k + 2] = v;
                        px[k + 3] = 255;
                    }
                    ctx.putImageData(data, 0, 0);
                    resolve(c.toDataURL('image/png'));
                } catch (e) {
                    resolve(null);   // картинку нельзя прочитать — остаётся фильтр CSS (grayscale + contrast)
                }
            };
            img.onerror = function () { resolve(null); };
            img.src = src;
        });
        return bwCache[src];
    }

    function otsu(hist, total) {
        var sum = 0;
        for (var i = 0; i < 256; i++) { sum += i * hist[i]; }
        var sumB = 0, wB = 0, best = 0, t = 127;
        for (var k = 0; k < 256; k++) {
            wB += hist[k];
            if (wB === 0) { continue; }
            var wF = total - wB;
            if (wF === 0) { break; }
            sumB += k * hist[k];
            var mB = sumB / wB, mF = (sum - sumB) / wF;
            var between = wB * wF * (mB - mF) * (mB - mF);
            if (between > best) { best = between; t = k; }
        }
        // Почти однотонная картинка (белый фон без рисунка) — порог посередине, чтобы не «залить» её чёрным.
        return best === 0 ? 127 : t;
    }

    function paint(sheet) {
        if (!sheet) { return Promise.resolve(); }
        var base = parseFloat(sheet.getAttribute('data-module')) || 0.375;
        var nameMin = parseFloat(sheet.getAttribute('data-name-min')) || 2;
        var cs = window.getComputedStyle(sheet);
        var widthMm = parseFloat(cs.getPropertyValue('--l-w')) || 50;
        var nameMax = parseFloat(cs.getPropertyValue('--l-name-fs')) || 2.6;
        var labels = sheet.querySelectorAll('.lbl');
        var codeCache = {};
        labels.forEach(function (lbl) {
            var code = lbl.getAttribute('data-code') || '';
            var done = codeCache[code];
            if (done) {
                // Тот же товар — копия уже нарисованных полос и цифр (500 наклеек рисуются мгновенно).
                lbl.querySelector('.lbl__code').innerHTML = done.code;
                var d = lbl.querySelector('.lbl__digits');
                d.outerHTML = done.digits;
                ['data-type', 'data-module-mm'].forEach(function (a) { if (done[a]) { lbl.setAttribute(a, done[a]); } });
                if (done.nocode) { lbl.classList.add('is-nocode'); }
                return;
            }
            drawCode(lbl, base, widthMm);
            codeCache[code] = { code: lbl.querySelector('.lbl__code').innerHTML, digits: lbl.querySelector('.lbl__digits').outerHTML,
                'data-type': lbl.getAttribute('data-type'), 'data-module-mm': lbl.getAttribute('data-module-mm'),
                nocode: lbl.classList.contains('is-nocode') };
        });

        var fonts = document.fonts && document.fonts.ready ? document.fonts.ready : Promise.resolve();
        var logoImgs = sheet.querySelectorAll('img.lbl__logo');
        var logoDone = logoImgs.length
            ? toBw(logoImgs[0].getAttribute('data-src') || logoImgs[0].getAttribute('src')).then(function (bw) {
                logoImgs.forEach(function (im) {
                    if (!im.getAttribute('data-src')) { im.setAttribute('data-src', im.getAttribute('src')); }
                    if (bw) { im.src = bw; im.classList.add('is-bw'); }
                });
            })
            : Promise.resolve();
        return fonts.then(function () {
            var cache = {};
            if (sheet.classList.contains('f-name')) {
                sheet.querySelectorAll('.lbl__name').forEach(function (box) { fitName(box, nameMax, nameMin, cache); });
            }
            return logoDone;
        });
    }

    window.LabelKit = { paint: paint, vars: vars, toBw: toBw, PX_MM: PX_MM };
})(window, document);
