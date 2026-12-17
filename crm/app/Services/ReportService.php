<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Цифры для отчётов и дашборда.
 *
 * Выручка/прибыль за период = продажи за период − возвраты, оформленные в этот период (по дате возврата).
 * Поэтому отчёт за прошлый месяц не меняется задним числом, когда товар возвращают позже.
 * Деньги (касса, нал/карта) — только из журнала cash_movements.
 */
final class ReportService
{
    public function __construct(private PDO $db)
    {
    }

    /** @return array{revenue:float, profit:float, sales_count:int, debt_collected:float, debt_issued:float, returned:float, refunds_paid:float} */
    public function summary(int $branchId, string $from, string $to): array
    {
        $range = ['b' => $branchId, 'from' => $from . ' 00:00:00', 'to' => $to . ' 23:59:59'];

        $sales = $this->row(
            'SELECT COALESCE(SUM(total_amount),0) AS revenue, COALESCE(SUM(profit_amount),0) AS profit, COUNT(*) AS cnt
             FROM sales WHERE branch_id = :b AND created_at BETWEEN :from AND :to',
            $range
        );
        $returns = $this->row(
            'SELECT COALESCE(SUM(r.amount),0) AS amount, COALESCE(SUM(r.profit_amount),0) AS profit
             FROM returns r JOIN sale_items si ON si.id = r.sale_item_id JOIN sales s ON s.id = si.sale_id
             WHERE s.branch_id = :b AND r.created_at BETWEEN :from AND :to',
            $range
        );
        $cash = $this->row(
            "SELECT COALESCE(SUM(CASE WHEN kind = 'payment' THEN amount ELSE 0 END),0) AS collected,
                    COALESCE(SUM(CASE WHEN kind = 'refund' THEN -amount ELSE 0 END),0) AS refunds
             FROM cash_movements WHERE branch_id = :b AND occurred_at BETWEEN :from AND :to",
            $range
        );
        $issued = $this->row(
            'SELECT COALESCE(SUM(ip.total_amount),0) AS total
             FROM installment_plans ip JOIN sales s ON s.id = ip.sale_id
             WHERE s.branch_id = :b AND ip.created_at BETWEEN :from AND :to',
            $range
        );

        return [
            'revenue'        => Amount::round((float) $sales['revenue'] - (float) $returns['amount']),
            'profit'         => Amount::round((float) $sales['profit'] - (float) $returns['profit']),
            'sales_count'    => (int) $sales['cnt'],
            'debt_collected' => Amount::round((float) $cash['collected']),
            'debt_issued'    => Amount::round((float) $issued['total']),
            'returned'       => Amount::round((float) $returns['amount']),
            'refunds_paid'   => Amount::round((float) $cash['refunds']),
        ];
    }

