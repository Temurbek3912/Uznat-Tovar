<?php

namespace App\Controllers;

use App\Core\Activity;
use App\Core\AdminBotService;
use App\Core\AppLog;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\FormOnce;
use App\Core\Database;
use App\Core\View;
use App\Services\FinanceException;
use App\Services\ReturnService;

class ReturnController
{
    /** История всех возвратов — общий список (аналог старого "отчёта по возвратам"). */
    public function index(): void
    {
        Auth::requirePermission('returns.manage');
        \App\Core\Privacy::zone();   // режим скрытности (этап 7.3)
        $db = Database::connection();
        $period = \App\Services\ReportPeriod::resolve($_GET);   // «Отчёты → Возвраты» за период (этап 7.9)

        $rows = $db->prepare(
            "SELECT r.id, r.quantity, r.reason, r.created_at,
                    p.model, p.photo,
                    si.unit_price, r.amount AS return_value, r.debt_credit, r.refund_amount, r.refund_method,
                    s.id AS sale_id, s.receipt_number,
                    c.full_name AS client_name,
                    u.full_name AS user_name
             FROM returns r
             JOIN sale_items si ON si.id = r.sale_item_id
             JOIN products p ON p.id = si.product_id
             JOIN sales s ON s.id = si.sale_id
             LEFT JOIN clients c ON c.id = s.client_id
             LEFT JOIN users u ON u.id = r.user_id
             WHERE s.branch_id = :b AND r.created_at BETWEEN :from AND :to
             ORDER BY r.created_at DESC
             LIMIT 300"
        );
        $rows->execute(['b' => Auth::branchId(), 'from' => $period['from'] . ' 00:00:00', 'to' => $period['to'] . ' 23:59:59']);

        View::render('returns/index', ['returns' => $rows->fetchAll(), 'period' => $period]);
    }

    /** Форма возврата — показывает чек с уже проданными и уже возвращёнными количествами. */
    public function form(int $saleId): void
    {
        Auth::requirePermission('returns.manage');
        $db = Database::connection();

        $sale = $db->prepare(
            'SELECT s.*, c.full_name AS client_name FROM sales s
             LEFT JOIN clients c ON c.id = s.client_id
             WHERE s.id = :id AND s.branch_id = :b'
        );
        $sale->execute(['id' => $saleId, 'b' => Auth::branchId()]);
        $sale = $sale->fetch();

        if (!$sale) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }

        $items = $db->prepare(
            "SELECT si.*, p.model, v.name AS variant_name,
                    COALESCE((SELECT SUM(r.quantity) FROM returns r WHERE r.sale_item_id = si.id), 0) AS already_returned
             FROM sale_items si
             JOIN products p ON p.id = si.product_id LEFT JOIN product_variants v ON v.id = si.variant_id
             WHERE si.sale_id = :id"
        );
        $items->execute(['id' => $saleId]);

        View::render('returns/form', ['sale' => $sale, 'items' => $items->fetchAll(), 'errors' => []]);
    }

    public function store(int $saleId): void
    {
        // Возвраты — только владелец и менеджер (решение владельца, 17.11.2026).
        Auth::requirePermission('returns.manage');
        Csrf::requireValid();
        FormOnce::redirectIfReplayed();

        $saleItemId   = (int) ($_POST['sale_item_id'] ?? 0);
        $qty          = (int) ($_POST['quantity'] ?? 0);
        $reason       = trim((string) ($_POST['reason'] ?? ''));
        $refundMethod = in_array($_POST['refund_method'] ?? '', ['cash', 'card'], true) ? $_POST['refund_method'] : null;

        try {
            $result = (new ReturnService(Database::connection()))->process(
                $saleId, (int) Auth::branchId(), $saleItemId, $qty, $reason, (int) Auth::userId(), $refundMethod
            );
        } catch (FinanceException $e) {
            $this->renderFormWithErrors($saleId, [$e->message()]);
            return;
        } catch (\Throwable $e) {
            AppLog::write('Return failed: ' . $e->getMessage());
            $this->renderFormWithErrors($saleId, [t('err.return_failed')]);
            return;
        }

        if ($result['amount'] >= AdminBotService::BIG_RETURN) {
            $receipt = (string) Database::connection()->query('SELECT receipt_number FROM sales WHERE id = ' . (int) $result['sale_id'])->fetchColumn();
            AdminBotService::notifyOwner((int) Auth::branchId(), 'big_return', [
                'receipt' => $receipt, 'amount' => number_format((float) ($result['amount']), 0, '.', ' '), 'refund' => number_format((float) ($result['refund_amount']), 0, '.', ' '),
                'user' => (string) Auth::fullName(),
            ]);
        }
        Activity::log('return', 'sale_item', $saleItemId,
            "qty={$qty}, amount={$result['amount']}, debt_credit={$result['debt_credit']}, refund={$result['refund_amount']} {$result['refund_method']}, reason={$reason}");

        $money = static fn(float $v): string => number_format($v, 0, '.', ' ') . ' ' . t('common.currency');
        $parts = [t('flash.return_done')];
        if ($result['debt_credit'] > 0) {
            $parts[] = t('flash.return_debt_credit', ['amount' => $money($result['debt_credit'])]);
        }
        if ($result['refund_amount'] > 0) {
            $parts[] = t('flash.return_refund', [
                'amount' => $money($result['refund_amount']),
                'method' => $result['refund_method'] === 'card' ? t('sales.by_card') : t('sales.by_cash'),
            ]);
        }
        $_SESSION['flash_success'] = implode(' ', $parts);

        FormOnce::remember('/sales/' . $saleId . '/receipt');
        header('Location: /sales/' . $saleId . '/receipt');
        exit;
    }
    private function renderFormWithErrors(int $saleId, array $errors): void
    {
        $db = Database::connection();
        $sale = $db->prepare(
            'SELECT s.*, c.full_name AS client_name FROM sales s
             LEFT JOIN clients c ON c.id = s.client_id WHERE s.id = :id'
        );
        $sale->execute(['id' => $saleId]);

        $items = $db->prepare(
            "SELECT si.*, p.model, v.name AS variant_name,
                    COALESCE((SELECT SUM(r.quantity) FROM returns r WHERE r.sale_item_id = si.id), 0) AS already_returned
             FROM sale_items si JOIN products p ON p.id = si.product_id LEFT JOIN product_variants v ON v.id = si.variant_id WHERE si.sale_id = :id"
        );
        $items->execute(['id' => $saleId]);

        View::render('returns/form', ['sale' => $sale->fetch(), 'items' => $items->fetchAll(), 'errors' => $errors]);
    }
}
