/**
 * Локальный генератор QR-кода — без внешних библиотек и без интернета.
 * Раньше QR-код привязки Telegram рисовала библиотека qrcodejs, которую
 * страница скачивала с внешнего CDN (cdnjs.cloudflare.com): на компьютере
 * без интернета (а программа задумана как полностью локальная) скрипт не
 * загружался, и вместо QR-кода оставалось пустое место. Эта реализация
 * ничего не скачивает.
 *
 * Что делает: кодирует текст в QR по стандарту ISO/IEC 18004 — режим «байты»
 * (UTF-8), версии 1–40, уровни коррекции L/M/Q/H, коды Рида — Соломона,
 * все 8 масок с выбором лучшей по штрафам — и выводит готовый SVG.
 *
 * Использование на странице:
 *     QrRender.render('#qrBox', 'https://t.me/MyBot?start=5', { size: 140 });
 *   render() возвращает true, если QR нарисован, и false, если не вышло
 *   (например, текст слишком длинный) — тогда страница остаётся как была;
 *   рядом с QR всегда показывается и обычная текстовая ссылка.
 *
 * SVG рисуется на белом фоне с «тихой зоной» в 4 модуля (требование
 * стандарта) — поэтому код читается и в тёмной теме интерфейса.
 *
 * Файл можно подключить и в Node (module.exports) — так он проверяется
 * автоматически: код рисуется в картинку и читается независимым
 * декодером (см. docs/dev-tools/check_qr.py).
 */
