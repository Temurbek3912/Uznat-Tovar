/**
 * Локальный рендерер штрихкодов — без внешних библиотек и без интернета (раньше здесь был JsBarcode с CDN:
 * на компьютере без интернета штрихкод не появлялся вообще).
 *
 * EAN-13 (GS1): 95 модулей — start-guard 3 + 6 цифр слева по 7 бит (L- или G-код по чётности первой цифры) +
 * center-guard 5 + 6 цифр справа по 7 бит (R-код) + end-guard 3; поля тишины 11 модулей слева и 7 справа.
 * Code 128 (этап 7.11) — для чужих кодов товара, которые не EAN-13 (буквы, другая длина, неверная контрольная цифра):
 * набор B (ASCII 32–126), длинные числа — набором C (по две цифры на символ), контрольный символ по модулю 103,
 * поля тишины по 10 модулей.
 *
 * window.JsBarcode(selector, code, opts) — та же обёртка, что раньше (карточка товара, app.js [data-barcode]).
 * window.BarcodeRender:
 *   encode(code)            → {type: 'ean13'|'code128', bits, quietL, quietR, text, groups?} или null (нечего печатать)
 *   ean13Valid(code)        → true, если 13 цифр и контрольная цифра сходится
 *   drawBars(svg, enc, opt) → полосы без цифр: opt.module (мм), opt.height (мм); ширина svg = модули × module мм
 */
