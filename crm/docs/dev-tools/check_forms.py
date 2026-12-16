#!/usr/bin/env python3
"""
Проверка числовых полей форм: <input type="number" step="…">.

Почему это важно. Браузер проверяет значение поля ПЕРЕД отправкой формы: допустимы только значения
«min + N × step». Раньше денежные поля стояли с step="1000" (а в формах платежа ещё и min="1"):
  * цена 249 500 или первый взнос 150 500 — браузер не отправлял чек («ближайшие допустимые 249 000 и 250 000»);
  * платёж 100 000 при min="1" step="1000" не проходил — принимались только 100 001, 500 001 и т. п.
Обработчик submit на странице при этом даже не вызывался, а на сервере ничего не видно — просто «кнопка не работает».
Шаг 1000 годится только как удобство стрелок, но ломает ввод любой суммы не кратной шагу.

Правило: у числовых полей step либо отсутствует, либо "any", либо <= 1 (например, "0.01").
Запуск из корня проекта:   python3 docs/dev-tools/check_forms.py app
Не заменяет проверку в настоящем браузере (форму нужно хотя бы раз реально отправить).
"""
import pathlib
import re
import sys

PHP_BLOCK = re.compile(r'<\?.*?\?>', re.S)
INPUT_TAG = re.compile(r'<input\b[^>]*>', re.I | re.S)
TYPE_NUMBER = re.compile(r'''\btype\s*=\s*\\?["']number\\?["']''', re.I)
STEP_ATTR = re.compile(r'''\bstep\s*=\s*\\?["']([^"'\\]*)\\?["']''', re.I)


def blank_php(src: str) -> str:
    """Заменяет <?php … ?> и <?= … ?> пробелами одинаковой длины: символ «>» в «?>» иначе обрывал бы тег,
    а номера строк и смещения остаются прежними."""
    return PHP_BLOCK.sub(lambda m: re.sub(r'[^\n]', ' ', m.group(0)), src)


def check(path: pathlib.Path):
    src = path.read_text(encoding='utf-8')
    clean = blank_php(src)
    problems = []
    for m in INPUT_TAG.finditer(clean):
        tag = m.group(0)
        if not TYPE_NUMBER.search(tag):
            continue
        step = STEP_ATTR.search(tag)
        if not step:
            continue
        value = step.group(1).strip().lower()
        if value == 'any':
            continue
        try:
            number = float(value)
        except ValueError:
            problems.append((clean.count('\n', 0, m.start()) + 1, f'step="{step.group(1)}" не число и не "any"'))
            continue
        if number > 1:
            line = clean.count('\n', 0, m.start()) + 1
            problems.append((line, f'step="{step.group(1)}" блокирует отправку формы при значениях не кратных шагу '
                                   f'(нужно step="any")'))
    return problems


def main(argv):
    roots = [pathlib.Path(a) for a in argv[1:]] or [pathlib.Path('app')]
    files = []
    for root in roots:
        files += [root] if root.is_file() else sorted(root.rglob('*.php'))
    total = 0
    for f in files:
        for line, text in check(f):
            print(f'{f}:{line}: {text}')
            total += 1
    if total:
        print(f'\nНАЙДЕНО проблем: {total}')
        return 1
    print(f'OK — {len(files)} файлов: числовые поля не блокируют ввод')
    return 0


if __name__ == '__main__':
    sys.exit(main(sys.argv))
