<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Barcode;
use PDO;

/**
 * Размеры товара с остатком у каждого (этап 7.17, миграция 021).
 *
 * products.qty_in_stock — общий остаток товара (все размеры), как и до 7.17; product_variants.qty — сколько из
 * общего приходится на этот размер. Правило, которое держит вся эта программа: у товара с размерами
 * СУММА qty вариантов = products.qty_in_stock. Продажа, возврат и приход меняют оба числа в одной транзакции
 * под SELECT … FOR UPDATE (сначала строка товара, потом строка размера — тот же порядок, что у Stock::move),
 * поэтому одновременные действия идут по очереди и ничего не разъезжается.
 *
 * Склад (7.7) остаётся по товару целиком: продать размер можно, если есть и сам размер, и столько в магазине.
 */
final class Variants
{
    public const MAX_NAME = 16;
    public const MAX_QTY = 100000;
    /** Больше размеров у одного товара не бывает (защита от вставки сотни строк из формы). */
    public const MAX_PER_PRODUCT = 40;

    /** Название размера: без запятых и лишних пробелов, не длиннее MAX_NAME. */
    public static function normalizeName(mixed $name): string
    {
        $clean = preg_replace('/[\s,]+/u', ' ', (string) $name) ?? '';
        return mb_substr(trim($clean), 0, self::MAX_NAME);
    }

