<?php

declare(strict_types=1);

namespace App\Services;

use DateTimeImmutable;
use PDO;

/**
 * Цифры страницы «Доходы» (этап 6: перенесено из DashboardController без изменения поведения):
 * выручка и долг за сегодня, график «прибыль vs новый долг» по периодам, крупные должники, что заканчивается.
 * Принимает PDO — проверяется без веб-сервера, как остальные сервисы.
 */
final class OverviewService
{
    public const PERIODS = ['week', 'month', 'season', 'year'];

    public function __construct(private PDO $db)
    {
    }

    public function kpi(int $branchId): array
    {
        $db = $this->db;

        // Выручка и прибыль за сегодня: продажи сегодня − возвраты, оформленные сегодня (см. ReportService).
        $todayDate = date('Y-m-d');
        $todayRow = (new ReportService($db))->summary($branchId, $todayDate, $todayDate);

        // Остаток долга по плану = сумма плана − книга плана (первый взнос, платежи, зачёты возвратов).
        $debt = $db->prepare(
            "SELECT
                COALESCE(SUM(GREATEST(ip.total_amount - COALESCE(paid.total_paid,0), 0)), 0) AS total_debt,
                COALESCE(SUM(CASE WHEN ip.status = 'overdue'
                    THEN GREATEST(ip.total_amount - COALESCE(paid.total_paid,0), 0) ELSE 0 END), 0) AS overdue_debt
             FROM installment_plans ip
             JOIN sales s ON s.id = ip.sale_id
             LEFT JOIN (
                 SELECT plan_id, SUM(amount) AS total_paid FROM installment_payments GROUP BY plan_id
             ) paid ON paid.plan_id = ip.id
             WHERE s.branch_id = :b AND ip.status IN ('active','overdue')"
        );
        $debt->execute(['b' => $branchId]);
        $debtRow = $debt->fetch();

        return [
            'revenue_today' => (float) $todayRow['revenue'],
            'profit_today'  => (float) $todayRow['profit'],
            'total_debt'    => (float) $debtRow['total_debt'],
            'overdue_debt'  => (float) $debtRow['overdue_debt'],
        ];
    }

    /**
     * Данные для графика "прибыль сделана vs новый долг выдан" по периодам.
     * period ограничен фиксированным списком (self::PERIODS), поэтому SQL-выражение
     * для группировки безопасно собирается по switch, без участия пользовательского ввода.
     */
    public function chart(int $branchId, string $period): array
    {
        $db = $this->db;
        [$from, $keys] = $this->periodKeys($period);

        // Прибыль продаж − прибыль возвратов, каждая по своей дате (возврат не переписывает прошлый период).
        $profitByBucket = (new ReportService($db))->profitByBucket($branchId, $from, $this->bucketSql($period, '{col}'));

        $debtBucket = $this->bucketSql($period, 'ip.created_at');
        $debtStmt = $db->prepare(
            "SELECT {$debtBucket} AS bucket, SUM(ip.total_amount) AS total
             FROM installment_plans ip
             JOIN sales s ON s.id = ip.sale_id
             WHERE s.branch_id = :b AND ip.created_at >= :from
             GROUP BY bucket"
        );
        $debtStmt->execute(['b' => $branchId, 'from' => $from]);
        $debtByBucket = array_column($debtStmt->fetchAll(), 'total', 'bucket');

        $labels = [];
        $profit = [];
        $debt   = [];
        foreach ($keys as $bucketKey => $label) {
            $labels[] = $label;
            $profit[] = round((float) ($profitByBucket[$bucketKey] ?? 0));
            $debt[]   = round((float) ($debtByBucket[$bucketKey] ?? 0));
        }

        return ['labels' => $labels, 'profit' => $profit, 'debt' => $debt];
    }

    /** SQL-выражение группировки по бакету периода. $period уже проверен по белому списку. */
    private function bucketSql(string $period, string $column): string
    {
        return match ($period) {
            'week'   => "DATE_FORMAT({$column}, '%Y-%m-%d')",
            'month'  => "DATE_FORMAT({$column}, '%Y-%m')",
            'season' => "CONCAT(YEAR({$column}), '-Q', QUARTER({$column}))",
            'year'   => "DATE_FORMAT({$column}, '%Y')",
            default  => "DATE_FORMAT({$column}, '%Y-%m-%d')",
        };
    }

