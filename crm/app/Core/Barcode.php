<?php

namespace App\Core;

/**
 * Генератор кодов товара.
 *
 * Использует диапазон 200-299 в начале кода — по стандарту GS1 эти префиксы
 * зарезервированы под внутреннее использование магазина (не пересекаются
 * с настоящими штрихкодами производителей), поэтому сгенерированный код
 * гарантированно уникален и при этом читается обычным сканером штрихкодов
 * как настоящий EAN-13.
 *
 * Формат: 2 00 XXXXXXXXX C
 *          |  |     |      └ контрольная цифра (стандартная формула EAN-13)
 *          |  |     └ ID товара, дополненный нулями слева (9 цифр)
 *          |  └ внутренний код магазина (пока всегда 00, можно расширить под филиалы)
 *          └ префикс "внутреннее использование" (2)
 */
class Barcode
{
    public static function generateForProduct(int $productId): string
    {
        $base = '200' . str_pad((string) $productId, 9, '0', STR_PAD_LEFT);
        $check = self::checksum($base);
        return $base . $check;
    }

    /**
     * Код размера товара (этап 7.17): тот же внутренний диапазон, но с префиксом «201», чтобы код размера
     * никогда не совпал с кодом товара («200…»). Нужен, чтобы сканер находил сразу размер, если бирка на нём.
     */
    public static function generateForVariant(int $variantId): string
    {
        $base = '201' . str_pad((string) $variantId, 9, '0', STR_PAD_LEFT);
        return $base . self::checksum($base);
    }

    private static function checksum(string $code12): string
    {
        $sum = 0;
        for ($i = 0; $i < 12; $i++) {
            $digit = (int) $code12[$i];
            // Нечётные позиции (считая с 1) весят x1, чётные — x3.
            $sum += ($i % 2 === 0) ? $digit : $digit * 3;
        }
        $check = (10 - ($sum % 10)) % 10;
        return (string) $check;
    }
}
