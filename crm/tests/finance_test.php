<?php

declare(strict_types=1);

/**
 * Тесты финансового ядра (App\Services) на настоящей MySQL/MariaDB — во временной базе qarz_finance_test,
 * рабочая база не трогается.
 *     docker compose exec app php tests/finance_test.php
 * Нужен пользователь с правом CREATE/DROP DATABASE: QARZ_TEST_DB_USER / QARZ_TEST_DB_PASSWORD (по умолчанию root/root).
 *
 * Покрыто: продажа (наличные, в долг, смешанная), первый взнос как платёж, график платежей и остаток округления,
 * просрочка по каждому платежу, платёж (урезание до остатка, повтор, чужой филиал), возврат (зачёт в долг,
 * переплата → выдача денег, возврат оплаченного сразу), журнал денег и сверка кассы, отчёт прошлого дня не меняется
 * после возврата, запрет смены цены кассиром, перенос старых данных миграцией 009.
 */

if (PHP_SAPI !== 'cli') {
    exit("Только из командной строки.\n");
}

require dirname(__DIR__) . '/app/autoload.php';

use App\Core\Migrator;
use App\Services\Amount;
use App\Services\ClientRisk;
use App\Services\DebtService;
use App\Services\FinanceException;
use App\Services\PaymentService;
use App\Services\ReportService;
use App\Services\ReturnService;
use App\Services\SaleService;
use App\Services\ShiftService;
use App\Services\Stock;
use App\Services\Variants;

$host = getenv('QARZ_TEST_DB_HOST') ?: 'db';
$user = getenv('QARZ_TEST_DB_USER') ?: 'root';
$pass = getenv('QARZ_TEST_DB_PASSWORD') ?: 'root';
$name = 'qarz_finance_test';
$dir  = dirname(__DIR__) . '/database';

$passed = 0;
$failed = 0;
function check(string $title, bool $ok, mixed $details = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    if (!is_string($details)) {
        $details = json_encode($details, JSON_UNESCAPED_UNICODE);
    }
    echo ($ok ? '  [OK]  ' : '  [FAIL] ') . $title . ($ok || $details === '' ? '' : " — {$details}") . "\n";
}
function same(float $a, float $b): bool
{
    return abs($a - $b) < 0.005;
}
/** Ожидаем FinanceException с ключом $key. */
function expectError(string $title, string $key, callable $fn): void
{
    try {
        $fn();
        check($title, false, 'ошибки не было');
    } catch (FinanceException $e) {
        check($title, $e->key === $key, $e->key);
    }
}

