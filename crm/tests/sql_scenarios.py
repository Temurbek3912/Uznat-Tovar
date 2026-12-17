#!/usr/bin/env python3
"""
SQL-сценарии денежной логики возвратов — без PHP и без MySQL (достаточно Python и встроенного SQLite).

Запуск из корня проекта:   python3 tests/sql_scenarios.py [путь к ReturnService.php] [путь к DebtService.php]

С этапа 1 (17.11.2026) возврат живёт в app/Services/ReturnService.php и исходную продажу НЕ переписывает:
стоимость возврата сначала гасит остаток долга по этому чеку (строка 'return_credit' в installment_payments),
всё сверх остатка выдаётся клиенту из кассы (строка 'refund' в журнале денег). Сумма плана не меняется.

Что проверяется. Настоящие SQL-строки вытаскиваются ПРЯМО из ReturnService.php и DebtService.php (а не
переписываются руками) и выполняются на SQLite: остаток долга (DebtService::remaining), «сколько уже вернули»,
«все позиции в долг возвращены» (allCreditItemsReturned) и статус чека (refreshSaleStatus). Поэтому тест ломается,
если SQL в PHP изменили или убрали. Сам PHP-поток (зачёт = min(возврат, остаток), выдача = возврат − зачёт,
отмена плана) воспроизведён в process_return() — это копия логики, а не запуск сервиса.

Совместимость SQLite ↔ MySQL: в проверяемых строках разница только в «FOR UPDATE» (в SQLite его нет — тест убирает).
Суммы в схеме — DECIMAL (в MySQL точные), в SQLite — REAL; поэтому сравнения округляются до 0,01.
Чего тест НЕ покрывает: пересчёт графика (rebuildSchedule), журнал денег, блокировки и параллельные запросы —
это проверяет tests/finance_test.php на настоящей MariaDB.
"""
import pathlib
import re
import sqlite3
import sys

RETURN_SRC = pathlib.Path(sys.argv[1] if len(sys.argv) > 1 else 'app/Services/ReturnService.php')
DEBT_SRC = pathlib.Path(sys.argv[2] if len(sys.argv) > 2 else 'app/Services/DebtService.php')


def prepared_strings(path: pathlib.Path) -> list[str]:
    """Все строковые литералы, переданные в prepare(…) (в одинарных или двойных кавычках, многострочные)."""
    text = path.read_text(encoding='utf-8')
    return [m.group(2) for m in re.finditer(r'prepare\(\s*([\'"])(.*?)\1\s*\)', text, re.S)]


def find_sql(path: pathlib.Path, *markers: str) -> str:
    for sql in prepared_strings(path):
        flat = ' '.join(sql.split())
        if all(m in flat for m in markers):
            return re.sub(r'\s+FOR UPDATE\b', '', sql)
    sys.exit(f'НЕ НАЙДЕН SQL ({" … ".join(markers)}) в {path}')


REMAINING_SQL = find_sql(DEBT_SRC, 'ip.total_amount - COALESCE((SELECT SUM(p.amount) FROM installment_payments p WHERE p.plan_id = ip.id), 0)')
RETURNED_SQL = find_sql(RETURN_SRC, 'SELECT COALESCE(SUM(quantity), 0) FROM returns WHERE sale_item_id = :id')
OPEN_CREDIT_SQL = find_sql(RETURN_SRC, "si.payment_method = 'installment'", 'si.quantity > COALESCE(')
ANY_CREDIT_SQL = find_sql(RETURN_SRC, "SELECT COUNT(*) FROM sale_items WHERE sale_id = :sale AND payment_method = 'installment'")
SALE_STATUS_SQL = find_sql(RETURN_SRC, 'AS sold', 'AS returned')


def new_db() -> sqlite3.Connection:
    db = sqlite3.connect(':memory:')
    db.executescript("""
        CREATE TABLE sales (id INTEGER PRIMARY KEY, status TEXT DEFAULT 'completed');
        CREATE TABLE sale_items (id INTEGER PRIMARY KEY, sale_id INTEGER, quantity INTEGER, unit_price REAL, payment_method TEXT);
        CREATE TABLE returns (id INTEGER PRIMARY KEY, sale_item_id INTEGER, quantity INTEGER);
        CREATE TABLE installment_plans (id INTEGER PRIMARY KEY, sale_id INTEGER, total_amount REAL,
                                        status TEXT CHECK (status IN ('active','paid','overdue','cancelled')));
        CREATE TABLE installment_payments (id INTEGER PRIMARY KEY, plan_id INTEGER, kind TEXT, amount REAL);
    """)
    return db


