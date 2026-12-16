#!/usr/bin/env python3
"""
Проверка public/assets/js/qr-render.js БЕЗ браузера и без PHP.

Как устроено: Python запускает JS-файл в Node, получает SVG ровно такой, какой
получит страница, рисует из него картинку (разбирая <path> самостоятельно —
чтобы проверялся именно вывод, а не внутренняя матрица) и читает её
независимым декодером OpenCV (cv2.QRCodeDetector). Совпал текст — QR верный.

Что проверяется:
  1. Реальные ссылки привязки Telegram (https://t.me/<бот>?start=<id>).
  2. ВСЕ версии 1–40 × ВСЕ уровни коррекции (L/M/Q/H): самый длинный текст,
     влезающий в версию, и самый короткий, для которого нужна именно она.
     Заодно сверяется, что выбрана ожидаемая версия (то есть таблицы ёмкости
     и числа блоков верные).
  3. UTF-8: кириллица, узбекские ʻ и ’, эмодзи (суррогатные пары).
  4. Каждая из 8 масок принудительно, на разных версиях.
  5. Контроль самого декодера: код с лёгкими повреждениями (1.5%) ДОЛЖЕН читаться
     (значит, коррекция ошибок настоящая), а сильно испорченный — НЕ должен
     (значит, декодер не «читает всё подряд»).

Требуется: Python 3, numpy, opencv (cv2), Pillow, Node.js.
Запуск из корня проекта:  python3 docs/dev-tools/check_qr.py .
"""
import json
import os
import random
import re
import subprocess
import sys
import tempfile

import cv2
import numpy as np
from PIL import Image, ImageDraw

ROOT = sys.argv[1] if len(sys.argv) > 1 else '.'
JS = os.path.abspath(os.path.join(ROOT, 'public/assets/js/qr-render.js'))

NODE_RUNNER = r"""
const qr = require(process.argv[2]);
const cases = JSON.parse(require('fs').readFileSync(process.argv[3], 'utf8'));
const out = cases.map(c => {
    try {
        const m = qr.encode(c.text, c.ecc, c.mask === undefined ? undefined : c.mask);
        return { version: m.version, mask: m.mask, svg: qr.toSvg(m, 4, 0), structure: qr.blockStructure(m.version, c.ecc) };
    } catch (e) { return { error: String(e.message || e) }; }
});
const caps = {};
for (const ecc of ['L','M','Q','H']) { caps[ecc] = []; for (let v = 1; v <= 40; v++) caps[ecc].push(qr.capacityBytes(v, ecc)); }
console.log(JSON.stringify({ out, caps }));
"""


def run_node(cases):
    with tempfile.TemporaryDirectory() as td:
        cj, rj = os.path.join(td, 'cases.json'), os.path.join(td, 'runner.js')
        open(cj, 'w', encoding='utf-8').write(json.dumps(cases, ensure_ascii=False))
        open(rj, 'w', encoding='utf-8').write(NODE_RUNNER)
        r = subprocess.run(['node', rj, JS, cj], capture_output=True, text=True, timeout=300)
        if r.returncode != 0:
            sys.exit('Node упал:\n' + r.stderr[-1500:])
        data = json.loads(r.stdout)
        return data['out'], data['caps']


SVG_VIEWBOX = re.compile(r'viewBox="0 0 (\d+) (\d+)"')
SVG_SEG = re.compile(r'M(\d+),(\d+)h(\d+)v1h-(\d+)z')


def svg_to_modules(svg):
    """Разбираем SVG сами (не доверяя внутренней матрице): белая подложка + чёрные отрезки."""
    total = int(SVG_VIEWBOX.search(svg).group(1))
    grid = np.zeros((total, total), dtype=bool)
    for x, y, w, w2 in SVG_SEG.findall(svg):
        assert w == w2, 'отрезок в SVG несимметричен'
        grid[int(y), int(x):int(x) + int(w)] = True
    return grid


def to_image(grid, scale=8):
    n = grid.shape[0]
    img = Image.new('L', (n * scale, n * scale), 255)
    d = ImageDraw.Draw(img)
    for y in range(n):
        for x in range(n):
            if grid[y, x]:
                d.rectangle([x * scale, y * scale, (x + 1) * scale - 1, (y + 1) * scale - 1], fill=0)
    return np.array(img)