(function (window, document) {
    'use strict';

    var L_CODE = {
        '0': '0001101', '1': '0011001', '2': '0010011', '3': '0111101', '4': '0100011',
        '5': '0110001', '6': '0101111', '7': '0111011', '8': '0110111', '9': '0001011'
    };
    var G_CODE = {
        '0': '0100111', '1': '0110011', '2': '0011011', '3': '0100001', '4': '0011101',
        '5': '0111001', '6': '0000101', '7': '0010001', '8': '0001001', '9': '0010111'
    };
    var R_CODE = {
        '0': '1110010', '1': '1100110', '2': '1101100', '3': '1000010', '4': '1011100',
        '5': '1001110', '6': '1010000', '7': '1000100', '8': '1001000', '9': '1110100'
    };
    // Какую комбинацию L/G использовать для 6 цифр слева, по первой цифре кода.
    var FIRST_DIGIT_PARITY = {
        '0': 'LLLLLL', '1': 'LLGLGG', '2': 'LLGGLG', '3': 'LLGGGL', '4': 'LGLLGG',
        '5': 'LGGLLG', '6': 'LGGGLL', '7': 'LGLGLG', '8': 'LGLGGL', '9': 'LGGLGL'
    };

    // Code 128: ширины «полоса, просвет, полоса, просвет, полоса, просвет» для значений 0…105, 106 — STOP (7 ширин).
    var C128 = [
        '212222', '222122', '222221', '121223', '121322', '131222', '122213', '122312', '132212', '221213',
        '221312', '231212', '112232', '122132', '122231', '113222', '123122', '123221', '223211', '221132',
        '221231', '213212', '223112', '312131', '311222', '321122', '321221', '312212', '322112', '322211',
        '212123', '212321', '232121', '111323', '131123', '131321', '112313', '132113', '132311', '211313',
        '231113', '231311', '112133', '112331', '132131', '113123', '113321', '133121', '313121', '211331',
        '231131', '213113', '213311', '213131', '311123', '311321', '331121', '312113', '312311', '332111',
        '314111', '221411', '431111', '111224', '111422', '121124', '121421', '141122', '141221', '112214',
        '112412', '122114', '122411', '142112', '142211', '241211', '221114', '413111', '241112', '134111',
        '111242', '121142', '121241', '114212', '124112', '124211', '411212', '421112', '421211', '212141',
        '214121', '412121', '111143', '111341', '131141', '114113', '114311', '411113', '411311', '113141',
        '114131', '311141', '411131', '211412', '211214', '211232', '2331112'
    ];
    var C128_START_B = 104, C128_START_C = 105, C128_TO_B = 100, C128_TO_C = 99, C128_STOP = 106;

    var SVG_NS = 'http://www.w3.org/2000/svg';

    function ean13Bits(code) {
        var parity = FIRST_DIGIT_PARITY[code.charAt(0)];
        var bits = '101';
        for (var i = 1; i <= 6; i++) {
            bits += (parity.charAt(i - 1) === 'L' ? L_CODE : G_CODE)[code.charAt(i)];
        }
        bits += '01010';
        for (var j = 7; j <= 12; j++) {
            bits += R_CODE[code.charAt(j)];
        }
        return bits + '101';
    }

    function ean13Valid(code) {
        code = String(code || '');
        if (!/^\d{13}$/.test(code)) { return false; }
        var sum = 0;
        for (var i = 0; i < 12; i++) { sum += Number(code.charAt(i)) * (i % 2 === 0 ? 1 : 3); }
        return (10 - (sum % 10)) % 10 === Number(code.charAt(12));
    }

    function widthsToBits(w) {
        var bits = '';
        for (var i = 0; i < w.length; i++) {
            bits += new Array(Number(w.charAt(i)) + 1).join(i % 2 === 0 ? '1' : '0');
        }
        return bits;
    }

    /** Значения символов Code 128: длинные цифровые участки — набором C, остальное — B. null — есть символы вне ASCII 32–126. */
    function code128Values(text) {
        if (!/^[\x20-\x7e]+$/.test(text)) { return null; }
        var vals = [];
        var set = null;
        var i = 0;
        while (i < text.length) {
            var run = /^\d*/.exec(text.slice(i))[0].length;
            // В C выгодно от 4 цифр (в начале или конце строки) / 6 цифр (в середине); нечётное — первая цифра уходит в B.
            var needC = (i === 0 || i + run === text.length) ? 4 : 6;
            if (run >= needC) {
                if (run % 2 === 1) {
                    if (set !== 'B') { vals.push(set === null ? C128_START_B : C128_TO_B); set = 'B'; }
                    vals.push(text.charCodeAt(i) - 32);
                    i++;
                    run--;
                }
                if (set !== 'C') { vals.push(set === null ? C128_START_C : C128_TO_C); set = 'C'; }
                for (var k = 0; k < run; k += 2) { vals.push(Number(text.substr(i + k, 2))); }
                i += run;
            } else {
                if (set !== 'B') { vals.push(set === null ? C128_START_B : C128_TO_B); set = 'B'; }
                vals.push(text.charCodeAt(i) - 32);
                i++;
            }
        }
        var check = vals[0];
        for (var j = 1; j < vals.length; j++) { check += vals[j] * j; }
        vals.push(check % 103);
        vals.push(C128_STOP);
        return vals;
    }

    function encode(rawCode) {
        var text = String(rawCode == null ? '' : rawCode).trim();
        if (text === '') { return null; }
        if (ean13Valid(text)) {
            return { type: 'ean13', bits: ean13Bits(text), quietL: 11, quietR: 7, text: text,
                groups: [text.charAt(0), text.slice(1, 7), text.slice(7, 13)] };
        }
        var vals = code128Values(text);
        if (!vals) { return null; }
        var bits = '';
        for (var i = 0; i < vals.length; i++) { bits += widthsToBits(C128[vals[i]]); }
        return { type: 'code128', bits: bits, quietL: 10, quietR: 10, text: text };
    }

    /** Полосы в мм: каждая полоса — прямоугольник целой ширины в модулях (подряд идущие единицы — одна полоса). */
    function drawBars(svg, enc, opt) {
        var module = opt.module;
        var total = enc.quietL + enc.bits.length + enc.quietR;
        svg.innerHTML = '';
        svg.setAttribute('viewBox', '0 0 ' + total + ' 1');
        svg.setAttribute('preserveAspectRatio', 'none');
        svg.setAttribute('shape-rendering', 'crispEdges');
        svg.setAttribute('width', (total * module).toFixed(3) + 'mm');
        if (opt.height) { svg.setAttribute('height', opt.height + 'mm'); } else { svg.removeAttribute('height'); }
        svg.setAttribute('data-modules', String(total));
        svg.setAttribute('data-bits', enc.bits);
        var x = 0;
        while (x < enc.bits.length) {
            if (enc.bits.charAt(x) === '1') {
                var w = 1;
                while (enc.bits.charAt(x + w) === '1') { w++; }
                var r = document.createElementNS(SVG_NS, 'rect');
                r.setAttribute('x', enc.quietL + x);
                r.setAttribute('y', 0);
                r.setAttribute('width', w);
                r.setAttribute('height', 1);
                r.setAttribute('fill', '#000');
                svg.appendChild(r);
                x += w;
            } else {
                x++;
            }
        }
        return total;
    }

    function resolveTarget(target) {
        if (typeof target !== 'string') {
            return target || null;
        }
        var bySelector = document.querySelector(target);
        if (bySelector) { return bySelector; }
        return document.getElementById(target.replace(/^#/, ''));
    }

    function renderInvalid(svg, rawCode) {
        svg.innerHTML = '';
        svg.setAttribute('viewBox', '0 0 220 28');
        svg.setAttribute('width', 220);
        svg.setAttribute('height', 28);
        var text = document.createElementNS(SVG_NS, 'text');
        text.setAttribute('x', 4);
        text.setAttribute('y', 19);
        text.setAttribute('font-size', 13);
        text.setAttribute('font-family', 'monospace');
        text.setAttribute('fill', rawCode ? '#000000' : '#b5502c');
        text.textContent = rawCode ? String(rawCode) : '—';
        svg.appendChild(text);
    }

    /**
     * Обёртка с именем и порядком аргументов JsBarcode (карточка товара): полосы в пикселях.
     *   width — ширина модуля, px (2); height — высота полос, px (60); fontSize (13); margin (6); displayValue (true)
     * Код не EAN-13 — Code 128 (раньше печатался только цифрами).
     */
    function renderBarcode(target, rawCode, opts) {
        opts = opts || {};
        var svg = resolveTarget(target);
        if (!svg) { return; }
        var width = opts.width || 2;
        var height = opts.height || 60;
        var fontSize = opts.fontSize || 13;
        var margin = opts.margin != null ? opts.margin : 6;
        var displayValue = opts.displayValue !== false;

        var digits = String(rawCode || '').replace(/\D/g, '');
        var enc = digits.length === 13 && String(rawCode).trim() === digits
            ? { type: 'ean13', bits: ean13Bits(digits), text: digits }
            : encode(rawCode);
        if (!enc) {
            renderInvalid(svg, rawCode);
            return;
        }
        var bits = enc.bits;
        var textHeight = displayValue ? (fontSize + 6) : 0;
        var svgWidth = bits.length * width + margin * 2;
        var svgHeight = height + textHeight;

        svg.innerHTML = '';
        svg.setAttribute('viewBox', '0 0 ' + svgWidth + ' ' + svgHeight);
        svg.setAttribute('width', svgWidth);
        svg.setAttribute('height', svgHeight);

        var bg = document.createElementNS(SVG_NS, 'rect');
        bg.setAttribute('x', 0);
        bg.setAttribute('y', 0);
        bg.setAttribute('width', svgWidth);
        bg.setAttribute('height', svgHeight);
        bg.setAttribute('fill', '#ffffff');
        svg.appendChild(bg);

        var isEan = enc.type === 'ean13';
        var x = margin;
        for (var k = 0; k < bits.length; k++) {
            if (bits.charAt(k) === '1') {
                var isGuard = isEan && ((k < 3) || (k >= 45 && k < 50) || (k >= 92));
                var rect = document.createElementNS(SVG_NS, 'rect');
                rect.setAttribute('x', x);
                rect.setAttribute('y', 0);
                rect.setAttribute('width', width);
                rect.setAttribute('height', height + (isGuard && displayValue ? 6 : 0));
                rect.setAttribute('fill', '#000000');
                svg.appendChild(rect);
            }
            x += width;
        }

        if (displayValue) {
            var text = document.createElementNS(SVG_NS, 'text');
            text.setAttribute('x', svgWidth / 2);
            text.setAttribute('y', height + fontSize);
            text.setAttribute('text-anchor', 'middle');
            text.setAttribute('font-size', fontSize);
            text.setAttribute('font-family', 'monospace');
            text.setAttribute('fill', '#000000');
            text.textContent = isEan ? enc.text.charAt(0) + ' ' + enc.text.slice(1, 7) + ' ' + enc.text.slice(7) : enc.text;
            svg.appendChild(text);
        }
    }

    window.JsBarcode = renderBarcode;
    window.renderBarcode = renderBarcode;
    window.BarcodeRender = { encode: encode, ean13Valid: ean13Valid, drawBars: drawBars, code128Values: code128Values };
})(window, document);
