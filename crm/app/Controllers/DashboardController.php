<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\CloudBackup;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\DebtMaintenance;
use App\Core\Privacy;
use App\Core\TelegramNotifier;
use App\Core\View;
use PDO;
use App\Services\DebtService;
use App\Services\NotificationService;
use App\Services\OverviewService;
use App\Services\ReportPeriod;
use App\Services\ReportService;

class DashboardController
{
    /** Вкладки «Кто должен заплатить»: какие строки графика попадают (срок не оплачен полностью). */
    private const DUE_TABS = [
        'today' => 'sch.due_date = CURDATE()',
        'late'  => 'sch.due_date < CURDATE()',
        'week'  => 'sch.due_date > CURDATE() AND sch.due_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY)',
    ];

    /**
     * Главная (этап 7.3, макет docs/mockups/stage7, экраны 1–2): 5 плиток действий, 4 цифры за сегодня, «Кто должен
     * заплатить» — одна строка на клиента (сумма по всем его рассрочкам) с вкладками Сегодня / Просрочили / На неделе,
     * последние продажи, «Заканчивается». Главная — «зона» режима скрытности: скрыто — суммы «• • •», списков
     * должников и продаж нет в HTML (их даже не запрашиваем), вместо них панель «Суммы и долги скрыты».
     * Деньги кассы и сравнение со вчера — тем, кому видны отчёты (право reports.view, этап 7.8).
     */
    public function home(): void
    {
        Auth::requireLogin();
        Privacy::zone();
        DebtMaintenance::refreshOverdueStatuses();
        CloudBackup::autoRunIfDue();

        $db = Database::connection();
        $b = (int) Auth::branchId();
        $canMoney = Auth::can('reports.view');
        $hidden = Privacy::hidden();

        $sales = $db->prepare(
            'SELECT COUNT(*) AS cnt, COALESCE(SUM(total_amount), 0) AS total FROM sales
             WHERE branch_id = :b AND created_at >= :from AND created_at < :to'
        );
        $sales->execute(['b' => $b, 'from' => date('Y-m-d'), 'to' => date('Y-m-d', strtotime('+1 day'))]);
        $today = $sales->fetch();
        $yesterday = null;
        if ($canMoney) {
            $sales->execute(['b' => $b, 'from' => date('Y-m-d', strtotime('-1 day')), 'to' => date('Y-m-d')]);
            $yesterday = $sales->fetch();
        }

        // Деньги за день — из журнала денег (этап 1): платежи по долгам, приход по способам, выдачи при возвратах.
        $cash = $db->prepare(
            "SELECT
                COALESCE(SUM(CASE WHEN kind = 'payment' THEN amount END), 0) AS payments,
                COALESCE(SUM(CASE WHEN kind = 'payment' THEN 1 ELSE 0 END), 0) AS payments_cnt,
                COALESCE(SUM(CASE WHEN method = 'cash' THEN amount END), 0) AS net_cash,
                COALESCE(SUM(CASE WHEN method = 'card' THEN amount END), 0) AS net_card,
                COALESCE(SUM(amount), 0) AS net
             FROM cash_movements WHERE branch_id = :b AND occurred_at >= :from AND occurred_at < :to"
        );
        $cash->execute(['b' => $b, 'from' => date('Y-m-d'), 'to' => date('Y-m-d', strtotime('+1 day'))]);

        // Строки графика, не оплаченные полностью, по активным рассрочкам филиала.
        $dueBase = "FROM installment_schedule sch
             JOIN installment_plans ip ON ip.id = sch.plan_id
             JOIN sales s ON s.id = ip.sale_id
             JOIN clients c ON c.id = ip.client_id
             WHERE s.branch_id = :b AND ip.status IN ('active','overdue')
               AND sch.amount_paid + 0.005 < sch.amount_due";
        $counts = [];
        foreach (self::DUE_TABS as $key => $cond) {
            $counts[] = "COUNT(DISTINCT CASE WHEN {$cond} THEN c.id END) AS {$key}";
        }
        $dueTotals = $db->prepare(
            'SELECT ' . implode(', ', $counts) . ",
                    COUNT(DISTINCT CASE WHEN sch.due_date <= CURDATE() THEN c.id END) AS clients,
                    COALESCE(SUM(CASE WHEN sch.due_date <= CURDATE() THEN sch.amount_due - sch.amount_paid END), 0) AS amount
             {$dueBase}"
        );
        $dueTotals->execute(['b' => $b]);
        $totals = $dueTotals->fetch();

        $due = ['today' => [], 'late' => [], 'week' => []];
        $recent = [];
        if (!$hidden) {
            $order = [
                'today' => 'due_amount DESC',
                'late'  => 'first_due ASC, due_amount DESC',
                'week'  => 'first_due ASC, due_amount DESC',
            ];
            foreach (self::DUE_TABS as $key => $cond) {
                // Одна строка на клиента: сумма всех его рассрочек за этот срок. remaining_one — остаток плана,
                // если у клиента он один (тогда «Принять» открывает окно платежа; планов больше — карточку клиента).
                $stmt = $db->prepare(
                    "SELECT c.id AS client_id, c.full_name, c.phone1,
                            COUNT(DISTINCT ip.id) AS plans, MIN(ip.id) AS plan_id,
                            SUM(sch.amount_due - sch.amount_paid) AS due_amount,
                            MIN(sch.due_date) AS first_due, DATEDIFF(CURDATE(), MIN(sch.due_date)) AS days,
                            MAX(GREATEST(ip.total_amount - COALESCE((SELECT SUM(p.amount) FROM installment_payments p WHERE p.plan_id = ip.id), 0), 0)) AS remaining_one
                     {$dueBase} AND {$cond}
                     GROUP BY c.id, c.full_name, c.phone1
                     ORDER BY {$order[$key]}
                     LIMIT 8"
                );
                $stmt->execute(['b' => $b]);
                $due[$key] = $stmt->fetchAll();
            }

            $rec = $db->prepare(
                'SELECT s.id, s.receipt_number, s.total_amount, s.sale_type, s.cash_payment_method, s.created_at, c.full_name
                 FROM sales s LEFT JOIN clients c ON c.id = s.client_id
                 WHERE s.branch_id = :b ORDER BY s.created_at DESC, s.id DESC LIMIT 5'
            );
            $rec->execute(['b' => $b]);
            $recent = $rec->fetchAll();
        }

        // Открытая вкладка: «Просрочили», если такие есть, иначе «Сегодня», иначе «На неделе».
        $tab = (int) $totals['late'] > 0 ? 'late' : ((int) $totals['today'] > 0 ? 'today' : ((int) $totals['week'] > 0 ? 'week' : 'late'));

        View::render('dashboard/home', [
            'hidden'    => $hidden,
            'canMoney'  => $canMoney,
            'today'     => $today,
            'yesterday' => $yesterday,
            'cash'      => $cash->fetch(),
            'dueTotals' => $totals,
            'due'       => $due,
            'dueTab'    => $tab,
            'recent'    => $recent,
            'lowStock'  => (new OverviewService($db))->lowStock($b),
        ]);
    }