DETECTOR = cv2.QRCodeDetector()
ARUCO = getattr(cv2, 'QRCodeDetectorAruco', None)
ARUCO = ARUCO() if ARUCO else None
# WeChat — отдельная реализация декодера (на основе ZXing, не тот же код, что у встроенного
# cv2.QRCodeDetector). Нужна потому, что встроенный декодер OpenCV ошибочно НЕ читает часть
# корректных кодов версии 21 уровня L (проверено: те же картинки WeChat читает, а данные
# проходят независимую проверку синдромов Рида — Соломона, см. check_qr_syndromes ниже).
WECHAT = cv2.wechat_qrcode_WeChatQRCode() if hasattr(cv2, 'wechat_qrcode_WeChatQRCode') else None


def _to_bytes(text):
    # OpenCV отдаёт байты как str; приводим к байтам обратно без потерь
    try:
        return text.encode('latin-1')
    except UnicodeEncodeError:
        return text.encode('utf-8')


def decode(img):
    """Возвращает (текст-как-байты | None). Три независимых декодера; хватает любого."""
    for det in (DETECTOR, ARUCO):
        if det is None:
            continue
        try:
            text, _, _ = det.detectAndDecode(img)
        except cv2.error:
            continue
        if text:
            return _to_bytes(text)
    if WECHAT is not None:
        try:
            res, _ = WECHAT.detectAndDecode(cv2.cvtColor(img, cv2.COLOR_GRAY2BGR))
        except cv2.error:
            res = None
        if res and res[0]:
            return _to_bytes(res[0])
    return None


# ---------------- независимая проверка кодовых слов (без декодеров) ----------------
# GF(256), многочлен 0x11D — таблицы степеней и логарифмов (другая реализация, чем rsMultiply в JS).
_EXP, _LOG = [0] * 512, [0] * 256
_x = 1
for _i in range(255):
    _EXP[_i], _LOG[_x] = _x, _i
    _x <<= 1
    if _x & 0x100:
        _x ^= 0x11D
for _i in range(255, 512):
    _EXP[_i] = _EXP[_i - 255]


def _gf_mul(a, b):
    return 0 if a == 0 or b == 0 else _EXP[_LOG[a] + _LOG[b]]


