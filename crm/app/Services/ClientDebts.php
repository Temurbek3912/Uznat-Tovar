<?php

namespace App\Services;

use PDO;

/**
 * «Клиенты и долги» (этап 7.5): одна строка на клиента — сумма по всем его открытым рассрочкам.
 * Только чтение: деньги считает и меняет DebtService / PaymentService, здесь — те же формулы, что в прежних «Долгах»:
 *   долг       = Σ GREATEST(total_amount − оплачено, 0) по планам active/overdue (филиал — по продаже, как раньше);
 *   просрочено = Σ (amount_due − amount_paid) по строкам графика тех же планов со сроком раньше сегодня.
 * Сверка с прежним запросом «Долгов» — в tests/security_test.php (блок 7.5).
 *
 * Вкладки: all — все клиенты; debtors — есть долг; overdue — есть просрочка; today — срок платежа сегодня;
 * week — срок в ближайшие 7 дней после сегодня (так же, как вкладки «Кто должен заплатить» на главной).
 */
final class ClientDebts
{
    public const TABS = ['all', 'debtors', 'overdue', 'today', 'week'];
    public const GRADES = ['A', 'B', 'C', 'D'];
    /** Сумма долга: ключ → [от, до) в сумах. */
    public const DEBT_BUCKETS = ['small' => [0.01, 300000], 'mid' => [300000, 1000000], 'big' => [1000000, null]];
    public const SORTS = ['late', 'debt', 'due', 'name', 'new'];
    /** Сортировка по умолчанию на каждой вкладке. */
    public const DEFAULT_SORT = ['all' => 'new', 'debtors' => 'debt', 'overdue' => 'late', 'today' => 'debt', 'week' => 'due'];

    public function __construct(private PDO $db, private ?string $today = null)
    {
        $this->today ??= date('Y-m-d');
    }

    /**
     * Все клиенты филиала с долгом, просрочкой и ближайшими сроками (поиск по имени и телефонам).
     * @return list<array<string,mixed>>
     */
    public function rows(int $branchId, string $q = ''): array
    {
        $params = ['b' => $branchId, 'b1' => $branchId, 'b2' => $branchId, 't1' => $this->today, 't2' => $this->today,
                   't3' => $this->today, 't4' => $this->today, 't5' => $this->today, 't6' => $this->today];
        $search = '';
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $search = ' AND (c.full_name LIKE :q1 OR c.phone1 LIKE :q2 OR c.phone2 LIKE :q3)';
            $params += ['q1' => $like, 'q2' => $like, 'q3' => $like];
        }
        $stmt = $this->db->prepare(
            "SELECT c.id, c.full_name, c.phone1, c.phone2, c.photo, c.created_at, c.telegram_chat_id,
                    COALESCE(d.debt, 0) AS debt, COALESCE(d.plans, 0) AS plans,
                    COALESCE(sc.overdue, 0) AS overdue, sc.overdue_since,
                    COALESCE(sc.due_today, 0) AS due_today, COALESCE(sc.due_week, 0) AS due_week,
                    sc.next_due, sc.next_week
             FROM clients c
             LEFT JOIN (
                 SELECT ip.client_id, SUM(GREATEST(ip.total_amount - COALESCE(paid.total_paid, 0), 0)) AS debt, COUNT(*) AS plans
                 FROM installment_plans ip
                 JOIN sales s ON s.id = ip.sale_id AND s.branch_id = :b1
                 LEFT JOIN (SELECT plan_id, SUM(amount) AS total_paid FROM installment_payments GROUP BY plan_id) paid ON paid.plan_id = ip.id
                 WHERE ip.status IN ('active','overdue')
                 GROUP BY ip.client_id
             ) d ON d.client_id = c.id
             LEFT JOIN (
                 SELECT ip.client_id,
                        SUM(CASE WHEN sch.due_date < :t1 THEN sch.amount_due - sch.amount_paid ELSE 0 END) AS overdue,
                        MIN(CASE WHEN sch.due_date < :t2 THEN sch.due_date END) AS overdue_since,
                        SUM(CASE WHEN sch.due_date = :t3 THEN sch.amount_due - sch.amount_paid ELSE 0 END) AS due_today,
                        SUM(CASE WHEN sch.due_date > :t4 AND sch.due_date <= DATE_ADD(:t5, INTERVAL 7 DAY)
                                 THEN sch.amount_due - sch.amount_paid ELSE 0 END) AS due_week,
                        MIN(CASE WHEN sch.due_date >= :t6 THEN sch.due_date END) AS next_week,
                        MIN(sch.due_date) AS next_due
                 FROM installment_schedule sch
                 JOIN installment_plans ip ON ip.id = sch.plan_id
                 JOIN sales s ON s.id = ip.sale_id AND s.branch_id = :b2
                 WHERE ip.status IN ('active','overdue') AND sch.amount_paid + 0.005 < sch.amount_due
                 GROUP BY ip.client_id
             ) sc ON sc.client_id = c.id
             WHERE c.branch_id = :b{$search}"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $todayTs = strtotime($this->today);
        foreach ($rows as &$r) {
            foreach (['debt', 'overdue', 'due_today', 'due_week'] as $k) {
                $r[$k] = round((float) $r[$k], 2);
            }
            $r['days'] = $r['overdue_since'] ? (int) round(($todayTs - strtotime((string) $r['overdue_since'])) / 86400) : 0;
        }
        unset($r);
        return $rows;
    }