def add_sale(db, items, plan_total=None, down=0.0, paid=(), status='active'):
    """items: [(qty, price, 'cash'|'card'|'installment')]. Возвращает (sale_id, [item_id], plan_id|None)."""
    sale_id = db.execute('INSERT INTO sales DEFAULT VALUES').lastrowid
    ids = [db.execute('INSERT INTO sale_items (sale_id, quantity, unit_price, payment_method) VALUES (?,?,?,?)',
                      (sale_id, q, p, m)).lastrowid for q, p, m in items]
    plan_id = None
    if plan_total is not None:
        plan_id = db.execute('INSERT INTO installment_plans (sale_id, total_amount, status) VALUES (?,?,?)',
                             (sale_id, plan_total, status)).lastrowid
        if down:
            db.execute("INSERT INTO installment_payments (plan_id, kind, amount) VALUES (?, 'down_payment', ?)", (plan_id, down))
        for a in paid:
            db.execute("INSERT INTO installment_payments (plan_id, kind, amount) VALUES (?, 'payment', ?)", (plan_id, a))
    return sale_id, ids, plan_id


def scalar(db, sql, params):
    return db.execute(sql, params).fetchone()[0]


def process_return(db, sale_id, item_id, qty):
    """Копия денежной части ReturnService::process(). Возвращает (зачёт в долг, выдано из кассы) или 'ошибка'."""
    item = db.execute('SELECT quantity, unit_price FROM sale_items WHERE id = ? AND sale_id = ?', (item_id, sale_id)).fetchone()
    if not item or qty <= 0:
        return 'ошибка'
    if qty > item[0] - scalar(db, RETURNED_SQL, {'id': item_id}):
        return 'ошибка'
    amount = round(qty * item[1], 2)
    db.execute('INSERT INTO returns (sale_item_id, quantity) VALUES (?, ?)', (item_id, qty))
    credit = 0.0
    plan = db.execute('SELECT id, status FROM installment_plans WHERE sale_id = ?', (sale_id,)).fetchone()
    if plan and plan[1] != 'cancelled':
        credit = round(max(0.0, min(amount, round(scalar(db, REMAINING_SQL, {'id': plan[0]}), 2))), 2)
        if credit > 0:
            db.execute("INSERT INTO installment_payments (plan_id, kind, amount) VALUES (?, 'return_credit', ?)", (plan[0], credit))
    refund = round(amount - credit, 2)
    if plan and plan[1] != 'cancelled':
        open_items = scalar(db, OPEN_CREDIT_SQL, {'sale': sale_id})
        any_items = scalar(db, ANY_CREDIT_SQL, {'sale': sale_id})
        if any_items > 0 and open_items == 0:
            db.execute("UPDATE installment_plans SET status = 'cancelled' WHERE id = ?", (plan[0],))
    sold, returned = db.execute(SALE_STATUS_SQL, {'sale': sale_id}).fetchone()
    status = 'completed' if returned == 0 else ('returned' if returned >= sold else 'partially_returned')
    db.execute('UPDATE sales SET status = ? WHERE id = ?', (status, sale_id))
    return credit, refund


def plan_state(db, plan_id):
    total, status = db.execute('SELECT total_amount, status FROM installment_plans WHERE id = ?', (plan_id,)).fetchone()
    return round(scalar(db, REMAINING_SQL, {'id': plan_id}), 2), status


def sale_status(db, sale_id):
    return db.execute('SELECT status FROM sales WHERE id = ?', (sale_id,)).fetchone()[0]


FAILED = 0
PASSED = 0


def case(name, got, expected):
    global FAILED, PASSED
    if got == expected:
        PASSED += 1
        print(f'  ✓ {name}')
    else:
        FAILED += 1
        print(f'  ✗ {name}\n      ожидалось: {expected}\n      получено:  {got}')