def _alignment_positions(ver):
    if ver == 1:
        return []
    n = ver // 7 + 2
    size = ver * 4 + 17
    step = 26 if ver == 32 else -(-(ver * 4 + 4) // (n * 2 - 2)) * 2
    pos = [6]
    p = size - 7
    while len(pos) < n:
        pos.insert(1, p)
        p -= step
    return pos


def check_qr_syndromes(grid, ver, mask, text_bytes, st):
    """Читает модули, снимает маску, раскладывает по блокам и проверяет: у КАЖДОГО блока все
    синдромы Рида — Соломона равны нулю (значит в коде нет ни одной ошибки), а данные
    разбираются обратно в исходный текст. Возвращает строку с причиной или None, если всё верно."""
    q = 4
    n = grid.shape[0] - 2 * q
    if n != ver * 4 + 17:
        return f'размер {n} не соответствует версии {ver}'
    m = grid[q:q + n, q:q + n]
    func = np.zeros((n, n), dtype=bool)
    func[0:9, 0:9] = func[0:9, n - 8:n] = func[n - 8:n, 0:9] = True
    func[6, :] = func[:, 6] = True
    pos = _alignment_positions(ver)
    for i, cy in enumerate(pos):
        for j, cx in enumerate(pos):
            if (i == 0 and j == 0) or (i == 0 and j == len(pos) - 1) or (i == len(pos) - 1 and j == 0):
                continue
            func[cy - 2:cy + 3, cx - 2:cx + 3] = True
    if ver >= 7:
        func[0:6, n - 11:n - 8] = True
        func[n - 11:n - 8, 0:6] = True

    masks = [lambda x, y: (x + y) % 2 == 0, lambda x, y: y % 2 == 0, lambda x, y: x % 3 == 0,
             lambda x, y: (x + y) % 3 == 0, lambda x, y: (x // 3 + y // 2) % 2 == 0,
             lambda x, y: x * y % 2 + x * y % 3 == 0, lambda x, y: (x * y % 2 + x * y % 3) % 2 == 0,
             lambda x, y: ((x + y) % 2 + x * y % 3) % 2 == 0]
    bits = []
    right = n - 1
    while right >= 1:
        if right == 6:
            right = 5
        for vert in range(n):
            for j in range(2):
                x = right - j
                y = (n - 1 - vert) if ((right + 1) & 2) == 0 else vert
                if not func[y, x]:
                    b = bool(m[y, x]) ^ masks[mask](x, y)
                    bits.append(1 if b else 0)
        right -= 2
    raw, nb, ecc_len = st['rawCodewords'], st['numBlocks'], st['blockEccLen']
    if len(bits) < raw * 8:
        return f'прочитано {len(bits)} бит, ожидалось не меньше {raw * 8}'
    cw = [int(''.join(map(str, bits[i * 8:i * 8 + 8])), 2) for i in range(raw)]

    short_n = nb - raw % nb
    short_len = raw // nb
    lens = [short_len + (0 if i < short_n else 1) for i in range(nb)]  # длина блока вместе с ECC
    blocks = [[] for _ in range(nb)]
    k = 0
    # перемешивание по стандарту: байты данных по столбцам, затем байты ECC по столбцам
    max_data = lens[-1] - ecc_len
    for col in range(max_data):
        for b in range(nb):
            if col < lens[b] - ecc_len:
                blocks[b].append(cw[k]); k += 1
    for col in range(ecc_len):
        for b in range(nb):
            blocks[b].append(cw[k]); k += 1
    if k != raw:
        return f'раскладка блоков использовала {k} слов из {raw}'

    for bi, blk in enumerate(blocks):
        for j in range(ecc_len):                    # корни порождающего многочлена: α^0 … α^(ecc-1)
            acc = 0
            for byte in blk:                        # схема Горнера в точке α^j
                acc = _gf_mul(acc, _EXP[j]) ^ byte
            if acc != 0:
                return f'блок {bi}: синдром S{j} = {acc} ≠ 0 — в коде есть ошибки'

    data = []
    for blk in blocks:
        data += blk[:len(blk) - ecc_len]
    bitstr = ''.join(f'{b:08b}' for b in data)
    if bitstr[:4] != '0100':
        return f'режим {bitstr[:4]} вместо 0100 (байты)'
    cc = 8 if ver <= 9 else 16
    length = int(bitstr[4:4 + cc], 2)
    payload = bytes(int(bitstr[4 + cc + 8 * i:4 + cc + 8 * i + 8], 2) for i in range(length))
    if payload != text_bytes:
        return 'данные после разбора не совпали с исходным текстом'
    return None


failures, checked = [], 0


def check(label, text, ecc, mask=None, expect_version=None):
    global checked
    case = {'text': text, 'ecc': ecc}
    if mask is not None:
        case['mask'] = mask
    return label, case, expect_version


def verify(batch):
    global checked
    cases = [c for _, c, _ in batch]
    out, _ = run_node(cases)
    for (label, case, expect_ver), res in zip(batch, out):
        checked += 1
        if 'error' in res:
            failures.append(f'{label}: JS бросил ошибку: {res["error"]}')
            continue
        if expect_ver is not None and res['version'] != expect_ver:
            failures.append(f'{label}: ожидалась версия {expect_ver}, получилась {res["version"]}')
            continue
        grid = svg_to_modules(res['svg'])
        want = case['text'].encode('utf-8')
        # 1) независимая структурная проверка: нет ли ошибок в кодовых словах вообще
        why = check_qr_syndromes(grid, res['version'], res['mask'], want, res['structure'])
        if why:
            failures.append(f'{label}: версия {res["version"]}, маска {res["mask"]}: {why}')
            continue
        # 2) читает ли реальный сканер
        got = decode(to_image(grid))
        if got != want:
            failures.append(f'{label}: версия {res["version"]}, маска {res["mask"]}, '
                            f'ожидали {want[:40]!r}…, прочитали {None if got is None else got[:40]!r}')


# ---------------- 1. реальные ссылки ----------------
rnd = random.Random(20261009)
batch = []
for bot in ('MadeInModaClientBot', 'MadeInModaStaffBot', 'Qarz_Pro_bot'):
    for pid in (1, 7, 42, 1234, 99999):
        batch.append(check(f'ссылка {bot}/{pid}', f'https://t.me/{bot}?start={pid}', 'M'))
verify(batch)

# ---------------- 2. все версии × все уровни ----------------
_, caps = run_node([{'text': 'x', 'ecc': 'M'}])
ALPHABET = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-._~:/?#[]@!$&()*+,;=%'
batch = []
for ecc in 'LMQH':
    for ver in range(1, 41):
        cap = caps[ecc][ver - 1]
        longest = ''.join(rnd.choice(ALPHABET) for _ in range(cap))
        batch.append(check(f'v{ver}-{ecc} максимум ({cap} Б)', longest, ecc, expect_version=ver))
        if ver >= 2:
            shortest_len = caps[ecc][ver - 2] + 1
            shortest = ''.join(rnd.choice(ALPHABET) for _ in range(shortest_len))
            batch.append(check(f'v{ver}-{ecc} минимум ({shortest_len} Б)', shortest, ecc, expect_version=ver))
verify(batch)

# ---------------- 3. юникод ----------------
batch = []
for ecc in 'MQ':
    for s in ('Привет, мир! Салом, дўстлар',
              "O'zbekiston, oʻzbekcha, gʻoya, ma’lumot",
              'Made in Moda — Qarz Pro №1',
              '😀 эмодзи 🎉 и текст',
              'я'):
        batch.append(check(f'unicode {ecc} {s[:14]!r}', s, ecc))
verify(batch)

# ---------------- 4. все 8 масок ----------------
batch = []
for ver_text_len in (5, 25, 60, 120, 400, 1500):
    for mask in range(8):
        text = ''.join(rnd.choice(ALPHABET) for _ in range(ver_text_len))
        batch.append(check(f'маска {mask}, {ver_text_len} Б', text, 'M', mask=mask))
verify(batch)

# ---------------- 5. контроль декодера ----------------
out, _ = run_node([{'text': 'https://t.me/MadeInModaClientBot?start=777', 'ecc': 'H'}])
res = out[0]
grid = svg_to_modules(res['svg'])
n = grid.shape[0]
quiet = 4
size = n - 2 * quiet


def damaged(frac, seed):
    g = grid.copy()
    r = random.Random(seed)
    cells = [(y, x) for y in range(quiet + 9, quiet + size - 9) for x in range(quiet + 9, quiet + size - 9)]
    # портим только область данных, не трогая «глазки» и служебные линии (рядом с ними — не трогаем)
    for y, x in r.sample(cells, int(len(cells) * frac)):
        g[y, x] = not g[y, x]
    return g


light_ok = sum(decode(to_image(damaged(0.015, s))) == b'https://t.me/MadeInModaClientBot?start=777' for s in range(10))
heavy_bad = sum(decode(to_image(damaged(0.45, s))) is None for s in range(10))
checked += 20
if light_ok < 8:
    failures.append(f'контроль: лёгкие повреждения (1.5%) читаются только в {light_ok}/10 случаев — коррекция ошибок подозрительна')
if heavy_bad < 9:
    failures.append(f'контроль: сильно испорченный код (45%) всё равно читается в {10 - heavy_bad}/10 случаев — декодер «читает всё подряд»')
print(f'контроль декодера: 1.5% повреждений читается {light_ok}/10, 45% не читается {heavy_bad}/10')

print(f'проверено кодов: {checked}')
if failures:
    print('\n'.join(failures[:40]))
    if len(failures) > 40:
        print(f'… и ещё {len(failures) - 40}')
    print(f'\nПРОБЛЕМЫ: {len(failures)}')
    sys.exit(1)
print('OK — все QR-коды читаются независимым декодером')