    /** Попадает ли строка во вкладку. */
    public static function inTab(array $row, string $tab): bool
    {
        return match ($tab) {
            'debtors' => (float) $row['debt'] > 0.004,
            'overdue' => (float) $row['overdue'] > 0.004,
            'today'   => (float) $row['due_today'] > 0.004,
            'week'    => (float) $row['due_week'] > 0.004,
            default   => true,
        };
    }

    public static function inDebtBucket(array $row, string $bucket): bool
    {
        if (!isset(self::DEBT_BUCKETS[$bucket])) {
            return true;
        }
        [$from, $to] = self::DEBT_BUCKETS[$bucket];
        $d = (float) $row['debt'];
        return $d >= $from && ($to === null || $d < $to);
    }

    /** Сортировка строк (на месте). */
    public static function sort(array &$rows, string $sort): void
    {
        $name = static fn (array $a, array $b): int => strcasecmp((string) $a['full_name'], (string) $b['full_name']);
        usort($rows, match ($sort) {
            'late' => static fn ($a, $b) => [$b['days'], $b['overdue'], $b['debt']] <=> [$a['days'], $a['overdue'], $a['debt']] ?: $name($a, $b),
            'debt' => static fn ($a, $b) => [$b['debt'], $b['overdue']] <=> [$a['debt'], $a['overdue']] ?: $name($a, $b),
            'due'  => static fn ($a, $b) => [$a['next_week'] ?? '9999-12-31', -$a['due_week']] <=> [$b['next_week'] ?? '9999-12-31', -$b['due_week']] ?: $name($a, $b),
            'name' => $name,
            default => static fn ($a, $b) => [(string) $b['created_at'], (int) $b['id']] <=> [(string) $a['created_at'], (int) $a['id']],
        });
    }

    /**
     * Открытые планы клиентов — для панели и окна платежа: остаток, «по графику» (просрочка, а если её нет —
     * ближайший неоплаченный платёж, как на карточке клиента), товар, график плитками.
     * @param list<int> $clientIds
     * @return array<int, list<array<string,mixed>>> client_id → планы (старые сверху)
     */
    public function openPlans(int $branchId, array $clientIds): array
    {
        $clientIds = array_values(array_unique(array_filter(array_map('intval', $clientIds))));
        if (!$clientIds) {
            return [];
        }
        $in = implode(',', $clientIds);   // только целые числа
        $stmt = $this->db->prepare(
            "SELECT ip.id, ip.client_id, ip.sale_id, ip.months, ip.start_date, ip.total_amount,
                    GREATEST(ip.total_amount - COALESCE(paid.total_paid, 0), 0) AS remaining,
                    (SELECT p.model FROM sale_items si JOIN products p ON p.id = si.product_id
                      WHERE si.sale_id = ip.sale_id ORDER BY si.id LIMIT 1) AS product,
                    (SELECT COUNT(*) FROM sale_items si2 WHERE si2.sale_id = ip.sale_id) AS items
             FROM installment_plans ip
             JOIN sales s ON s.id = ip.sale_id AND s.branch_id = :b
             LEFT JOIN (SELECT plan_id, SUM(amount) AS total_paid FROM installment_payments GROUP BY plan_id) paid ON paid.plan_id = ip.id
             WHERE ip.status IN ('active','overdue') AND ip.client_id IN ({$in})
             ORDER BY ip.start_date, ip.id"
        );
        $stmt->execute(['b' => $branchId]);
        $plans = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $schedules = (new DebtService($this->db, $this->today))->schedules(array_map('intval', array_column($plans, 'id')));
        $out = [];
        foreach ($plans as $p) {
            if ((float) $p['remaining'] <= 0.004) {
                continue;
            }
            $rows = $schedules[$p['id']] ?? [];
            $overdue = 0.0;
            $next = 0.0;
            $tiles = [];
            $firstFuture = true;
            foreach ($rows as $row) {
                $left = (float) $row['amount_due'] - (float) $row['amount_paid'];
                $paid = $left < 0.005;
                $date = (string) $row['due_date'];
                if ($paid) {
                    $state = 'paid';
                } elseif ($date < $this->today) {
                    $state = 'late';
                    $overdue += $left;
                } elseif ($date === $this->today) {
                    $state = 'today';
                } else {
                    $state = $firstFuture ? 'next' : 'later';
                    $firstFuture = false;
                }
                if (!$paid && $next <= 0) {
                    $next = $left;
                }
                $tiles[] = [
                    'date'  => $date,
                    'state' => $state,
                    'days'  => $state === 'late' ? (int) round((strtotime($this->today) - strtotime($date)) / 86400) : 0,
                    'part'  => !$paid && (float) $row['amount_paid'] > 0,
                ];
            }
            $out[(int) $p['client_id']][] = [
                'id'        => (int) $p['id'],
                'sale_id'   => (int) $p['sale_id'],
                'months'    => (int) $p['months'],
                'start'     => (string) $p['start_date'],
                'product'   => (string) ($p['product'] ?? ''),
                'items'     => (int) $p['items'],
                'remaining' => round((float) $p['remaining'], 2),
                'due'       => round($overdue > 0 ? $overdue : $next, 2),
                'tiles'     => $tiles,
            ];
        }
        return $out;
    }
}