    /** Возвращает дату начала выборки и упорядоченный список [ключ_бакета => подпись]. */
    private function periodKeys(string $period): array
    {
        $now = new DateTimeImmutable('now');
        $keys = [];

        switch ($period) {
            case 'month':
                for ($i = 5; $i >= 0; $i--) {
                    $d = $now->modify("-{$i} months");
                    $keys[$d->format('Y-m')] = $this->monthLabel((int) $d->format('n'));
                }
                $from = $now->modify('-5 months')->modify('first day of this month')->setTime(0, 0);
                break;

            case 'season':
                for ($i = 3; $i >= 0; $i--) {
                    $d = $now->modify("-{$i} months");
                    $q = intdiv(((int) $d->format('n') - 1), 3) + 1;
                    $keys[$d->format('Y') . '-Q' . $q] = $this->seasonLabel($q) . ' ' . $d->format('Y');
                }
                $from = $now->modify('-9 months')->modify('first day of this month')->setTime(0, 0);
                break;

            case 'year':
                for ($i = 3; $i >= 0; $i--) {
                    $y = (int) $now->format('Y') - $i;
                    $keys[(string) $y] = (string) $y;
                }
                $from = $now->modify('-3 years')->modify('first day of january this year')->setTime(0, 0);
                break;

            case 'week':
            default:
                for ($i = 6; $i >= 0; $i--) {
                    $d = $now->modify("-{$i} days");
                    $keys[$d->format('Y-m-d')] = $this->weekdayLabel((int) $d->format('N'));
                }
                $from = $now->modify('-6 days')->setTime(0, 0);
                break;
        }

        return [$from->format('Y-m-d H:i:s'), $keys];
    }

    private function weekdayLabel(int $isoDay): string
    {
        return t('chart.dow.' . $isoDay);
    }

    private function monthLabel(int $month): string
    {
        return t('chart.mon.' . $month);
    }

    private function seasonLabel(int $quarter): string
    {
        return ($quarter >= 1 && $quarter <= 4) ? t('chart.season.' . $quarter) : "Q{$quarter}";
    }

    public function topDebtors(int $branchId, int $limit = 5): array
    {
        $db = $this->db;
        $stmt = $db->prepare(
            "SELECT c.id, c.full_name,
                    GREATEST(ip.total_amount - COALESCE(paid.total_paid,0), 0) AS remaining,
                    DATEDIFF(CURDATE(), od.overdue_since) AS days_overdue
             FROM installment_plans ip
             JOIN clients c ON c.id = ip.client_id
             JOIN sales s ON s.id = ip.sale_id
             LEFT JOIN (
                 SELECT plan_id, SUM(amount) AS total_paid FROM installment_payments GROUP BY plan_id
             ) paid ON paid.plan_id = ip.id
             " . DebtService::SCHEDULE_JOIN . "
             WHERE s.branch_id = :b AND ip.status = 'overdue'
             ORDER BY remaining DESC
             LIMIT :lim"
        );
        $stmt->bindValue('b', $branchId, PDO::PARAM_INT);
        $stmt->bindValue('lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /**
     * «Кончается»: остаток В МАГАЗИНЕ (этап 7.7 — продать можно только его) не больше порога «мало»;
     * qty_in_stock в ответе — магазин, wh_qty — сколько ещё на складе (тогда «перенесите в магазин»).
     */
    public function lowStock(int $branchId, int $limit = 5): array
    {
        $db = $this->db;
        $shop = Stock::SHOP_QTY;
        $stmt = $db->prepare(
            "SELECT p.id, p.model, GREATEST({$shop}, 0) AS qty_in_stock, " . Stock::WH . " AS wh_qty, p.min_stock_alert
             FROM products p " . Stock::JOIN . "
             WHERE p.branch_id = :b AND p.is_active = 1 AND {$shop} <= p.min_stock_alert
             ORDER BY {$shop} ASC LIMIT :lim"
        );
        $stmt->bindValue('b', $branchId, PDO::PARAM_INT);
        $stmt->bindValue('lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }
}
