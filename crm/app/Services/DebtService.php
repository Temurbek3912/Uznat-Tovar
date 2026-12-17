<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Долг по рассрочке: остаток, график платежей и просрочка.
 *
 * Книга плана — таблица installment_payments: первый взнос (down_payment), платежи (payment)
 * и зачёт возврата (return_credit). Остаток = сумма плана − всё, что записано в книге плана.
 *
 * График (installment_schedule) покрывает «базу» = сумма плана − первый взнос − зачёты возвратов,
 * поделённую на N месяцев целыми сумами; последний платёж забирает остаток округления. Срок i-го
 * платежа — дата начала + i месяцев (31 января + 1 месяц = 28/29 февраля). Оплаченное по строкам
 * графика не хранится «на совесть» — оно каждый раз заново раскладывается из платежей (сначала
 * гасятся ранние строки), поэтому график всегда сходится с книгой плана.
 */
final class DebtService
{
    /**
     * Подзапросы по графику для списков долгов (план — под псевдонимом ip):
     *   od.overdue_count / od.overdue_since / od.overdue_amount — просроченные платежи;
     *   nx.next_due_date / nx.next_due_amount — ближайший неоплаченный платёж.
     * Дни просрочки: DATEDIFF(CURDATE(), od.overdue_since).
     */
    public const SCHEDULE_JOIN = "
        LEFT JOIN (
            SELECT plan_id, COUNT(*) AS overdue_count, MIN(due_date) AS overdue_since,
                   SUM(amount_due - amount_paid) AS overdue_amount
            FROM installment_schedule
            WHERE due_date < CURDATE() AND amount_paid + 0.005 < amount_due
            GROUP BY plan_id
        ) od ON od.plan_id = ip.id
        LEFT JOIN (
            SELECT s1.plan_id, s1.due_date AS next_due_date, s1.amount_due - s1.amount_paid AS next_due_amount
            FROM installment_schedule s1
            JOIN (
                SELECT plan_id, MIN(seq) AS seq FROM installment_schedule
                WHERE amount_paid + 0.005 < amount_due GROUP BY plan_id
            ) m ON m.plan_id = s1.plan_id AND m.seq = s1.seq
        ) nx ON nx.plan_id = ip.id";

    private string $today;

    public function __construct(private PDO $db, ?string $today = null)
    {
        $this->today = $today ?? date('Y-m-d');
    }

    public function remaining(int $planId): float
    {
        $stmt = $this->db->prepare(
            'SELECT ip.total_amount - COALESCE((SELECT SUM(p.amount) FROM installment_payments p WHERE p.plan_id = ip.id), 0)
             FROM installment_plans ip WHERE ip.id = :id'
        );
        $stmt->execute(['id' => $planId]);
        return Amount::round((float) $stmt->fetchColumn());
    }

