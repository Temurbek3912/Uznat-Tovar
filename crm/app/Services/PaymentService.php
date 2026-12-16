<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/** Приём платежа по рассрочке. */
final class PaymentService
{
    public function __construct(private PDO $db, private ?DebtService $debts = null)
    {
        $this->debts ??= new DebtService($db);
    }

    /**
     * Принимает платёж: строка в книге плана + поступление в журнал денег + раскладка по графику.
     * Сумма больше остатка урезается до остатка (переплату через приём платежа не создаём).
     * Вся операция — одна транзакция с блокировкой плана: двойной клик не запишет платёж дважды.
     *
     * @return array{payment_id:int, amount:float, remaining:float, status:string, client_id:int}
     * @throws FinanceException
     */
    public function accept(int $planId, int $branchId, float $amount, string $method, int $userId, string $note = ''): array
    {
        $amount = Amount::round($amount);
        $method = $method === 'card' ? 'card' : 'cash';

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                'SELECT ip.id, ip.client_id, ip.sale_id, ip.status, s.branch_id
                 FROM installment_plans ip JOIN sales s ON s.id = ip.sale_id
                 WHERE ip.id = :id FOR UPDATE'
            );
            $stmt->execute(['id' => $planId]);
            $plan = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$plan || (int) $plan['branch_id'] !== $branchId) {
                throw new FinanceException('err.plan_not_found');
            }
            if ($amount <= 0) {
                throw new FinanceException('err.payment_amount_positive');
            }
            $remaining = $this->debts->remaining($planId);
            if ($remaining <= Amount::EPS || $plan['status'] === 'cancelled') {
                throw new FinanceException('err.payment_already_paid');
            }
            $amount = min($amount, $remaining);

            $this->db->prepare(
                "INSERT INTO installment_payments (plan_id, kind, amount, payment_method, paid_at, received_by, note)
                 VALUES (:plan, 'payment', :amount, :method, NOW(), :user, :note)"
            )->execute(['plan' => $planId, 'amount' => $amount, 'method' => $method, 'user' => $userId, 'note' => mb_substr($note, 0, 255)]);
            $paymentId = (int) $this->db->lastInsertId();

            (new CashLedger($this->db))->record($branchId, 'payment', $method, $amount, [
                'sale_id' => (int) $plan['sale_id'], 'plan_id' => $planId, 'payment_id' => $paymentId,
                'user_id' => $userId, 'note' => $note,
            ]);

            $this->debts->reallocate($planId);
            $status = $this->debts->refreshPlanStatus($planId);
            $remainingAfter = $this->debts->remaining($planId);

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return [
            'payment_id' => $paymentId,
            'amount'     => $amount,
            'remaining'  => max(0.0, $remainingAfter),
            'status'     => $status,
            'client_id'  => (int) $plan['client_id'],
        ];
    }
}
