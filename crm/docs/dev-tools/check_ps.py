#!/usr/bin/env python3
"""
Статическая проверка PowerShell-скриптов БЕЗ PowerShell (его в песочнице Claude нет).
Не заменяет запуск на Windows — ловит самые частые поломки после правок.

Проверяет:
  1. Баланс и порядок (), {}, [] — с учётом строк '...' и "...", here-string (@"…"@, @'…'@),
     комментариев (# и <# … #>), ${имя} и экранирования обратной кавычкой.
  2. Опечатки в именах команд: каждое имя вида Глагол-Существительное должно быть либо функцией,
     объявленной в этом же файле, либо из списка известных команд (KNOWN ниже).
  3. Вызовы собственных функций до их объявления с верхнего уровня скрипта (там функцию нужно объявить ДО
     вызова; внутри тела другой функции вызов ищется при выполнении — так можно).
  4. Конструкции только для PowerShell 7 (&&, ||, ??, ?.), которых нет в Windows PowerShell 5.1.
  5. Присваивание автоматическим переменным ($Pid, $Args, $Host, $Error, $Input, $Home, $Matches).
  6. Файл с не-ASCII (русский текст) без UTF-8 BOM: PowerShell 5.1 прочитает его как ANSI и сломается.
  7. Переменная используется, но нигде не задана (опечатка в имени).

Запуск:  python3 docs/dev-tools/check_ps.py installer/launcher/launch.ps1 installer/build_installer.ps1
"""
import re
import sys

KNOWN = set('''
Get-Item Get-Content Set-Content Add-Content Test-Path New-Item Remove-Item Move-Item Copy-Item
Join-Path Split-Path Start-Process Stop-Process Get-Process Start-Sleep Get-Date New-Object Add-Type
Write-Host Get-ChildItem Sort-Object Select-Object Where-Object ConvertTo-Json ConvertFrom-Json
Get-CimInstance Get-ItemProperty Out-Null Write-Output Write-Error Start-Transcript Get-FileHash Get-Command Out-Host
Resolve-Path Measure-Object ForEach-Object
'''.split())

PS7_ONLY = [(re.compile(r'&&'), '&&'), (re.compile(r'\|\|'), '||'), (re.compile(r'\?\?'), '??'), (re.compile(r'\?\.'), '?.')]
AUTOVARS = re.compile(r'\$(Pid|Args|Host|Error|Input|Home|Matches|PSItem|PSScriptRoot|MyInvocation)\s*=(?!=)', re.I)
PAIRS = {')': '(', ']': '[', '}': '{'}


def strip(src, errors, path):
    """Возвращает (код_без_строк_и_комментариев, список_объявленных_функций). Строки/комментарии
    заменяются пробелами, переводы строк сохраняются — номера строк остаются верными."""
    out = []
    i, n = 0, len(src)
    stack = []

    def blank(s):
        return re.sub(r'[^\n]', ' ', s)

    while i < n:
        c = src[i]
        nxt = src[i + 1] if i + 1 < n else ''

        # блочный комментарий <# ... #>
        if c == '<' and nxt == '#':
            j = src.find('#>', i + 2)
            if j == -1:
                errors.append(f'{path}:{src.count(chr(10), 0, i) + 1}: не закрыт блочный комментарий <# #>')
                break
            out.append(blank(src[i:j + 2]))
            i = j + 2
            continue
        # строчный комментарий
        if c == '#':
            j = src.find('\n', i)
            j = n if j == -1 else j
            out.append(blank(src[i:j]))
            i = j
            continue
        # here-string @" ... "@  и  @' ... '@  (открывающая пара — в конце строки, закрывающая — в начале)
        if c == '@' and nxt in ('"', "'") and re.match(r'[ \t]*\r?\n', src[i + 2:i + 6] or ''):
            q = nxt
            m = re.compile(r'\n' + q + r'@').search(src, i + 2)
            if not m:
                errors.append(f'{path}:{src.count(chr(10), 0, i) + 1}: не закрыт here-string @{q}…{q}@')
                break
            out.append(blank(src[i:m.end()]))
            i = m.end()
            continue
        # переменная ${...}
        if c == '$' and nxt == '{':
            j = src.find('}', i + 2)
            if j == -1:
                errors.append(f'{path}:{src.count(chr(10), 0, i) + 1}: не закрыта ${{…}}')
                break
            out.append(blank(src[i:j + 1]))
            i = j + 1
            continue
        # строка в одинарных кавычках ('' внутри — это одна кавычка)
        if c == "'":
            j = i + 1
            while j < n:
                if src[j] == "'":
                    if j + 1 < n and src[j + 1] == "'":
                        j += 2
                        continue
                    break
                j += 1
            else:
                errors.append(f'{path}:{src.count(chr(10), 0, i) + 1}: не закрыта строка в одинарных кавычках')
                break
            out.append(blank(src[i:j + 1]))
            i = j + 1
            continue
        # строка в двойных кавычках (обратная кавычка экранирует; "" внутри — одна кавычка)
        if c == '"':
            j = i + 1
            while j < n:
                if src[j] == '`':
                    if src[j + 1:j + 2] == '\n':
                        # `<перевод строки> ВНУТРИ строки: PowerShell склеит строки без переноса. Почти всегда это
                        # испорченный `r`n (инструмент правки превратил \r\n в настоящие переводы строки).
                        errors.append(f'{path}:{src.count(chr(10), 0, j) + 1}: обратная кавычка перед переводом строки '
                                      f'внутри строки в кавычках — вероятно, повреждённый `r`n')
                    j += 2
                    continue
                if src[j] == '"':
                    if j + 1 < n and src[j + 1] == '"':
                        j += 2
                        continue
                    break
                j += 1
            else:
                errors.append(f'{path}:{src.count(chr(10), 0, i) + 1}: не закрыта строка в двойных кавычках')
                break
            out.append(blank(src[i:j + 1]))
            i = j + 1
            continue
        # обратная кавычка вне строки: экранирует следующий символ
        if c == '`':
            out.append('  ')
            i += 2
            continue

        out.append(c)
        i += 1
    return ''.join(out)


