#!/usr/bin/env python3
"""
Статическая проверка скрипта Inno Setup (.iss) БЕЗ компилятора (его в песочнице Claude нет).
Не заменяет сборку на Windows — ловит опечатки, из-за которых ISCC.exe остановился бы с ошибкой.

Проверяет:
  1. Файл с не-ASCII (русский) имеет UTF-8 BOM — иначе Inno Setup читает его как ANSI и портит кириллицу.
  2. Имена параметров в каждом разделе ([Files], [Icons], [Run] …) — допустимые.
  3. Значения Flags — допустимые для своего раздела.
  4. Функции из Check:/BeforeInstall:/AfterInstall: объявлены в [Code].
  5. {cm:Имя} — сообщение определено для ВСЕХ языков из [Languages] (или это встроенное сообщение Inno).
  6. {#Имя} — определено через #define; в #if/#endif и #ifndef/#endif поровну.
  7. Кавычки: после подстановки {#Имя} в каждой строке чётное число кавычек (нечётное = значение разорвано).
  8. Tasks: ссылается на объявленные задачи; неизвестные константы {…} (опечатки) — нет.
  9. Баланс begin/case/try и end в [Code].

Запуск:  python3 docs/dev-tools/check_iss.py installer/qarz-pro.iss
"""
import re
import sys

PARAMS = {
    'Files': 'Source DestDir DestName Flags Check Excludes Components Tasks Permissions BeforeInstall AfterInstall Languages Attribs FontInstall StrongAssemblyName CopyMode ExternalSize',
    'Icons': 'Name Filename Parameters WorkingDir HotKey Comment IconFilename IconIndex AppUserModelID Flags Components Tasks Languages Check BeforeInstall AfterInstall',
    'Run': 'Filename Description Parameters WorkingDir StatusMsg RunOnceId Verb Flags Components Tasks Languages Check BeforeInstall AfterInstall',
    'UninstallRun': 'Filename Description Parameters WorkingDir StatusMsg RunOnceId Verb Flags Components Tasks Languages Check BeforeInstall AfterInstall',
    'Dirs': 'Name Attribs Permissions Flags Components Tasks Languages Check BeforeInstall AfterInstall',
    'Tasks': 'Name Description GroupDescription Flags Components Languages Check',
    'Languages': 'Name MessagesFile LicenseFile InfoBeforeFile InfoAfterFile',
    'UninstallDelete': 'Type Name Tasks Components Languages Check',
    'InstallDelete': 'Type Name Tasks Components Languages Check',
}
FLAGS = {
    'Files': 'allowunsafefiles comparetimestamp confirmoverwrite createallsubdirs deleteafterinstall dontcopy dontverifychecksum external fontisnttruetype gacinstall ignoreversion isreadme nocompression noencryption noregerror onlyifdestfileexists onlyifdoesntexist overwritereadonly promptifolder recursesubdirs regserver regtypelib replacesameversion restartreplace setntfscompression sharedfile skipifsourcedoesntexist sortfilesbyextension sortfilesbyname touch uninsneveruninstall uninsremovereadonly uninsrestartdelete uninsnosharedfileprompt unsetntfscompression solidbreak 32bit 64bit',
    'Icons': 'closeonexit createonlyiffileexists dontcloseonexit foldershortcut runmaximized runminimized uninsneveruninstall useapppaths',
    'Run': '32bit 64bit hidewizard nowait postinstall runascurrentuser runasoriginaluser runhidden runmaximized runminimized shellexec skipifdoesntexist skipifnotsilent skipifsilent unchecked waituntilidle waituntilterminated dontlogparameters',
    'UninstallRun': '32bit 64bit hidewizard nowait postinstall runascurrentuser runasoriginaluser runhidden runmaximized runminimized shellexec skipifdoesntexist skipifnotsilent skipifsilent unchecked waituntilidle waituntilterminated dontlogparameters',
    'Dirs': 'deleteafterinstall setntfscompression uninsalwaysuninstall uninsneveruninstall unsetntfscompression',
    'Tasks': 'checkablealone checkedonce dontinheritcheck exclusive restart unchecked',
}
BUILTIN_CM = {'CreateDesktopIcon', 'AdditionalIcons', 'LaunchProgram', 'UninstallProgram', 'ProgramOnTheWeb',
              'AssocFileExtension', 'CreateQuickLaunchIcon', 'AutoStartProgram', 'NameAndVersion', 'AssocingFileExtension'}
