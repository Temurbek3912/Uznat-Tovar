<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Лимит долга и надёжность клиента (этап 4.2).
 *
 * Лимит: clients.credit_limit, если задан, иначе общий лимит из настроек (credit_limit_default);
 * пусто или 0 — без лимита. Проверяется при продаже в долг: долг после покупки = текущий остаток по
 * открытым планам + новая рассрочка без первого взноса (SaleService).
 *
 * Рейтинг считается на лету по графику (installment_schedule) и платежам — нигде не хранится, поэтому
 * всегда актуален. Для каждой строки графика находим день, когда она была погашена: платежи ('payment')
 * по дате копятся, строка погашена, когда накопленное ≥ сумме строк графика до неё включительно (так же
 * сначала гасятся ранние строки в DebtService::reallocate). Опоздание = день погашения − срок.
 *   A — все платежи вовремя или с опозданием до 3 дней;
 *   B — бывали опоздания до 30 дней;
 *   C — бывали опоздания больше 30 дней или сейчас просрочка больше 3 дней;
 *   D — сейчас просрочка больше 60 дней;
 *   null — истории нет (ни одного срока ещё не наступило).
 * У отменённых планов (вернули товар) учитываются только уже погашенные строки.
 */
final class ClientRisk
{
    public const GRACE_DAYS = 3;
    public const B_MAX_DAYS = 30;
    public const D_CURRENT_DAYS = 60;

    private string $today;

    public function __construct(private PDO $db, ?string $today = null)
    {
        $this->today = $today ?? date('Y-m-d');
    }

    /** Действующий лимит клиента: свой или общий; null — без лимита. */
    public function limitFor(int $clientId, ?float $defaultLimit): ?float
    {
        $stmt = $this->db->prepare('SELECT credit_limit FROM clients WHERE id = :id');
        $stmt->execute(['id' => $clientId]);
        $own = $stmt->fetchColumn();
        return self::effectiveLimit($own === false ? null : $own, $defaultLimit);
    }

    /** @param mixed $own значение clients.credit_limit (NULL — не задан) */
    public static function effectiveLimit(mixed $own, ?float $defaultLimit): ?float
    {
        if ($own !== null && $own !== '') {
            return (float) $own > Amount::EPS ? Amount::round((float) $own) : null;
        }
        return $defaultLimit !== null && $defaultLimit > Amount::EPS ? Amount::round($defaultLimit) : null;
    }

    /** Текущий долг клиента по открытым планам. */
    public function debt(int $clientId): float
    {
        $stmt = $this->db->prepare(
            "SELECT COALESCE(SUM(GREATEST(ip.total_amount - COALESCE((SELECT SUM(p.amount) FROM installment_payments p WHERE p.plan_id = ip.id), 0), 0)), 0)
             FROM installment_plans ip WHERE ip.client_id = :c AND ip.status IN ('active','overdue')"
        );
        $stmt->execute(['c' => $clientId]);
        return Amount::round((float) $stmt->fetchColumn());
    }

    /** @return array{grade:?string, max_late:int, current_late:int, due_rows:int} */
    public function rating(int $clientId): array
    {
        return $this->ratings([$clientId])[$clientId];
    }

    /**
     * Рейтинг сразу для многих клиентов (списки) — два запроса на всех.
     *
     * @param int[] $clientIds
     * @return array<int, array{grade:?string, max_late:int, current_late:int, due_rows:int}>
     */
    public function ratings(array $clientIds): array
    {
        $clientIds = array_values(array_unique(array_map('intval', $clientIds)));
        $out = [];
        foreach ($clientIds as $id) {
            $out[$id] = ['grade' => null, 'max_late' => 0, 'current_late' => 0, 'due_rows' => 0];
        }
        if (!$clientIds) {
            return $out;
        }
        $in = implode(',', $clientIds); // только целые числа — безопасно

        $plans = [];
        foreach ($this->db->query(
            "SELECT ip.id, ip.client_id, ip.status, sch.due_date, sch.amount_due
             FROM installment_plans ip JOIN installment_schedule sch ON sch.plan_id = ip.id
             WHERE ip.client_id IN ({$in}) ORDER BY ip.id, sch.seq"
        )->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $pid = (int) $r['id'];
            $plans[$pid] ??= ['client' => (int) $r['client_id'], 'cancelled' => $r['status'] === 'cancelled', 'rows' => [], 'pays' => []];
            $plans[$pid]['rows'][] = ['due' => (string) $r['due_date'], 'amount' => (float) $r['amount_due']];
        }
        if (!$plans) {
            return $out;
        }
        $pin = implode(',', array_keys($plans));
        foreach ($this->db->query(
            "SELECT plan_id, DATE(paid_at) AS d, amount FROM installment_payments
             WHERE plan_id IN ({$pin}) AND kind = 'payment' ORDER BY plan_id, paid_at, id"
        )->fetchAll(PDO::FETCH_ASSOC) as $p) {
            $plans[(int) $p['plan_id']]['pays'][] = ['d' => (string) $p['d'], 'amount' => (float) $p['amount']];
        }

        $today = new \DateTimeImmutable($this->today);
        foreach ($plans as $plan) {
            $o = &$out[$plan['client']];
            $paidCum = 0.0;
            $pi = 0;
            $dueCum = 0.0;
            foreach ($plan['rows'] as $row) {
                $dueCum += $row['amount'];
                // Платежи, которых хватило на эту строку: копим, пока накопленное не покроет её.
                while ($paidCum + Amount::EPS < $dueCum && $pi < count($plan['pays'])) {
                    $paidCum += $plan['pays'][$pi]['amount'];
                    $pi++;
                }
                $due = new \DateTimeImmutable($row['due']);
                if ($paidCum + Amount::EPS >= $dueCum) {
                    $paidOn = new \DateTimeImmutable($plan['pays'][max(0, $pi - 1)]['d'] ?? $row['due']);
                    $late = $paidOn > $due ? (int) $due->diff($paidOn)->days : 0;
                    $o['max_late'] = max($o['max_late'], $late);
                    $o['due_rows']++;
                } elseif (!$plan['cancelled'] && $due < $today) {
                    $o['current_late'] = max($o['current_late'], (int) $due->diff($today)->days);
                    $o['due_rows']++;
                }
            }
            unset($o);
        }
        foreach ($out as &$o) {
            $o['grade'] = self::grade($o['due_rows'], $o['max_late'], $o['current_late']);
        }
        unset($o);
        return $out;
    }

    public static function grade(int $dueRows, int $maxLate, int $currentLate): ?string
    {
        if ($dueRows === 0) {
            return null;
        }
        if ($currentLate > self::D_CURRENT_DAYS) {
            return 'D';
        }
        if ($currentLate > self::GRACE_DAYS || $maxLate > self::B_MAX_DAYS) {
            return 'C';
        }
        if ($maxLate > self::GRACE_DAYS) {
            return 'B';
        }
        return 'A';
    }
}
