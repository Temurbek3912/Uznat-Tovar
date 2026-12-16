#!/usr/bin/env python3
"""
Статическая проверка PHP без интерпретатора (его в песочнице нет).

Это НЕ парсер PHP, но он по-настоящему токенизирует файл, а не считает
символы регулярками:
  * отделяет PHP от inline-HTML (<?php ... ?>, <?= ... ?>), как во views;
  * пропускает содержимое строк '...' и "...", комментарии //, #, /* */,
    heredoc/nowdoc;
  * проверяет баланс и ПОРЯДОК вложенности (), [], {} со стеком;
  * проверяет альтернативный синтаксис: if(...): / elseif / else: / endif;
    foreach: / endforeach; for: / while: / switch: — тип закрытия должен
    совпадать с типом открытия.
Ловит: пропавшую/лишнюю скобку, незакрытую строку, неверный endif,
оборванный <?php. Не ловит: опечатки в именах, неверные типы, логику.
"""
import re
import sys

ALT_OPEN = {'if', 'foreach', 'for', 'while', 'switch'}
ALT_CLOSE = {'endif': 'if', 'endforeach': 'foreach', 'endfor': 'for', 'endwhile': 'while', 'endswitch': 'switch'}
PAIRS = {')': '(', ']': '[', '}': '{'}


def line_of(src, pos):
    return src.count('\n', 0, pos) + 1


def check(path):
    src = open(path, encoding='utf-8').read()
    errors = []
    n = len(src)
    i = 0
    stack = []        # (символ, позиция)
    alt = []          # (тип конструкции, позиция) — для if: ... endif;
    # Файл может начинаться с inline-HTML (views) — режим определяем сканированием.
    in_php = False
    php_blocks = 0

    def err(msg, pos):
        errors.append(f'{path}:{line_of(src, pos)}: {msg}')

    while i < n:
        if not in_php:
            m = re.compile(r'<\?(php\b|=)?').search(src, i)
            if not m:
                break
            i = m.end()
            in_php = True
            php_blocks += 1
            continue

        c = src[i]

        # конец PHP-блока
        if c == '?' and src.startswith('?>', i):
            in_php = False
            i += 2
            continue

        # комментарии
        if c == '#' and not src.startswith('#[', i):
            j = i
            while j < n and src[j] != '\n' and not src.startswith('?>', j):
                j += 1
            i = j
            continue
        if c == '/' and src.startswith('//', i):
            j = i
            while j < n and src[j] != '\n' and not src.startswith('?>', j):
                j += 1
            i = j
            continue
        if c == '/' and src.startswith('/*', i):
            j = src.find('*/', i + 2)
            if j == -1:
                err('незакрытый комментарий /* */', i)
                break
            i = j + 2
            continue

        # heredoc / nowdoc
        if c == '<' and src.startswith('<<<', i):
            m = re.compile(r"<<<\s*(['\"]?)([A-Za-z_][A-Za-z0-9_]*)\1\r?\n").match(src, i)
            if m:
                label = m.group(2)
                end = re.compile(r'^[ \t]*' + re.escape(label) + r'\b', re.M).search(src, m.end())
                if not end:
                    err(f'незакрытый heredoc {label}', i)
                    break
                i = end.end()
                continue

        # строки
        if c in ('"', "'"):
            j = i + 1
            while j < n:
                if src[j] == '\\':
                    j += 2
                    continue
                if src[j] == c:
                    break
                j += 1
            else:
                err(f'незакрытая строка {c}…', i)
                break
            i = j + 1
            continue

        # скобки
        if c in '([{':
            stack.append((c, i))
            i += 1
            continue
        if c in ')]}':
            if not stack:
                err(f'лишняя закрывающая {c}', i)
            elif stack[-1][0] != PAIRS[c]:
                o, p = stack[-1]
                err(f'«{c}» закрывает «{o}» из строки {line_of(src, p)}', i)
                stack.pop()
            else:
                stack.pop()
            i += 1
            continue

        # ключевые слова альтернативного синтаксиса
        if c.isascii() and (c.isalpha() or c == '_'):
            m = re.compile(r'[A-Za-z_][A-Za-z0-9_]*').match(src, i)
            word = m.group(0)
            prev = src[i - 1] if i > 0 else ''
            is_member = prev in ('>', ':', '$', '\\')  # ->name, ::name, $name, \Namespace
            kw = word.lower()
            j = m.end()
            if not is_member:
                if kw in ALT_OPEN or kw == 'elseif':
                    # найти скобку условия и её закрытие
                    k = j
                    while k < n and src[k] in ' \t\r\n':
                        k += 1
                    if k < n and src[k] == '(':
                        depth, p = 0, k
                        while p < n:
                            ch = src[p]
                            if ch in ('"', "'"):
                                q = p + 1
                                while q < n and src[q] != ch:
                                    q += 2 if src[q] == '\\' else 1
                                p = q + 1
                                continue
                            if ch == '(':
                                depth += 1
                            elif ch == ')':
                                depth -= 1
                                if depth == 0:
                                    break
                            p += 1
                        q = p + 1
                        while q < n and src[q] in ' \t\r\n':
                            q += 1
                        if q < n and src[q] == ':' and not src.startswith('::', q):
                            if kw == 'elseif':
                                if not alt or alt[-1][0] != 'if':
                                    err('elseif: без открытого if:', i)
                            else:
                                alt.append((kw, i))
                elif kw == 'else':
                    k = j
                    while k < n and src[k] in ' \t\r\n':
                        k += 1
                    if k < n and src[k] == ':' and not src.startswith('::', k):
                        if not alt or alt[-1][0] != 'if':
                            err('else: без открытого if:', i)
                elif kw in ALT_CLOSE:
                    if not alt:
                        err(f'{kw} без открывающего {ALT_CLOSE[kw]}(): ', i)
                    elif alt[-1][0] != ALT_CLOSE[kw]:
                        o, p = alt[-1]
                        err(f'{kw} закрывает {o}: из строки {line_of(src, p)}', i)
                        alt.pop()
                    else:
                        alt.pop()
            i = j
            continue

        i += 1

    for o, p in stack:
        err(f'не закрыта «{o}»', p)
    for o, p in alt:
        err(f'не закрыт {o}: (нет end{o})', p)
    return errors


if __name__ == '__main__':
    files = sys.argv[1:]
    bad = []
    for f in files:
        bad += check(f)
    if bad:
        print('\n'.join(bad))
        print(f'\nПРОБЛЕМЫ: {len(bad)} в {len(files)} файлах')
        sys.exit(1)
    print(f'OK — {len(files)} файлов: скобки и if/endif сбалансированы')
