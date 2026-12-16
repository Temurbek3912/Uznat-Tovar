<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Разбор денежных сумм из форм.
 *
 * Раньше везде было `(float) str_replace(' ', '', $_POST[...])` — убирались только ОБЫЧНЫЕ пробелы.
 * Если сумму вставили из показанного на экране текста («1 250 000» с неразрывными пробелами, их ставит
 * toLocaleString('ru-RU')), `(float)` читал только «1» — платёж на 1 сум вместо 1 250 000. Здесь убираются
 * любые пробельные символы (включая неразрывный и узкий неразрывный), запятая считается десятичной точкой,
 * а всё, что не похоже на число, даёт 0 — а не «первую цифру».
 */
final class Money
{
    public static function parse(mixed $raw): float
    {
        if (is_int($raw) || is_float($raw)) {
            return (float) $raw;
        }
        $s = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', (string) $raw);
        $s = str_replace(',', '.', (string) $s);
        if ($s === '' || !preg_match('/^-?\d+(\.\d+)?$/', $s)) {
            return 0.0;
        }
        return (float) $s;
    }
}