    /** Размеры товара по порядку ввода: id, name, barcode, qty. */
    public static function listFor(PDO $db, int $productId): array
    {
        $stmt = $db->prepare('SELECT id, product_id, name, barcode, qty FROM product_variants WHERE product_id = :p ORDER BY sort, id');
        $stmt->execute(['p' => $productId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Размеры сразу у многих товаров — для списков («Товары», «Приход», «Продать»): product_id => строки.
     * @param list<int> $productIds
     * @return array<int, list<array<string, mixed>>>
     */
    public static function mapFor(PDO $db, array $productIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        if (!$ids) {
            return [];
        }
        $rows = $db->query('SELECT id, product_id, name, barcode, qty FROM product_variants
                            WHERE product_id IN (' . implode(',', $ids) . ') ORDER BY product_id, sort, id')->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['product_id']][] = $r;
        }
        return $out;
    }

    public static function has(PDO $db, int $productId): bool
    {
        $stmt = $db->prepare('SELECT 1 FROM product_variants WHERE product_id = :p LIMIT 1');
        $stmt->execute(['p' => $productId]);
        return (bool) $stmt->fetchColumn();
    }

    /** Строка «S, M, L» для карточки, списка и наклейки (products.sizes). */
    public static function sizesLine(array $rows): string
    {
        $names = [];
        foreach ($rows as $r) {
            $names[] = (string) $r['name'];
        }
        return mb_substr(implode(', ', $names), 0, 120);
    }

    /** Сканер: размер по своему штрихкоду — только в своём филиале. Вернёт variant_id, product_id и название размера. */
    public static function findByBarcode(PDO $db, string $code, int $branchId): ?array
    {
        if ($code === '') {
            return null;
        }
        $stmt = $db->prepare('SELECT v.id, v.product_id, v.name, v.qty FROM product_variants v
                              JOIN products p ON p.id = v.product_id
                              WHERE v.barcode = :c AND p.branch_id = :b AND p.is_active = 1 LIMIT 1');
        $stmt->execute(['c' => $code, 'b' => $branchId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Размер этого товара под блокировкой строки — для продажи, возврата и прихода. null — не этого товара. */
    public static function lockOne(PDO $db, int $variantId, int $productId): ?array
    {
        $stmt = $db->prepare('SELECT id, name, qty FROM product_variants WHERE id = :id AND product_id = :p FOR UPDATE');
        $stmt->execute(['id' => $variantId, 'p' => $productId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /** Остаток размера без блокировки (проверка до транзакции, подсказки в списках). null — размера нет у товара. */
    public static function qty(PDO $db, int $variantId, int $productId): ?int
    {
        $stmt = $db->prepare('SELECT qty FROM product_variants WHERE id = :id AND product_id = :p');
        $stmt->execute(['id' => $variantId, 'p' => $productId]);
        $qty = $stmt->fetchColumn();
        return $qty === false ? null : (int) $qty;
    }

    /**
     * Изменить остаток размера на $delta (продажа — минус, возврат и приход — плюс). Вызывается только внутри
     * транзакции, после lockOne. В минус не уходит: условие qty + delta >= 0 — вернёт false, и вызывающий всё отменит.
     */
    public static function addQty(PDO $db, int $variantId, int $delta): bool
    {
        $stmt = $db->prepare('UPDATE product_variants SET qty = qty + :d WHERE id = :id AND qty + :d2 >= 0');
        $stmt->execute(['d' => $delta, 'id' => $variantId, 'd2' => $delta]);
        return $stmt->rowCount() === 1;
    }

    /** Сумма размеров товара (должна совпадать с products.qty_in_stock). */
    public static function sum(PDO $db, int $productId): int
    {
        $stmt = $db->prepare('SELECT COALESCE(SUM(qty), 0) FROM product_variants WHERE product_id = :p');
        $stmt->execute(['p' => $productId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Создать размер (или добавить к уже существующему с тем же названием). Общий остаток товара меняет вызывающий.
     * У каждого размера свой внутренний штрихкод «201…» — чтобы сканер находил сразу размер, если бирка на нём.
     *
     * @return int id размера
     */
    public static function create(PDO $db, int $productId, string $name, int $qty, int $sort = 0): int
    {
        $name = self::normalizeName($name);
        $qty = max(0, min(self::MAX_QTY, $qty));
        $stmt = $db->prepare('SELECT id FROM product_variants WHERE product_id = :p AND name = :n');
        $stmt->execute(['p' => $productId, 'n' => $name]);
        $existing = (int) ($stmt->fetchColumn() ?: 0);
        if ($existing > 0) {
            if ($qty > 0) {
                self::addQty($db, $existing, $qty);
            }
            return $existing;
        }
        $db->prepare('INSERT INTO product_variants (product_id, name, qty, sort, created_at) VALUES (:p, :n, :q, :s, NOW())')
           ->execute(['p' => $productId, 'n' => $name, 'q' => $qty, 's' => max(0, min(999, $sort))]);
        $id = (int) $db->lastInsertId();
        $db->prepare('UPDATE product_variants SET barcode = :c WHERE id = :id')
           ->execute(['c' => Barcode::generateForVariant($id), 'id' => $id]);
        return $id;
    }

    /** products.sizes = перечень размеров товара (для списка, карточки и наклейки). */
    public static function refreshSizes(PDO $db, int $productId): void
    {
        $line = self::sizesLine(self::listFor($db, $productId));
        $db->prepare('UPDATE products SET sizes = :s WHERE id = :id')
           ->execute(['s' => $line !== '' ? $line : null, 'id' => $productId]);
    }

    /**
     * Размеры с количеством из формы («Новый товар», «Приход»): size_name[] / size_qty[] → [название => сколько].
     * Размер без количества не считается; порядок ввода сохраняется.
     *
     * @return array<string, int>
     */
    public static function readForm(mixed $names, mixed $counts): array
    {
        if (!is_array($names) || !is_array($counts)) {
            return [];
        }
        $out = [];
        foreach ($names as $i => $name) {
            $name = self::normalizeName($name);
            $n = max(0, min(10000, (int) ($counts[$i] ?? 0)));
            if ($name === '' || $n === 0 || count($out) >= self::MAX_PER_PRODUCT) {
                continue;
            }
            $key = mb_strtoupper($name);
            if (isset($out[$key])) {
                continue;
            }
            $out[$key] = ['name' => $name, 'qty' => $n];
        }
        $list = [];
        foreach ($out as $row) {
            $list[$row['name']] = $row['qty'];
        }
        return $list;
    }
}
