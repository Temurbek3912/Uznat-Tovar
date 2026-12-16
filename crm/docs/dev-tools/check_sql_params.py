#!/usr/bin/env python3
"""Страж SQL-параметров: одно и то же имя `:name` дважды в одном запросе.

Программа работает с PDO::ATTR_EMULATE_PREPARES = false: при настоящих подготовленных запросах MySQL/MariaDB
повтор имени даёт `SQLSTATE[HY093]: Invalid parameter number` (ошибка 500). Так был сломан поиск клиентов
(`full_name LIKE :q OR phone1 LIKE :q`) — без живого PHP этого не видно.
Запуск: python docs/dev-tools/check_sql_params.py app
"""
import os
import re
import sys

root = sys.argv[1] if len(sys.argv) > 1 else 'app'
problems = 0
string_re = re.compile(r"'(?:[^'\\]|\\.)*'|\"(?:[^\"\\]|\\.)*\"", re.S)
param_re = re.compile(r'(?<![:\w]):([a-zA-Z_]\w*)')
sql_re = re.compile(r'\b(SELECT|INSERT|UPDATE|DELETE)\b', re.I)

for dirpath, _, files in os.walk(root):
    for name in sorted(files):
        if not name.endswith('.php'):
            continue
        path = os.path.join(dirpath, name)
        src = open(path, encoding='utf-8').read()
        for m in string_re.finditer(src):
            s = m.group(0)
            if not sql_re.search(s):
                continue
            seen = {}
            for p in param_re.findall(s):
                seen[p] = seen.get(p, 0) + 1
            dup = [p for p, n in seen.items() if n > 1]
            if dup:
                line = src.count('\n', 0, m.start()) + 1
                rel = path.replace(os.sep, '/')
                print(f"{rel}:{line}: {', '.join(':' + d for d in dup)} — повтор имени в одном запросе")
                problems += 1

print(f'ПРОБЛЕМЫ: {problems}' if problems else 'OK — повторов именованных параметров в SQL нет')
sys.exit(1 if problems else 0)