KNOWN_CONST = {'app', 'tmp', 'sys', 'group', 'autodesktop', 'autoprograms', 'userdesktop', 'localappdata', 'win',
               'cm', 'src', 'sd', 'pf', 'autopf', 'commonappdata', 'userappdata', 'userdocs', 'cf', 'dao', 'fonts',
               'userstartup', 'userprograms', 'autostartup', 'commonprograms', 'commonstartup', 'commondesktop'}


def split_params(line, with_end=False):
    """Разбирает 'Имя: "значение"; Имя2: значение2' с учётом кавычек (внутри — удвоенные "").
    with_end=True — вернуть ещё позицию, до которой строка разобрана (если не до конца — значение «разорвано»)."""
    out, i, n = [], 0, len(line)
    while i < n:
        m = re.compile(r'\s*([A-Za-z]+)\s*:\s*').match(line, i)
        if not m:
            break
        name = m.group(1)
        i = m.end()
        if i < n and line[i] == '"':
            j = i + 1
            while j < n:
                if line[j] == '"':
                    if j + 1 < n and line[j + 1] == '"':
                        j += 2
                        continue
                    break
                j += 1
            out.append((name, line[i + 1:j]))
            i = j + 1
        else:
            j = line.find(';', i)
            j = n if j == -1 else j
            out.append((name, line[i:j].strip()))
            i = j
        while i < n and line[i] in ' \t;':
            i += 1
    return (out, i) if with_end else out


