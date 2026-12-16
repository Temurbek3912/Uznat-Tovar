<?php

declare(strict_types=1);

/**
 * Удаляет из базы следы проверок (тестовые продажи, платежи и смены кассы) так, чтобы книга плана,
 * график и журнал денег сходились — как будто этих операций не было. Только для демо-базы разработчика.
 *
 *   docker compose exec -T app php tests/purge_test_traces.php --sales=81-118 --payments=86-89,147 --shifts=1-25
 *   ... --apply     — без этого флага только показывает, что будет удалено (ничего не меняет)
 *   ... --check     — только проверить согласованность базы (ничего не удаляет)
 *
 * Что делает с продажей: удаляет чек, его строки, рассрочку, график, все записи книги плана, возвраты и записи
 * журнала денег по этому чеку; товар, который остался проданным (не возвращён), возвращается на склад.
 * Отдельный платёж (по настоящему, не тестовому плану) удаляется вместе с записью журнала денег, а график
 * этого плана раскладывается заново (DebtService::reallocate), статус плана пересчитывается.
 * Смена удаляется вместе с внесениями/выдачами; если в ней остались чужие (не удаляемые) операции — отказ.
 * Записи журнала действий об удалённых операциях тоже удаляются. Всё в одной транзакции; после неё счётчики
 * номеров (чек, смена) возвращаются к последнему настоящему номеру.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Только из командной строки.\n");
}

require dirname(__DIR__) . '/app/autoload.php';

use App\Core\Database;
use App\Services\DebtService;

/** «81-89,92,100-118» → [81, …, 89, 92, 100, …]. */
function idList(string $spec): array
{
    $ids = [];
    foreach (array_filter(array_map('trim', explode(',', $spec)), 'strlen') as $part) {
        if (preg_match('/^(\d+)-(\d+)$/', $part, $m)) {
            $ids = array_merge($ids, range((int) $m[1], (int) $m[2]));
        } elseif (ctype_digit($part)) {
            $ids[] = (int) $part;
        } else {
            fwrite(STDERR, "Неверный список номеров: {$spec}\n");
            exit(2);
        }
    }
    return array_values(array_unique($ids));
}

function opt(array $argv, string $name): string
{
    foreach ($argv as $a) {
        if (str_starts_with($a, "--{$name}=")) {
            return substr($a, strlen($name) + 3);
        }
    }
    return '';
}

function in(array $ids): string
{
    return $ids ? implode(',', array_map('intval', $ids)) : 'NULL';
}

