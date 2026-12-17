#!/usr/bin/env python3
"""
Сверка переводов без PHP. Запуск: python3 check_i18n.py <корень qarz-pro>

Проверяет:
 1. lang/ru.php и lang/uz.php разбираются целиком (число '=>' == число найденных записей);
 2. нет дублей ключей внутри файла (в PHP дубль молча перезаписывает значение);
 3. наборы ключей ru и uz совпадают;
 4. плейсхолдеры {x} каждого ключа одинаковы в ru и uz;
 5. каждый ключ, использованный в коде, есть в обоих языках (динамические — по префиксу);
 6. имена параметров в вызовах (['qty' => …]) совпадают с плейсхолдерами шаблона;
 7. в строковых литералах кода нет кириллицы (кроме комментариев) — кроме белого списка.
"""
import glob
import os
import re
import sys

ROOT = sys.argv[1] if len(sys.argv) > 1 else '.'
errors, notes = [], []

ENTRY = re.compile(r"""'([A-Za-z0-9_.]+)'\s*=>\s*('(?:[^'\\]|\\.)*'|"(?:[^"\\]|\\.)*")\s*,""")


def decode(lit):
    body = lit[1:-1]
    if lit[0] == "'":
        return re.sub(r"\\([\\'])", r'\1', body)
    out, i = [], 0
    while i < len(body):
        ch = body[i]
        if ch == '\\' and i + 1 < len(body):
            nx = body[i + 1]
            out.append({'n': '\n', 't': '\t', '"': '"', '\\': '\\', '$': '$'}.get(nx, '\\' + nx))
            i += 2
        else:
            out.append(ch)
            i += 1
    return ''.join(out)


def load(lang):
    src = open(f'{ROOT}/lang/{lang}.php', encoding='utf-8').read()
    body = re.sub(r'/\*.*?\*/', '', src, flags=re.S)
    body = re.sub(r'^\s*//.*$', '', body, flags=re.M)
    found = ENTRY.findall(body)
    arrows = len(re.findall(r"=>", body))
    if arrows != len(found):
        errors.append(f'{lang}.php: "=>" встречается {arrows} раз, разобрано записей {len(found)} — есть непонятная строка')
    seen, data = {}, {}
    for k, v in found:
        if k in seen:
            errors.append(f'{lang}.php: дубль ключа {k}')
        seen[k] = True
        data[k] = decode(v)
    return data


ru, uz = load('ru'), load('uz')
print(f'ключей: ru={len(ru)} uz={len(uz)}')

for k in sorted(set(ru) - set(uz)):
    errors.append(f'нет в uz.php: {k}')
for k in sorted(set(uz) - set(ru)):
    errors.append(f'нет в ru.php: {k}')


def ph(s):
    return sorted(set(re.findall(r'\{([a-z_]+)\}', s)))


for k in sorted(set(ru) & set(uz)):
    if ph(ru[k]) != ph(uz[k]):
        errors.append(f'плейсхолдеры расходятся в {k}: ru={ph(ru[k])} uz={ph(uz[k])}')

# ---------- вызовы в коде ----------
files = [f for f in glob.glob(f'{ROOT}/app/**/*.php', recursive=True)] + [f'{ROOT}/public/index.php']
CALL = re.compile(r'(?<![A-Za-z0-9_>$])(?:I18n::tIn|I18n::t|self::tr|static::tr|self::broadcastToStaff|t)\(')


def call_args(src, start):
    """Текст аргументов вызова от '(' до парной ')', учитывая строки."""
    depth, i, n = 0, start, len(src)
    while i < n:
        c = src[i]
        if c in ('"', "'"):
            j = i + 1
            while j < n and src[j] != c:
                j += 2 if src[j] == '\\' else 1
            i = j + 1
            continue
        if c == '(':
            depth += 1
        elif c == ')':
            depth -= 1
            if depth == 0:
                return src[start + 1:i]
        i += 1
    return None