def check(path):
    raw = open(path, 'rb').read()
    errors = []
    if any(b > 127 for b in raw) and not raw.startswith(b'\xef\xbb\xbf'):
        errors.append(f'{path}:1: в файле есть не-ASCII (русский), но нет UTF-8 BOM — Inno Setup прочитает кириллицу как ANSI и испортит')
    text = raw.decode('utf-8-sig')
    lines = text.split('\n')

    # ---- #define ----
    defines = {}
    for ln, l in enumerate(lines, 1):
        m = re.match(r'\s*#define\s+(\w+)\s+(.*?)\s*$', l)
        if m:
            val = m.group(2)
            if val.startswith('"') and val.endswith('"') and '+' not in val:
                defines[m.group(1)] = val[1:-1].replace('""', '"')       # ISPP: "" внутри литерала = одна кавычка
            else:
                defines[m.group(1)] = 'EXPR'                              # выражение — значение не раскрываем
    opens = len(re.findall(r'(?m)^\s*#(?:if|ifdef|ifndef)\b', text))
    closes = len(re.findall(r'(?m)^\s*#endif\b', text))
    if opens != closes:
        errors.append(f'{path}: директив #if/#ifdef/#ifndef {opens}, а #endif {closes}')

    # ---- разделы ----
    section, code_lines = None, []
    entries = []            # (раздел, номер строки, строка)
    langs, tasks, custom = [], set(), {}
    for ln, l in enumerate(lines, 1):
        s = l.strip()
        m = re.match(r'^\[(\w+)\]$', s)
        if m:
            section = m.group(1)
            continue
        if not s or s.startswith(';') or s.startswith('#'):
            continue
        if section == 'Code':
            code_lines.append((ln, l))
        elif section == 'CustomMessages':
            mm = re.match(r'(\w+)\.(\w+)\s*=', s)
            if mm:
                custom.setdefault(mm.group(2), set()).add(mm.group(1))
        elif section in PARAMS:
            entries.append((section, ln, s))

    for sec, ln, s in entries:
        if sec == 'Languages':
            langs.append(dict(split_params(s)).get('Name'))
        if sec == 'Tasks':
            tasks.add(dict(split_params(s)).get('Name'))

    code_text = '\n'.join(l for _, l in code_lines)
    code_funcs = set(re.findall(r'(?im)^\s*(?:function|procedure)\s+(\w+)', code_text))

    for sec, ln, s in entries:
        s_exp = re.sub(r'\{#(\w+)\}', lambda m: defines.get(m.group(1), ''), s)
        pairs, end = split_params(s_exp, with_end=True)
        if s_exp[end:].strip(' \t;'):
            errors.append(f'{path}:{ln}: после подстановки {{#…}} строка разобрана не до конца — значение «разорвано» '
                          f'лишней кавычкой (внутри значения кавычка пишется удвоенной ""). Остаток: {s_exp[end:].strip()[:50]!r}')
        valid = set(PARAMS[sec].split())
        for name, val in pairs:
            if name not in valid:
                errors.append(f'{path}:{ln}: неизвестный параметр «{name}» в [{sec}]')
            if name == 'Flags' and sec in FLAGS:
                for f in val.split():
                    if f not in FLAGS[sec].split():
                        errors.append(f'{path}:{ln}: недопустимый флаг «{f}» в [{sec}]')
            if name in ('Check', 'BeforeInstall', 'AfterInstall'):
                fn = re.sub(r'\(.*', '', val).replace('not ', '').strip()
                if fn and fn not in code_funcs:
                    errors.append(f'{path}:{ln}: функция {fn} из {name}: не найдена в [Code]')
            if name == 'Tasks':
                for t in re.split(r'[ ,]+', val.replace('not ', '').strip()):
                    if t and t not in tasks:
                        errors.append(f'{path}:{ln}: задача «{t}» не объявлена в [Tasks]')

    # ---- {cm:..}, {#..}, {константы}, кавычки — по всем строкам ----
    for ln, l in enumerate(lines, 1):
        s = l.strip()
        if not s or s.startswith(';'):
            continue
        for m in re.finditer(r'\{cm:(\w+)', l):
            name = m.group(1)
            if name in BUILTIN_CM:
                continue
            have = custom.get(name, set())
            for lg in langs:
                if lg and lg not in have:
                    errors.append(f'{path}:{ln}: сообщение {{cm:{name}}} не определено для языка «{lg}»')
        expanded = l
        for m in re.finditer(r'\{#(\w+)\}', l):
            if m.group(1) not in defines:
                errors.append(f'{path}:{ln}: {{#{m.group(1)}}} — нет такого #define')
        expanded = re.sub(r'\{#(\w+)\}', lambda m: defines.get(m.group(1), ''), expanded)
        if s.startswith('#'):
            continue
        for m in re.finditer(r'\{(?!\{)([a-zA-Z]+)', expanded):
            if m.group(1) not in KNOWN_CONST and not s.startswith(('AppId', '//')):
                if m.group(1) not in ('cm',):
                    errors.append(f'{path}:{ln}: подозрительная константа «{{{m.group(1)}…}}» (опечатка?)')
        # кавычки: только в строках разделов с параметрами (там значения в "…" с удвоенными "")
        in_param_section = any(ln == e[1] for e in entries)
        if in_param_section and expanded.count('"') % 2 != 0:
            errors.append(f'{path}:{ln}: после подстановки {{#…}} нечётное число кавычек — значение разорвано '
                          f'(внутри значения кавычка пишется удвоенной "")')

    # ---- [Code]: begin/end ----
    body = re.sub(r"'[^'\n]*'", "''", code_text)
    body = re.sub(r'//[^\n]*', '', body)
    opens = len(re.findall(r'\b(?:begin|case|try)\b', body, re.I))
    ends = len(re.findall(r'\bend\b', body, re.I))
    if opens != ends:
        errors.append(f'{path}: в [Code] begin/case/try — {opens}, а end — {ends}')
    return errors


if __name__ == '__main__':
    bad = []
    for p in sys.argv[1:]:
        bad += check(p)
    if bad:
        print('\n'.join(bad))
        print(f'\nПРОБЛЕМЫ: {len(bad)}')
        sys.exit(1)
    print(f'OK — {len(sys.argv) - 1} файлов: разделы, параметры, флаги, сообщения и кавычки Inno Setup в порядке')
