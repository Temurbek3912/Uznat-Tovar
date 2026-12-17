<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Журнал денег (таблица cash_movements): каждое поступление в кассу и каждая выдача из неё.
 * Сумма со знаком: поступление > 0, выдача < 0. Касса одна на филиал (решение владельца, 17.11.2026),
 * поэтому отдельного поля «касса» нет — разрез по филиалу и способу оплаты (нал / карта).
 *
 * Движение само попадает в открытую смену филиала (cash_shifts, этап 4); нет открытой смены — shift_id = NULL.
 *
 * Записи только добавляются: ошибку исправляют встречной записью (kind = 'adjustment'), а не правкой старой.
 */
final class CashLedger
{
    public const KINDS = ['sale', 'down_payment', 'payment', 'refund', 'adjustment', 'cash_in', 'cash_out'];

    public function __construct(private PDO $db)
    {
    }

    /**
     * @param array{sale_id?:int|null,plan_id?:int|null,payment_id?:int|null,return_id?:int|null,user_id?:int|null,note?:string,reason?:string|null,occurred_at?:string} $refs
     */
    public function record(int $branchId, string $kind, string $method, float $amount, array $refs = []): int
    {
        if (!in_array($kind, self::KINDS, true)) {
            throw new \InvalidArgumentException("Unknown cash movement kind: {$kind}");
        }
        $method = $method === 'card' ? 'card' : 'cash';
        $stmt = $this->db->prepare(
            'INSERT INTO cash_movements (branch_id, shift_id, occurred_at, kind, method, amount, sale_id, plan_id, payment_id, return_id, user_id, note, reason)
             VALUES (:b, (SELECT sh.id FROM cash_shifts sh WHERE sh.branch_id = :b2 AND sh.closed_at IS NULL ORDER BY sh.id DESC LIMIT 1),
                     COALESCE(:at, NOW()), :kind, :method, :amount, :sale, :plan, :payment, :ret, :user, :note, :reason)'
        );
        $stmt->execute([
            'b'       => $branchId,
            'b2'      => $branchId,
            'at'      => $refs['occurred_at'] ?? null,
            'kind'    => $kind,
            'method'  => $method,
            'amount'  => Amount::round($amount),
            'sale'    => $refs['sale_id'] ?? null,
            'plan'    => $refs['plan_id'] ?? null,
            'payment' => $refs['payment_id'] ?? null,
            'ret'     => $refs['return_id'] ?? null,
            'user'    => $refs['user_id'] ?? null,
            'note'    => mb_substr((string) ($refs['note'] ?? ''), 0, 255),
            'reason'  => $refs['reason'] ?? null,
        ]);
        return (int) $this->db->lastInsertId();
    }
}
