<?php

declare(strict_types=1);

namespace App\Services;

use PDO;

/** Оформление продажи: чек, списание со склада, рассрочка с графиком, деньги в журнал. */
final class SaleService
{
    public function __construct(private PDO $db, private ?DebtService $debts = null)
    {
        $this->debts ??= new DebtService($db);
    }

    /**
     * @param array{
     *   branch_id:int, user_id:int, client_id:?int, cart:array, months:int, down_payment:float,
     *   cash_method:string, can_change_price:bool, can_exceed_limit?:bool, default_credit_limit?:?float
     * } $in
     *   cart — строки из формы: product_id, quantity, unit_price (необязательно), payment_method ('cash'|'installment').
     *          variant_id — размер (этап 7.17): у товара с размерами обязателен, у остальных не нужен.
     *   can_change_price — можно ли продать не по цене из карточки товара (кассиру нельзя — решение владельца).
     *   can_exceed_limit — можно ли продать в долг сверх лимита клиента (кассиру нельзя); default_credit_limit — общий лимит.
     *
     * @return array{sale_id:int, receipt:string, total:float, profit:float, type:string, credit:float, plan_id:?int,
     *               price_changes: array<int, array{product_id:int, model:string, from:float, to:float}>,
     *               over_limit: ?array{limit:float, debt_after:float}}
     * @throws FinanceException
     */
    public function create(array $in): array
    {
        $branchId    = (int) $in['branch_id'];
        $userId      = (int) $in['user_id'];
        $clientId    = $in['client_id'] ? (int) $in['client_id'] : null;
        $months      = max(1, min(255, (int) $in['months']));
        $downPayment = Amount::round(max(0.0, (float) $in['down_payment']));
        $cashMethod  = ($in['cash_method'] ?? 'cash') === 'card' ? 'card' : 'cash';
        $cart        = is_array($in['cart'] ?? null) ? $in['cart'] : [];

        if (!$cart) {
            throw new FinanceException('err.sale_empty');
        }
        // Клиент — только из своего филиала (раньше id из формы не проверялся: чужой или удалённый клиент
        // давал сбой базы или долг на клиента другого филиала).
        if ($clientId !== null) {
            $c = $this->db->prepare('SELECT 1 FROM clients WHERE id = :id AND branch_id = :b');
            $c->execute(['id' => $clientId, 'b' => $branchId]);
            if (!$c->fetchColumn()) {
                throw new FinanceException('err.sale_client_missing');
            }
        }

        $lines = [];
        $priceChanges = [];
        $productStmt = $this->db->prepare('SELECT * FROM products WHERE id = :id AND branch_id = :b AND is_active = 1');
        foreach ($cart as $line) {
            $productId = (int) ($line['product_id'] ?? 0);
            $qty = (int) ($line['quantity'] ?? 0);
            if ($productId <= 0 || $qty <= 0) {
                continue;
            }
            $productStmt->execute(['id' => $productId, 'b' => $branchId]);
            $product = $productStmt->fetch(PDO::FETCH_ASSOC);
            if (!$product) {
                throw new FinanceException('err.sale_product_missing');
            }
            // Продать можно только то, что в магазине (этап 7.7): в магазине = общий остаток − склад.
            $wh = Stock::warehouseQty($this->db, $productId);
            $shop = max(0, (int) $product['qty_in_stock'] - $wh);
            if ($qty > $shop) {
                if ($wh > 0) {
                    throw new FinanceException('err.sale_in_warehouse', ['model' => $product['model'], 'qty' => $shop, 'wh' => $wh]);
                }
                throw new FinanceException('err.sale_insufficient_stock', ['model' => $product['model'], 'qty' => $shop]);
            }

            // Размер (этап 7.17): у товара с размерами продаётся конкретный размер, и остаток меняется у него.
            // Без размеров всё как раньше — variant_id остаётся NULL.
            $variantId = (int) ($line['variant_id'] ?? 0) ?: null;
            $variantName = null;
            if (Variants::has($this->db, $productId)) {
                if ($variantId === null) {
                    throw new FinanceException('err.sale_variant_required', ['model' => $product['model']]);
                }
                $variant = null;
                foreach (Variants::listFor($this->db, $productId) as $v) {
                    if ((int) $v['id'] === $variantId) {
                        $variant = $v;
                    }
                }
                if ($variant === null) {
                    throw new FinanceException('err.sale_variant_missing', ['model' => $product['model']]);
                }
                $variantName = (string) $variant['name'];
                $vQty = (int) $variant['qty'];
                if ($qty > $vQty) {
                    throw new FinanceException('err.sale_variant_short', ['model' => $product['model'], 'size' => $variantName, 'qty' => $vQty]);
                }
            } else {
                // Размер прислали товару без размеров — просто не записываем его (чек остаётся как раньше).
                $variantId = null;
            }

            $listPrice = (float) $product['sale_price'];
            $unitPrice = isset($line['unit_price']) ? Amount::round((float) $line['unit_price']) : $listPrice;
            if ($unitPrice < 0) {
                $unitPrice = $listPrice;
            }
            if (abs($unitPrice - $listPrice) >= Amount::EPS) {
                if (empty($in['can_change_price'])) {
                    throw new FinanceException('err.sale_price_locked', ['model' => $product['model']]);
                }
                $priceChanges[] = ['product_id' => $productId, 'model' => (string) $product['model'], 'from' => $listPrice, 'to' => $unitPrice];
            }

            $lines[] = [
                'product'        => $product,
                'variant_id'     => $variantId,
                'variant_name'   => $variantName,
                'quantity'       => $qty,
                'unit_price'     => $unitPrice,
                // Себестоимость — всегда из базы, не из браузера.
                'unit_cost'      => (float) $product['purchase_price'],
                'payment_method' => ($line['payment_method'] ?? '') === 'installment' ? 'installment' : 'cash',
            ];
        }
        if (!$lines) {
            throw new FinanceException('err.sale_empty');
        }

        $cashTotal = 0.0;
        $creditTotal = 0.0;
        $profit = 0.0;
        foreach ($lines as $l) {
            $lineTotal = Amount::round($l['unit_price'] * $l['quantity']);
            $profit += ($l['unit_price'] - $l['unit_cost']) * $l['quantity'];
            if ($l['payment_method'] === 'installment') {
                $creditTotal += $lineTotal;
            } else {
                $cashTotal += $lineTotal;
            }
        }
        $cashTotal = Amount::round($cashTotal);
        $creditTotal = Amount::round($creditTotal);
        $total = Amount::round($cashTotal + $creditTotal);
        $profit = Amount::round($profit);

        if ($creditTotal > 0 && !$clientId) {
            throw new FinanceException('err.sale_credit_needs_client');
        }
        if ($creditTotal > 0 && $downPayment > $creditTotal + Amount::EPS) {
            throw new FinanceException('err.sale_down_payment_too_big');
        }
        if ($creditTotal <= 0) {
            $downPayment = 0.0;
        }

        $saleType = $creditTotal > 0 ? ($cashTotal > 0 ? 'mixed' : 'installment') : 'cash';
        $cash = new CashLedger($this->db);

        $this->db->beginTransaction();
        try {
            // Лимит долга (этап 4.2): кассиру сверх лимита нельзя, менеджеру и владельцу можно — продажа помечается.
            // Проверка внутри транзакции под блокировкой строки клиента (этап 5.5): две одновременные продажи в долг
            // одному клиенту идут по очереди, и вторая видит долг первой — вместе лимит не обойти.
            $overLimit = null;
            if ($creditTotal > 0 && $clientId) {
                $lock = $this->db->prepare('SELECT id FROM clients WHERE id = :id FOR UPDATE');
                $lock->execute(['id' => $clientId]);
                $risk = new ClientRisk($this->db);
                $default = isset($in['default_credit_limit']) && $in['default_credit_limit'] !== null ? (float) $in['default_credit_limit'] : null;
                $limit = $risk->limitFor($clientId, $default);
                if ($limit !== null) {
                    $debtAfter = Amount::round($risk->debt($clientId) + $creditTotal - $downPayment);
                    if ($debtAfter > $limit + Amount::EPS) {
                        if (empty($in['can_exceed_limit'])) {
                            throw new FinanceException('err.sale_over_limit', [
                                'limit' => number_format($limit, 0, '.', ' '),
                                'debt'  => number_format($debtAfter, 0, '.', ' '),
                            ]);
                        }
                        $overLimit = ['limit' => $limit, 'debt_after' => $debtAfter];
                    }
                }
            }

            $this->db->prepare(
                "INSERT INTO sales (branch_id, client_id, user_id, receipt_number, sale_type, total_amount, profit_amount, cash_payment_method, status, created_at)
                 VALUES (:b, :client, :user, :receipt, :type, :total, :profit, :method, 'completed', NOW())"
            )->execute([
                'b' => $branchId, 'client' => $clientId, 'user' => $userId, 'receipt' => 'TMP-' . bin2hex(random_bytes(6)),
                'type' => $saleType, 'total' => $total, 'profit' => $profit, 'method' => $cashMethod,
            ]);
            $saleId = (int) $this->db->lastInsertId();
            $receipt = 'MM-' . str_pad((string) $saleId, 5, '0', STR_PAD_LEFT);
            $this->db->prepare('UPDATE sales SET receipt_number = :r WHERE id = :id')->execute(['r' => $receipt, 'id' => $saleId]);

            $itemStmt = $this->db->prepare(
                'INSERT INTO sale_items (sale_id, product_id, variant_id, quantity, unit_price, unit_cost, line_total, payment_method)
                 VALUES (:sale, :product, :variant, :qty, :price, :cost, :total, :method)'
            );
            // Остаток магазина — под блокировкой строки товара (тот же порядок, что у перемещения Stock::move):
            // одновременные продажа и перемещение одного товара идут по очереди.
            $stockLock = $this->db->prepare('SELECT qty_in_stock FROM products WHERE id = :id FOR UPDATE');
            $stockStmt = $this->db->prepare('UPDATE products SET qty_in_stock = qty_in_stock - :qty WHERE id = :id AND qty_in_stock >= :qty2');
            foreach ($lines as $l) {
                $itemStmt->execute([
                    'sale' => $saleId, 'product' => $l['product']['id'], 'variant' => $l['variant_id'], 'qty' => $l['quantity'],
                    'price' => $l['unit_price'], 'cost' => $l['unit_cost'],
                    'total' => Amount::round($l['unit_price'] * $l['quantity']), 'method' => $l['payment_method'],
                ]);
                $stockLock->execute(['id' => $l['product']['id']]);
                $shopNow = (int) $stockLock->fetchColumn() - Stock::warehouseQty($this->db, (int) $l['product']['id'], true);
                $stockLock->closeCursor();
                $rows = 0;
                if ($shopNow >= $l['quantity']) {
                    $stockStmt->execute(['qty' => $l['quantity'], 'id' => $l['product']['id'], 'qty2' => $l['quantity']]);
                    $rows = $stockStmt->rowCount();
                }
                if ($rows === 0) {
                    // Кто-то другой успел продать этот же товар первым — отменяем всё.
                    throw new FinanceException('err.sale_sold_out', ['model' => $l['product']['model']]);
                }
                // Размер (этап 7.17): остаток размера под блокировкой его строки, в той же транзакции и после
                // блокировки товара — сумма размеров остаётся равной общему остатку. Не хватило (кто-то успел
                // продать этот же размер) — весь чек отменяется.
                if ($l['variant_id'] !== null) {
                    $v = Variants::lockOne($this->db, $l['variant_id'], (int) $l['product']['id']);
                    if ($v === null || (int) $v['qty'] < $l['quantity'] || !Variants::addQty($this->db, $l['variant_id'], -$l['quantity'])) {
                        throw new FinanceException('err.sale_variant_sold_out', [
                            'model' => $l['product']['model'], 'size' => (string) $l['variant_name'],
                        ]);
                    }
                }
            }

            if ($cashTotal > 0) {
                $cash->record($branchId, 'sale', $cashMethod, $cashTotal, ['sale_id' => $saleId, 'user_id' => $userId]);
            }

            $planId = null;
            if ($creditTotal > 0) {
                $this->db->prepare(
                    "INSERT INTO installment_plans (sale_id, client_id, total_amount, down_payment, months, monthly_amount, start_date, status, created_at)
                     VALUES (:sale, :client, :total, :down, :months, 0, CURDATE(), 'active', NOW())"
                )->execute(['sale' => $saleId, 'client' => $clientId, 'total' => $creditTotal, 'down' => $downPayment, 'months' => $months]);
                $planId = (int) $this->db->lastInsertId();

                if ($downPayment > 0) {
                    // Первый взнос — обычная строка книги плана и поступление в кассу.
                    $this->db->prepare(
                        "INSERT INTO installment_payments (plan_id, kind, amount, payment_method, paid_at, received_by, note)
                         VALUES (:plan, 'down_payment', :amount, :method, NOW(), :user, '')"
                    )->execute(['plan' => $planId, 'amount' => $downPayment, 'method' => $cashMethod, 'user' => $userId]);
                    $paymentId = (int) $this->db->lastInsertId();
                    $cash->record($branchId, 'down_payment', $cashMethod, $downPayment, [
                        'sale_id' => $saleId, 'plan_id' => $planId, 'payment_id' => $paymentId, 'user_id' => $userId,
                    ]);
                }

                // График и статус: если первым взносом покрыт весь долг — план сразу «погашен».
                $this->debts->rebuildSchedule($planId);
            }

            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return [
            'sale_id' => $saleId, 'receipt' => $receipt, 'total' => $total, 'profit' => $profit, 'type' => $saleType,
            'credit' => $creditTotal, 'plan_id' => $planId, 'price_changes' => $priceChanges, 'over_limit' => $overLimit,
        ];
    }
}
