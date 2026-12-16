<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Database;
use App\Core\View;
use App\Services\ReportPeriod;
use App\Services\ReportService;

class ReportController
{
    /**
     * «Отчёты → Товары и клиенты» (этап 7.9): что продаётся, кто покупает, сравнение с прошлым периодом.
     * «Касса за день» переехала на вкладку «Деньги» — старый адрес /reports?day=… ведёт туда же.
     */
    public function index(): void
    {
        Auth::requirePermission('reports.view');
        if (isset($_GET['day'])) {
            header('Location: /reports/income?' . http_build_query(array_intersect_key($_GET, array_flip(['from', 'to', 'day']))) . '#cash-day', true, 302);
            exit;
        }
        \App\Core\Privacy::zone();   // режим скрытности (этап 7.3)
        $period = ReportPeriod::resolve($_GET);
        $branchId = (int) Auth::branchId();
        $reports = new ReportService(Database::connection());

        // Сравнение с предыдущим периодом ТОЙ ЖЕ длины — какой диапазон ни выбери, считается такой же по длине
        // период непосредственно перед ним.
        [$prevFrom, $prevTo] = ReportPeriod::previous($period['from'], $period['to']);

        View::render('reports/index', [
            'period'       => $period,
            'summary'      => $reports->summary($branchId, $period['from'], $period['to']),
            'prevFrom'     => $prevFrom,
            'prevTo'       => $prevTo,
            'prevSummary'  => $reports->summary($branchId, $prevFrom, $prevTo),
            'paymentSplit' => $reports->cashBreakdown($branchId, $period['from'], $period['to']),
            'topProducts'  => $reports->topProducts($branchId, $period['from'], $period['to'], 20),
            'topClients'   => $reports->topClients($branchId, $period['from'], $period['to'], 20),
        ]);
    }

    public function exportCsv(): void
    {
        Auth::requirePermission('reports.view');
        // Режим скрытности (этап 7.3): пока суммы скрыты, выгрузки с ними нет — сначала «Показать».
        if (\App\Core\Privacy::hidden()) {
            $_SESSION['flash_error'] = t('privacy.export_hidden');
            header('Location: /reports');
            exit;
        }
        $period = ReportPeriod::resolve($_GET);
        $from = $period['from'];
        $to = $period['to'];
        $branchId = Auth::branchId();
        $db = Database::connection();

        $stmt = $db->prepare(
            'SELECT s.receipt_number, s.created_at, c.full_name AS client_name,
                    s.sale_type, s.cash_payment_method, s.total_amount, s.profit_amount, s.status
             FROM sales s LEFT JOIN clients c ON c.id = s.client_id
             WHERE s.branch_id = :b AND s.created_at BETWEEN :from AND :to
             ORDER BY s.created_at'
        );
        $stmt->execute(['b' => $branchId, 'from' => $from . ' 00:00:00', 'to' => $to . ' 23:59:59']);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="otchet_' . $from . '_' . $to . '.csv"');

        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF"); // BOM — чтобы Excel сразу правильно показал кириллицу
        fputcsv($out, [
            t('csv.receipt'), t('csv.date'), t('csv.client'), t('csv.type'),
            t('csv.payment'), t('csv.amount'), t('csv.profit'), t('csv.status'),
        ], ';');

        $statusLabels = [
            'completed'          => t('csv.status_completed'),
            'returned'           => t('sales.status_returned'),
            'partially_returned' => t('sales.status_partial_return'),
        ];
        $typeLabels = [
            'installment' => t('sales.type_installment'),
            'mixed'       => t('sales.type_mixed'),
            'cash'        => t('sales.type_cash'),
        ];
        while ($row = $stmt->fetch()) {
            fputcsv($out, [
                $row['receipt_number'],
                $row['created_at'],
                $row['client_name'] ?? t('common.no_client'),
                $typeLabels[$row['sale_type']] ?? $row['sale_type'],
                $row['cash_payment_method'] === 'card' ? t('common.card') : t('common.cash'),
                $row['total_amount'],
                $row['profit_amount'],
                $statusLabels[$row['status']] ?? $row['status'],
            ], ';');
        }
        fclose($out);
        exit;
    }
}