    /**
     * Сверка кассы за период: сколько пришло и сколько выдано наличными и картой.
     *
     * @return array{cash: array{in:float,out:float,net:float}, card: array{in:float,out:float,net:float},
     *               by_kind: array<string, array{cash:float, card:float}>}
     */
    public function cashBreakdown(int $branchId, string $from, string $to): array
    {
        $stmt = $this->db->prepare(
            'SELECT kind, method, COALESCE(SUM(amount),0) AS total
             FROM cash_movements WHERE branch_id = :b AND occurred_at BETWEEN :from AND :to
             GROUP BY kind, method'
        );
        $stmt->execute(['b' => $branchId, 'from' => $from . ' 00:00:00', 'to' => $to . ' 23:59:59']);

        $out = [
            'cash' => ['in' => 0.0, 'out' => 0.0, 'net' => 0.0],
            'card' => ['in' => 0.0, 'out' => 0.0, 'net' => 0.0],
            'by_kind' => [],
        ];
        foreach (CashLedger::KINDS as $kind) {
            $out['by_kind'][$kind] = ['cash' => 0.0, 'card' => 0.0];
        }
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $total = (float) $row['total'];
            $m = $row['method'];
            $out['by_kind'][$row['kind']][$m] = Amount::round($total);
            if ($total >= 0) {
                $out[$m]['in'] = Amount::round($out[$m]['in'] + $total);
            } else {
                $out[$m]['out'] = Amount::round($out[$m]['out'] - $total);
            }
            $out[$m]['net'] = Amount::round($out[$m]['in'] - $out[$m]['out']);
        }
        return $out;
    }

    /**
     * Касса за день: все движения денег (время, вид, способ, сумма, чек, клиент, сотрудник), по времени.
     *
     * @return list<array<string,mixed>>
     */
    public function cashMovements(int $branchId, string $day, int $limit = 300): array
    {
        $stmt = $this->db->prepare(
            'SELECT cm.occurred_at, cm.kind, cm.method, cm.amount, cm.note, cm.sale_id,
                    s.receipt_number, c.id AS client_id, c.full_name AS client_name, u.full_name AS user_name
             FROM cash_movements cm
             LEFT JOIN sales s ON s.id = cm.sale_id
             LEFT JOIN installment_plans ip ON ip.id = cm.plan_id
             LEFT JOIN clients c ON c.id = COALESCE(s.client_id, ip.client_id)
             LEFT JOIN users u ON u.id = cm.user_id
             WHERE cm.branch_id = :b AND cm.occurred_at BETWEEN :from AND :to
             ORDER BY cm.occurred_at DESC, cm.id DESC
             LIMIT ' . max(1, $limit)
        );
        $stmt->execute(['b' => $branchId, 'from' => $day . ' 00:00:00', 'to' => $day . ' 23:59:59']);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Деньги по дням периода для графика: приход наличными, приход картой, выдано (положительным числом).
     * Дни без движений — нули, чтобы на графике не было «дыр».
     *
     * @return array{labels: list<string>, cash: list<float>, card: list<float>, out: list<float>}
     */
    public function cashByDay(int $branchId, string $from, string $to): array
    {
        $stmt = $this->db->prepare(
            "SELECT DATE(occurred_at) AS d,
                    COALESCE(SUM(CASE WHEN method = 'cash' AND amount > 0 THEN amount END), 0) AS cash_in,
                    COALESCE(SUM(CASE WHEN method = 'card' AND amount > 0 THEN amount END), 0) AS card_in,
                    COALESCE(SUM(CASE WHEN amount < 0 THEN -amount END), 0) AS paid_out
             FROM cash_movements WHERE branch_id = :b AND occurred_at BETWEEN :from AND :to
             GROUP BY DATE(occurred_at)"
        );
        $stmt->execute(['b' => $branchId, 'from' => $from . ' 00:00:00', 'to' => $to . ' 23:59:59']);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $rows[$r['d']] = $r;
        }
        $out = ['labels' => [], 'cash' => [], 'card' => [], 'out' => []];
        $day = new \DateTimeImmutable($from);
        $end = new \DateTimeImmutable($to);
        for ($i = 0; $day <= $end && $i < 400; $i++, $day = $day->modify('+1 day')) {
            $k = $day->format('Y-m-d');
            $out['labels'][] = $day->format('d.m');
            $out['cash'][] = Amount::round((float) ($rows[$k]['cash_in'] ?? 0));
            $out['card'][] = Amount::round((float) ($rows[$k]['card_in'] ?? 0));
            $out['out'][] = Amount::round((float) ($rows[$k]['paid_out'] ?? 0));
        }
        return $out;
    }

    /**
     * Прибыль по корзинам периода (для графика): прибыль продаж − прибыль возвратов, каждая по своей дате.
     * $bucketSql — выражение группировки с плейсхолдером {col}, уже проверенное вызывающим кодом.
     *
     * @return array<string,float> bucket => прибыль
     */
    public function profitByBucket(int $branchId, string $fromDateTime, string $bucketSql): array
    {
        $sales = $this->db->prepare(
            'SELECT ' . str_replace('{col}', 'created_at', $bucketSql) . ' AS bucket, SUM(profit_amount) AS total
             FROM sales WHERE branch_id = :b AND created_at >= :from GROUP BY bucket'
        );
        $sales->execute(['b' => $branchId, 'from' => $fromDateTime]);
        $out = [];
        foreach ($sales->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[$row['bucket']] = (float) $row['total'];
        }

        $returns = $this->db->prepare(
            'SELECT ' . str_replace('{col}', 'r.created_at', $bucketSql) . ' AS bucket, SUM(r.profit_amount) AS total
             FROM returns r JOIN sale_items si ON si.id = r.sale_item_id JOIN sales s ON s.id = si.sale_id
             WHERE s.branch_id = :b AND r.created_at >= :from GROUP BY bucket'
        );
        $returns->execute(['b' => $branchId, 'from' => $fromDateTime]);
        foreach ($returns->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[$row['bucket']] = ($out[$row['bucket']] ?? 0.0) - (float) $row['total'];
        }
        return $out;
    }

    /**
     * Продано и прибыль по дням периода (этап 7.9, столбики «Продажи по дням»): та же формула, что в summary() —
     * продажи по дате продажи минус возвраты по дате возврата. Дни без продаж — нули. Больше 62 дней — по месяцам.
     *
     * @return array{unit:string, bars: list<array{key:string, sold:float, profit:float}>}
     */
    public function salesChart(int $branchId, string $from, string $to): array
    {
        $range = ['b' => $branchId, 'from' => $from . ' 00:00:00', 'to' => $to . ' 23:59:59'];
        $byDay = [];
        $sales = $this->db->prepare(
            'SELECT DATE(created_at) AS d, COALESCE(SUM(total_amount),0) AS sold, COALESCE(SUM(profit_amount),0) AS profit
             FROM sales WHERE branch_id = :b AND created_at BETWEEN :from AND :to GROUP BY DATE(created_at)'
        );
        $sales->execute($range);
        foreach ($sales->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $byDay[$r['d']] = ['sold' => (float) $r['sold'], 'profit' => (float) $r['profit']];
        }
        $returns = $this->db->prepare(
            'SELECT DATE(r.created_at) AS d, COALESCE(SUM(r.amount),0) AS amount, COALESCE(SUM(r.profit_amount),0) AS profit
             FROM returns r JOIN sale_items si ON si.id = r.sale_item_id JOIN sales s ON s.id = si.sale_id
             WHERE s.branch_id = :b AND r.created_at BETWEEN :from AND :to GROUP BY DATE(r.created_at)'
        );
        $returns->execute($range);
        foreach ($returns->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $byDay[$r['d']]['sold'] = ($byDay[$r['d']]['sold'] ?? 0.0) - (float) $r['amount'];
            $byDay[$r['d']]['profit'] = ($byDay[$r['d']]['profit'] ?? 0.0) - (float) $r['profit'];
        }

        $byMonth = ReportPeriod::days($from, $to) > 62;
        $bars = [];
        $day = new \DateTimeImmutable($from);
        $end = new \DateTimeImmutable($to);
        for ($i = 0; $day <= $end && $i < 800; $i++, $day = $day->modify('+1 day')) {
            $key = $byMonth ? $day->format('Y-m') : $day->format('Y-m-d');
            $bars[$key] ??= ['key' => $key, 'sold' => 0.0, 'profit' => 0.0];
            $bars[$key]['sold'] += $byDay[$day->format('Y-m-d')]['sold'] ?? 0.0;
            $bars[$key]['profit'] += $byDay[$day->format('Y-m-d')]['profit'] ?? 0.0;
        }
        foreach ($bars as &$b) {
            $b['sold'] = Amount::round($b['sold']);
            $b['profit'] = Amount::round($b['profit']);
        }
        unset($b);
        return ['unit' => $byMonth ? 'month' : 'day', 'bars' => array_values($bars)];
    }

    /** @return array<string,mixed> */
    private function row(string $sql, array $params): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
    }

    /** Самые продаваемые товары за период (за вычетом возвратов) — отчёты, этап 6: из ReportController. */
    public function topProducts(int $branchId, string $from, string $to, int $limit = 8): array
    {
        $stmt = $this->db->prepare(
            'SELECT si.product_id AS id, p.model, p.photo, SUM(si.quantity - COALESCE(rt.qty,0)) AS qty, SUM(si.line_total - COALESCE(rt.amount,0)) AS total
             FROM sale_items si
             JOIN sales s ON s.id = si.sale_id
             JOIN products p ON p.id = si.product_id
             LEFT JOIN (SELECT sale_item_id, SUM(quantity) AS qty, SUM(amount) AS amount FROM returns GROUP BY sale_item_id) rt
                    ON rt.sale_item_id = si.id
             WHERE s.branch_id = :b AND s.created_at BETWEEN :from AND :to
             GROUP BY si.product_id, p.model, p.photo
             HAVING qty > 0
             ORDER BY qty DESC
             LIMIT :lim'
        );
        $stmt->bindValue('b', $branchId, PDO::PARAM_INT);
        $stmt->bindValue('from', $from . ' 00:00:00');
        $stmt->bindValue('to', $to . ' 23:59:59');
        $stmt->bindValue('lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function topClients(int $branchId, string $from, string $to, int $limit = 8): array
    {
        $stmt = $this->db->prepare(
            "SELECT c.full_name AS full_name, c.id, SUM(s.total_amount - COALESCE(rt.amount,0)) AS total
             FROM sales s
             LEFT JOIN clients c ON c.id = s.client_id
             LEFT JOIN (
                 SELECT si.sale_id, SUM(r.amount) AS amount FROM returns r JOIN sale_items si ON si.id = r.sale_item_id GROUP BY si.sale_id
             ) rt ON rt.sale_id = s.id
             WHERE s.branch_id = :b AND s.created_at BETWEEN :from AND :to
             GROUP BY s.client_id, c.full_name
             ORDER BY total DESC
             LIMIT :lim"
        );
        $stmt->bindValue('b', $branchId, PDO::PARAM_INT);
        $stmt->bindValue('from', $from . ' 00:00:00');
        $stmt->bindValue('to', $to . ' 23:59:59');
        $stmt->bindValue('lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        $rows = $stmt->fetchAll();

        // Продажи без клиента (NULL) подписываем на языке интерфейса.
        foreach ($rows as &$row) {
            $row['full_name'] = $row['full_name'] ?? t('common.no_client');
        }
        unset($row);

        return $rows;
    }
}
