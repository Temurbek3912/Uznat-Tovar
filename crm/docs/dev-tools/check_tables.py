#!/usr/bin/env python3
"""
Проверка таблиц-карточек: <table class="data stack-sm"> (на телефоне строка превращается в карточку).

Подпись каждой ячейки скрипт в layout.php берёт из заголовка столбца с тем же НОМЕРОМ. Поэтому, если в шапку добавили
столбец, а в строку нет (или наоборот), или в строке есть colspan/rowspan, подписи «съезжают»: «Сумма» окажется над датой.
Ни PHP, ни браузер на это не ругаются — видно только глазами на телефоне.

Правила для каждой таблицы с классом stack-sm:
  1. в <thead> ровно одна строка, и число <th> в ней равно числу <td> в каждой литеральной строке <tbody><tr>;
  2. нет colspan и rowspan;
  3. есть <thead> (иначе подписей не будет вообще).
Исключение — строка-сообщение <tr class="stack-note"> («Корзина пуста»): в ней ровно одна <td colspan="N"> на всю ширину.
Строки, которые страница рисует из JS (корзина), этой проверкой не покрыты — их подписи проверяет preview/table-fit.js.
  4. между ячейками строки нет PHP-условий и циклов: «<?php if … ?><td>…</td><?php endif; ?>» не поддерживается — ячейка
     должна быть всегда, пусть и пустая (условие допустимо ВНУТРИ <td>). Иначе число ячеек зависит от данных и подписи
     съедут на части строк; простой подсчёт <td> этого не видит, потому что «if» лежит вне тегов и ячейка в исходнике есть.

Запуск из корня проекта:   python3 docs/dev-tools/check_tables.py app
"""
import pathlib
import re
import sys

PHP_BLOCK = re.compile(r'<\?.*?\?>', re.S)
TABLE = re.compile(r'<table\b([^>]*)>(.*?)</table>', re.S | re.I)


def blank_php(src: str) -> str:
    """PHP-вставки → пробелы той же длины (номера строк сохраняются; «>» в «?>» не рвёт теги)."""
    return PHP_BLOCK.sub(lambda m: re.sub(r'[^\n]', ' ', m.group(0)), src)


def check(path: pathlib.Path):
    src = path.read_text(encoding='utf-8')
    clean = blank_php(src)
    problems, found = [], 0
    for m in TABLE.finditer(clean):
        attrs, body = m.group(1), m.group(2)
        cls = re.search(r'class\s*=\s*"([^"]*)"', attrs)
        if not cls or 'stack-sm' not in cls.group(1).split():
            continue
        found += 1
        line = clean.count('\n', 0, m.start()) + 1
        head = re.search(r'<thead\b.*?</thead>', body, re.S | re.I)
        if not head:
            problems.append((line, 'у таблицы stack-sm нет <thead> — подписей в карточках не будет'))
            continue
        head_rows = re.findall(r'<tr\b.*?</tr>', head.group(0), re.S | re.I)
        if len(head_rows) != 1:
            problems.append((line, f'в <thead> должна быть одна строка, найдено {len(head_rows)}'))
            continue
        n_th = len(re.findall(r'<th\b', head_rows[0], re.I))
        tbody = re.search(r'<tbody\b.*?</tbody>', body, re.S | re.I)
        body_start = m.start(2)
        tbody_start = body_start + (tbody.start() if tbody else 0)
        row_matches = list(re.finditer(r'<tr\b.*?</tr>', tbody.group(0) if tbody else '', re.S | re.I))
        if not row_matches:
            problems.append((line, 'в <tbody> не найдено ни одной строки <tr>'))
        for rm in row_matches:
            a, b = tbody_start + rm.start(), tbody_start + rm.end()
            row_clean, row_src = clean[a:b], src[a:b]          # blank_php сохраняет длину: смещения совпадают
            row_line = clean.count('\n', 0, a) + 1
            row_tag = re.match(r'<tr\b[^>]*>', row_clean, re.I).group(0)
            if re.search(r'class\s*=\s*"[^"]*\bstack-note\b', row_tag):      # строка-сообщение: одна ячейка на всю ширину
                span = re.search(r'colspan\s*=\s*"?(\d+)', row_clean, re.I)
                if len(re.findall(r'<td\b', row_clean, re.I)) != 1 or not span or int(span.group(1)) != n_th:
                    problems.append((row_line, f'строка stack-note: нужна ровно одна <td colspan="{n_th}"> (по числу столбцов шапки)'))
                continue
            if re.search(r'\b(colspan|rowspan)\s*=', row_clean, re.I):
                problems.append((row_line, 'colspan/rowspan в строке таблицы stack-sm: подписи ячеек поедут (для сообщения — <tr class="stack-note">)'))
            n_td = len(re.findall(r'<td\b', row_clean, re.I))
            if n_td != n_th:
                problems.append((row_line, f'столбцов в шапке {n_th}, ячеек в строке {n_td}: подписи в карточках съедут'))
            between = re.sub(r'<td\b.*?</td>', '', row_src, flags=re.S | re.I)   # то, что лежит МЕЖДУ ячейками
            if re.search(r'<\?(php)?\s*(if|elseif|else|endif|foreach|endforeach|for|endfor|while|endwhile|switch)\b', between):
                problems.append((row_line, 'PHP-условие или цикл между ячейками строки: число ячеек зависит от данных, подписи съедут'))
    return found, problems


def main(argv):
    roots = [pathlib.Path(a) for a in argv[1:]] or [pathlib.Path('app')]
    files = []
    for root in roots:
        files += [root] if root.is_file() else sorted(root.rglob('*.php'))
    total, tables = 0, 0
    for f in files:
        found, problems = check(f)
        tables += found
        for line, text in problems:
            print(f'{f}:{line}: {text}')
            total += 1
    if total:
        print(f'\nНАЙДЕНО проблем: {total}')
        return 1
    print(f'OK — таблиц stack-sm: {tables}, шапка и строки согласованы')
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
