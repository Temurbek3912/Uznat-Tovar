<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/**
 * Два остатка товара: магазин и склад (этап 7.7, миграция 018).
 *
 * products.qty_in_stock — ОБЩИЙ остаток (как раньше: отчёты, стоимость, приход «было / станет» его и считают);
 * product_stock — сколько из общего лежит на складе; в магазине = общий − склад. Продажа и возврат меняют только
 * магазин (qty_in_stock), склад не трогают. Перемещение общий остаток не меняет — двигает только строку склада.
 *
 * Блокировки: и перемещение, и продажа сначала берут строку products (FOR UPDATE / UPDATE), поэтому одновременные
 * продажа и перемещение одного товара идут по очереди и не уводят ни одно место в минус.
 */
final class Stock
{
    public const SHOP = 'shop';
    public const WAREHOUSE = 'warehouse';
    public const MAX_QTY = 100000;

    /** Присоединить остаток склада к выборке из products p (одна строка: ключ product_id + variant_id + location). */
    public const JOIN = "LEFT JOIN product_stock ws ON ws.product_id = p.id AND ws.variant_id = 0 AND ws.location = 'warehouse'";
    /** Остаток на складе в выборке с JOIN. */
    public const WH = 'COALESCE(ws.qty, 0)';
    /** Остаток в магазине в выборке с JOIN. */
    public const SHOP_QTY = '(p.qty_in_stock - COALESCE(ws.qty, 0))';
    /** Остаток в магазине подзапросом — там, где JOIN неудобен (products без алиаса или с алиасом p). */
    public static function shopSql(string $alias = 'products'): string
    {
        return "({$alias}.qty_in_stock - COALESCE((SELECT SUM(ps.qty) FROM product_stock ps WHERE ps.product_id = {$alias}.id), 0))";
    }

    public static function warehouseQty(PDO $db, int $productId, bool $lock = false): int
    {
        $stmt = $db->prepare("SELECT qty FROM product_stock WHERE product_id = :p AND variant_id = 0 AND location = 'warehouse'" . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute(['p' => $productId]);
        return (int) ($stmt->fetchColumn() ?: 0);
    }

    /** Положить на склад (приход «на склад», новый товар «на складе»). Общий остаток меняет вызывающий. */
    public static function addToWarehouse(PDO $db, int $productId, int $qty): void
    {
        $db->prepare("INSERT INTO product_stock (product_id, variant_id, location, qty) VALUES (:p, 0, 'warehouse', :q)
                      ON DUPLICATE KEY UPDATE qty = qty + VALUES(qty)")
           ->execute(['p' => $productId, 'q' => $qty]);
    }

    /**
     * Переместить товары одним нажатием: $to = 'shop' (склад → магазин) или 'warehouse' (магазин → склад).
     * Одна транзакция: товары блокируются по возрастанию id (без взаимных блокировок), затем их строки склада;
     * больше, чем есть в месте «откуда», — FinanceException, ничего не перемещается.
     *
     * @param array<int,int> $items product_id => qty (> 0)
     * @return array{batch:int, qty:int, lines:list<array{id:int, model:string, qty:int, shop_before:int, wh_before:int, shop_after:int, wh_after:int}>}
     */
    public static function move(PDO $db, int $branchId, ?int $userId, array $items, string $to, ?string $note = null): array
    {
        if (!in_array($to, [self::SHOP, self::WAREHOUSE], true)) {
            throw new FinanceException('err.move_direction');
        }
        $clean = [];
        foreach ($items as $id => $qty) {
            $id = (int) $id;
            $qty = (int) $qty;
            if ($id > 0 && $qty > 0) {
                $clean[$id] = ($clean[$id] ?? 0) + $qty;
            }
        }
        if (!$clean) {
            throw new FinanceException('err.move_empty');
        }
        ksort($clean);
        $from = $to === self::SHOP ? self::WAREHOUSE : self::SHOP;

        $own = !$db->inTransaction();
        if ($own) {
            $db->beginTransaction();
        }
        try {
            $lock = $db->prepare('SELECT id, model, qty_in_stock FROM products WHERE id = :id AND branch_id = :b FOR UPDATE');
            $ins = $db->prepare('INSERT INTO stock_moves (batch_id, branch_id, product_id, variant_id, from_loc, to_loc, qty, user_id, note, created_at)
                                 VALUES (:batch, :b, :p, 0, :f, :t, :q, :u, :n, NOW())');
            $batch = 0;
            $total = 0;
            $lines = [];
            foreach ($clean as $id => $qty) {
                if ($qty > self::MAX_QTY) {
                    throw new FinanceException('err.move_empty');
                }
                $lock->execute(['id' => $id, 'b' => $branchId]);
                $p = $lock->fetch(PDO::FETCH_ASSOC);
                if (!$p) {
                    throw new FinanceException('err.sale_product_missing');
                }
                $wh = self::warehouseQty($db, $id, true);
                $shop = max(0, (int) $p['qty_in_stock'] - $wh);
                $have = $to === self::SHOP ? $wh : $shop;
                if ($qty > $have) {
                    throw new FinanceException($to === self::SHOP ? 'err.move_too_much_wh' : 'err.move_too_much_shop',
                        ['model' => $p['model'], 'qty' => $have]);
                }
                if ($to === self::WAREHOUSE) {
                    self::addToWarehouse($db, $id, $qty);
                } else {
                    $db->prepare("UPDATE product_stock SET qty = qty - :q WHERE product_id = :p AND variant_id = 0 AND location = 'warehouse'")
                       ->execute(['q' => $qty, 'p' => $id]);
                }
                $ins->execute(['batch' => $batch ?: null, 'b' => $branchId, 'p' => $id, 'f' => $from, 't' => $to, 'q' => $qty, 'u' => $userId,
                    'n' => $note !== null ? mb_substr($note, 0, 255) : null]);
                if ($batch === 0) {
                    $batch = (int) $db->lastInsertId();
                    $db->prepare('UPDATE stock_moves SET batch_id = id WHERE id = :id')->execute(['id' => $batch]);
                }
                $sign = $to === self::SHOP ? 1 : -1;
                $lines[] = ['id' => $id, 'model' => (string) $p['model'], 'qty' => $qty, 'shop_before' => $shop, 'wh_before' => $wh,
                    'shop_after' => $shop + $sign * $qty, 'wh_after' => $wh - $sign * $qty];
                $total += $qty;
            }
            if ($own) {
                $db->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        return ['batch' => $batch, 'qty' => $total, 'lines' => $lines];
    }
}