used = {}
dynamic = []
for f in files:
    src = open(f, encoding='utf-8').read()
    for m in CALL.finditer(src):
        callee = m.group(0)
        args = call_args(src, m.end() - 1)
        if args is None:
            continue
        line = src.count('\n', 0, m.start()) + 1
        where = f'{f.replace(ROOT + "/", "")}:{line}'
        # self::tr($lang, $key, …) — язык ПЕРВЫЙ аргумент. Старый вызов tr('ключ', …) без языка
        # в PHP даст TypeError (массив вместо строки), а проверки скобок это не видят.
        if callee == 'self::tr(' and re.match(r"""\s*['\"]""", args):
            errors.append(f'{where}: self::tr() вызван без языка первым аргументом: tr({args.strip()[:50]}…)')
            continue
        # ключ — первый строковый литерал вида a.b.c (у tIn/tr с языком он идёт не первым)
        km = re.search(r"""(?:^|,)\s*'([a-z0-9_]+(?:\.[a-z0-9_]*)+)'\s*(\.|,|$)""", args.strip())
        if not km:
            # t($key) с переменной / не наш вызов — пропускаем, но запомним для заметок
            continue
        key, tail = km.group(1), km.group(2)
        if tail == '.':
            dynamic.append((key, where))
            continue
        used.setdefault(key, []).append((where, callee, args))

for key, where in dynamic:
    if not any(k.startswith(key) for k in ru):
        errors.append(f'{where}: динамический ключ с префиксом {key!r} — в ru.php нет ни одного такого ключа')
    elif not any(k.startswith(key) for k in uz):
        errors.append(f'{where}: динамический ключ с префиксом {key!r} — в uz.php нет ни одного такого ключа')

for key, uses in sorted(used.items()):
    if key not in ru:
        errors.append(f'{uses[0][0]}: ключ {key!r} не определён в ru.php')
    if key not in uz:
        errors.append(f'{uses[0][0]}: ключ {key!r} не определён в uz.php')
    if key not in ru:
        continue
    want = set(ph(ru[key]))
    for where, callee, args in uses:
        given = set(re.findall(r"""['"]([a-z_]+)['"]\s*=>""", args))
        # tr() и broadcastToStaff() сами добавляют {cur} (валюту) в параметры
        auto = {'cur'} if (callee.endswith('tr(') or 'broadcastToStaff' in callee) else set()
        # {shop} подставляет сам I18n::fill() — название магазина (white-label, этап 6), если 'shop' не передан явно
        auto.add('shop')
        missing = want - given - auto
        extra = given - want
        if missing:
            errors.append(f'{where}: для {key!r} не передан параметр {sorted(missing)}')
        if extra:
            errors.append(f'{where}: для {key!r} лишний параметр {sorted(extra)} (в шаблоне нет такого {{плейсхолдера}})')

# ---------- кириллица в литералах кода ----------
CY = re.compile('[А-Яа-яЁё]')
ALLOW_FILES = {
    'app/Core/I18n.php',      # 'ru' => 'Русский' — это название языка, оно должно быть родным
    'app/Core/Migrator.php',  # сообщения только для командной строки (scripts/migrate.php, setup.php), не интерфейс
}


def strip_comments(src):
    out = re.sub(r'/\*.*?\*/', lambda m: re.sub(r'[^\n]', ' ', m.group(0)), src, flags=re.S)
    res = []
    for line in out.split('\n'):
        s = line.lstrip()
        if s.startswith(('//', '*', '#')):
            res.append('')
            continue
        # хвостовой // комментарий — только если до него нет кавычки
        m = re.search(r"(?<!:)//", line)
        if m and line[:m.start()].count("'") % 2 == 0 and line[:m.start()].count('"') % 2 == 0:
            line = line[:m.start()]
        res.append(line)
    return '\n'.join(res)


for f in files:
    rel = os.path.relpath(f, ROOT).replace(os.sep, '/')  # на Windows путь приходит с обратными слэшами
    if rel in ALLOW_FILES:
        continue
    code = strip_comments(open(f, encoding='utf-8').read())
    for i, line in enumerate(code.split('\n'), 1):
        if CY.search(line):
            # во views кириллица допустима только внутри HTML-комментариев/JS-комментариев — они уже вырезаны выше
            errors.append(f'{rel}:{i}: кириллица в коде: {line.strip()[:100]}')

print(f'использовано ключей в коде: {len(used)} (+{len({k for k, _ in dynamic})} динамических префиксов)')
if errors:
    print('\n'.join(errors))
    print(f'\nПРОБЛЕМЫ: {len(errors)}')
    sys.exit(1)
print('OK — переводы согласованы')
