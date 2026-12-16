<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Возврат товара.
 *
 * Исходная продажа НЕ переписывается: сумма и прибыль возврата хранятся в самой строке returns
 * и вычитаются в отчётах по дате возврата. Деньги (решение владельца, 17.11.2026):
 *   1) если по этому чеку есть рассрочка с остатком — стоимость возврата сначала гасит остаток долга
 *      (зачёт возврата в книге плана, kind = 'return_credit');
 *   2) всё, что сверх остатка (или весь возврат, если долга нет), выдаётся клиенту из кассы
 *      наличными или на карту — это строка 'refund' со знаком минус в журнале денег.
 * Так переплата клиента по рассрочке (платил, потом вернул товар) больше не теряется.
 */
final class ReturnService
{
    public function __construct(private PDO $db, private ?DebtService $debts = null)
    {
        $this->debts ??= new DebtService($db);
    }

    /**
     * @param string|null $refundMethod 'cash' | 'card'; null — тем же способом, что и оплата чека
     * @return array{return_id:int, sale_id:int, amount:float, debt_credit:float, refund_amount:float, refund_method:?string, plan_id:?int}
     * @throws FinanceException
     */
    public function process(int $saleId, int $branchId, int $saleItemId, int $qty, string $reason, int $userId, ?string $refundMethod = null): array
    {
        $this->db->beginTransaction();
        try {
            // Блокировка строки чека ДО проверки «сколько уже возвращено»: иначе двойной клик оформит возврат дважды.
            $stmt = $this->db->prepare(
                'SELECT si.*, s.branch_id, s.cash_payment_method
                 FROM sale_items si JOIN sales s ON s.id = si.sale_id
                 WHERE si.id = :id AND si.sale_id = :sale FOR UPDATE'
            );
            $stmt->execute(['id' => $saleItemId, 'sale' => $saleId]);
            $item = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$item || (int) $item['branch_id'] !== $branchId) {
                throw new FinanceException('err.return_item_not_found');
            }
            if ($qty <= 0) {
                throw new FinanceException('err.return_qty_required');
            }
            $returnedStmt = $this->db->prepare('SELECT COALESCE(SUM(quantity), 0) FROM returns WHERE sale_item_id = :id');
            $returnedStmt->execute(['id' => $saleItemId]);
            if ($qty > (int) $item['quantity'] - (int) $returnedStmt->fetchColumn()) {
                throw new FinanceException('err.return_qty_exceeds');
            }

            $amount = Amount::round($qty * (float) $item['unit_price']);
            $profit = Amount::round($qty * ((float) $item['unit_price'] - (float) $item['unit_cost']));
            $refundMethod = in_array($refundMethod, ['cash', 'card'], true) ? $refundMethod : $item['cash_payment_method'];

            $this->db->prepare(
                'INSERT INTO returns (sale_item_id, quantity, amount, profit_amount, reason, user_id, created_at)
                 VALUES (:si, :q, :amount, :profit, :reason, :user, NOW())'
            )->execute(['si' => $saleItemId, 'q' => $qty, 'amount' => $amount, 'profit' => $profit, 'reason' => mb_substr($reason, 0, 255), 'user' => $userId]);
            $returnId = (int) $this->db->lastInsertId();

            $this->db->prepare('UPDATE products SET qty_in_stock = qty_in_stock + :q WHERE id = :id')
                ->execute(['q' => $qty, 'id' => $item['product_id']]);
            // Размер (этап 7.17): штуки возвращаются в ТОТ ЖЕ размер, который продали, — в этой же транзакции,
            // чтобы сумма размеров снова сошлась с общим остатком. Размер потом убрали (variant_id = NULL) —
            // возврат идёт по товару целиком, как до 7.17.
            if (!empty($item['variant_id'])) {
                $variantId = (int) $item['variant_id'];
                if (Variants::lockOne($this->db, $variantId, (int) $item['product_id']) !== null) {
                    Variants::addQty($this->db, $variantId, $qty);
                }
            }

            // 1) Зачёт в остаток долга по этому же чеку.
            $credit = 0.0;
            $planStmt = $this->db->prepare("SELECT id, status FROM installment_plans WHERE sale_id = :sale FOR UPDATE");
            $planStmt->execute(['sale' => $saleId]);
            $plan = $planStmt->fetch(PDO::FETCH_ASSOC) ?: null;
            $planId = $plan ? (int) $plan['id'] : null;

            if ($plan && $plan['status'] !== 'cancelled') {
                $credit = Amount::round(max(0.0, min($amount, $this->debts->remaining($planId))));
                if ($credit > 0) {
                    $this->db->prepare(
                        "INSERT INTO installment_payments (plan_id, kind, amount, payment_method, paid_at, received_by, note, return_id)
                         VALUES (:plan, 'return_credit', :amount, 'cash', NOW(), :user, '', :ret)"
                    )->execute(['plan' => $planId, 'amount' => $credit, 'user' => $userId, 'ret' => $returnId]);
                }
            }

            // 2) Остальное — деньги клиенту из кассы.
            $refund = Amount::round($amount - $credit);
            // Наличными при открытой смене — не больше, чем в ящике по расчёту; проверка и запись под блокировкой
            // филиала, как у выдачи из кассы (ShiftService::move), — два возврата разом не уведут ящик в минус.
            if ($refund > 0 && $refundMethod === 'cash') {
                (new ShiftService($this->db))->guardCashPayout($branchId, $refund);
            }
            if ($refund > 0) {
                (new CashLedger($this->db))->record($branchId, 'refund', $refundMethod, -$refund, [
                    'sale_id' => $saleId, 'plan_id' => $planId, 'return_id' => $returnId, 'user_id' => $userId, 'note' => $reason,
                ]);
            }

            $this->db->prepare(
                'UPDATE returns SET debt_credit = :credit, refund_amount = :refund, refund_method = :method WHERE id = :id'
            )->execute(['credit' => $credit, 'refund' => $refund, 'method' => $refund > 0 ? $refundMethod : null, 'id' => $returnId]);

            if ($plan && $plan['status'] !== 'cancelled') {
                $this->debts->rebuildSchedule($planId);
                // Вернули всё, что брали в долг, — план «отменён» (деньги, если были уплачены, уже выданы выше).
                if ($this->allCreditItemsReturned($saleId)) {
                    $this->db->prepare("UPDATE installment_plans SET status = 'cancelled' WHERE id = :id")->execute(['id' => $planId]);
                }
            }

            $this->refreshSaleStatus($saleId);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return [
            'return_id' => $returnId, 'sale_id' => $saleId, 'amount' => $amount, 'debt_credit' => $credit,
            'refund_amount' => $refund, 'refund_method' => $refund > 0 ? $refundMethod : null, 'plan_id' => $planId,
        ];
    }