    /**
     * Общий поиск (Ctrl+K на любой странице): клиенты по имени/телефону, товары по названию/штрихкоду, чеки по номеру.
     * Ответ — JSON для assets/js/search-palette.js.
     */
    public function search(): void
    {
        Auth::requireLogin();
        header('Content-Type: application/json; charset=utf-8');
        $q = trim((string) ($_GET['q'] ?? ''));
        if (mb_strlen($q) < 2) {
            echo json_encode(['clients' => [], 'products' => [], 'sales' => []]);
            return;
        }
        $db = Database::connection();
        $b = (int) Auth::branchId();
        $like = '%' . addcslashes($q, '%_\\') . '%';

        $clients = $db->prepare(
            "SELECT c.id, c.full_name, c.phone1,
                    COALESCE((SELECT SUM(GREATEST(ip.total_amount - COALESCE((SELECT SUM(p.amount) FROM installment_payments p WHERE p.plan_id = ip.id), 0), 0))
                              FROM installment_plans ip WHERE ip.client_id = c.id AND ip.status IN ('active','overdue')), 0) AS debt
             FROM clients c
             WHERE c.branch_id = :b AND (c.full_name LIKE :q1 OR c.phone1 LIKE :q2 OR c.phone2 LIKE :q3)
             ORDER BY c.full_name LIMIT 6"
        );
        $clients->execute(['b' => $b, 'q1' => $like, 'q2' => $like, 'q3' => $like]);

        $products = $db->prepare(
            'SELECT id, model, barcode, sale_price, qty_in_stock FROM products
             WHERE branch_id = :b AND is_active = 1 AND (model LIKE :q1 OR barcode LIKE :q2)
             ORDER BY model LIMIT 6'
        );
        $products->execute(['b' => $b, 'q1' => $like, 'q2' => $like]);

        $sales = $db->prepare(
            'SELECT s.id, s.receipt_number, s.total_amount, s.created_at, c.full_name
             FROM sales s LEFT JOIN clients c ON c.id = s.client_id
             WHERE s.branch_id = :b AND s.receipt_number LIKE :q1
             ORDER BY s.created_at DESC LIMIT 5'
        );
        $sales->execute(['b' => $b, 'q1' => $like]);

        $clientRows = $clients->fetchAll(PDO::FETCH_ASSOC);
        // Режим скрытности (этап 7.3): поиск у кассы не показывает, кто сколько должен (сумма — в карточке клиента).
        if (Privacy::hidden()) {
            foreach ($clientRows as &$row) {
                $row['debt'] = null;
            }
            unset($row);
        }
        echo json_encode([
            'clients'  => $clientRows,
            'products' => $products->fetchAll(PDO::FETCH_ASSOC),
            'sales'    => $sales->fetchAll(PDO::FETCH_ASSOC),
        ], JSON_UNESCAPED_UNICODE);
    }