function freshDb(string $host, string $user, string $pass, string $name): PDO
{
    $root = new PDO("mysql:host={$host};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $root->exec("DROP DATABASE IF EXISTS `{$name}`");
    $root->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4");
    $db = new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $db->exec("SET time_zone = '+05:00'");
    return $db;
}
function val(PDO $db, string $sql, array $p = []): mixed
{
    $st = $db->prepare($sql);
    $st->execute($p);
    return $st->fetchColumn();
}
function rows(PDO $db, string $sql, array $p = []): array
{
    $st = $db->prepare($sql);
    $st->execute($p);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

$today = date('Y-m-d');
$yesterday = date('Y-m-d', strtotime('-1 day'));

// =====================================================================================================
echo "== Деление суммы и сроки платежей\n";
check('100 000 на 3 → 33 333 + 33 333 + 33 334', Amount::split(100000, 3) === [33333.0, 33333.0, 33334.0], Amount::split(100000, 3));
check('сумма частей всегда равна долгу', same(array_sum(Amount::split(1234567.89, 7)), 1234567.89));
check('31.01 + 1 мес. = 28.02 (не 3 марта)', DebtService::dueDate('2026-01-31', 1) === '2026-02-28', DebtService::dueDate('2026-01-31', 1));
check('31.01 + 1 мес. в високосный год = 29.02', DebtService::dueDate('2024-01-31', 1) === '2024-02-29');
check('31.01 + 2 мес. = 31.03 (день не «съезжает»)', DebtService::dueDate('2026-01-31', 2) === '2026-03-31');
check('17.11.2026 + 12 мес. = 17.11.2027', DebtService::dueDate('2026-11-17', 12) === '2027-11-17');

// =====================================================================================================
echo "== Подготовка: чистая база через Migrator (schema.sql + 009)\n";
$db = freshDb($host, $user, $pass, $name);
$applied = (new Migrator($db, $dir))->run();
check('пустая база: schema + миграции 009+', $applied[0] === 'schema' && in_array('009_finance_core', $applied, true), $applied);
foreach (['installment_schedule', 'cash_movements'] as $table) {
    check("таблица {$table} создана", (int) val($db, 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$table]) === 1);
}

$db->exec("INSERT INTO branches (id, name) VALUES (2, 'Второй филиал')");
$db->exec("INSERT INTO users (id, branch_id, full_name, username, password_hash, role) VALUES (1, 1, 'Владелец', 'owner', 'x', 'owner')");
$db->exec("INSERT INTO clients (id, branch_id, full_name) VALUES (1, 1, 'Клиент Один')");
$db->exec("INSERT INTO products (id, branch_id, model, purchase_price, sale_price, qty_in_stock) VALUES
           (1, 1, 'Платье', 60000, 100000, 20), (2, 1, 'Шарф', 20000, 50000, 20), (3, 2, 'Чужой товар', 1, 2, 5)");

$debts = new DebtService($db, $today);
$sales = new SaleService($db, $debts);
$payments = new PaymentService($db, $debts);
$returns = new ReturnService($db, $debts);
$reports = new ReportService($db);

$sale = fn(array $cart, array $extra = []) => $sales->create($extra + [
    'branch_id' => 1, 'user_id' => 1, 'client_id' => 1, 'cart' => $cart, 'months' => 3,
    'down_payment' => 0, 'cash_method' => 'cash', 'can_change_price' => true,
]);
$cashOf = fn(int $saleId) => rows($db, 'SELECT kind, method, amount FROM cash_movements WHERE sale_id = ? ORDER BY id', [$saleId]);

// =====================================================================================================
echo "== Продажа за наличные (карта)\n";
$s1 = $sale([['product_id' => 1, 'quantity' => 2, 'payment_method' => 'cash']], ['cash_method' => 'card', 'client_id' => null]);
check('сумма чека 200 000, прибыль 80 000', same($s1['total'], 200000) && same($s1['profit'], 80000), $s1);
check('со склада списано 2 шт.', (int) val($db, 'SELECT qty_in_stock FROM products WHERE id = 1') === 18);
check('в журнале денег: продажа 200 000 картой', $cashOf($s1['sale_id']) == [['kind' => 'sale', 'method' => 'card', 'amount' => '200000.00']], $cashOf($s1['sale_id']));
check('плана рассрочки нет', $s1['plan_id'] === null);

// =====================================================================================================
echo "== Рассрочка: первый взнос — обычный платёж, график 3 мес.\n";
$s2 = $sale([['product_id' => 1, 'quantity' => 1, 'payment_method' => 'installment']], ['down_payment' => 10000]);
$p2 = $s2['plan_id'];
$ledger = rows($db, 'SELECT kind, amount FROM installment_payments WHERE plan_id = ?', [$p2]);
check('первый взнос записан в книгу плана', $ledger == [['kind' => 'down_payment', 'amount' => '10000.00']], $ledger);
check('первый взнос — поступление в кассу', $cashOf($s2['sale_id']) == [['kind' => 'down_payment', 'method' => 'cash', 'amount' => '10000.00']], $cashOf($s2['sale_id']));
check('остаток 90 000', same($debts->remaining($p2), 90000));
$sched = $debts->schedules([$p2])[$p2] ?? [];
check('график: 3 платежа по 30 000', array_map(fn($r) => (float) $r['amount_due'], $sched) === [30000.0, 30000.0, 30000.0], $sched);
check('первый срок — через месяц', ($sched[0]['due_date'] ?? '') === DebtService::dueDate($today, 1));
check('ежемесячный платёж в плане = 30 000', same((float) val($db, 'SELECT monthly_amount FROM installment_plans WHERE id = ?', [$p2]), 30000));
check('статус «активен»', val($db, 'SELECT status FROM installment_plans WHERE id = ?', [$p2]) === 'active');

echo "== Остаток округления забирает последний платёж\n";
$s3 = $sale([['product_id' => 2, 'quantity' => 2, 'payment_method' => 'installment']]);
$p3 = $s3['plan_id'];
$sched = array_map(fn($r) => (float) $r['amount_due'], $debts->schedules([$p3])[$p3] ?? []);
check('100 000 / 3 → 33 333, 33 333, 33 334', $sched === [33333.0, 33333.0, 33334.0], $sched);
check('сумма графика = долг', same(array_sum($sched), $debts->remaining($p3)));

echo "== Первый взнос на весь долг → план сразу погашен\n";
$s4 = $sale([['product_id' => 2, 'quantity' => 1, 'payment_method' => 'installment']], ['down_payment' => 50000]);
check('статус «погашен», графика нет', val($db, 'SELECT status FROM installment_plans WHERE id = ?', [$s4['plan_id']]) === 'paid'
    && (int) val($db, 'SELECT COUNT(*) FROM installment_schedule WHERE plan_id = ?', [$s4['plan_id']]) === 0);

echo "== Ошибки продажи\n";
expectError('пустой чек', 'err.sale_empty', fn() => $sale([]));
expectError('товар другого филиала', 'err.sale_product_missing', fn() => $sale([['product_id' => 3, 'quantity' => 1]]));
expectError('больше, чем на складе', 'err.sale_insufficient_stock', fn() => $sale([['product_id' => 2, 'quantity' => 999]]));
expectError('в долг без клиента', 'err.sale_credit_needs_client', fn() => $sale([['product_id' => 2, 'quantity' => 1, 'payment_method' => 'installment']], ['client_id' => null]));
expectError('взнос больше долга', 'err.sale_down_payment_too_big', fn() => $sale([['product_id' => 2, 'quantity' => 1, 'payment_method' => 'installment']], ['down_payment' => 60000]));
expectError('кассир не может менять цену', 'err.sale_price_locked', fn() => $sale([['product_id' => 2, 'quantity' => 1, 'unit_price' => 45000]], ['can_change_price' => false]));
$stockBefore = (int) val($db, 'SELECT qty_in_stock FROM products WHERE id = 2');
$s5 = $sale([['product_id' => 2, 'quantity' => 1, 'unit_price' => 45000]], ['client_id' => null]);
check('менеджер может, изменение цены возвращается для журнала', count($s5['price_changes']) === 1 && same($s5['price_changes'][0]['to'], 45000), $s5['price_changes']);
check('кассир по цене из карточки — можно', ($sale([['product_id' => 2, 'quantity' => 1, 'unit_price' => '50000']], ['can_change_price' => false, 'client_id' => null])['sale_id'] ?? 0) > 0);
check('после ошибок склад не тронут (только 2 успешные продажи)', (int) val($db, 'SELECT qty_in_stock FROM products WHERE id = 2') === $stockBefore - 2);

// =====================================================================================================
echo "== Платёж\n";
$r = $payments->accept($p2, 1, 40000, 'cash', 1, 'за декабрь');
check('принято 40 000, остаток 50 000', same($r['amount'], 40000) && same($r['remaining'], 50000), $r);
$sched = $debts->schedules([$p2])[$p2];
check('платёж разложен по графику: 30 000 + 10 000 + 0', array_map(fn($x) => (float) $x['amount_paid'], $sched) === [30000.0, 10000.0, 0.0], $sched);
check('поступление в журнал денег', (float) val($db, "SELECT amount FROM cash_movements WHERE payment_id = ? AND kind = 'payment'", [$r['payment_id']]) == 40000);
expectError('платёж 0', 'err.payment_amount_positive', fn() => $payments->accept($p2, 1, 0, 'cash', 1));
expectError('чужой филиал', 'err.plan_not_found', fn() => $payments->accept($p2, 2, 1000, 'cash', 1));
$r = $payments->accept($p2, 1, 999999, 'card', 1);
check('сумма больше остатка урезана до остатка', same($r['amount'], 50000) && same($r['remaining'], 0) && $r['status'] === 'paid', $r);
expectError('повторный платёж по погашенному (двойной клик)', 'err.payment_already_paid', fn() => $payments->accept($p2, 1, 50000, 'cash', 1));

// =====================================================================================================
echo "== Просрочка по каждому платежу\n";
$start = date('Y-m-d', strtotime('-70 days'));
$db->prepare('UPDATE installment_plans SET start_date = ? WHERE id = ?')->execute([$start, $p3]);
$debts->rebuildSchedule($p3);
$debts->refreshStatuses();
$od = $debts->overdue($p3);
$expectedDays = (int) (new DateTimeImmutable(DebtService::dueDate($start, 1)))->diff(new DateTimeImmutable($today))->days;
check('через 70 дней просрочены 2 платежа', $od['count'] === 2, $od);
check("дней просрочки = от первого неоплаченного срока ({$expectedDays})", $od['days'] === $expectedDays, $od);
check('сумма просрочки 66 666', same($od['amount'], 66666), $od);
check('план «просрочен» уже сейчас, а не после конца срока', val($db, 'SELECT status FROM installment_plans WHERE id = ?', [$p3]) === 'overdue');
$payments->accept($p3, 1, 33333, 'cash', 1);
check('оплатил один — всё ещё просрочен (1 платёж)', $debts->overdue($p3)['count'] === 1 && val($db, 'SELECT status FROM installment_plans WHERE id = ?', [$p3]) === 'overdue');
$payments->accept($p3, 1, 33333, 'cash', 1);
check('оплатил всё просроченное — снова «активен»', $debts->overdue($p3)['count'] === 0 && val($db, 'SELECT status FROM installment_plans WHERE id = ?', [$p3]) === 'active');
$listed = rows($db, "SELECT ip.id, od.overdue_count, nx.next_due_date, nx.next_due_amount FROM installment_plans ip " . DebtService::SCHEDULE_JOIN . " WHERE ip.id = ?", [$p3]);
check('подзапрос списка долгов: следующий платёж 33 334', same((float) ($listed[0]['next_due_amount'] ?? 0), 33334) && $listed[0]['overdue_count'] === null, $listed);

// =====================================================================================================
echo "== Возврат «долгового» товара с переплатой: долг гасится, остальное выдаётся из кассы\n";
$s6 = $sale([['product_id' => 1, 'quantity' => 1, 'payment_method' => 'installment']], ['months' => 2, 'down_payment' => 20000]);
$p6 = $s6['plan_id'];
$payments->accept($p6, 1, 50000, 'cash', 1);
$item6 = (int) val($db, 'SELECT id FROM sale_items WHERE sale_id = ?', [$s6['sale_id']]);
$stock = (int) val($db, 'SELECT qty_in_stock FROM products WHERE id = 1');
$ret = $returns->process($s6['sale_id'], 1, $item6, 1, 'не подошёл размер', 1, 'cash');
check('возврат 100 000: в счёт долга 30 000, выдать 70 000', same($ret['amount'], 100000) && same($ret['debt_credit'], 30000) && same($ret['refund_amount'], 70000), $ret);
check('план «отменён», остаток 0', val($db, 'SELECT status FROM installment_plans WHERE id = ?', [$p6]) === 'cancelled' && same($debts->remaining($p6), 0));
check('исходная продажа не переписана (100 000 / 40 000)', same((float) val($db, 'SELECT total_amount FROM sales WHERE id = ?', [$s6['sale_id']]), 100000)
    && same((float) val($db, 'SELECT profit_amount FROM sales WHERE id = ?', [$s6['sale_id']]), 40000));
check('сумма плана не переписана (100 000)', same((float) val($db, 'SELECT total_amount FROM installment_plans WHERE id = ?', [$p6]), 100000));
$retRow = rows($db, 'SELECT amount, profit_amount, debt_credit, refund_amount, refund_method FROM returns WHERE id = ?', [$ret['return_id']])[0];
check('в returns: сумма, прибыль, зачёт, выдано и способ', $retRow == ['amount' => '100000.00', 'profit_amount' => '40000.00', 'debt_credit' => '30000.00', 'refund_amount' => '70000.00', 'refund_method' => 'cash'], $retRow);
check('в журнале денег выдача −70 000 наличными', (float) val($db, "SELECT amount FROM cash_movements WHERE return_id = ? AND kind = 'refund' AND method = 'cash'", [$ret['return_id']]) == -70000);
check('товар вернулся на склад', (int) val($db, 'SELECT qty_in_stock FROM products WHERE id = 1') === $stock + 1);
check('чек «возвращён»', val($db, 'SELECT status FROM sales WHERE id = ?', [$s6['sale_id']]) === 'returned');
expectError('повторный возврат того же товара', 'err.return_qty_exceeds', fn() => $returns->process($s6['sale_id'], 1, $item6, 1, '', 1));
expectError('возврат из чужого филиала', 'err.return_item_not_found', fn() => $returns->process($s6['sale_id'], 2, $item6, 1, '', 1));
expectError('количество 0', 'err.return_qty_required', fn() => $returns->process($s1['sale_id'], 1, (int) val($db, 'SELECT id FROM sale_items WHERE sale_id = ?', [$s1['sale_id']]), 0, '', 1));

echo "== Частичный возврат «долгового» товара без переплаты — только уменьшает долг и график\n";
$s7 = $sale([['product_id' => 2, 'quantity' => 3, 'payment_method' => 'installment']]);
$p7 = $s7['plan_id'];
$item7 = (int) val($db, 'SELECT id FROM sale_items WHERE sale_id = ?', [$s7['sale_id']]);
$ret = $returns->process($s7['sale_id'], 1, $item7, 1, '', 1);
check('зачёт 50 000, денег не выдаём', same($ret['debt_credit'], 50000) && same($ret['refund_amount'], 0), $ret);
$sched = array_map(fn($x) => (float) $x['amount_due'], $debts->schedules([$p7])[$p7]);
check('график пересчитан на 100 000: 33 333 + 33 333 + 33 334', $sched === [33333.0, 33333.0, 33334.0], $sched);
check('план остаётся активным, чек «частично возвращён»', val($db, 'SELECT status FROM installment_plans WHERE id = ?', [$p7]) === 'active'
    && val($db, 'SELECT status FROM sales WHERE id = ?', [$s7['sale_id']]) === 'partially_returned');

echo "== Возврат оплаченного сразу товара — деньги тем же способом, что и оплата\n";
$item1 = (int) val($db, 'SELECT id FROM sale_items WHERE sale_id = ?', [$s1['sale_id']]);
$ret = $returns->process($s1['sale_id'], 1, $item1, 1, '', 1);
check('выдать 100 000 картой', same($ret['refund_amount'], 100000) && $ret['refund_method'] === 'card', $ret);

echo "== Смешанный чек: возврат оплаченного сразу товара при долге по этому чеку — сначала в счёт долга\n";
$s8 = $sale([['product_id' => 1, 'quantity' => 1, 'payment_method' => 'cash'], ['product_id' => 2, 'quantity' => 1, 'payment_method' => 'installment']], ['months' => 2]);
check('тип «смешанная», в кассу 100 000, долг 50 000', $s8['type'] === 'mixed' && same($debts->remaining($s8['plan_id']), 50000)
    && $cashOf($s8['sale_id']) == [['kind' => 'sale', 'method' => 'cash', 'amount' => '100000.00']], $cashOf($s8['sale_id']));
$cashItem8 = (int) val($db, "SELECT id FROM sale_items WHERE sale_id = ? AND payment_method = 'cash'", [$s8['sale_id']]);
$ret = $returns->process($s8['sale_id'], 1, $cashItem8, 1, '', 1);
check('50 000 в счёт долга, 50 000 выдать', same($ret['debt_credit'], 50000) && same($ret['refund_amount'], 50000), $ret);
check('долг по чеку погашен (шарф остался у клиента)', val($db, 'SELECT status FROM installment_plans WHERE id = ?', [$s8['plan_id']]) === 'paid');

// =====================================================================================================
echo "== Отчёты и сверка кассы\n";
$sum = $reports->summary(1, $today, $today);
$expRevenue = (float) val($db, 'SELECT SUM(total_amount) FROM sales WHERE branch_id = 1') - (float) val($db, 'SELECT SUM(amount) FROM returns');
$expProfit = (float) val($db, 'SELECT SUM(profit_amount) FROM sales WHERE branch_id = 1') - (float) val($db, 'SELECT SUM(profit_amount) FROM returns');
check('выручка = продажи − возвраты', same($sum['revenue'], $expRevenue), [$sum['revenue'], $expRevenue]);
check('прибыль = прибыль продаж − прибыль возвратов', same($sum['profit'], $expProfit), [$sum['profit'], $expProfit]);
check('погашено долгов = только платежи (без взносов и зачётов)', same($sum['debt_collected'], (float) val($db, "SELECT SUM(amount) FROM installment_payments WHERE kind = 'payment'")), $sum);
check('выдано клиентам = 70 000 + 100 000 + 50 000', same($sum['refunds_paid'], 220000), $sum);
$cb = $reports->cashBreakdown(1, $today, $today);
check('касса наличными (итог) = сумма журнала', same($cb['cash']['net'], (float) val($db, "SELECT SUM(amount) FROM cash_movements WHERE method = 'cash'")), $cb['cash']);
check('касса картой: пришло 200 000 + 50 000, выдано 100 000', same($cb['card']['in'], 250000) && same($cb['card']['out'], 100000) && same($cb['card']['net'], 150000), $cb['card']);
check('разбивка по видам: возвраты наличными −120 000', same($cb['by_kind']['refund']['cash'], -120000), $cb['by_kind']['refund']);

echo "== Возврат сегодня не меняет отчёт за вчера\n";
$s9 = $sale([['product_id' => 2, 'quantity' => 1, 'payment_method' => 'cash']], ['client_id' => null]);
$db->prepare('UPDATE sales SET created_at = ? WHERE id = ?')->execute([$yesterday . ' 12:00:00', $s9['sale_id']]);
$db->prepare('UPDATE cash_movements SET occurred_at = ? WHERE sale_id = ?')->execute([$yesterday . ' 12:00:00', $s9['sale_id']]);
$before = $reports->summary(1, $yesterday, $yesterday);
$cashBefore = $reports->cashBreakdown(1, $yesterday, $yesterday);
$todayBefore = $reports->summary(1, $today, $today);
$returns->process($s9['sale_id'], 1, (int) val($db, 'SELECT id FROM sale_items WHERE sale_id = ?', [$s9['sale_id']]), 1, '', 1);
check('вчерашняя выручка/прибыль прежние', $reports->summary(1, $yesterday, $yesterday) == $before, [$before, $reports->summary(1, $yesterday, $yesterday)]);
check('вчерашняя касса прежняя', $reports->cashBreakdown(1, $yesterday, $yesterday) == $cashBefore);
$todayAfter = $reports->summary(1, $today, $today);
check('сегодняшняя выручка −50 000, выдано +50 000', same($todayBefore['revenue'] - $todayAfter['revenue'], 50000) && same($todayAfter['refunds_paid'] - $todayBefore['refunds_paid'], 50000));
$buckets = $reports->profitByBucket(1, $yesterday . ' 00:00:00', "DATE_FORMAT({col}, '%Y-%m-%d')");
check('график прибыли: вчера +30 000 от этой продажи, сегодня −30 000 от возврата', same($buckets[$yesterday] ?? 0, 30000), $buckets);

// =====================================================================================================
echo "== Кассовая смена и Z-отчёт (этап 4)\n";
$shifts = new ShiftService($db);
$db->exec("INSERT INTO products (id, branch_id, model, purchase_price, sale_price, qty_in_stock) VALUES (10, 1, 'Ремень', 10000, 50000, 50)");
check('смены нет — current() = null', $shifts->current(1) === null);
$outside = $shifts->outsideShift(1, $today);
check('движения без смены видны отдельно', $outside['count'] > 0, $outside);
expectError('остаток на начало < 0', 'err.shift_opening_negative', fn() => $shifts->open(1, 1, -1));
expectError('выдача без смены запрещена', 'err.shift_not_open', fn() => $shifts->move(1, 1, 'out', 1000, 'expense', 'обед'));
$shiftId = $shifts->open(1, 1, 100000);
check('смена открыта', ($shifts->current(1)['id'] ?? 0) == $shiftId);
expectError('вторая смена в том же филиале', 'err.shift_already_open', fn() => $shifts->open(1, 1, 0));
check('в другом филиале своя смена', $shifts->open(2, 1, 0) > 0 && $shifts->current(1)['id'] == $shiftId);
$z1 = $sale([['product_id' => 10, 'quantity' => 1, 'payment_method' => 'cash']], ['client_id' => null]);
$z2 = $sale([['product_id' => 10, 'quantity' => 1, 'payment_method' => 'cash']], ['client_id' => null, 'cash_method' => 'card']);
check('продажа попала в смену', (int) val($db, 'SELECT shift_id FROM cash_movements WHERE sale_id = ?', [$z1['sale_id']]) === $shiftId);
$shifts->move(1, 1, 'in', 20000, 'change', '');
$shifts->move(1, 1, 'out', 30000, 'expense', 'пакеты');
expectError('выдача без причины-текста', 'err.shift_note_required', fn() => $shifts->move(1, 1, 'out', 1000, 'expense', ' '));
expectError('неизвестная причина', 'err.shift_reason', fn() => $shifts->move(1, 1, 'in', 1000, 'expense', ''));
expectError('сумма 0', 'err.shift_amount_positive', fn() => $shifts->move(1, 1, 'in', 0, 'change', ''));
expectError('выдать больше, чем в ящике', 'err.shift_not_enough_cash', fn() => $shifts->move(1, 1, 'out', 140001, 'collection', 'банк'));
check('ожидается в ящике 100 000 + 50 000 + 20 000 − 30 000 = 140 000', same($shifts->expectedCash(1), 140000), $shifts->expectedCash(1));
$t = $shifts->totals($shiftId);
check('итоги смены: нал пришло 70 000, выдано 30 000; карта 50 000', same($t['cash']['in'], 70000) && same($t['cash']['out'], 30000) && same($t['card']['net'], 50000), $t);
$closed = $shifts->close(1, 1, 139000, 'недостача');
check('закрытие: ожидалось 140 000, насчитали 139 000, разница −1 000', same($closed['expected'], 140000) && same($closed['difference'], -1000), $closed);
$zr = $shifts->report($shiftId, 1);
check('Z-отчёт: смена закрыта, карта 50 000, 4 движения', $zr['shift']['closed_at'] !== null && same((float) $zr['shift']['card_total'], 50000) && count($zr['moves']) === 4, $zr['shift']);
check('Z-отчёт по видам: продажи наличными 50 000, выдача −30 000', same($zr['totals']['by_kind']['sale']['cash'], 50000) && same($zr['totals']['by_kind']['cash_out']['cash'], -30000));
check('чужой филиал не видит Z-отчёт', $shifts->report($shiftId, 2) === null);
expectError('повторное закрытие', 'err.shift_not_open', fn() => $shifts->close(1, 1, 0));
$z3 = $sale([['product_id' => 10, 'quantity' => 1, 'payment_method' => 'cash']], ['client_id' => null]);
check('после закрытия движения идут без смены', val($db, 'SELECT shift_id FROM cash_movements WHERE sale_id = ?', [$z3['sale_id']]) === null);
check('закрытая смена не меняется после новых продаж', $shifts->report($shiftId, 1)['totals'] == $zr['totals']);
check('история смен: последняя — закрытая', (int) ($shifts->history(1)[0]['id'] ?? 0) === $shiftId);

// =====================================================================================================
echo "== Лимит долга (этап 4.2)\n";
$db->exec("INSERT INTO clients (id, branch_id, full_name) VALUES (5, 1, 'Лимитный'), (6, 1, 'Рейтинговый')");
$risk = new ClientRisk($db, $today);
$credit = fn(int $client, int $qty, array $extra = []) => $sale([['product_id' => 10, 'quantity' => $qty, 'payment_method' => 'installment']],
    $extra + ['client_id' => $client, 'can_change_price' => false, 'can_exceed_limit' => false, 'default_credit_limit' => 100000]);
check('ровно до лимита 100 000 — можно', $credit(5, 2)['over_limit'] === null);
check('долг клиента 100 000', same($risk->debt(5), 100000));
expectError('кассиру сверх лимита — нельзя', 'err.sale_over_limit', fn() => $credit(5, 1));
$r = $credit(5, 1, ['down_payment' => 0, 'can_exceed_limit' => true]);
check('менеджеру можно, продажа помечена (долг после 150 000)', ($r['over_limit']['debt_after'] ?? 0) == 150000 && same($r['over_limit']['limit'], 100000), $r['over_limit']);
check('без общего лимита — можно', $credit(5, 1, ['default_credit_limit' => null])['over_limit'] === null);
$db->exec('UPDATE clients SET credit_limit = 0 WHERE id = 5');
check('свой лимит 0 = без лимита, даже если общий задан', $risk->limitFor(5, 100000) === null && $credit(5, 1)['over_limit'] === null);
$db->exec('UPDATE clients SET credit_limit = 500000 WHERE id = 5');
check('свой лимит важнее общего', same((float) $risk->limitFor(5, 100000), 500000));
$cashNow = (int) val($db, 'SELECT qty_in_stock FROM products WHERE id = 10');
expectError('первый взнос не спасает, если долг всё равно выше', 'err.sale_over_limit', fn() => $credit(5, 6, ['down_payment' => 10000]));
check('после отказа склад не тронут', (int) val($db, 'SELECT qty_in_stock FROM products WHERE id = 10') === $cashNow);
$r = $credit(5, 6, ['down_payment' => 50000]);
check('с первым взносом долг укладывается в лимит (250 000 + 300 000 − 50 000 = 500 000)', $r['over_limit'] === null && same($risk->debt(5), 500000), $risk->debt(5));

echo "== Рейтинг клиента\n";
check('пороги: нет истории → нет оценки', ClientRisk::grade(0, 0, 0) === null);
check('пороги: опоздание 3 дня → A, 4 → B, 31 → C', ClientRisk::grade(3, 3, 0) === 'A' && ClientRisk::grade(3, 4, 0) === 'B' && ClientRisk::grade(3, 31, 0) === 'C');
check('пороги: сейчас просрочка 4 дня → C, 61 → D', ClientRisk::grade(3, 0, 4) === 'C' && ClientRisk::grade(3, 0, 61) === 'D');
check('новый клиент без сроков — без оценки', $risk->rating(6)['grade'] === null);
$rs = $sale([['product_id' => 10, 'quantity' => 3, 'unit_price' => 30000, 'payment_method' => 'installment']], ['client_id' => 6]);
check('только что купил в рассрочку — ещё без оценки', $risk->rating(6)['grade'] === null);
$start = date('Y-m-d', strtotime('-95 days'));
$db->prepare('UPDATE installment_plans SET start_date = ? WHERE id = ?')->execute([$start, $rs['plan_id']]);
$debts->rebuildSchedule($rs['plan_id']);
$d1 = DebtService::dueDate($start, 1);
$d2 = DebtService::dueDate($start, 2);
$d3 = DebtService::dueDate($start, 3);
$pay = function (float $amount, string $date) use ($payments, $db, $rs) {
    $id = $payments->accept($rs['plan_id'], 1, $amount, 'cash', 1)['payment_id'];
    $db->prepare('UPDATE installment_payments SET paid_at = ? WHERE id = ?')->execute([$date . ' 12:00:00', $id]);
};
$pay(30000, date('Y-m-d', strtotime($d1 . ' +2 days')));
$pay(30000, date('Y-m-d', strtotime($d2 . ' +10 days')));
$rt = $risk->rating(6);
$late3 = (int) (new DateTimeImmutable($d3))->diff(new DateTimeImmutable($today))->days;
check("опоздания 2 и 10 дней, третий платёж просрочен на {$late3} дн. → C", $rt['max_late'] === 10 && $rt['current_late'] === $late3 && $rt['grade'] === ($late3 > 3 ? 'C' : 'B'), $rt);
$pay(30000, $today);
$rt = $risk->rating(6);
check('погасил сегодня → просрочки нет, худшее опоздание 10 дней → B', $rt['current_late'] === 0 && $rt['max_late'] === max(10, $late3) && $rt['grade'] === ($late3 > 30 ? 'C' : 'B'), $rt);
$all = $risk->ratings([5, 6, 999]);
check('пакетный расчёт для списка (несуществующий клиент — без оценки)', count($all) === 3 && $all[6]['grade'] === $rt['grade'] && $all[999]['grade'] === null);
check('одним большим платежом закрыть несколько строк — опоздание по каждой своей', (function () use ($db, $sale, $debts, $payments, $risk, $today) {
    $db->exec("INSERT INTO clients (id, branch_id, full_name) VALUES (7, 1, 'Разом')");
    $s = $sale([['product_id' => 10, 'quantity' => 2, 'unit_price' => 30000, 'payment_method' => 'installment']], ['client_id' => 7, 'months' => 2]);
    $st = date('Y-m-d', strtotime('-75 days'));
    $db->prepare('UPDATE installment_plans SET start_date = ? WHERE id = ?')->execute([$st, $s['plan_id']]);
    $debts->rebuildSchedule($s['plan_id']);
    $id = $payments->accept($s['plan_id'], 1, 60000, 'cash', 1)['payment_id'];
    $db->prepare('UPDATE installment_payments SET paid_at = ? WHERE id = ?')->execute([$today . ' 10:00:00', $id]);
    $r = $risk->rating(7);
    $expect = (int) (new DateTimeImmutable(DebtService::dueDate($st, 1)))->diff(new DateTimeImmutable($today))->days;
    return $r['max_late'] === $expect && $r['current_late'] === 0 && $r['due_rows'] === 2;
})());

// =====================================================================================================
echo "== Аудит 5.4: клиент продажи, суммы с тийинами (вопрос BIGINT)\n";
expectError('продажа в долг несуществующему клиенту', 'err.sale_client_missing',
    fn() => $sale([['product_id' => 10, 'quantity' => 1, 'payment_method' => 'installment']], ['client_id' => 999999]));
$db->exec("INSERT INTO clients (id, branch_id, full_name) VALUES (20, 2, 'Клиент второго филиала')");
expectError('продажа клиенту чужого филиала', 'err.sale_client_missing',
    fn() => $sale([['product_id' => 10, 'quantity' => 1, 'payment_method' => 'installment']], ['client_id' => 20]));
// Классическая ловушка float: 0.1 × 10 ≠ 1.0. Суммы — DECIMAL(14,2) в базе, остаток считает SQL, PHP округляет
// до тийина на каждом шаге. Проверяем, что десятки платежей с тийинами закрывают план ровно в ноль.
$db->exec("INSERT INTO clients (id, branch_id, full_name) VALUES (21, 1, 'Тийины')");
$db->exec("INSERT INTO products (id, branch_id, model, purchase_price, sale_price, qty_in_stock) VALUES (21, 1, 'Нитки', 0.07, 1000.10, 5)");
$tp = $sale([['product_id' => 21, 'quantity' => 3, 'payment_method' => 'installment']], ['client_id' => 21, 'months' => 7, 'down_payment' => 0.3]);
$tPlan = $tp['plan_id'];
check('чек 3 × 1 000.10 = 3 000.30, прибыль 3 × 1 000.03', same($tp['total'], 3000.30) && same($tp['profit'], 3000.09), $tp);
$tSched = array_map(fn($r) => (float) $r['amount_due'], $debts->schedules([$tPlan])[$tPlan] ?? []);
check('график 3 000.00 / 7: 6 × 428 + 432, без потерянного тийина', $tSched === [428.0, 428.0, 428.0, 428.0, 428.0, 428.0, 432.0], $tSched);
for ($i = 0; $i < 30; $i++) {
    $payments->accept($tPlan, 1, 0.1, 'cash', 1);
}
for ($i = 0; $i < 9; $i++) {
    $payments->accept($tPlan, 1, 332.99, 'card', 1);
}
check('после 30 × 0.10 и 9 × 332.99 остаток ровно 0.09', same($debts->remaining($tPlan), 0.09) && (string) val($db, 'SELECT total_amount - (SELECT SUM(amount) FROM installment_payments WHERE plan_id = ?) FROM installment_plans WHERE id = ?', [$tPlan, $tPlan]) === '0.09', $debts->remaining($tPlan));
$last = $payments->accept($tPlan, 1, 5, 'cash', 1);
check('последний платёж урезан до 0.09, план погашен', same($last['amount'], 0.09) && $last['status'] === 'paid' && $last['remaining'] === 0.0, $last);
check('книга плана в базе = сумма плана до тийина', (string) val($db, 'SELECT SUM(amount) FROM installment_payments WHERE plan_id = ?', [$tPlan]) === '3000.30');
check('по графику всё оплачено ровно', (int) val($db, 'SELECT COUNT(*) FROM installment_schedule WHERE plan_id = ? AND amount_paid <> amount_due', [$tPlan]) === 0);
check('журнал денег по чеку = сумма плана', (string) val($db, 'SELECT SUM(amount) FROM cash_movements WHERE plan_id = ?', [$tPlan]) === '3000.30');
expectError('платёж по погашенному плану', 'err.payment_already_paid', fn() => $payments->accept($tPlan, 1, 0.01, 'cash', 1));

// =====================================================================================================
echo "== Этап 5.5: возврат наличными — не больше, чем в ящике; лимит долга под блокировкой клиента\n";
// Второе подключение к той же базе — «второй кассир»: держит блокировку, пока первый пытается провести операцию.
$other = new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('SET SESSION innodb_lock_wait_timeout = 1');
$isLockWait = fn(\Throwable $e) => $e instanceof PDOException && str_contains($e->getMessage(), '1205');
$shifts = new ShiftService($db);
$db->exec("INSERT INTO products (id, branch_id, model, purchase_price, sale_price, qty_in_stock) VALUES (30, 1, 'Куртка', 20000, 50000, 20)");
$itemOf = fn(array $s) => (int) val($db, 'SELECT id FROM sale_items WHERE sale_id = ?', [$s['sale_id']]);
$returnsOf = fn(array $s) => (int) val($db, 'SELECT COUNT(*) FROM returns r JOIN sale_items si ON si.id = r.sale_item_id WHERE si.sale_id = ?', [$s['sale_id']]);

$shift55 = $shifts->open(1, 1, 10000);
$card1 = $sale([['product_id' => 30, 'quantity' => 1, 'payment_method' => 'cash']], ['client_id' => null, 'cash_method' => 'card']);
check('в ящике 10 000 (продажа картой наличных не добавила)', same($shifts->expectedCash(1), 10000), $shifts->expectedCash(1));
$stock30 = (int) val($db, 'SELECT qty_in_stock FROM products WHERE id = 30');
expectError('возврат 50 000 наличными при 10 000 в ящике — нельзя', 'err.shift_not_enough_cash',
    fn() => $returns->process($card1['sale_id'], 1, $itemOf($card1), 1, 'мал', 1, 'cash'));
check('после отказа возврата нет, склад и ящик не тронуты', $returnsOf($card1) === 0
    && (int) val($db, 'SELECT qty_in_stock FROM products WHERE id = 30') === $stock30 && same($shifts->expectedCash(1), 10000));
$r55 = $returns->process($card1['sale_id'], 1, $itemOf($card1), 1, 'на карту', 1, 'card');
check('тот же возврат на карту — проходит, ящик прежний', same($r55['refund_amount'], 50000) && $r55['refund_method'] === 'card' && same($shifts->expectedCash(1), 10000), $r55);

$cash2 = $sale([['product_id' => 30, 'quantity' => 1, 'payment_method' => 'cash']], ['client_id' => null]);
check('продажа наличными: в ящике 60 000', same($shifts->expectedCash(1), 60000));
// Второй кассир держит блокировку филиала (как выдача из кассы) — возврат наличными ждёт его, а не проходит мимо.
$other->beginTransaction();
$other->query('SELECT id FROM branches WHERE id = 1 FOR UPDATE')->fetchAll();
$waited = false;
try {
    $returns->process($cash2['sale_id'], 1, $itemOf($cash2), 1, '', 1, 'cash');
} catch (\Throwable $e) {
    $waited = $isLockWait($e);
}
$other->rollBack();
check('возврат наличными идёт под блокировкой филиала (ждал второго кассира)', $waited && $returnsOf($cash2) === 0);
$r55 = $returns->process($cash2['sale_id'], 1, $itemOf($cash2), 1, '', 1, 'cash');
check('возврат 50 000 наличными при 60 000 в ящике — проходит, осталось 10 000', same($r55['refund_amount'], 50000) && same($shifts->expectedCash(1), 10000), $shifts->expectedCash(1));
$shifts->close(1, 1, 10000);

$card3 = $sale([['product_id' => 30, 'quantity' => 1, 'payment_method' => 'cash']], ['client_id' => null, 'cash_method' => 'card']);
$r55 = $returns->process($card3['sale_id'], 1, $itemOf($card3), 1, '', 1, 'cash');
check('без открытой смены возврат наличными разрешён (смена «мягкая»)', same($r55['refund_amount'], 50000) && $r55['refund_method'] === 'cash', $r55);

// Переплата по плану наличными — та же проверка через guardCashPayout.
$shifts->open(1, 1, 0);
check('выдача из кассы и переплата: одна проверка (guardCashPayout)', (function () use ($shifts) {
    try {
        $shifts->guardCashPayout(1, 1);
        return false;
    } catch (FinanceException $e) {
        return $e->key === 'err.shift_not_enough_cash';
    }
})());
$shifts->close(1, 1, 0);

// Лимит: проверка внутри транзакции продажи под блокировкой строки клиента.
$db->exec("INSERT INTO clients (id, branch_id, full_name) VALUES (30, 1, 'Два кассира')");
$credit55 = fn(int $qty) => $sale([['product_id' => 30, 'quantity' => $qty, 'payment_method' => 'installment']],
    ['client_id' => 30, 'can_change_price' => false, 'can_exceed_limit' => false, 'default_credit_limit' => 100000]);
$other->beginTransaction();
$other->query('SELECT id FROM clients WHERE id = 30 FOR UPDATE')->fetchAll();
$stock30 = (int) val($db, 'SELECT qty_in_stock FROM products WHERE id = 30');
$waited = false;
try {
    $credit55(1);
} catch (\Throwable $e) {
    $waited = $isLockWait($e);
}
check('продажа в долг ждёт, пока другая продажа этому клиенту не закончится', $waited
    && (int) val($db, 'SELECT qty_in_stock FROM products WHERE id = 30') === $stock30
    && (int) val($db, 'SELECT COUNT(*) FROM installment_plans WHERE client_id = 30') === 0);
$cashOnly = $sale([['product_id' => 30, 'quantity' => 1, 'payment_method' => 'cash']], ['client_id' => null]);
check('продажа без клиента в это время проходит (блокируется только этот клиент)', $cashOnly['plan_id'] === null && $cashOnly['sale_id'] > 0);
// «Второй кассир» успел продать в долг на 100 000 (весь лимит) и закончил — первый видит его долг внутри своей транзакции.
$other->exec("INSERT INTO sales (id, branch_id, client_id, user_id, receipt_number, sale_type, total_amount, profit_amount, cash_payment_method, status, created_at)
              VALUES (5500, 1, 30, 1, 'MM-05500', 'installment', 100000, 0, 'cash', 'completed', NOW())");
$other->exec("INSERT INTO installment_plans (sale_id, client_id, total_amount, down_payment, months, monthly_amount, start_date, status, created_at)
              VALUES (5500, 30, 100000, 0, 2, 50000, CURDATE(), 'active', NOW())");
$other->commit();
expectError('после продажи второго кассира лимит исчерпан — кассиру нельзя', 'err.sale_over_limit', fn() => $credit55(1));
check('долг клиента — ровно лимит 100 000', same($risk->debt(30), 100000), $risk->debt(30));
$other = null;
$db->exec('SET SESSION innodb_lock_wait_timeout = 50');

// =====================================================================================================
echo "== Миграция 009 на старой базе (данные в том виде, в каком их оставлял прежний код)\n";
$db = freshDb($host, $user, $pass, $name);
$m = new Migrator($db, $dir);
$m->execFile($dir . '/schema.sql'); // структура до 008, без schema_migrations — как у старой установки
$db->exec("INSERT INTO users (id, branch_id, full_name, username, password_hash, role) VALUES (1, 1, 'Владелец', 'owner', 'x', 'owner')");
$db->exec("INSERT INTO clients (id, branch_id, full_name) VALUES (1, 1, 'Клиент')");
$db->exec("INSERT INTO products (id, branch_id, model, purchase_price, sale_price, qty_in_stock) VALUES (1, 1, 'A', 60000, 100000, 5), (2, 1, 'B', 100000, 200000, 5), (3, 1, 'C', 30000, 50000, 5)");
// Чек 1 (смешанный): A за наличные 100 000 + B в долг 200 000, взнос 50 000, платёж 30 000, потом B вернули.
// Старый код: sales 300 000 → 100 000, прибыль 140 000 → 40 000; план 200 000 → 0 и «отменён».
$db->exec("INSERT INTO sales (id, branch_id, client_id, user_id, receipt_number, sale_type, total_amount, profit_amount, cash_payment_method, status, created_at)
           VALUES (1, 1, 1, 1, 'MM-00001', 'mixed', 100000, 40000, 'cash', 'partially_returned', '2026-09-01 10:00:00')");
$db->exec("INSERT INTO sale_items (id, sale_id, product_id, quantity, unit_price, unit_cost, line_total, payment_method)
           VALUES (1, 1, 1, 1, 100000, 60000, 100000, 'cash'), (2, 1, 2, 1, 200000, 100000, 200000, 'installment')");
$db->exec("INSERT INTO installment_plans (id, sale_id, client_id, total_amount, down_payment, months, monthly_amount, start_date, status, created_at)
           VALUES (1, 1, 1, 0, 50000, 3, 50000, '2026-09-01', 'cancelled', '2026-09-01 10:00:00')");
$db->exec("INSERT INTO installment_payments (id, plan_id, amount, payment_method, paid_at, received_by) VALUES (1, 1, 30000, 'card', '2026-10-01 11:00:00', 1)");
$db->exec("INSERT INTO returns (id, sale_item_id, quantity, reason, user_id, created_at) VALUES (1, 2, 1, 'брак', 1, '2026-10-05 12:00:00')");
// Чек 2: C за наличные 50 000, полностью возвращён (старый код обнулил сумму и прибыль).
$db->exec("INSERT INTO sales (id, branch_id, client_id, user_id, receipt_number, sale_type, total_amount, profit_amount, cash_payment_method, status, created_at)
           VALUES (2, 1, NULL, 1, 'MM-00002', 'cash', 0, 0, 'cash', 'returned', '2026-10-02 10:00:00')");
$db->exec("INSERT INTO sale_items (id, sale_id, product_id, quantity, unit_price, unit_cost, line_total, payment_method) VALUES (3, 2, 3, 1, 50000, 30000, 50000, 'cash')");
$db->exec("INSERT INTO returns (id, sale_item_id, quantity, reason, user_id, created_at) VALUES (2, 3, 1, '', 1, '2026-10-03 12:00:00')");
// Чек 3: в долг 90 000 на 3 месяца, начало — 2 месяца и 5 дней назад, уплачено 40 000.
$start3 = date('Y-m-d', strtotime('-2 months -5 days'));
$db->exec("INSERT INTO sales (id, branch_id, client_id, user_id, receipt_number, sale_type, total_amount, profit_amount, cash_payment_method, status, created_at)
           VALUES (3, 1, 1, 1, 'MM-00003', 'installment', 90000, 30000, 'cash', 'completed', '{$start3} 10:00:00')");
$db->exec("INSERT INTO sale_items (id, sale_id, product_id, quantity, unit_price, unit_cost, line_total, payment_method) VALUES (4, 3, 2, 1, 90000, 60000, 90000, 'installment')");
$db->exec("INSERT INTO installment_plans (id, sale_id, client_id, total_amount, down_payment, months, monthly_amount, start_date, status, created_at)
           VALUES (2, 3, 1, 90000, 0, 3, 30000, '{$start3}', 'active', '{$start3} 10:00:00')");
$db->exec("INSERT INTO installment_payments (id, plan_id, amount, payment_method, paid_at, received_by) VALUES (2, 2, 40000, 'cash', NOW(), 1)");

$applied = $m->run();
check('на старой базе выполнены только 009+ (001–008 узнаны по признакам)', ($applied[0] ?? '') === '009_finance_core' && !array_filter($applied, fn($n) => (int) substr($n, 0, 3) < 9), $applied);
check('повторный запуск ничего не делает', (new Migrator($db, $dir))->run() === []);
$debts = new DebtService($db, $today);
check('построены графики только для открытых планов (1 шт.)', $debts->ensureSchedules() === 1);

$salesRows = rows($db, 'SELECT id, total_amount, profit_amount FROM sales ORDER BY id');
check('суммы чеков восстановлены как при продаже', $salesRows == [
    ['id' => 1, 'total_amount' => '300000.00', 'profit_amount' => '140000.00'],
    ['id' => 2, 'total_amount' => '50000.00', 'profit_amount' => '20000.00'],
    ['id' => 3, 'total_amount' => '90000.00', 'profit_amount' => '30000.00'],
], $salesRows);
check('сумма плана восстановлена (200 000)', same((float) val($db, 'SELECT total_amount FROM installment_plans WHERE id = 1'), 200000));
$ledger = rows($db, 'SELECT kind, amount FROM installment_payments WHERE plan_id = 1 ORDER BY kind');
check('книга плана: взнос 50 000, платёж 30 000, зачёт возврата 200 000', $ledger == [
    ['kind' => 'down_payment', 'amount' => '50000.00'], ['kind' => 'payment', 'amount' => '30000.00'], ['kind' => 'return_credit', 'amount' => '200000.00'],
], $ledger);
$retRows = rows($db, 'SELECT id, amount, profit_amount, debt_credit, refund_amount, refund_method FROM returns ORDER BY id');
check('возвраты: суммы проставлены, возврат оплаченного сразу — выдан наличными', $retRows == [
    ['id' => 1, 'amount' => '200000.00', 'profit_amount' => '100000.00', 'debt_credit' => '200000.00', 'refund_amount' => '0.00', 'refund_method' => null],
    ['id' => 2, 'amount' => '50000.00', 'profit_amount' => '20000.00', 'debt_credit' => '0.00', 'refund_amount' => '50000.00', 'refund_method' => 'cash'],
], $retRows);
$cash = rows($db, 'SELECT kind, method, amount, DATE(occurred_at) AS d FROM cash_movements ORDER BY occurred_at, id');
$kinds = array_map(fn($r) => $r['kind'] . ':' . $r['method'] . ':' . (float) $r['amount'], $cash);
check('журнал денег за прошлое', array_slice($kinds, 0, 5) === ['sale:cash:100000', 'down_payment:cash:50000', 'payment:card:30000', 'sale:cash:50000', 'refund:cash:-50000'], $kinds);
check('операции записаны своими датами (продажа 01.09, возврат 03.10)', $cash[0]['d'] === '2026-09-01' && $cash[4]['d'] === '2026-10-03', $cash);
$reports = new ReportService($db);
$sep = $reports->summary(1, '2026-09-01', '2026-09-01');
$oct = $reports->summary(1, '2026-10-01', '2026-10-31');
check('01.09: выручка 300 000 (возврат октября его не трогает)', same($sep['revenue'], 300000), $sep);
check('октябрь: продажа 50 000 − возвраты 250 000 = −200 000', same($oct['revenue'], -200000), $oct);
// Этап 7.9: столбики «Продажи по дням/месяцам» — та же формула, что summary(): сумма столбиков = «Продано» и «Прибыль».
$autumn = $reports->summary(1, '2026-09-01', '2026-10-31');
$dayChart = $reports->salesChart(1, '2026-09-01', '2026-10-31');
$monthChart = $reports->salesChart(1, '2026-01-01', '2026-12-31');
$sum = fn(array $c, string $k) => array_sum(array_column($c['bars'], $k));
check('7.9: по дням — 61 столбик, сумма = выручка и прибыль периода', $dayChart['unit'] === 'day' && count($dayChart['bars']) === 61
    && same($sum($dayChart, 'sold'), $autumn['revenue']) && same($sum($dayChart, 'profit'), $autumn['profit']), [$autumn, $sum($dayChart, 'sold')]);
check('7.9: год — 12 столбиков по месяцам, сентябрь +300 000, октябрь −200 000', $monthChart['unit'] === 'month' && count($monthChart['bars']) === 12
    && same($monthChart['bars'][8]['sold'], $sep['revenue'] + (float) $reports->summary(1, '2026-09-02', '2026-09-30')['revenue'])
    && same($monthChart['bars'][9]['sold'], -200000), $monthChart['bars']);
[$pf, $pt] = App\Services\ReportPeriod::previous('2026-11-01', '2026-11-26');
check('7.9: прошлый период той же длины (01–26.11 → 06–31.10)', $pf === '2026-10-06' && $pt === '2026-10-31', [$pf, $pt]);
$rp = App\Services\ReportPeriod::resolve(['from' => '2026-11-10', 'to' => '2026-11-01']);
$bad = App\Services\ReportPeriod::resolve(['from' => 'x', 'to' => ['y']]);
check('7.9: период — перепутанные даты меняются местами, мусор → текущий месяц',
    $rp['from'] === '2026-11-01' && $rp['to'] === '2026-11-10' && $rp['key'] === 'custom' && $bad['key'] === 'month', [$rp, $bad]);
$sched = $debts->schedules([2])[2] ?? [];
check('старый план: график 30 000 × 3, уплаченное гасит первые платежи', array_map(fn($r) => [(float) $r['amount_due'], (float) $r['amount_paid']], $sched) === [[30000.0, 30000.0], [30000.0, 10000.0], [30000.0, 0.0]], $sched);
$debts->refreshStatuses();
check('старый план с неоплаченным вторым платежом — «просрочен»', val($db, 'SELECT status FROM installment_plans WHERE id = 2') === 'overdue');
check('отменённый план остаётся отменённым', val($db, 'SELECT status FROM installment_plans WHERE id = 1') === 'cancelled');

echo "== Выдача старой переплаты (план 1: уплачено 80 000 сверх суммы плана)\n";
$shifts = new ShiftService($db);
$over = $shifts->overpaidPlans(1);
check('переплата найдена: план 1, 80 000', count($over) === 1 && $over[0]['plan_id'] === 1 && same($over[0]['overpaid'], 80000), $over);
expectError('чужой филиал', 'err.plan_not_found', fn() => $shifts->payOverpayment(1, 2, 1, 'cash'));
check('выдано 80 000', same($shifts->payOverpayment(1, 1, 1, 'cash'), 80000));
check('книга плана сошлась с суммой плана', same((float) val($db, 'SELECT SUM(amount) FROM installment_payments WHERE plan_id = 1'), 200000));
check('в журнале денег — выдача −80 000 наличными', same((float) val($db, "SELECT amount FROM cash_movements WHERE plan_id = 1 AND kind = 'refund' ORDER BY id DESC LIMIT 1"), -80000));
check('переплат больше нет', $shifts->overpaidPlans(1) === []);
expectError('повторная выдача (двойной клик)', 'err.shift_no_overpayment', fn() => $shifts->payOverpayment(1, 1, 1, 'cash'));

// =====================================================================================================
echo "== Этап 7.7: склад — два остатка и перемещение\n";
$sname = $name . '_s77';
$sdb = freshDb($host, $user, $pass, $sname);
// Старые товары: «магазин» и «дома / на складе» (products.location, миграция 002) — до миграции 018.
(new Migrator($sdb, $dir))->run(function () use ($sdb): void {
    $sdb->exec("INSERT INTO products (id, branch_id, model, purchase_price, sale_price, qty_in_stock, location) VALUES
               (1, 1, 'В магазине', 10000, 30000, 7, 'shop'), (2, 1, 'Дома', 10000, 30000, 9, 'warehouse'),
               (3, 1, 'Дома пусто', 10000, 30000, 0, 'warehouse')");
});
$before = [1 => 7, 2 => 9, 3 => 0];
$place = fn(int $id) => [
    'total' => (int) val($sdb, 'SELECT qty_in_stock FROM products WHERE id = ?', [$id]),
    'wh'    => Stock::warehouseQty($sdb, $id),
];
$okSum = true;
foreach ($before as $id => $q) {
    $p = $place($id);
    $okSum = $okSum && ($p['total'] - $p['wh']) + $p['wh'] === $q && $p['total'] === $q;
}
check('миграция 018: сумма остатков по местам = прежний qty_in_stock у каждого товара', $okSum);
check('товар «дома» — весь остаток на складе (9), в магазине 0', $place(2) === ['total' => 9, 'wh' => 9]);
check('товар «в магазине» — склада нет', $place(1) === ['total' => 7, 'wh' => 0]);
check('товар «дома» с остатком 0 — пустой строки склада нет', (int) val($sdb, 'SELECT COUNT(*) FROM product_stock WHERE product_id = 3') === 0);

$sdb->exec("INSERT INTO users (id, branch_id, full_name, username, password_hash, role) VALUES (1, 1, 'Владелец', 'owner', 'x', 'owner')");
$sdb->exec("INSERT INTO clients (id, branch_id, full_name) VALUES (1, 1, 'Клиент')");
$sDebts = new DebtService($sdb, $today);
$sSales = new SaleService($sdb, $sDebts);
$sReturns = new ReturnService($sdb, $sDebts);
$sell = fn(int $pid, int $qty) => $sSales->create(['branch_id' => 1, 'user_id' => 1, 'client_id' => null,
    'cart' => [['product_id' => $pid, 'quantity' => $qty, 'payment_method' => 'cash']], 'months' => 3, 'down_payment' => 0,
    'cash_method' => 'cash', 'can_change_price' => false]);

$r = Stock::move($sdb, 1, 1, [1 => 3], Stock::WAREHOUSE);
check('магазин → склад 3 шт.: магазин 4, склад 3, общий 7', $place(1) === ['total' => 7, 'wh' => 3] && $r['qty'] === 3
    && $r['lines'][0]['shop_after'] === 4 && $r['lines'][0]['wh_after'] === 3, [$place(1), $r]);
Stock::move($sdb, 1, 1, [1 => 3], Stock::SHOP);
check('и обратно склад → магазин 3 шт.: общий остаток не изменился (7), склад 0', $place(1) === ['total' => 7, 'wh' => 0]);
check('журнал: 2 перемещения, у каждого своя пачка, кто и откуда → куда',
    rows($sdb, 'SELECT from_loc, to_loc, qty, user_id, batch_id = id AS own FROM stock_moves ORDER BY id') === [
        ['from_loc' => 'shop', 'to_loc' => 'warehouse', 'qty' => 3, 'user_id' => 1, 'own' => 1],
        ['from_loc' => 'warehouse', 'to_loc' => 'shop', 'qty' => 3, 'user_id' => 1, 'own' => 1]]);
// товар 2: в магазине 0 — «магазин → склад 4» невозможно: вся пачка отменена.
expectError('магазин → склад больше, чем в магазине', 'err.move_too_much_shop', fn() => Stock::move($sdb, 1, 1, [1 => 2, 2 => 4], Stock::WAREHOUSE));
check('…и ничего не переместилось (товар 1 тоже: магазин 7, склад 0)', $place(1) === ['total' => 7, 'wh' => 0] && $place(2) === ['total' => 9, 'wh' => 9]);
Stock::move($sdb, 1, 1, [2 => 4], Stock::SHOP);                       // товар 2: склад 5, магазин 4
$r = Stock::move($sdb, 1, 1, [2 => 1, 1 => 2], Stock::WAREHOUSE);
check('пачка из двух товаров — одна пачка, две строки журнала, всего 3 шт.', $r['qty'] === 3
    && (int) val($sdb, 'SELECT COUNT(*) FROM stock_moves WHERE batch_id = ?', [$r['batch']]) === 2, $r);
Stock::move($sdb, 1, 1, [2 => 3], Stock::WAREHOUSE);
Stock::move($sdb, 1, 1, [1 => 2], Stock::SHOP);
check('после всех перемещений общий остаток прежний: 7 и 9', $place(1) === ['total' => 7, 'wh' => 0] && $place(2) === ['total' => 9, 'wh' => 9]);
expectError('склад → магазин больше, чем на складе (10 из 9)', 'err.move_too_much_wh', fn() => Stock::move($sdb, 1, 1, [1 => 1, 2 => 10], Stock::SHOP));
check('…вся пачка отменена (товар 1 из той же пачки не сдвинулся)', $place(1) === ['total' => 7, 'wh' => 0] && $place(2) === ['total' => 9, 'wh' => 9]);
expectError('пустое перемещение', 'err.move_empty', fn() => Stock::move($sdb, 1, 1, [1 => 0], Stock::SHOP));
expectError('чужой филиал', 'err.sale_product_missing', fn() => Stock::move($sdb, 2, 1, [1 => 1], Stock::WAREHOUSE));
expectError('неизвестное направление', 'err.move_direction', fn() => Stock::move($sdb, 1, 1, [1 => 1], 'home'));

echo "== Этап 7.7: продажа и возврат — только магазин\n";
expectError('продажа товара, который только на складе → «перенесите в магазин»', 'err.sale_in_warehouse', fn() => $sell(2, 1));
try {
    $sell(2, 1);
} catch (FinanceException $e) {
    check('подсказка называет товар, 0 в магазине и 9 на складе', $e->params === ['model' => 'Дома', 'qty' => 0, 'wh' => 9], $e->params);
}
Stock::move($sdb, 1, 1, [1 => 3], Stock::WAREHOUSE);                  // товар 1: магазин 4, склад 3
expectError('продать 5, когда в магазине 4 (и 3 на складе)', 'err.sale_in_warehouse', fn() => $sell(1, 5));
$sOk = $sell(1, 4);
check('продажа 4 шт. из магазина: общий 3, склад 3 не тронут, магазин 0', $place(1) === ['total' => 3, 'wh' => 3]);
expectError('ещё одна продажа — в магазине 0', 'err.sale_in_warehouse', fn() => $sell(1, 1));
$item = (int) val($sdb, 'SELECT id FROM sale_items WHERE sale_id = ?', [$sOk['sale_id']]);
$sReturns->process($sOk['sale_id'], 1, $item, 1, 'размер', 1, 'cash');
check('возврат 1 шт. — в магазин: общий 4, склад 3, магазин 1', $place(1) === ['total' => 4, 'wh' => 3]);
expectError('товар без склада и без остатка — прежняя ошибка «недостаточно»', 'err.sale_insufficient_stock', fn() => $sell(3, 1));

echo "== Этап 7.7: два одновременных перемещения (два соединения)\n";
// Товар 2: склад 9. Соединение A переносит 6 в магазин и держит транзакцию; B в это время пытается перенести 6 тоже.
$db2 = new PDO("mysql:host={$host};dbname={$sname};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$db2->exec('SET SESSION innodb_lock_wait_timeout = 1');
$sdb->beginTransaction();
Stock::move($sdb, 1, 1, [2 => 6], Stock::SHOP);
$blocked = false;
try {
    Stock::move($db2, 1, 1, [2 => 6], Stock::SHOP);
} catch (\PDOException $e) {
    $blocked = str_contains($e->getMessage(), 'Lock wait timeout') || (string) $e->errorInfo[1] === '1205';
}
check('пока A не закончил, B ждёт блокировку товара (не читает старый остаток)', $blocked);
$sdb->commit();
check('остаток после A: склад 3, магазин 6, общий 9', $place(2) === ['total' => 9, 'wh' => 3]);
expectError('B повторяет после A: на складе только 3 → отказ, в минус не ушло', 'err.move_too_much_wh', fn() => Stock::move($db2, 1, 1, [2 => 6], Stock::SHOP));
check('склад не отрицательный, общий не изменился', $place(2) === ['total' => 9, 'wh' => 3]
    && (int) val($sdb, 'SELECT COUNT(*) FROM product_stock WHERE qty < 0') === 0);
// Продажа и перемещение одного товара: A переносит весь магазин товара 2 на склад (6), B продаёт 1 из магазина.
$sdb->beginTransaction();
Stock::move($sdb, 1, 1, [2 => 6], Stock::WAREHOUSE);
$sellBlocked = false;
try {
    (new SaleService($db2, new DebtService($db2, $today)))->create(['branch_id' => 1, 'user_id' => 1, 'client_id' => null,
        'cart' => [['product_id' => 2, 'quantity' => 1, 'payment_method' => 'cash']], 'months' => 3, 'down_payment' => 0,
        'cash_method' => 'cash', 'can_change_price' => false]);
} catch (\PDOException $e) {
    $sellBlocked = true;
} catch (FinanceException $e) {
    $sellBlocked = false;
}
$sdb->commit();
check('продажа того же товара ждёт перемещение (блокировка строки товара)', $sellBlocked);
expectError('после перемещения в магазине 0 — продажа отклонена, остаток не ушёл в минус', 'err.sale_in_warehouse',
    fn() => (new SaleService($db2, new DebtService($db2, $today)))->create(['branch_id' => 1, 'user_id' => 1, 'client_id' => null,
        'cart' => [['product_id' => 2, 'quantity' => 1, 'payment_method' => 'cash']], 'months' => 3, 'down_payment' => 0,
        'cash_method' => 'cash', 'can_change_price' => false]));
check('итог: общий 9 = склад 9 + магазин 0', $place(2) === ['total' => 9, 'wh' => 9]);
$db2 = null;
$root = new PDO("mysql:host={$host};charset=utf8mb4", $user, $pass);
$root->exec("DROP DATABASE IF EXISTS `{$sname}`");


$root = new PDO("mysql:host={$host};charset=utf8mb4", $user, $pass);
$root->exec("DROP DATABASE IF EXISTS `{$name}`");


echo "== Этап 7.17: размеры товара — остаток у каждого\n";
// Отдельная база. Товары вставлены ДО миграций 009+ (как у 7.7), значит миграция 021 прошла по ним —
// проверяем, что она ничего им не поменяла: вариантов нет, остатки прежние, товар продаётся как раньше.
$vname = 'qarz_finance_test_s717';
$vdb = freshDb($host, $user, $pass, $vname);
(new Migrator($vdb, $dir))->run(function () use ($vdb): void {
    $vdb->exec("INSERT INTO products (id, branch_id, model, purchase_price, sale_price, qty_in_stock, location) VALUES
               (1, 1, 'Платье', 10000, 30000, 5, 'shop'),
               (2, 1, 'Без размеров', 10000, 30000, 4, 'shop')");
});
// Подсказка размеров из 7.6 (строка products.sizes) — у таких товаров остаток по-прежнему по товару целиком.
$vdb->exec("UPDATE products SET sizes = 'S, M' WHERE id = 1");
check('миграция 021: у нынешних товаров вариантов нет, остатки прежние (5 и 4)',
    (int) val($vdb, 'SELECT COUNT(*) FROM product_variants') === 0
    && rows($vdb, 'SELECT id, qty_in_stock FROM products ORDER BY id') === [
        ['id' => 1, 'qty_in_stock' => 5], ['id' => 2, 'qty_in_stock' => 4]]);
check('миграция 021: в строках чека и прихода появился variant_id',
    (int) val($vdb, "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE()
                     AND column_name = 'variant_id' AND table_name IN ('sale_items', 'stock_receipt_items')") === 2);

$vdb->exec("INSERT INTO users (id, branch_id, full_name, username, password_hash, role) VALUES (1, 1, 'Владелец', 'owner', 'x', 'owner')");
$vdb->exec("INSERT INTO clients (id, branch_id, full_name) VALUES (1, 1, 'Клиент')");
$vDebts = new DebtService($vdb, $today);
$vSales = new SaleService($vdb, $vDebts);
$vReturns = new ReturnService($vdb, $vDebts);
$sellSize = fn(int $pid, int $qty, ?int $variant) => $vSales->create(['branch_id' => 1, 'user_id' => 1, 'client_id' => null,
    'cart' => [['product_id' => $pid, 'variant_id' => $variant, 'quantity' => $qty, 'payment_method' => 'cash']], 'months' => 3,
    'down_payment' => 0, 'cash_method' => 'cash', 'can_change_price' => false]);

// Товар со старой подсказкой размеров, но без вариантов, продаётся целиком — как до 7.17.
$oldWay = $sellSize(1, 1, null);
check('товар с подсказкой «S, M» и без вариантов продаётся как раньше: остаток 4, размер в чеке пустой',
    (int) val($vdb, 'SELECT qty_in_stock FROM products WHERE id = 1') === 4
    && val($vdb, 'SELECT variant_id FROM sale_items WHERE sale_id = ?', [$oldWay['sale_id']]) === null);
$vReturns->process($oldWay['sale_id'], 1, (int) val($vdb, 'SELECT id FROM sale_items WHERE sale_id = ?', [$oldWay['sale_id']]), 1, 'назад', 1, 'cash');

// Размеры задали после обновления: S·2, M·3 — общий остаток товара тот же, 5.
$vS = Variants::create($vdb, 1, 'S', 2, 0);
$vM = Variants::create($vdb, 1, 'M', 3, 1);
Variants::refreshSizes($vdb, 1);
$sizeQty = fn(int $id) => (int) val($vdb, 'SELECT qty FROM product_variants WHERE id = ?', [$id]);
$total1 = fn() => (int) val($vdb, 'SELECT qty_in_stock FROM products WHERE id = 1');
check('размеры S·2 и M·3: сумма размеров = остаток товара (5), подсказка собрана из размеров',
    Variants::sum($vdb, 1) === 5 && $total1() === 5 && (string) val($vdb, 'SELECT sizes FROM products WHERE id = 1') === 'S, M');
check('у каждого размера свой внутренний штрихкод «201…», и сканер находит по нему размер',
    (int) val($vdb, "SELECT COUNT(*) FROM product_variants WHERE barcode LIKE '201%' AND LENGTH(barcode) = 13") === 2
    && (int) (Variants::findByBarcode($vdb, (string) val($vdb, 'SELECT barcode FROM product_variants WHERE id = ?', [$vM]), 1)['id'] ?? 0) === $vM
    && Variants::findByBarcode($vdb, (string) val($vdb, 'SELECT barcode FROM product_variants WHERE id = ?', [$vM]), 2) === null);

$sold = $sellSize(1, 1, $vM);
check('продали 1 шт. размера M: M 3 → 2, S не тронут (2), остаток товара 4 = сумма размеров',
    $sizeQty($vM) === 2 && $sizeQty($vS) === 2 && $total1() === 4 && Variants::sum($vdb, 1) === 4,
    ['M' => $sizeQty($vM), 'S' => $sizeQty($vS), 'total' => $total1()]);
$soldItem = (int) val($vdb, 'SELECT id FROM sale_items WHERE sale_id = ?', [$sold['sale_id']]);
check('в строке чека записан проданный размер',
    (int) val($vdb, 'SELECT variant_id FROM sale_items WHERE id = ?', [$soldItem]) === $vM);

$vReturns->process($sold['sale_id'], 1, $soldItem, 1, 'не подошёл размер', 1, 'cash');
check('возврат вернул штуку в ТОТ ЖЕ размер: M снова 3, S 2, товар 5',
    $sizeQty($vM) === 3 && $sizeQty($vS) === 2 && $total1() === 5 && Variants::sum($vdb, 1) === 5,
    ['M' => $sizeQty($vM), 'S' => $sizeQty($vS), 'total' => $total1()]);

expectError('товар с размерами без размера не продаётся', 'err.sale_variant_required', fn() => $sellSize(1, 1, null));
expectError('чужой размер в корзине', 'err.sale_variant_missing', fn() => $sellSize(1, 1, 999));
expectError('размера меньше, чем просят (M 3, просят 4)', 'err.sale_variant_short', fn() => $sellSize(1, 4, $vM));
try {
    $sellSize(1, 4, $vM);
} catch (FinanceException $e) {
    check('подсказка называет товар, размер и остаток', $e->params === ['model' => 'Платье', 'size' => 'M', 'qty' => 3], $e->params);
}
check('ни один отказ не сдвинул остатки', $sizeQty($vM) === 3 && $sizeQty($vS) === 2 && $total1() === 5);

// Товар без размеров — всё как до 7.17.
$plain = $sellSize(2, 2, null);
check('товар без размеров продаётся как раньше: остаток 2, размер в чеке не записан',
    (int) val($vdb, 'SELECT qty_in_stock FROM products WHERE id = 2') === 2
    && val($vdb, 'SELECT variant_id FROM sale_items WHERE sale_id = ?', [$plain['sale_id']]) === null);
$plainItem = (int) val($vdb, 'SELECT id FROM sale_items WHERE sale_id = ?', [$plain['sale_id']]);
$vReturns->process($plain['sale_id'], 1, $plainItem, 1, 'без размера', 1, 'cash');
check('и возврат без размера работает по-прежнему (остаток 3)',
    (int) val($vdb, 'SELECT qty_in_stock FROM products WHERE id = 2') === 3);
$strange = $sellSize(2, 1, $vM);
check('размер, присланный товару без размеров, в чек не попадает и чужой остаток не трогает',
    val($vdb, 'SELECT variant_id FROM sale_items WHERE sale_id = ?', [$strange['sale_id']]) === null
    && $sizeQty($vM) === 3);

// Склад (7.7) и размеры вместе: склад ведётся по товару целиком, продать можно то, что есть и в магазине, и у размера.
Stock::move($vdb, 1, 1, [1 => 3], Stock::WAREHOUSE);          // товар 1: общий 5, склад 3, магазин 2
expectError('размер есть (M 3), а в магазине только 2 — прежняя подсказка про склад',
    'err.sale_in_warehouse', fn() => $sellSize(1, 3, $vM));
$okWh = $sellSize(1, 2, $vM);
check('продали 2 шт. M из магазина: M 1, общий 3, склад 3 не тронут, сумма размеров = общий',
    $sizeQty($vM) === 1 && $sizeQty($vS) === 2 && $total1() === 3 && Stock::warehouseQty($vdb, 1) === 3 && Variants::sum($vdb, 1) === 3,
    ['M' => $sizeQty($vM), 'total' => $total1(), 'wh' => Stock::warehouseQty($vdb, 1)]);
$whItem = (int) val($vdb, 'SELECT id FROM sale_items WHERE sale_id = ?', [$okWh['sale_id']]);
$vReturns->process($okWh['sale_id'], 1, $whItem, 2, 'вернули оба', 1, 'cash');
check('возврат при складе: M снова 3, общий 5, склад 3, сумма размеров = общий',
    $sizeQty($vM) === 3 && $total1() === 5 && Stock::warehouseQty($vdb, 1) === 3 && Variants::sum($vdb, 1) === 5);

// В минус размер не уходит даже при прямом вызове.
check('остаток размера не уходит в минус', Variants::addQty($vdb, $vM, -99) === false && $sizeQty($vM) === 3);
check('размер с тем же названием не дублируется — штуки прибавляются к нему',
    Variants::create($vdb, 1, 'M', 2, 5) === $vM && $sizeQty($vM) === 5
    && (int) val($vdb, 'SELECT COUNT(*) FROM product_variants WHERE product_id = 1') === 2);
Variants::addQty($vdb, $vM, -2);
check('форма размеров: пустые и нулевые не считаются, повтор один раз',
    Variants::readForm(['S', 'M', 'L', 's', ' '], ['2', '3', '0', '4', '7']) === ['S' => 2, 'M' => 3]
    && Variants::readForm('x', []) === [] && Variants::readForm([' 26–32 '], ['-5']) === []);

// Две кассы продают один размер: пока первая не закончила, вторая ждёт строку товара и после получает отказ.
$vdb2 = new PDO("mysql:host={$host};dbname={$vname};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
$vdb2->exec('SET SESSION innodb_lock_wait_timeout = 1');
Stock::move($vdb, 1, 1, [1 => 3], Stock::SHOP);               // всё в магазин: общий 5, M 3, S 2
$vdb->beginTransaction();
$vdb->prepare('SELECT qty_in_stock FROM products WHERE id = 1 FOR UPDATE')->execute();
$vdb->prepare('UPDATE products SET qty_in_stock = qty_in_stock - 3 WHERE id = 1')->execute();
Variants::addQty($vdb, $vM, -3);
$waited = false;
try {
    (new SaleService($vdb2, new DebtService($vdb2, $today)))->create(['branch_id' => 1, 'user_id' => 1, 'client_id' => null,
        'cart' => [['product_id' => 1, 'variant_id' => $vM, 'quantity' => 3, 'payment_method' => 'cash']], 'months' => 3,
        'down_payment' => 0, 'cash_method' => 'cash', 'can_change_price' => false]);
} catch (\PDOException $e) {
    $waited = true;
} catch (FinanceException $e) {
    $waited = false;
}
$vdb->commit();
check('вторая касса ждёт первую (блокировка строки товара), а не читает старый остаток размера', $waited);
expectError('после первой кассы размера M нет — вторая получает отказ, в минус не ушло', 'err.sale_variant_short',
    fn() => (new SaleService($vdb2, new DebtService($vdb2, $today)))->create(['branch_id' => 1, 'user_id' => 1, 'client_id' => null,
        'cart' => [['product_id' => 1, 'variant_id' => $vM, 'quantity' => 1, 'payment_method' => 'cash']], 'months' => 3,
        'down_payment' => 0, 'cash_method' => 'cash', 'can_change_price' => false]));
check('итог: M 0, S 2, общий остаток 2 = сумма размеров, в минус ничего не ушло',
    $sizeQty($vM) === 0 && $sizeQty($vS) === 2 && $total1() === 2 && Variants::sum($vdb, 1) === 2
    && (int) val($vdb, 'SELECT COUNT(*) FROM product_variants WHERE qty < 0') === 0);
$vdb2 = null;

$root = new PDO("mysql:host={$host};charset=utf8mb4", $user, $pass);
$root->exec("DROP DATABASE IF EXISTS `{$vname}`");


echo "\nПройдено: {$passed}, упало: {$failed}\n";
exit($failed ? 1 : 0);