    private function allCreditItemsReturned(int $saleId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM sale_items si
             WHERE si.sale_id = :sale AND si.payment_method = 'installment'
               AND si.quantity > COALESCE((SELECT SUM(r.quantity) FROM returns r WHERE r.sale_item_id = si.id), 0)"
        );
        $stmt->execute(['sale' => $saleId]);
        $open = (int) $stmt->fetchColumn();

        $any = $this->db->prepare("SELECT COUNT(*) FROM sale_items WHERE sale_id = :sale AND payment_method = 'installment'");
        $any->execute(['sale' => $saleId]);
        return (int) $any->fetchColumn() > 0 && $open === 0;
    }

    /** Статус чека (не суммы!): всё вернули или часть. */
    private function refreshSaleStatus(int $saleId): void
    {
        $stmt = $this->db->prepare(
            'SELECT COALESCE(SUM(si.quantity), 0) AS sold,
                    COALESCE(SUM((SELECT COALESCE(SUM(r.quantity), 0) FROM returns r WHERE r.sale_item_id = si.id)), 0) AS returned
             FROM sale_items si WHERE si.sale_id = :sale'
        );
        $stmt->execute(['sale' => $saleId]);
        $t = $stmt->fetch(PDO::FETCH_ASSOC);
        $status = 'completed';
        if ((int) $t['returned'] > 0) {
            $status = (int) $t['returned'] >= (int) $t['sold'] ? 'returned' : 'partially_returned';
        }
        $this->db->prepare('UPDATE sales SET status = :s WHERE id = :id')->execute(['s' => $status, 'id' => $saleId]);
    }
}
