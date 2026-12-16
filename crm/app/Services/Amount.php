<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Денежная арифметика сервисов. В базе суммы — DECIMAL(14,2); в PHP они float, поэтому каждое
 * промежуточное значение округляется до тийина, а сравнения «остаток исчерпан» идут с порогом EPS.
 * (Переход на целые BIGINT-сумы — отдельный пункт плана, см. docs/AUDIT_PLAN.md.)
 */
final class Amount
{
    public const EPS = 0.005;

    public static function round(float $v): float
    {
        return round($v, 2);
    }

    public static function isZero(float $v): bool
    {
        return abs($v) < self::EPS;
    }

    /**
     * Делит сумму на $parts частей целыми сумами; последняя часть забирает остаток округления.
     * 100 000 / 3 → [33 333, 33 333, 33 334]. Если частей больше, чем сумов, — одна часть на всю сумму.
     *
     * @return float[]
     */
    public static function split(float $total, int $parts): array
    {
        $total = self::round($total);
        $parts = max(1, $parts);
        $part = floor($total / $parts);
        if ($part <= 0) {
            return [$total];
        }
        $out = array_fill(0, $parts, (float) $part);
        $out[$parts - 1] = self::round($total - $part * ($parts - 1));
        return $out;
    }
}