    /** "Доходы" — то, что раньше было главным экраном: выручка, долги, график, должники, остатки. */
    /**
     * «Отчёты → Деньги» (этап 7.9, макет 13): период, 4 цифры со сравнением с прошлым периодом, столбики по дням,
     * «как платили», «лучше всего продаётся» и касса за день. Все цифры — из ReportService, новой логики нет.
     */
    public function overview(): void
    {
        Auth::requirePermission('reports.view');
        \App\Core\Privacy::zone();   // режим скрытности (этап 7.3)
        DebtMaintenance::refreshOverdueStatuses();
        $branchId = (int) Auth::branchId();
        $db = Database::connection();
        $reports = new ReportService($db);
        $period = ReportPeriod::resolve($_GET);
        [$prevFrom, $prevTo] = ReportPeriod::previous($period['from'], $period['to']);

        // Локальная запись на диск, не сеть — можно спокойно синхронно,
        // сама решает раз в сутки ли пора (см. CloudBackup::autoRunIfDue).
        CloudBackup::autoRunIfDue();

        // Касса за день (этап 3): по умолчанию сегодня, ?day=ГГГГ-ММ-ДД — другой день.
        $day = (string) ($_GET['day'] ?? date('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) || strtotime($day) === false) {
            $day = date('Y-m-d');
        }

        View::render('dashboard/overview', [
            'period'        => $period,
            'prevFrom'      => $prevFrom,
            'prevTo'        => $prevTo,
            'summary'       => $reports->summary($branchId, $period['from'], $period['to']),
            'prevSummary'   => $reports->summary($branchId, $prevFrom, $prevTo),
            'money'         => $reports->cashBreakdown($branchId, $period['from'], $period['to']),
            'chart'         => $reports->salesChart($branchId, $period['from'], $period['to']),
            'topProducts'   => $reports->topProducts($branchId, $period['from'], $period['to'], 5),
            'day'           => $day,
            'dayCash'       => $reports->cashBreakdown($branchId, $day, $day),
            'dayMoves'      => $reports->cashMovements($branchId, $day),
            'telegramReady' => TelegramNotifier::isConfigured(TelegramNotifier::CLIENT)
                               || TelegramNotifier::isConfigured(TelegramNotifier::STAFF),
            'backupBanner'  => Auth::can('backup.download') ? $this->backupBannerState() : null,
        ]);
    }

    /**
     * Что показать на дашборде про резервные копии: null — всё хорошо,
     * баннер не нужен. Иначе — текст и тон баннера.
     */
    private function backupBannerState(): ?array
    {
        if (!CloudBackup::isConfigured()) {
            return [
                'tone' => 'warning',
                'text' => t('dash.backup_not_configured'),
            ];
        }

        $last = CloudBackup::lastBackupAt();
        if (!$last || (time() - strtotime($last)) > 3 * 24 * 3600) {
            return [
                'tone' => 'danger',
                'text' => t('dash.backup_stale'),
            ];
        }

        return null;
    }

    /**
     * Вызывается фоновым запросом с уже отрисованной страницы "Доходы"
     * (см. app/Views/dashboard/overview.php) — не блокирует загрузку страницы,
     * даже если интернета сейчас нет и Telegram недоступен несколько секунд.
     * Сама себя ограничивает: не чаще раза в 15 минут, сколько бы раз
     * подряд ни открывали страницу. Обслуживает оба бота — клиентский
     * (привязка + напоминания о просрочке) и для персонала (привязка
     * сотрудников, поиск клиентов, уведомления о давних просрочках).
     */
    public function telegramCheck(): void
    {
        Auth::requireLogin();
        Csrf::requireValid();
        header('Content-Type: application/json; charset=utf-8');

        $result = NotificationService::backgroundCheck((int) Auth::branchId());
        echo json_encode($result ?? ['skipped' => true]);
    }

    /** JSON-эндпоинт для переключения периода на графике без перезагрузки страницы. */
    public function chartData(): void
    {
        Auth::requirePermission('reports.view');
        // Режим скрытности (этап 7.3): скрыто — график без цифр.
        if (\App\Core\Privacy::hidden()) {
            http_response_code(403);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['hidden' => true]);
            return;
        }
        $period = $_GET['period'] ?? 'week';
        if (!in_array($period, OverviewService::PERIODS, true)) {
            $period = 'week';
        }

        header('Content-Type: application/json; charset=utf-8');
        $overview = new OverviewService(Database::connection());
        echo json_encode($overview->chart(Auth::branchId(), $period), JSON_UNESCAPED_UNICODE);
    }
}