/** @return string[] найденные расхождения */
function consistencyProblems(PDO $db): array
{
    $problems = [];
    $q = fn(string $sql) => $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);

    foreach ($q("SELECT ip.id, ip.total_amount - COALESCE(SUM(p.amount),0) AS rest FROM installment_plans ip
                 LEFT JOIN installment_payments p ON p.plan_id = ip.id GROUP BY ip.id HAVING rest < -0.005") as $r) {
        $problems[] = "план {$r['id']}: оплачено больше суммы плана ({$r['rest']})";
    }
    // График: оплаченное по строкам = платежи (kind=payment), но не больше суммы графика.
    foreach ($q("SELECT ip.id,
                        COALESCE((SELECT SUM(s.amount_paid) FROM installment_schedule s WHERE s.plan_id = ip.id),0) AS sched_paid,
                        COALESCE((SELECT SUM(s.amount_due) FROM installment_schedule s WHERE s.plan_id = ip.id),0) AS sched_due,
                        COALESCE((SELECT SUM(p.amount) FROM installment_payments p WHERE p.plan_id = ip.id AND p.kind='payment'),0) AS paid,
                        EXISTS (SELECT 1 FROM installment_schedule s WHERE s.plan_id = ip.id) AS has_sched
                 FROM installment_plans ip") as $r) {
        if ((int) $r['has_sched'] && abs((float) $r['sched_paid'] - min((float) $r['paid'], (float) $r['sched_due'])) > 0.005) {
            $problems[] = "план {$r['id']}: в графике оплачено {$r['sched_paid']}, в книге плана {$r['paid']}";
        }
    }
    foreach ([
        'sale_id' => 'sales', 'plan_id' => 'installment_plans', 'payment_id' => 'installment_payments',
        'return_id' => 'returns', 'shift_id' => 'cash_shifts',
    ] as $col => $table) {
        foreach ($q("SELECT m.id FROM cash_movements m LEFT JOIN {$table} t ON t.id = m.{$col}
                     WHERE m.{$col} IS NOT NULL AND t.id IS NULL") as $r) {
            $problems[] = "журнал денег {$r['id']}: ссылка {$col} на удалённую запись";
        }
    }
    foreach ($q("SELECT p.id FROM installment_payments p LEFT JOIN returns r ON r.id = p.return_id
                 WHERE p.return_id IS NOT NULL AND r.id IS NULL") as $r) {
        $problems[] = "книга плана {$r['id']}: зачёт возврата без возврата";
    }
    foreach ($q("SELECT id, qty_in_stock FROM products WHERE qty_in_stock < 0") as $r) {
        $problems[] = "товар {$r['id']}: отрицательный остаток {$r['qty_in_stock']}";
    }
    // Размеры (этап 7.17): у товара с размерами сумма размеров должна равняться остатку товара.
    foreach ($q("SELECT v.product_id, SUM(v.qty) AS s, p.qty_in_stock FROM product_variants v JOIN products p ON p.id = v.product_id
                 GROUP BY v.product_id, p.qty_in_stock HAVING s <> p.qty_in_stock") as $r) {
        $problems[] = "товар {$r['product_id']}: сумма размеров {$r['s']} не равна остатку {$r['qty_in_stock']}";
    }
    foreach ($q("SELECT id, product_id, qty FROM product_variants WHERE qty < 0") as $r) {
        $problems[] = "размер {$r['id']} товара {$r['product_id']}: отрицательный остаток {$r['qty']}";
    }
    return $problems;
}

$db = Database::connection();
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

if (in_array('--check', $argv, true)) {
    $p = consistencyProblems($db);
    echo $p ? "Расхождения:\n  " . implode("\n  ", $p) . "\n" : "База согласована: книга плана, график и журнал денег сходятся.\n";
    exit($p ? 1 : 0);
}

$apply    = in_array('--apply', $argv, true);
$sales    = idList(opt($argv, 'sales'));
$payments = idList(opt($argv, 'payments'));
$shifts   = idList(opt($argv, 'shifts'));
if (!$sales && !$payments && !$shifts) {
    fwrite(STDERR, "Укажите --sales=, --payments= и/или --shifts= (см. начало файла).\n");
    exit(2);
}

$before = consistencyProblems($db);
$db->beginTransaction();
try {
    $col = fn(string $sql) => array_map('intval', $db->query($sql)->fetchAll(PDO::FETCH_COLUMN));

    $sales   = $col('SELECT id FROM sales WHERE id IN (' . in($sales) . ')');
    $plans   = $col('SELECT id FROM installment_plans WHERE sale_id IN (' . in($sales) . ')');
    $items   = $col('SELECT id FROM sale_items WHERE sale_id IN (' . in($sales) . ')');
    $returns = $col('SELECT id FROM returns WHERE sale_item_id IN (' . in($items) . ')');
    $planPayments = $col('SELECT id FROM installment_payments WHERE plan_id IN (' . in($plans) . ')');
    $payments = $col('SELECT id FROM installment_payments WHERE id IN (' . in($payments) . ') AND plan_id NOT IN (' . in($plans ?: [0]) . ')');   // NOT IN (NULL) не нашёл бы ничего
    $touchedPlans = $col('SELECT DISTINCT plan_id FROM installment_payments WHERE id IN (' . in($payments) . ')');
    $shifts  = $col('SELECT id FROM cash_shifts WHERE id IN (' . in($shifts) . ')');

    // Склад: что продано и не возвращено — обратно на склад.
    $restock = $db->query('SELECT si.product_id, SUM(si.quantity) - COALESCE(SUM(r.qty), 0) AS q
                           FROM sale_items si
                           LEFT JOIN (SELECT sale_item_id, SUM(quantity) AS qty FROM returns GROUP BY sale_item_id) r ON r.sale_item_id = si.id
                           WHERE si.id IN (' . in($items) . ') GROUP BY si.product_id')->fetchAll(PDO::FETCH_KEY_PAIR);
    // То же по размерам (этап 7.17): штуки возвращаются в тот же размер, иначе сумма размеров разошлась бы с остатком.
    $restockVariants = $db->query('SELECT si.variant_id, SUM(si.quantity) - COALESCE(SUM(r.qty), 0) AS q
                           FROM sale_items si
                           LEFT JOIN (SELECT sale_item_id, SUM(quantity) AS qty FROM returns GROUP BY sale_item_id) r ON r.sale_item_id = si.id
                           WHERE si.variant_id IS NOT NULL AND si.id IN (' . in($items) . ') GROUP BY si.variant_id')->fetchAll(PDO::FETCH_KEY_PAIR);

    $movements = $col('SELECT id FROM cash_movements WHERE sale_id IN (' . in($sales) . ') OR plan_id IN (' . in($plans) . ')
                       OR payment_id IN (' . in(array_merge($payments, $planPayments)) . ') OR return_id IN (' . in($returns) . ')
                       OR (shift_id IN (' . in($shifts) . ") AND kind IN ('cash_in','cash_out'))");
    $foreign = $col('SELECT id FROM cash_movements WHERE shift_id IN (' . in($shifts) . ') AND id NOT IN (' . in($movements) . ')');
    if ($foreign) {
        throw new RuntimeException('в удаляемых сменах есть операции, которые не удаляются (журнал денег: '
            . implode(', ', $foreign) . ') — добавьте их чеки/платежи в список или не трогайте смену');
    }

    printf("Чеков: %d, планов: %d, возвратов: %d, записей книги плана: %d (+%d отдельных платежей по планам %s), смен: %d, записей журнала денег: %d\n",
        count($sales), count($plans), count($returns), count($planPayments), count($payments),
        $touchedPlans ? implode(',', $touchedPlans) : '—', count($shifts), count($movements));
    foreach ($restock as $pid => $q) {
        if ((int) $q !== 0) {
            echo "  товар {$pid}: +{$q} на склад\n";
        }
    }

    $exec = fn(string $sql) => $db->exec($sql);
    $exec('DELETE FROM cash_movements WHERE id IN (' . in($movements) . ')');
    // Журнал действий: записи об удаляемых операциях.
    $exec("DELETE FROM activity_log WHERE (entity_type = 'sale' AND entity_id IN (" . in($sales) . "))
           OR (entity_type = 'sale_item' AND entity_id IN (" . in($items) . "))
           OR (entity_type = 'installment_plan' AND entity_id IN (" . in($plans) . "))
           OR (entity_type = 'cash_shift' AND entity_id IN (" . in($shifts) . "))
           OR (entity_type = 'cash_movement' AND entity_id IN (" . in($movements) . '))');
    foreach ($db->query('SELECT plan_id, amount, paid_at FROM installment_payments WHERE id IN (' . in($payments) . ')')->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $db->prepare("DELETE FROM activity_log WHERE entity_type = 'installment_plan' AND action = 'payment' AND entity_id = :plan
                      AND created_at BETWEEN :at - INTERVAL 2 SECOND AND :at2 + INTERVAL 2 SECOND LIMIT 1")
            ->execute(['plan' => $p['plan_id'], 'at' => $p['paid_at'], 'at2' => $p['paid_at']]);
    }
    $exec('DELETE FROM installment_payments WHERE id IN (' . in(array_merge($payments, $planPayments)) . ')');
    $exec('DELETE FROM installment_schedule WHERE plan_id IN (' . in($plans) . ')');
    $exec('DELETE FROM returns WHERE id IN (' . in($returns) . ')');
    $exec('DELETE FROM installment_plans WHERE id IN (' . in($plans) . ')');
    $exec('DELETE FROM sale_items WHERE id IN (' . in($items) . ')');
    $exec('DELETE FROM sales WHERE id IN (' . in($sales) . ')');
    $exec('DELETE FROM cash_shifts WHERE id IN (' . in($shifts) . ')');
    $stock = $db->prepare('UPDATE products SET qty_in_stock = qty_in_stock + :q WHERE id = :id');
    foreach ($restock as $pid => $q) {
        $stock->execute(['q' => (int) $q, 'id' => (int) $pid]);
    }
    $stockV = $db->prepare('UPDATE product_variants SET qty = qty + :q WHERE id = :id');
    foreach ($restockVariants as $vid => $q) {
        $stockV->execute(['q' => (int) $q, 'id' => (int) $vid]);
    }
    $debts = new DebtService($db);
    foreach ($touchedPlans as $planId) {
        $debts->reallocate($planId);
    }

    $after = consistencyProblems($db);
    $new = array_diff($after, $before);
    if ($new) {
        throw new RuntimeException("после удаления база не сходится:\n  " . implode("\n  ", $new));
    }
    if ($apply) {
        $db->commit();
        // Номер чека (MM-00081) и смены идут от id: следующий снова сразу после последнего настоящего.
        // AUTO_INCREMENT = 1 InnoDB поднимает до MAX(id) + 1. ALTER — вне транзакции (неявный COMMIT).
        foreach (['sales', 'sale_items', 'installment_plans', 'installment_payments', 'installment_schedule',
                  'returns', 'cash_shifts', 'cash_movements'] as $table) {
            $db->exec("ALTER TABLE {$table} AUTO_INCREMENT = 1");
        }
        echo "Удалено. Проверка: " . ($after ? count($after) . " старых расхождений осталось" : 'книга плана, график и журнал денег сходятся') . ".\n";
    } else {
        $db->rollBack();
        echo "Пробный прогон — ничего не изменено. Чтобы удалить, добавьте --apply.\n";
    }
} catch (Throwable $e) {
    if ($db->inTransaction()) {
        $db->rollBack();
    }
    fwrite(STDERR, '[ОТКАЗ] ' . $e->getMessage() . "\n");
    exit(1);
}
