#!/usr/bin/env python3
"""
Кнопки и ссылки только с иконкой (внутри нет текста) обязаны иметь aria-label.

Без него экранный диктор читает такую кнопку как «кнопка» или «ссылка» без названия; атрибут title для этого ненадёжен.
Страж проходит по ВСЕМ вьюхам — в том числе по условным ветвям, которых нет в данных заглушки превью (например, кнопка
удаления показывается только у пустой категории). Иконка — вставка <?= Icon::svg(...) ?>. Строки, которые рисует JS
(корзина продажи), проверяет docs/dev-tools/preview/cart-a11y.js.

Запуск из корня проекта:   python3 docs/dev-tools/check_a11y.py app
"""
import pathlib
import re
import sys

PHP_BLOCK = re.compile(r'<\?.*?\?>', re.S)
ELEMENT = re.compile(r'<(a|button)\b([^>]*)>(.*?)</\1>', re.S | re.I)
ICON = re.compile(r'<\?=\s*Icon::svg\([^)]*\)\s*\?>')


def blank_php(src: str) -> str:
    """PHP-вставки → пробелы той же длины: «>» в «?>» не рвёт теги, смещения совпадают с исходником."""
    return PHP_BLOCK.sub(lambda m: re.sub(r'[^\n]', ' ', m.group(0)), src)


def check(path: pathlib.Path):
    src = path.read_text(encoding='utf-8')
    clean = blank_php(src)
    problems, icon_only = [], 0
    for m in ELEMENT.finditer(clean):
        inner_src = src[m.start(3):m.end(3)]                   # внутренность — из исходника (там видна вставка Icon::svg)
        if not ICON.search(inner_src):
            continue
        if re.sub(r'\s+', '', ICON.sub('', inner_src)):         # кроме иконки есть ещё что-то (текст, <span>, PHP) — не «только иконка»
            continue
        icon_only += 1
        if not re.search(r'\baria-label\s*=', m.group(2), re.I):
            problems.append((clean.count('\n', 0, m.start()) + 1, f'<{m.group(1)}> только с иконкой, но без aria-label'))
    return icon_only, problems


def main(argv):
    roots = [pathlib.Path(a) for a in argv[1:]] or [pathlib.Path('app')]
    files = []
    for root in roots:
        files += [root] if root.is_file() else sorted(root.rglob('*.php'))
    total, icons = 0, 0
    for f in files:
        n, problems = check(f)
        icons += n
        for line, text in problems:
            print(f'{f}:{line}: {text}')
            total += 1
    if total:
        print(f'\nНАЙДЕНО проблем: {total}')
        return 1
    print(f'OK — кнопок/ссылок только с иконкой: {icons}, у всех есть aria-label')
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
