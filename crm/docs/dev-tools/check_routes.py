#!/usr/bin/env python3
"""
Страж маршрутов (public/index.php):

 1. Каждый POST-маршрут обязан проверять CSRF-токен: в теле его обработчика (метода контроллера или closure)
    должен быть вызов Csrf::requireValid(...) или Csrf::verify(...). Иначе чужая страница сможет выполнить это
    действие от имени вошедшего сотрудника.
 2. GET-маршрут не должен называться как действие с побочным эффектом (notify, delete, logout, reset, send, …):
    GET открывается ссылкой, картинкой и предзагрузкой браузера — без токена и без ведома пользователя.
    Исключение — явный список ALLOWED_GET (сейчас только /logout: это пустое перенаправление на главную).

Запуск из корня проекта:   python3 docs/dev-tools/check_routes.py
Это статический анализ по тексту: он не заменяет ручную проверку, но не даёт новому маршруту «забыть» токен.
"""
import pathlib
import re
import sys

SIDE_EFFECT_WORDS = re.compile(r'(notify|delete|remove|toggle|reset|send|restore|save|import|logout|remind|pay|telegram)', re.I)
ALLOWED_GET = {'/logout'}          # безопасный редирект без выхода (см. комментарий в public/index.php)
CSRF_CALL = re.compile(r'Csrf::(requireValid|verify)\s*\(')

ROOT = pathlib.Path('.')
INDEX = ROOT / 'public' / 'index.php'
CONTROLLERS = ROOT / 'app' / 'Controllers'


def method_body(source: str, name: str):
    """Текст метода от «function name(» до следующего метода (любой видимости) или конца файла."""
    m = re.search(r'function\s+' + re.escape(name) + r'\s*\(', source)
    if not m:
        return None
    nxt = re.search(r'\n\s*(public|private|protected)\s+(static\s+)?function\s', source[m.end():])
    return source[m.start(): m.end() + (nxt.start() if nxt else len(source))]


def main() -> int:
    if not INDEX.exists():
        print('Запускать из корня проекта (нет public/index.php)')
        return 2
    text = INDEX.read_text(encoding='utf-8')
    lines = text.splitlines()
    controllers = dict(re.findall(r'^\$(\w+)\s*=\s*new\s+(\w+Controller)\s*\(', text, re.M))

    problems = []
    checked_post = 0

    for i, line in enumerate(lines):
        # ---- GET: имя маршрута не должно быть «действием» ----
        g = re.match(r"\$router->get\(\s*'([^']+)'\s*,\s*(.*)", line)
        if g and SIDE_EFFECT_WORDS.search(g.group(1)):
            if g.group(1) not in ALLOWED_GET:
                problems.append(f'public/index.php:{i + 1}: GET {g.group(1)} — похоже на действие с побочным эффектом, нужен POST + токен')
            elif not g.group(2).lstrip().startswith('function'):
                # исключение действует только для пустого перенаправления (closure), а не для настоящего обработчика
                problems.append(f'public/index.php:{i + 1}: GET {g.group(1)} разрешён только как closure-редирект без действия, а здесь контроллер')

        # ---- POST: обработчик обязан проверять токен ----
        p = re.match(r"\$router->post\(\s*'([^']+)'\s*,\s*(.*)", line)
        if not p:
            continue
        path, rest = p.group(1), p.group(2)
        checked_post += 1

        # тело closure — до следующей строки, начинающейся с $router-> или с пустой строки после «});»
        block = [rest]
        if rest.lstrip().startswith('function'):
            j = i + 1
            while j < len(lines) and not lines[j].startswith('$router->') and not lines[j].startswith('//'):
                block.append(lines[j])
                if lines[j].startswith('});'):
                    break
                j += 1
        body = '\n'.join(block)

        targets = []                                         # (класс, метод) обработчиков, которых надо проверить
        arr = re.search(r"\[\s*\$(\w+)\s*,\s*'(\w+)'\s*\]", rest)
        if arr:
            targets.append((arr.group(1), arr.group(2)))
        else:
            targets += re.findall(r'\$(\w+)->(\w+)\(', body)

        if CSRF_CALL.search(body):                           # токен проверяется прямо в closure (например, /lang/{code})
            continue
        if not targets:
            problems.append(f'public/index.php:{i + 1}: POST {path} — closure без вызова метода контроллера и без Csrf::requireValid/verify')
            continue
        for var, meth in targets:
            cls = controllers.get(var)
            if not cls:
                continue
            src = (CONTROLLERS / f'{cls}.php').read_text(encoding='utf-8')
            mb = method_body(src, meth)
            if mb is None:
                problems.append(f'public/index.php:{i + 1}: POST {path} — метод {cls}::{meth} не найден')
            elif not CSRF_CALL.search(mb):
                problems.append(f'app/Controllers/{cls}.php: POST {path} → {meth}() не проверяет CSRF-токен (нет Csrf::requireValid/verify)')

    for pr in problems:
        print(pr)
    if problems:
        print(f'\nНАЙДЕНО проблем: {len(problems)}')
        return 1
    print(f'OK — POST-маршрутов проверено: {checked_post}, все проверяют токен; в GET-маршрутах действий нет')
    return 0


if __name__ == '__main__':
    sys.exit(main())