# Переменные, которые PowerShell создаёт сам или которые мы берём из окружения.
BUILTIN_VARS = {'_', 'true', 'false', 'null', 'args', 'psscriptroot', 'psversiontable', 'lastexitcode',
                'erroractionpreference', 'progresspreference', 'psitem', 'myinvocation', 'env', 'script', 'global',
                'psboundparameters', 'pshome', 'pwd', 'profile'}


def check_vars(path, code, errors):
    """Правило 7: имя переменной используется, но нигде в файле не задано (присваивание, параметр,
    foreach, параметр функции). Почти всегда это опечатка: в PowerShell неизвестная переменная молча
    равна $null, и скрипт ведёт себя странно, не падая."""
    used = {}
    # Переменные окружения ($env:ИМЯ) — не обычные переменные: их задавать в файле не нужно.
    scan = re.sub(r'\$env:[A-Za-z_][A-Za-z0-9_]*', lambda m: ' ' * len(m.group(0)), code, flags=re.I)
    for m in re.finditer(r'\$(?:(?:script|global):)?([A-Za-z_][A-Za-z0-9_]*)', scan):
        used.setdefault(m.group(1).lower(), scan.count('\n', 0, m.start()) + 1)
    defined = set()
    for m in re.finditer(r'\$(?:script:|global:)?([A-Za-z_][A-Za-z0-9_]*)\s*(?:\.[A-Za-z_][\w]*\s*)?(?:[-+*/]?=)(?!=)', code):
        defined.add(m.group(1).lower())
    for m in re.finditer(r'\[[^\]\n]+\]\s*\$([A-Za-z_][A-Za-z0-9_]*)', code):      # [type]$param
        defined.add(m.group(1).lower())
    for m in re.finditer(r'foreach\s*\(\s*\$([A-Za-z_][A-Za-z0-9_]*)', code, re.I):
        defined.add(m.group(1).lower())
    for m in re.finditer(r'(?is)\bparam\s*\((.*?)\)\s*\n\s*\$ErrorActionPreference', code):  # param-блок скрипта
        for v in re.finditer(r'\$([A-Za-z_][A-Za-z0-9_]*)', m.group(1)):
            defined.add(v.group(1).lower())
    for m in re.finditer(r'(?im)^\s*function\s+[\w-]+\s*\(([^)]*)\)', code):          # function F($a, [int]$b)
        for v in re.finditer(r'\$([A-Za-z_][A-Za-z0-9_]*)', m.group(1)):
            defined.add(v.group(1).lower())
    for name, ln in sorted(used.items(), key=lambda kv: kv[1]):
        if name not in defined and name not in BUILTIN_VARS:
            errors.append(f'{path}:{ln}: переменная ${name} используется, но нигде не задана (опечатка?)')