def run():
    print(f'SQL из: {RETURN_SRC}, {DEBT_SRC}\n')

    db = new_db(); s, (i,), p = add_sale(db, [(1, 1_000_000, 'installment')], plan_total=1_000_000)
    r = process_return(db, s, i, 1)
    case('полный возврат единственной позиции в долг, платежей нет → весь возврат гасит долг, план «отменён», чек «возвращён»',
         (r, plan_state(db, p), sale_status(db, s)), ((1_000_000, 0), (0, 'cancelled'), 'returned'))

    db = new_db(); s, (i,), p = add_sale(db, [(2, 500_000, 'installment')], plan_total=1_000_000, down=300_000, paid=[200_000])
    r = process_return(db, s, i, 1)
    case('частичный возврат (500 при остатке 500) → зачёт 500, из кассы 0, план активен, чек «частично»',
         (r, plan_state(db, p), sale_status(db, s)), ((500_000, 0), (0, 'active'), 'partially_returned'))

    db = new_db(); s, (i,), p = add_sale(db, [(2, 500_000, 'installment')], plan_total=1_000_000, down=300_000, paid=[500_000])
    r = process_return(db, s, i, 1)
    case('переплата: остаток 200, вернули на 500 → зачёт 200, клиенту из кассы 300', (r, plan_state(db, p)), ((200_000, 300_000), (0, 'active')))

    db = new_db(); s, (i,), p = add_sale(db, [(1, 1_000_000, 'installment')], plan_total=1_000_000, down=300_000, paid=[700_000], status='paid')
    r = process_return(db, s, i, 1)
    case('план уже оплачен целиком, вернули всё → весь возврат из кассы, план «отменён»', (r, plan_state(db, p)), ((0, 1_000_000), (0, 'cancelled')))

    db = new_db(); s, (i,), p = add_sale(db, [(3, 100_000, 'installment')], plan_total=300_000, paid=[50_000], status='overdue')
    r = process_return(db, s, i, 1)
    case('просроченный план: зачёт 100, остаток 150, статус не трогаем', (r, plan_state(db, p)), ((100_000, 0), (150_000, 'overdue')))

    db = new_db(); s, (i,), p = add_sale(db, [(1, 500_000, 'installment')], plan_total=500_000, status='cancelled')
    r = process_return(db, s, i, 1)
    case('отменённый план не получает зачёт: всё из кассы', (r, plan_state(db, p)[1]), ((0, 500_000), 'cancelled'))

    db = new_db(); s, (a, b), p = add_sale(db, [(1, 400_000, 'cash'), (1, 600_000, 'installment')], plan_total=600_000)
    r = process_return(db, s, a, 1)
    case('смешанный чек: возврат НАЛИЧНОЙ позиции при долге 600 гасит долг (решение владельца), план не отменяется',
         (r, plan_state(db, p)), ((400_000, 0), (200_000, 'active')))

    db = new_db(); s, (a, b), p = add_sale(db, [(1, 400_000, 'cash'), (1, 600_000, 'installment')], plan_total=600_000, paid=[600_000])
    process_return(db, s, b, 1)
    case('смешанный чек: вернули единственную позицию в долг → план «отменён», чек «частично»',
         (plan_state(db, p)[1], sale_status(db, s)), ('cancelled', 'partially_returned'))

    db = new_db(); s1, (i1,), p1 = add_sale(db, [(1, 1_000_000, 'installment')], plan_total=1_000_000)
    s2, (i2,), p2 = add_sale(db, [(1, 500_000, 'installment')], plan_total=500_000, down=500_000)
    process_return(db, s1, i1, 1)
    case('возврат по чеку 1 не трогает план и статус чека 2 (даже с остатком 0)',
         (plan_state(db, p2), sale_status(db, s2)), ((0, 'active'), 'completed'))

    db = new_db(); s, (i,), p = add_sale(db, [(3, 1_000_000, 'installment')], plan_total=3_000_000)
    first = process_return(db, s, i, 1)
    second = process_return(db, s, i, 2)
    case('две частичные выдачи по одной строке: 1, потом 2 → план «отменён», чек «возвращён»',
         (first, second, plan_state(db, p), sale_status(db, s)), ((1_000_000, 0), (2_000_000, 0), (0, 'cancelled'), 'returned'))

    db = new_db(); s, (i,), p = add_sale(db, [(2, 100_000, 'installment')], plan_total=200_000)
    process_return(db, s, i, 2)
    case('вернуть больше, чем осталось в строке, нельзя', process_return(db, s, i, 1), 'ошибка')

    db = new_db(); s, (i,), p = add_sale(db, [(1, 100_000, 'cash')])
    case('нулевое количество — ошибка', process_return(db, s, i, 0), 'ошибка')

    db = new_db(); s, (i,), p = add_sale(db, [(1, 250_000, 'card')])
    r = process_return(db, s, i, 1)
    case('чек без рассрочки: всё из кассы, чек «возвращён»', (r, sale_status(db, s)), ((0, 250_000), 'returned'))

    # Граница 0,01 — на малых суммах (у SQLite REAL есть погрешность, у MySQL DECIMAL — нет).
    db = new_db(); s, (i,), p = add_sale(db, [(1, 10.0, 'installment')], plan_total=10.0, paid=[9.99])
    r = process_return(db, s, i, 1)
    case('граница: остаток 0,01, вернули 10 → зачёт 0,01, из кассы 9,99', r, (0.01, 9.99))

    db = new_db(); s, (i,), p = add_sale(db, [(1, 1_000_000, 'installment')], plan_total=1_000_000, down=1_000_000)
    r = process_return(db, s, i, 1)
    case('взнос покрыл весь план → возврат целиком из кассы', r, (0, 1_000_000))

    print(f'\nПройдено: {PASSED}, упало: {FAILED}')
    return 0 if FAILED == 0 else 1


if __name__ == '__main__':
    sys.exit(run())
