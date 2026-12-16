<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Кассовые смены (этап 4.1). Смена «мягкая»: продавать можно и без неё (решение 18.11.2026), но тогда
 * движения денег не попадают ни в одну смену (shift_id = NULL) и в Z-отчёт не входят — программа
 * просит открыть смену и показывает такие движения отдельно.
 *
 * Касса одна на филиал, поэтому открытая смена — тоже одна на филиал. Открытие и закрытие идут под
 * блокировкой строки филиала (SELECT … FOR UPDATE), чтобы два кассира одновременно не открыли две смены.
 *
 * Ожидаемые наличные в ящике = остаток на начало + сумма всех наличных движений смены (поступления со
 * знаком «+», выдачи со знаком «−»). Карта в ящик не попадает — в Z-отчёте она только для сверки с терминалом.
 */
final class ShiftService
{
    /** Причины ручного внесения и выдачи — коды в cash_movements.reason, подписи — ключи shift.reason_*. */
    public const IN_REASONS  = ['change', 'other_in'];
    public const OUT_REASONS = ['expense', 'collection', 'other_out'];

    public function __construct(private PDO $db)
    {
    }

    /** Открытая смена филиала или null. */
    public function current(int $branchId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT sh.*, u.full_name AS opened_by_name
             FROM cash_shifts sh LEFT JOIN users u ON u.id = sh.opened_by
             WHERE sh.branch_id = :b AND sh.closed_at IS NULL ORDER BY sh.id DESC LIMIT 1'
        );
        $stmt->execute(['b' => $branchId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function open(int $branchId, int $userId, float $openingCash, string $note = ''): int
    {
        $openingCash = Amount::round($openingCash);
        if ($openingCash < 0) {
            throw new FinanceException('err.shift_opening_negative');
        }
        $this->db->beginTransaction();
        try {
            $this->lockBranch($branchId);
            if ($this->current($branchId)) {
                throw new FinanceException('err.shift_already_open');
            }
            $this->db->prepare(
                'INSERT INTO cash_shifts (branch_id, opened_by, opened_at, opening_cash, note) VALUES (:b, :u, NOW(), :cash, :note)'
            )->execute(['b' => $branchId, 'u' => $userId, 'cash' => $openingCash, 'note' => mb_substr($note, 0, 255)]);
            $id = (int) $this->db->lastInsertId();
            $this->db->commit();
            return $id;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Ручное движение наличных: внесение (размен) или выдача (расход, инкассация). Только наличные —
     * карта в ящик не попадает. Нужна открытая смена: иначе такое движение не с чем сверять.
     *
     * @param 'in'|'out' $direction
     */
    public function move(int $branchId, int $userId, string $direction, float $amount, string $reason, string $note): int
    {
        $amount = Amount::round($amount);
        if ($amount <= 0) {
            throw new FinanceException('err.shift_amount_positive');
        }
        $reasons = $direction === 'out' ? self::OUT_REASONS : self::IN_REASONS;
        if (!in_array($reason, $reasons, true)) {
            throw new FinanceException('err.shift_reason');
        }
        $note = trim($note);
        if ($direction === 'out' && $note === '') {
            throw new FinanceException('err.shift_note_required');
        }
        // Проверка «хватает ли наличных» и запись — под блокировкой филиала: две выдачи одновременно
        // (два сотрудника, повтор запроса) не уведут кассу в минус (аудит 5.4).
        $this->db->beginTransaction();
        try {
            $this->lockBranch($branchId);
            if (!$this->current($branchId)) {
                throw new FinanceException('err.shift_not_open');
            }
            if ($direction === 'out' && $amount > $this->expectedCash($branchId) + Amount::EPS) {
                throw new FinanceException('err.shift_not_enough_cash');
            }
            $id = (new CashLedger($this->db))->record(
                $branchId,
                $direction === 'out' ? 'cash_out' : 'cash_in',
                'cash',
                $direction === 'out' ? -$amount : $amount,
                ['user_id' => $userId, 'note' => $note, 'reason' => $reason]
            );
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $id;
    }

    /** Сколько наличных должно быть в ящике сейчас (по открытой смене); без смены — 0. */
    public function expectedCash(int $branchId): float
    {
        $shift = $this->current($branchId);
        if (!$shift) {
            return 0.0;
        }
        return Amount::round((float) $shift['opening_cash'] + $this->totals((int) $shift['id'])['cash']['net']);
    }

    /**
     * Закрыть смену: пересчитанные наличные → ожидалось / разница. Возвращает id закрытой смены.
     *
     * @return array{shift_id:int, expected:float, counted:float, difference:float}
     */
    public function close(int $branchId, int $userId, float $countedCash, string $note = ''): array
    {
        $countedCash = Amount::round($countedCash);
        if ($countedCash < 0) {
            throw new FinanceException('err.shift_opening_negative');
        }
        $this->db->beginTransaction();
        try {
            $this->lockBranch($branchId);
            $shift = $this->current($branchId);
            if (!$shift) {
                throw new FinanceException('err.shift_not_open');
            }
            $id = (int) $shift['id'];
            $totals = $this->totals($id);
            $expected = Amount::round((float) $shift['opening_cash'] + $totals['cash']['net']);
            $diff = Amount::round($countedCash - $expected);
            $this->db->prepare(
                'UPDATE cash_shifts SET closed_by = :u, closed_at = NOW(), expected_cash = :exp, counted_cash = :cnt,
                        difference = :diff, card_total = :card, note = :note
                 WHERE id = :id AND closed_at IS NULL'
            )->execute([
                'u' => $userId, 'exp' => $expected, 'cnt' => $countedCash, 'diff' => $diff,
                'card' => $totals['card']['net'], 'id' => $id,
                'note' => mb_substr(trim($shift['note'] . ($note !== '' ? ' ' . $note : '')), 0, 255),
            ]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return ['shift_id' => $id, 'expected' => $expected, 'counted' => $countedCash, 'difference' => $diff];
    }

    /**
     * Итоги смены по журналу денег: нал / карта (пришло, выдано, итог) и по видам операций.
     *
     * @return array{cash: array{in:float,out:float,net:float}, card: array{in:float,out:float,net:float}, by_kind: array<string, array{cash:float,card:float}>, count:int}
     */
    public function totals(int $shiftId): array
    {
        $stmt = $this->db->prepare(
            'SELECT kind, method, COALESCE(SUM(amount), 0) AS total, COUNT(*) AS n
             FROM cash_movements WHERE shift_id = :s GROUP BY kind, method'
        );
        $stmt->execute(['s' => $shiftId]);
        $out = [
            'cash' => ['in' => 0.0, 'out' => 0.0, 'net' => 0.0],
            'card' => ['in' => 0.0, 'out' => 0.0, 'net' => 0.0],
            'by_kind' => [],
            'count' => 0,
        ];
        foreach (CashLedger::KINDS as $kind) {
            $out['by_kind'][$kind] = ['cash' => 0.0, 'card' => 0.0];
        }
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $m = $row['method'];
            $total = Amount::round((float) $row['total']);
            $out['by_kind'][$row['kind']][$m] = $total;
            $out['count'] += (int) $row['n'];
        }
        // «Пришло» и «выдано» считаются по строкам, а не по видам: в одном виде бывают и плюсы, и минусы (корректировки).
        $stmt = $this->db->prepare(
            'SELECT method, COALESCE(SUM(CASE WHEN amount > 0 THEN amount END), 0) AS i,
                    COALESCE(SUM(CASE WHEN amount < 0 THEN -amount END), 0) AS o
             FROM cash_movements WHERE shift_id = :s GROUP BY method'
        );
        $stmt->execute(['s' => $shiftId]);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $m = $row['method'];
            $out[$m]['in'] = Amount::round((float) $row['i']);
            $out[$m]['out'] = Amount::round((float) $row['o']);
            $out[$m]['net'] = Amount::round($out[$m]['in'] - $out[$m]['out']);
        }
        return $out;
    }

    /**
     * Z-отчёт смены: сама смена (кто открыл/закрыл), итоги и список движений. Чужой филиал — null.
     *
     * @return array{shift: array<string,mixed>, totals: array, expected: float, moves: list<array<string,mixed>>}|null
     */
    public function report(int $shiftId, int $branchId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT sh.*, uo.full_name AS opened_by_name, uc.full_name AS closed_by_name
             FROM cash_shifts sh
             LEFT JOIN users uo ON uo.id = sh.opened_by
             LEFT JOIN users uc ON uc.id = sh.closed_by
             WHERE sh.id = :id AND sh.branch_id = :b'
        );
        $stmt->execute(['id' => $shiftId, 'b' => $branchId]);
        $shift = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$shift) {
            return null;
        }
        $totals = $this->totals($shiftId);
        $moves = $this->db->prepare(
            'SELECT cm.occurred_at, cm.kind, cm.method, cm.amount, cm.note, cm.reason, cm.sale_id,
                    s.receipt_number, c.id AS client_id, c.full_name AS client_name, u.full_name AS user_name
             FROM cash_movements cm
             LEFT JOIN sales s ON s.id = cm.sale_id
             LEFT JOIN installment_plans ip ON ip.id = cm.plan_id
             LEFT JOIN clients c ON c.id = COALESCE(s.client_id, ip.client_id)
             LEFT JOIN users u ON u.id = cm.user_id
             WHERE cm.shift_id = :s ORDER BY cm.occurred_at, cm.id'
        );
        $moves->execute(['s' => $shiftId]);
        return [
            'shift'    => $shift,
            'totals'   => $totals,
            'expected' => $shift['closed_at'] !== null
                ? (float) $shift['expected_cash']
                : Amount::round((float) $shift['opening_cash'] + $totals['cash']['net']),
            'moves'    => $moves->fetchAll(PDO::FETCH_ASSOC),
        ];
    }

    /** @return list<array<string,mixed>> последние смены филиала (новые сверху) */
    public function history(int $branchId, int $limit = 30): array
    {
        $stmt = $this->db->prepare(
            'SELECT sh.*, uo.full_name AS opened_by_name, uc.full_name AS closed_by_name
             FROM cash_shifts sh
             LEFT JOIN users uo ON uo.id = sh.opened_by
             LEFT JOIN users uc ON uc.id = sh.closed_by
             WHERE sh.branch_id = :b ORDER BY sh.id DESC LIMIT ' . max(1, $limit)
        );
        $stmt->execute(['b' => $branchId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Деньги, прошедшие сегодня мимо смены (смена не была открыта): их нет ни в одном Z-отчёте.
     *
     * @return array{count:int, cash:float, card:float}
     */
    public function outsideShift(int $branchId, string $day): array
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) AS n,
                    COALESCE(SUM(CASE WHEN method = 'cash' THEN amount END), 0) AS cash,
                    COALESCE(SUM(CASE WHEN method = 'card' THEN amount END), 0) AS card
             FROM cash_movements WHERE branch_id = :b AND shift_id IS NULL AND occurred_at BETWEEN :from AND :to"
        );
        $stmt->execute(['b' => $branchId, 'from' => $day . ' 00:00:00', 'to' => $day . ' 23:59:59']);
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        return ['count' => (int) $r['n'], 'cash' => Amount::round((float) $r['cash']), 'card' => Amount::round((float) $r['card'])];
    }

    /**
     * Планы, по которым клиент заплатил больше суммы плана (старые данные до этапа 1: товар вернули после
     * платежей, а деньги нигде не выдали). Выдаёт их payOverpayment().
     *
     * @return list<array{plan_id:int, client_id:int, client_name:string, receipt_number:string, overpaid:float}>
     */
    public function overpaidPlans(int $branchId): array
    {
        $stmt = $this->db->prepare(
            'SELECT ip.id AS plan_id, c.id AS client_id, c.full_name AS client_name, s.receipt_number,
                    led.paid - ip.total_amount AS overpaid
             FROM installment_plans ip
             JOIN sales s ON s.id = ip.sale_id
             JOIN clients c ON c.id = ip.client_id
             JOIN (SELECT plan_id, SUM(amount) AS paid FROM installment_payments GROUP BY plan_id) led ON led.plan_id = ip.id
             WHERE s.branch_id = :b AND led.paid - ip.total_amount > 0.005
             ORDER BY ip.id'
        );
        $stmt->execute(['b' => $branchId]);
        return array_map(static fn(array $r) => [
            'plan_id' => (int) $r['plan_id'], 'client_id' => (int) $r['client_id'], 'client_name' => (string) $r['client_name'],
            'receipt_number' => (string) $r['receipt_number'], 'overpaid' => Amount::round((float) $r['overpaid']),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Выдать клиенту переплату по плану: в книгу плана — строка 'payout' со знаком минус (план снова сходится),
     * в журнал денег — 'refund' со знаком минус. Возвращает выданную сумму.
     */
    public function payOverpayment(int $planId, int $branchId, int $userId, string $method): float
    {
        $method = $method === 'card' ? 'card' : 'cash';
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                'SELECT ip.id, ip.sale_id, ip.total_amount, s.branch_id
                 FROM installment_plans ip JOIN sales s ON s.id = ip.sale_id WHERE ip.id = :id FOR UPDATE'
            );
            $stmt->execute(['id' => $planId]);
            $plan = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$plan || (int) $plan['branch_id'] !== $branchId) {
                throw new FinanceException('err.plan_not_found');
            }
            $paid = (float) $this->scalar('SELECT COALESCE(SUM(amount), 0) FROM installment_payments WHERE plan_id = ?', [$planId]);
            $over = Amount::round($paid - (float) $plan['total_amount']);
            if ($over <= Amount::EPS) {
                throw new FinanceException('err.shift_no_overpayment');
            }
            if ($method === 'cash') {
                $this->guardCashPayout($branchId, $over);
            }
            $this->db->prepare(
                "INSERT INTO installment_payments (plan_id, kind, amount, payment_method, paid_at, received_by, note)
                 VALUES (:plan, 'payout', :amount, :method, NOW(), :user, :note)"
            )->execute(['plan' => $planId, 'amount' => -$over, 'method' => $method, 'user' => $userId, 'note' => 'overpayment']);
            $paymentId = (int) $this->db->lastInsertId();
            (new CashLedger($this->db))->record($branchId, 'refund', $method, -$over, [
                'sale_id' => (int) $plan['sale_id'], 'plan_id' => $planId, 'payment_id' => $paymentId,
                'user_id' => $userId, 'note' => 'overpayment',
            ]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
        return $over;
    }

    /**
     * Перед выдачей наличных клиенту (возврат, переплата) — внутри уже открытой транзакции. Блокирует строку филиала
     * (как выдача из кассы, move) и, если смена открыта, проверяет, что в ящике по расчёту хватает денег.
     * Без открытой смены выдача разрешена: смена «мягкая» (решение владельца), разница видна в Z-отчёте.
     *
     * @throws FinanceException err.shift_not_enough_cash
     */
    public function guardCashPayout(int $branchId, float $amount): void
    {
        $this->lockBranch($branchId);
        if ($amount > Amount::EPS && $this->current($branchId) && $amount > $this->expectedCash($branchId) + Amount::EPS) {
            throw new FinanceException('err.shift_not_enough_cash');
        }
    }

    private function lockBranch(int $branchId): void
    {
        $stmt = $this->db->prepare('SELECT id FROM branches WHERE id = :b FOR UPDATE');
        $stmt->execute(['b' => $branchId]);
        if (!$stmt->fetchColumn()) {
            throw new FinanceException('err.plan_not_found');
        }
    }

    private function scalar(string $sql, array $params): mixed
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchColumn();
    }
}