def check(path):
    raw = open(path, 'rb').read()
    errors = []
    # Правило 6: Windows PowerShell 5.1 читает .ps1 без BOM как ANSI. Байты русских букв Б В Г Д ё при этом
    # превращаются в типографские кавычки, и скрипт ломается при разборе. Файл с не-ASCII ОБЯЗАН иметь BOM.
    if any(b > 127 for b in raw) and not raw.startswith(b'\xef\xbb\xbf'):
        errors.append(f'{path}:1: в файле есть не-ASCII символы, но нет UTF-8 BOM — Windows PowerShell 5.1 прочитает его '
                      f'как ANSI и сломается на русских буквах (Б, В, Г, Д, ё превращаются в кавычки)')
    src = raw.decode('utf-8-sig')
    code = strip(src, errors, path)
    if errors and not any('BOM' in e for e in errors):
        return errors

    # 1. скобки
    stack = []
    line = 1
    for idx, ch in enumerate(code):
        if ch == '\n':
            line += 1
        elif ch in '([{':
            stack.append((ch, line))
        elif ch in ')]}':
            if not stack:
                errors.append(f'{path}:{line}: лишняя «{ch}»')
            elif stack[-1][0] != PAIRS[ch]:
                o, l = stack[-1]
                errors.append(f'{path}:{line}: «{ch}» закрывает «{o}» из строки {l}')
                stack.pop()
            else:
                stack.pop()
    for o, l in stack:
        errors.append(f'{path}:{l}: не закрыта «{o}»')

    # 2-3. команды и порядок объявления функций
    defined = {}
    for m in re.finditer(r'(?im)^\s*function\s+([A-Za-z][\w-]*)', code):
        defined.setdefault(m.group(1), code.count('\n', 0, m.start()) + 1)
    names_in_code = [(m.group(0), code.count('\n', 0, m.start()) + 1)
                     for m in re.finditer(r'(?<![\w$.\\/-])[A-Z][a-z]+-[A-Z][A-Za-z]+(?![\w-])', code)]
    declared_lines = set(defined.values())
    # Тела функций: вызов ВНУТРИ функции ищется при её выполнении, поэтому функция может звать ту, что объявлена
    # ниже. Раньше объявления нельзя звать только с верхнего уровня скрипта (там команды выполняются по порядку).
    bodies = []
    for m in re.finditer(r'(?im)^\s*function\s+[A-Za-z][\w-]*[^{]*\{', code):
        depth, j = 1, m.end()
        while j < len(code) and depth:
            if code[j] == '{':
                depth += 1
            elif code[j] == '}':
                depth -= 1
            j += 1
        bodies.append((code.count('\n', 0, m.start()) + 1, code.count('\n', 0, j) + 1))

    def in_body(ln):
        return any(a <= ln <= b for a, b in bodies)

    for name, ln in names_in_code:
        if name in defined:
            if ln < defined[name] and ln not in declared_lines and not in_body(ln):
                errors.append(f'{path}:{ln}: функция {name} вызывается раньше, чем объявлена (строка {defined[name]})')
        elif name not in KNOWN and not re.match(r'(?i)^(Add|Remove|New|Set|Get|Write|Test|Start|Stop|Wait)-(Type|Item|Object)$', name):
            errors.append(f'{path}:{ln}: неизвестная команда {name} (опечатка? или добавьте в KNOWN)')

    check_vars(path, code, errors)

    # 4-5. PowerShell 7 и автоматические переменные
    for ln, text in enumerate(code.split('\n'), 1):
        for rx, label in PS7_ONLY:
            if rx.search(text):
                errors.append(f'{path}:{ln}: «{label}» есть только в PowerShell 7, в Windows PowerShell 5.1 не работает')
        if AUTOVARS.search(text):
            errors.append(f'{path}:{ln}: присваивание автоматической переменной: {text.strip()[:70]}')
    return errors


if __name__ == '__main__':
    bad = []
    for p in sys.argv[1:]:
        path = p
        bad += check(p)
    if bad:
        print('\n'.join(bad))
        print(f'\nПРОБЛЕМЫ: {len(bad)}')
        sys.exit(1)
    print(f'OK — {len(sys.argv) - 1} файлов: скобки, команды и синтаксис PowerShell 5.1 в порядке')