(function (root, factory) {
    'use strict';
    var api = factory();
    if (typeof module === 'object' && module && module.exports) {
        module.exports = api;
    } else {
        root.QrRender = api;
    }
})(typeof window !== 'undefined' ? window : this, function () {
    'use strict';

    // Уровни коррекции ошибок: индекс в таблицах ниже и 2 бита в служебной строке формата.
    var ECC_INDEX = { L: 0, M: 1, Q: 2, H: 3 };
    var ECC_FORMAT_BITS = [1, 0, 3, 2];

    // Число байт коррекции на один блок — по уровню (L, M, Q, H) и версии (0-й элемент не используется).
    var ECC_CODEWORDS_PER_BLOCK = [
        [-1, 7, 10, 15, 20, 26, 18, 20, 24, 30, 18, 20, 24, 26, 30, 22, 24, 28, 30, 28, 28, 28, 28, 30, 30, 26, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
        [-1, 10, 16, 26, 18, 24, 16, 18, 22, 22, 26, 30, 22, 22, 24, 24, 28, 28, 26, 26, 26, 26, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28, 28],
        [-1, 13, 22, 18, 26, 18, 24, 18, 22, 20, 24, 28, 26, 24, 20, 30, 24, 28, 28, 26, 30, 28, 30, 30, 30, 30, 28, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30],
        [-1, 17, 28, 22, 16, 22, 28, 26, 26, 24, 28, 24, 28, 22, 24, 24, 30, 28, 28, 26, 28, 30, 24, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30, 30]
    ];
    // Число блоков коррекции — по уровню и версии.
    var NUM_ERROR_CORRECTION_BLOCKS = [
        [-1, 1, 1, 1, 1, 1, 2, 2, 2, 2, 4, 4, 4, 4, 4, 6, 6, 6, 6, 7, 8, 8, 9, 9, 10, 12, 12, 12, 13, 14, 15, 16, 17, 18, 19, 19, 20, 21, 22, 24, 25],
        [-1, 1, 1, 1, 2, 2, 4, 4, 4, 5, 5, 5, 8, 9, 9, 10, 10, 11, 13, 14, 16, 17, 17, 18, 20, 21, 23, 25, 26, 28, 29, 31, 33, 35, 37, 38, 40, 43, 45, 47, 49],
        [-1, 1, 1, 2, 2, 4, 4, 6, 6, 8, 8, 8, 10, 12, 16, 12, 17, 16, 18, 21, 20, 23, 23, 25, 27, 29, 34, 34, 35, 38, 40, 43, 45, 48, 51, 53, 56, 59, 62, 65, 68],
        [-1, 1, 1, 2, 4, 4, 4, 5, 6, 8, 8, 11, 11, 16, 16, 18, 16, 19, 21, 25, 25, 25, 34, 30, 32, 35, 37, 40, 42, 45, 48, 51, 54, 57, 60, 63, 66, 70, 74, 77, 81]
    ];

    // ---------------------------------------------------------------- вспомогательное

    function getBit(x, i) {
        return ((x >>> i) & 1) !== 0;
    }

    /** Строка → байты UTF-8 (не зависим от TextEncoder — он есть не во всех старых браузерах). */
    function utf8Bytes(str) {
        var out = [];
        for (var i = 0; i < str.length; i++) {
            var c = str.charCodeAt(i);
            if (c >= 0xD800 && c <= 0xDBFF && i + 1 < str.length) {
                var d = str.charCodeAt(i + 1);
                if (d >= 0xDC00 && d <= 0xDFFF) {
                    c = 0x10000 + ((c - 0xD800) << 10) + (d - 0xDC00);
                    i++;
                }
            }
            if (c < 0x80) {
                out.push(c);
            } else if (c < 0x800) {
                out.push(0xC0 | (c >> 6), 0x80 | (c & 63));
            } else if (c < 0x10000) {
                out.push(0xE0 | (c >> 12), 0x80 | ((c >> 6) & 63), 0x80 | (c & 63));
            } else {
                out.push(0xF0 | (c >> 18), 0x80 | ((c >> 12) & 63), 0x80 | ((c >> 6) & 63), 0x80 | (c & 63));
            }
        }
        return out;
    }

    // ---------------------------------------------------------------- ёмкость версий

    /** Сколько битов в коде отведено под данные + коррекцию (всё, кроме служебных узоров). */
    function getNumRawDataModules(ver) {
        var result = (16 * ver + 128) * ver + 64;
        if (ver >= 2) {
            var numAlign = Math.floor(ver / 7) + 2;
            result -= (25 * numAlign - 10) * numAlign - 55;
            if (ver >= 7) {
                result -= 36;
            }
        }
        return result;
    }

    /** Сколько байт данных помещается в версию при заданном уровне коррекции. */
    function getNumDataCodewords(ver, ecl) {
        return Math.floor(getNumRawDataModules(ver) / 8) -
            ECC_CODEWORDS_PER_BLOCK[ecl][ver] * NUM_ERROR_CORRECTION_BLOCKS[ecl][ver];
    }

    // ---------------------------------------------------------------- Рид — Соломон над GF(256)

    function rsMultiply(x, y) {
        var z = 0;
        for (var i = 7; i >= 0; i--) {
            z = (z << 1) ^ ((z >>> 7) * 0x11D);
            z ^= ((y >>> i) & 1) * x;
        }
        return z;
    }

    function rsComputeDivisor(degree) {
        var result = [];
        for (var i = 0; i < degree - 1; i++) {
            result.push(0);
        }
        result.push(1);
        var root = 1;
        for (var k = 0; k < degree; k++) {
            for (var j = 0; j < result.length; j++) {
                result[j] = rsMultiply(result[j], root);
                if (j + 1 < result.length) {
                    result[j] ^= result[j + 1];
                }
            }
            root = rsMultiply(root, 0x02);
        }
        return result;
    }

    function rsComputeRemainder(data, divisor) {
        var result = [];
        for (var i = 0; i < divisor.length; i++) {
            result.push(0);
        }
        for (var d = 0; d < data.length; d++) {
            var factor = data[d] ^ result.shift();
            result.push(0);
            for (var j = 0; j < divisor.length; j++) {
                result[j] ^= rsMultiply(divisor[j], factor);
            }
        }
        return result;
    }

    /** Режет данные на блоки, считает коррекцию каждого и перемешивает байты блоков по стандарту. */
    function addEccAndInterleave(data, ver, ecl) {
        var numBlocks = NUM_ERROR_CORRECTION_BLOCKS[ecl][ver];
        var blockEccLen = ECC_CODEWORDS_PER_BLOCK[ecl][ver];
        var rawCodewords = Math.floor(getNumRawDataModules(ver) / 8);
        var numShortBlocks = numBlocks - rawCodewords % numBlocks;
        var shortBlockLen = Math.floor(rawCodewords / numBlocks);

        var blocks = [];
        var rsDiv = rsComputeDivisor(blockEccLen);
        for (var i = 0, k = 0; i < numBlocks; i++) {
            var dat = data.slice(k, k + shortBlockLen - blockEccLen + (i < numShortBlocks ? 0 : 1));
            k += dat.length;
            var ecc = rsComputeRemainder(dat, rsDiv);
            if (i < numShortBlocks) {
                dat.push(0); // заглушка, чтобы все блоки были одной длины; при перемешивании пропускается
            }
            blocks.push(dat.concat(ecc));
        }

        var result = [];
        for (var x = 0; x < blocks[0].length; x++) {
            for (var j = 0; j < blocks.length; j++) {
                if (x !== shortBlockLen - blockEccLen || j >= numShortBlocks) {
                    result.push(blocks[j][x]);
                }
            }
        }
        return result;
    }

    // ---------------------------------------------------------------- матрица модулей

    function buildMatrix(ver, ecl, codewords, forcedMask) {
        var size = ver * 4 + 17;
        var modules = [];
        var isFunction = [];
        for (var r = 0; r < size; r++) {
            var row = [];
            var frow = [];
            for (var c = 0; c < size; c++) {
                row.push(false);
                frow.push(false);
            }
            modules.push(row);
            isFunction.push(frow);
        }

        function setFunctionModule(x, y, isDark) {
            modules[y][x] = isDark;
            isFunction[y][x] = true;
        }

        function drawFinderPattern(cx, cy) {
            for (var dy = -4; dy <= 4; dy++) {
                for (var dx = -4; dx <= 4; dx++) {
                    var dist = Math.max(Math.abs(dx), Math.abs(dy));
                    var xx = cx + dx;
                    var yy = cy + dy;
                    if (xx >= 0 && xx < size && yy >= 0 && yy < size) {
                        setFunctionModule(xx, yy, dist !== 2 && dist !== 4);
                    }
                }
            }
        }

        function drawAlignmentPattern(cx, cy) {
            for (var dy = -2; dy <= 2; dy++) {
                for (var dx = -2; dx <= 2; dx++) {
                    setFunctionModule(cx + dx, cy + dy, Math.max(Math.abs(dx), Math.abs(dy)) !== 1);
                }
            }
        }

        function alignmentPositions() {
            if (ver === 1) {
                return [];
            }
            var numAlign = Math.floor(ver / 7) + 2;
            var step = (ver === 32) ? 26 : Math.ceil((ver * 4 + 4) / (numAlign * 2 - 2)) * 2;
            var result = [6];
            for (var pos = size - 7; result.length < numAlign; pos -= step) {
                result.splice(1, 0, pos);
            }
            return result;
        }

        function drawFormatBits(mask) {
            var data = ECC_FORMAT_BITS[ecl] << 3 | mask;
            var rem = data;
            for (var i = 0; i < 10; i++) {
                rem = (rem << 1) ^ ((rem >>> 9) * 0x537);
            }
            var bits = (data << 10 | rem) ^ 0x5412;
            // Первая копия — вокруг левого верхнего угла.
            for (var a = 0; a <= 5; a++) {
                setFunctionModule(8, a, getBit(bits, a));
            }
            setFunctionModule(8, 7, getBit(bits, 6));
            setFunctionModule(8, 8, getBit(bits, 7));
            setFunctionModule(7, 8, getBit(bits, 8));
            for (var b = 9; b < 15; b++) {
                setFunctionModule(14 - b, 8, getBit(bits, b));
            }
            // Вторая копия — у правого верхнего и левого нижнего углов.
            for (var e = 0; e < 8; e++) {
                setFunctionModule(size - 1 - e, 8, getBit(bits, e));
            }
            for (var f = 8; f < 15; f++) {
                setFunctionModule(8, size - 15 + f, getBit(bits, f));
            }
            setFunctionModule(8, size - 8, true); // «тёмный модуль», всегда чёрный
        }

        function drawVersion() {
            if (ver < 7) {
                return;
            }
            var rem = ver;
            for (var i = 0; i < 12; i++) {
                rem = (rem << 1) ^ ((rem >>> 11) * 0x1F25);
            }
            var bits = ver << 12 | rem;
            for (var k = 0; k < 18; k++) {
                var bit = getBit(bits, k);
                var a = size - 11 + k % 3;
                var b = Math.floor(k / 3);
                setFunctionModule(a, b, bit);
                setFunctionModule(b, a, bit);
            }
        }

        function drawFunctionPatterns() {
            for (var i = 0; i < size; i++) {
                setFunctionModule(6, i, i % 2 === 0);
                setFunctionModule(i, 6, i % 2 === 0);
            }
            drawFinderPattern(3, 3);
            drawFinderPattern(size - 4, 3);
            drawFinderPattern(3, size - 4);

            var pos = alignmentPositions();
            var n = pos.length;
            for (var a = 0; a < n; a++) {
                for (var b = 0; b < n; b++) {
                    // Три угла, где стоят «глазки», выравнивающих узоров не имеют.
                    if (!((a === 0 && b === 0) || (a === 0 && b === n - 1) || (a === n - 1 && b === 0))) {
                        drawAlignmentPattern(pos[a], pos[b]);
                    }
                }
            }
            drawFormatBits(0); // временно; настоящая маска записывается позже
            drawVersion();
        }

        function drawCodewords(data) {
            var i = 0;
            for (var right = size - 1; right >= 1; right -= 2) {
                if (right === 6) {
                    right = 5; // вертикальную линию синхронизации пропускаем
                }
                for (var vert = 0; vert < size; vert++) {
                    for (var j = 0; j < 2; j++) {
                        var x = right - j;
                        var upward = ((right + 1) & 2) === 0;
                        var y = upward ? size - 1 - vert : vert;
                        if (!isFunction[y][x] && i < data.length * 8) {
                            modules[y][x] = getBit(data[i >>> 3], 7 - (i & 7));
                            i++;
                        }
                    }
                }
            }
        }

        function applyMask(mask) {
            for (var y = 0; y < size; y++) {
                for (var x = 0; x < size; x++) {
                    var invert;
                    switch (mask) {
                        case 0: invert = (x + y) % 2 === 0; break;
                        case 1: invert = y % 2 === 0; break;
                        case 2: invert = x % 3 === 0; break;
                        case 3: invert = (x + y) % 3 === 0; break;
                        case 4: invert = (Math.floor(x / 3) + Math.floor(y / 2)) % 2 === 0; break;
                        case 5: invert = x * y % 2 + x * y % 3 === 0; break;
                        case 6: invert = (x * y % 2 + x * y % 3) % 2 === 0; break;
                        case 7: invert = ((x + y) % 2 + x * y % 3) % 2 === 0; break;
                        default: throw new Error('Неверная маска');
                    }
                    if (!isFunction[y][x] && invert) {
                        modules[y][x] = !modules[y][x];
                    }
                }
            }
        }

        // ---- штрафы за «плохие» картинки: чем меньше, тем легче сканируется ----

        function finderPenaltyAddHistory(runLen, history) {
            if (history[0] === 0) {
                runLen += size; // белая «рамка» вокруг кода считается продолжением белой полосы
            }
            history.pop();
            history.unshift(runLen);
        }

        function finderPenaltyCountPatterns(h) {
            var n = h[1];
            var core = n > 0 && h[2] === n && h[3] === n * 3 && h[4] === n && h[5] === n;
            return (core && h[0] >= n * 4 && h[6] >= n ? 1 : 0) +
                (core && h[6] >= n * 4 && h[0] >= n ? 1 : 0);
        }

        function finderPenaltyTerminateAndCount(runColor, runLen, history) {
            if (runColor) {
                finderPenaltyAddHistory(runLen, history);
                runLen = 0;
            }
            runLen += size;
            finderPenaltyAddHistory(runLen, history);
            return finderPenaltyCountPatterns(history);
        }

        function penaltyScore() {
            var result = 0;
            var x, y, runColor, runLen, history;

            for (y = 0; y < size; y++) {
                runColor = false;
                runLen = 0;
                history = [0, 0, 0, 0, 0, 0, 0];
                for (x = 0; x < size; x++) {
                    if (modules[y][x] === runColor) {
                        runLen++;
                        if (runLen === 5) {
                            result += 3;
                        } else if (runLen > 5) {
                            result++;
                        }
                    } else {
                        finderPenaltyAddHistory(runLen, history);
                        if (!runColor) {
                            result += finderPenaltyCountPatterns(history) * 40;
                        }
                        runColor = modules[y][x];
                        runLen = 1;
                    }
                }
                result += finderPenaltyTerminateAndCount(runColor, runLen, history) * 40;
            }
            for (x = 0; x < size; x++) {
                runColor = false;
                runLen = 0;
                history = [0, 0, 0, 0, 0, 0, 0];
                for (y = 0; y < size; y++) {
                    if (modules[y][x] === runColor) {
                        runLen++;
                        if (runLen === 5) {
                            result += 3;
                        } else if (runLen > 5) {
                            result++;
                        }
                    } else {
                        finderPenaltyAddHistory(runLen, history);
                        if (!runColor) {
                            result += finderPenaltyCountPatterns(history) * 40;
                        }
                        runColor = modules[y][x];
                        runLen = 1;
                    }
                }
                result += finderPenaltyTerminateAndCount(runColor, runLen, history) * 40;
            }

            // Блоки 2×2 одного цвета.
            for (y = 0; y < size - 1; y++) {
                for (x = 0; x < size - 1; x++) {
                    var color = modules[y][x];
                    if (color === modules[y][x + 1] && color === modules[y + 1][x] && color === modules[y + 1][x + 1]) {
                        result += 3;
                    }
                }
            }

            // Перекос баланса чёрного и белого.
            var dark = 0;
            for (y = 0; y < size; y++) {
                for (x = 0; x < size; x++) {
                    if (modules[y][x]) {
                        dark++;
                    }
                }
            }
            var total = size * size;
            var k = Math.ceil(Math.abs(dark * 20 - total * 10) / total) - 1;
            result += k * 10;
            return result;
        }

        drawFunctionPatterns();
        drawCodewords(codewords);

        var mask = forcedMask;
        if (mask === undefined || mask === null) {
            var minPenalty = Infinity;
            mask = 0;
            for (var m = 0; m < 8; m++) {
                applyMask(m);
                drawFormatBits(m);
                var p = penaltyScore();
                if (p < minPenalty) {
                    mask = m;
                    minPenalty = p;
                }
                applyMask(m); // маска — это XOR, повторное применение её снимает
            }
        }
        applyMask(mask);
        drawFormatBits(mask);

        return { size: size, modules: modules, mask: mask };
    }

    // ---------------------------------------------------------------- кодирование текста

    /**
     * Текст → QR. Возвращает { version, size, mask, ecc, modules }, где
     * modules[y][x] === true — чёрный модуль. Бросает Error, если текст не
     * помещается даже в версию 40.
     * forcedMask (0..7) нужен только для проверки; обычно маска выбирается сама.
     */
    function encode(text, eccName, forcedMask) {
        var ecc = eccName || 'M';
        var ecl = ECC_INDEX[ecc];
        if (ecl === undefined) {
            throw new Error('Неизвестный уровень коррекции: ' + ecc);
        }
        var bytes = utf8Bytes(String(text));

        var ver, capBits, ccBits;
        for (ver = 1; ; ver++) {
            if (ver > 40) {
                throw new Error('Текст слишком длинный для QR-кода');
            }
            capBits = getNumDataCodewords(ver, ecl) * 8;
            ccBits = ver <= 9 ? 8 : 16;
            if (bytes.length < (1 << ccBits) && 4 + ccBits + bytes.length * 8 <= capBits) {
                break;
            }
        }

        var bits = [];
        function appendBits(val, len) {
            for (var i = len - 1; i >= 0; i--) {
                bits.push((val >>> i) & 1);
            }
        }
        appendBits(4, 4);              // режим «байты» = 0100
        appendBits(bytes.length, ccBits);
        for (var i = 0; i < bytes.length; i++) {
            appendBits(bytes[i], 8);
        }
        appendBits(0, Math.min(4, capBits - bits.length));        // терминатор
        appendBits(0, (8 - bits.length % 8) % 8);                  // добить до целого байта
        for (var pad = 0xEC; bits.length < capBits; pad ^= 0xEC ^ 0x11) {
            appendBits(pad, 8);                                    // чередующиеся байты-заполнители
        }

        var dataCodewords = [];
        for (var b = 0; b < bits.length; b += 8) {
            var byte = 0;
            for (var j = 0; j < 8; j++) {
                byte = (byte << 1) | bits[b + j];
            }
            dataCodewords.push(byte);
        }

        var all = addEccAndInterleave(dataCodewords, ver, ecl);
        var matrix = buildMatrix(ver, ecl, all, forcedMask);
        return { version: ver, size: matrix.size, mask: matrix.mask, ecc: ecc, modules: matrix.modules };
    }

    // ---------------------------------------------------------------- вывод в SVG

    /**
     * Готовая строка <svg>. Чёрные модули — один <path> из горизонтальных
     * отрезков; под ним белая подложка вместе с «тихой зоной» (border модулей
     * с каждой стороны) — чтобы код читался и на тёмном фоне страницы.
     * pixels — желаемая ширина в пикселях; округляется до целого числа
     * пикселей на модуль, иначе края модулей размываются.
     */
    function toSvg(qr, border, pixels) {
        border = (border === undefined) ? 4 : border;
        var total = qr.size + border * 2;
        var scale = Math.max(2, Math.round((pixels || total * 4) / total));
        var px = total * scale;

        var d = '';
        for (var y = 0; y < qr.size; y++) {
            var x = 0;
            while (x < qr.size) {
                if (qr.modules[y][x]) {
                    var start = x;
                    while (x < qr.size && qr.modules[y][x]) {
                        x++;
                    }
                    d += 'M' + (start + border) + ',' + (y + border) + 'h' + (x - start) + 'v1h-' + (x - start) + 'z';
                } else {
                    x++;
                }
            }
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' + total + ' ' + total + '"' +
            ' width="' + px + '" height="' + px + '" shape-rendering="crispEdges" role="img" aria-label="QR">' +
            '<rect width="' + total + '" height="' + total + '" fill="#ffffff"/>' +
            '<path d="' + d + '" fill="#000000"/></svg>';
    }

    function resolveTarget(target) {
        if (typeof target === 'string') {
            return document.querySelector(target);
        }
        return target || null;
    }

    /**
     * Рисует QR-код в элемент (селектор или DOM-узел).
     * opts: { size: желаемая ширина в px (по умолчанию 140), ecc: 'L'|'M'|'Q'|'H' (по умолчанию 'M') }
     * @return {boolean} true — QR нарисован; false — не получилось, элемент не тронут.
     */
    function render(target, text, opts) {
        opts = opts || {};
        try {
            var el = resolveTarget(target);
            if (!el) {
                return false;
            }
            var qr = encode(text, opts.ecc || 'M');
            el.innerHTML = toSvg(qr, 4, opts.size || 140);
            return true;
        } catch (e) {
            if (typeof console !== 'undefined' && console.warn) {
                console.warn('QR-код не нарисован:', e && e.message);
            }
            return false;
        }
    }

    return {
        encode: encode,
        toSvg: toSvg,
        render: render,
        // Только для автоматической проверки (docs/dev-tools/check_qr.py): разбиение на блоки коррекции.
        blockStructure: function (ver, eccName) {
            var ecl = ECC_INDEX[eccName];
            return {
                numBlocks: NUM_ERROR_CORRECTION_BLOCKS[ecl][ver],
                blockEccLen: ECC_CODEWORDS_PER_BLOCK[ecl][ver],
                rawCodewords: Math.floor(getNumRawDataModules(ver) / 8)
            };
        },
        // Для автоматической проверки ёмкости версий (docs/dev-tools/check_qr.py).
        capacityBytes: function (ver, eccName) {
            var ecl = ECC_INDEX[eccName];
            var ccBits = ver <= 9 ? 8 : 16;
            return Math.floor((getNumDataCodewords(ver, ecl) * 8 - 4 - ccBits) / 8);
        }
    };
});