    /** Сумма, которую должен покрыть график: план − первый взнос − зачёты возвратов. */
    public function scheduleBase(int $planId): float
    {
        $stmt = $this->db->prepare(
            "SELECT ip.total_amount - COALESCE((SELECT SUM(p.amount) FROM installment_payments p
                                                WHERE p.plan_id = ip.id AND p.kind IN ('down_payment','return_credit')), 0)
             FROM installment_plans ip WHERE ip.id = :id"
        );
        $stmt->execute(['id' => $planId]);
        return Amount::round((float) $stmt->fetchColumn());
    }

    /** Срок i-го платежа (i от 1): дата начала + i месяцев, день — не больше последнего дня месяца. */
    public static function dueDate(string $startDate, int $i): string
    {
        $start = new \DateTimeImmutable($startDate);
        $firstOfMonth = $start->modify('first day of this month')->modify("+{$i} months");
        $day = min((int) $start->format('j'), (int) $firstOfMonth->format('t'));
        return $firstOfMonth->setDate((int) $firstOfMonth->format('Y'), (int) $firstOfMonth->format('n'), $day)->format('Y-m-d');
    }

    /** Строит график заново (после продажи, возврата или для старого плана) и раскладывает платежи. */
    public function rebuildSchedule(int $planId): void
    {
        $plan = $this->plan($planId);
        $base = $this->scheduleBase($planId);

        $this->db->prepare('DELETE FROM installment_schedule WHERE plan_id = :id')->execute(['id' => $planId]);

        if ($base > Amount::EPS) {
            $parts = Amount::split($base, max(1, (int) $plan['months']));
            $insert = $this->db->prepare(
                'INSERT INTO installment_schedule (plan_id, seq, due_date, amount_due) VALUES (:plan, :seq, :due, :amount)'
            );
            foreach ($parts as $i => $amount) {
                $insert->execute([
                    'plan'   => $planId,
                    'seq'    => $i + 1,
                    'due'    => self::dueDate((string) $plan['start_date'], $i + 1),
                    'amount' => $amount,
                ]);
            }
            $this->db->prepare('UPDATE installment_plans SET monthly_amount = :m WHERE id = :id')
                ->execute(['m' => $parts[0], 'id' => $planId]);
        }

        $this->reallocate($planId);
    }

    /** Раскладывает платежи по строкам графика (сначала ранние) и обновляет статус плана. */
    public function reallocate(int $planId): void
    {
        $paidStmt = $this->db->prepare(
            "SELECT COALESCE(SUM(amount), 0) FROM installment_payments WHERE plan_id = :id AND kind = 'payment'"
        );
        $paidStmt->execute(['id' => $planId]);
        $pool = (float) $paidStmt->fetchColumn();

        $rows = $this->db->prepare('SELECT id, amount_due, amount_paid FROM installment_schedule WHERE plan_id = :id ORDER BY seq');
        $rows->execute(['id' => $planId]);
        $update = $this->db->prepare('UPDATE installment_schedule SET amount_paid = :paid WHERE id = :id');
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $paid = Amount::round(max(0.0, min((float) $row['amount_due'], $pool)));
            $pool = Amount::round($pool - $paid);
            if (abs($paid - (float) $row['amount_paid']) >= Amount::EPS) {
                $update->execute(['paid' => $paid, 'id' => $row['id']]);
            }
        }

        $this->refreshPlanStatus($planId);
    }

    /** Статус одного плана по фактам: погашен / просрочен / активен. Отменённый не трогаем. */
    public function refreshPlanStatus(int $planId): string
    {
        $plan = $this->plan($planId);
        if ($plan['status'] === 'cancelled') {
            return 'cancelled';
        }
        $status = 'active';
        if ($this->remaining($planId) <= Amount::EPS) {
            $status = 'paid';
        } elseif ($this->overdueCount($planId) > 0) {
            $status = 'overdue';
        }
        if ($status !== $plan['status']) {
            $this->db->prepare('UPDATE installment_plans SET status = :s WHERE id = :id')->execute(['s' => $status, 'id' => $planId]);
        }
        return $status;
    }

    public function overdueCount(int $planId): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM installment_schedule WHERE plan_id = :id AND due_date < :today AND amount_paid + 0.005 < amount_due'
        );
        $stmt->execute(['id' => $planId, 'today' => $this->today]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Просрочка по плану: сколько платежей, с какой даты, сколько дней и на какую сумму.
     *
     * @return array{count:int, since:?string, days:int, amount:float}
     */
    public function overdue(int $planId): array
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) AS cnt, MIN(due_date) AS since, COALESCE(SUM(amount_due - amount_paid), 0) AS amount
             FROM installment_schedule WHERE plan_id = :id AND due_date < :today AND amount_paid + 0.005 < amount_due'
        );
        $stmt->execute(['id' => $planId, 'today' => $this->today]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        $days = 0;
        if ($row['since']) {
            $days = (int) (new \DateTimeImmutable($row['since']))->diff(new \DateTimeImmutable($this->today))->days;
        }
        return ['count' => (int) $row['cnt'], 'since' => $row['since'], 'days' => $days, 'amount' => Amount::round((float) $row['amount'])];
    }

    /** @return array<int, array<int, array<string,mixed>>> plan_id => строки графика */
    public function schedules(array $planIds): array
    {
        $planIds = array_values(array_filter(array_map('intval', $planIds)));
        if (!$planIds) {
            return [];
        }
        $in = implode(',', array_fill(0, count($planIds), '?'));
        $stmt = $this->db->prepare("SELECT * FROM installment_schedule WHERE plan_id IN ({$in}) ORDER BY plan_id, seq");
        $stmt->execute($planIds);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(int) $row['plan_id']][] = $row;
        }
        return $out;
    }

    /**
     * Строит график планам, у которых его нет (старые планы, демо-данные). Уже уплаченное гасит первые платежи.
     * @return int сколько графиков построено
     */
    public function ensureSchedules(): int
    {
        $ids = $this->db->query(
            "SELECT ip.id FROM installment_plans ip
             WHERE ip.status <> 'cancelled'
               AND NOT EXISTS (SELECT 1 FROM installment_schedule s WHERE s.plan_id = ip.id)
               AND ip.total_amount - COALESCE((SELECT SUM(p.amount) FROM installment_payments p
                                               WHERE p.plan_id = ip.id AND p.kind IN ('down_payment','return_credit')), 0) > 0.005"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $id) {
            $this->rebuildSchedule((int) $id);
        }
        return count($ids);
    }

    /**
     * Пересчёт статусов всех открытых планов по графику — вызывается при открытии дашборда/долгов (cron не нужен).
     * Просрочен = есть неоплаченный платёж со сроком раньше сегодняшнего; оплатил просроченное — снова активен.
     */
    public function refreshStatuses(): void
    {
        $this->ensureSchedules();

        $remaining = 'ip.total_amount - COALESCE((SELECT SUM(p.amount) FROM installment_payments p WHERE p.plan_id = ip.id), 0)';
        $hasOverdue = 'EXISTS (SELECT 1 FROM installment_schedule s WHERE s.plan_id = ip.id AND s.due_date < :today AND s.amount_paid + 0.005 < s.amount_due)';

        $this->db->prepare(
            "UPDATE installment_plans ip SET ip.status = 'overdue'
             WHERE ip.status = 'active' AND {$remaining} > 0.005 AND {$hasOverdue}"
        )->execute(['today' => $this->today]);

        $this->db->prepare(
            "UPDATE installment_plans ip SET ip.status = 'active'
             WHERE ip.status = 'overdue' AND {$remaining} > 0.005 AND NOT {$hasOverdue}"
        )->execute(['today' => $this->today]);

        $this->db->exec(
            "UPDATE installment_plans ip SET ip.status = 'paid'
             WHERE ip.status IN ('active','overdue') AND {$remaining} <= 0.005"
        );
    }

    /** @return array<string,mixed> */
    private function plan(int $planId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM installment_plans WHERE id = :id');
        $stmt->execute(['id' => $planId]);
        $plan = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$plan) {
            throw new FinanceException('err.plan_not_found');
        }
        return $plan;
    }
}
