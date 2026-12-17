<?php

namespace App\Controllers;

use App\Core\Activity;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\FormOnce;
use App\Core\View;
use App\Services\FinanceException;
use App\Services\Stock;
use PDO;

/**
 * «Товары → Склад» (этап 7.7, макет 14): что где лежит (два остатка у каждого товара) и перемещение
 * «Склад → Магазин» / «Магазин → Склад». Смотреть может каждый (как «Товары»), перемещать — с правом stock.move.
 */
class StockController
{
    /** Фильтр списка: на складе есть / в магазине кончается, а на складе есть / все товары. */
    public const SHOWS = ['wh', 'low', 'all'];

    public function index(): void
    {
        Auth::requireLogin();
        $db = Database::connection();
        $b = Auth::branchId();
        $q = trim((string) ($_GET['q'] ?? ''));
        $show = in_array($_GET['show'] ?? '', self::SHOWS, true) ? (string) $_GET['show'] : 'wh';
        $canCost = Auth::can('products.view_cost');

        $shop = Stock::SHOP_QTY;
        $wh = Stock::WH;
        // «Кончается в магазине, на складе есть»: в магазине не больше порога «мало» (min_stock_alert), на складе > 0.
        $lowCond = "{$wh} > 0 AND {$shop} <= p.min_stock_alert";

        $k = $db->prepare(
            "SELECT COALESCE(SUM({$wh}), 0) AS wh_qty, COALESCE(SUM({$wh} > 0), 0) AS wh_items,
                    COALESCE(SUM({$wh} * p.purchase_price), 0) AS wh_cost,
                    COALESCE(SUM(GREATEST({$shop}, 0)), 0) AS shop_qty, COALESCE(SUM({$shop} > 0), 0) AS shop_items,
                    COALESCE(SUM({$lowCond}), 0) AS low_items, COUNT(*) AS all_items
             FROM products p " . Stock::JOIN . ' WHERE p.branch_id = :b AND p.is_active = 1'
        );
        $k->execute(['b' => $b]);
        $kpi = array_map('floatval', $k->fetch(PDO::FETCH_ASSOC));

        $where = 'p.branch_id = :b AND p.is_active = 1';
        $params = ['b' => $b];
        if ($show === 'wh') {
            $where .= " AND {$wh} > 0";
        } elseif ($show === 'low') {
            $where .= " AND {$lowCond}";
        }
        if ($q !== '') {
            $where .= ' AND (p.model LIKE :q1 OR p.barcode LIKE :q2)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $params += ['q1' => $like, 'q2' => $like];
        }
        $stmt = $db->prepare(
            "SELECT p.id, p.model, p.sizes, p.barcode, p.photo, p.min_stock_alert, GREATEST({$shop}, 0) AS shop_qty, {$wh} AS wh_qty,
                    c.name AS category_name, c.color AS category_color, c.icon AS category_icon
             FROM products p LEFT JOIN categories c ON c.id = p.category_id " . Stock::JOIN . "
             WHERE {$where}
             ORDER BY ({$lowCond}) DESC, p.model ASC LIMIT 300"
        );
        $stmt->execute($params);

        $recent = $db->prepare(
            'SELECT m.batch_id, MIN(m.from_loc) AS from_loc, MIN(m.to_loc) AS to_loc, SUM(m.qty) AS qty, COUNT(*) AS line_count,
                    MIN(m.created_at) AS created_at, MIN(u.full_name) AS user_name
             FROM stock_moves m LEFT JOIN users u ON u.id = m.user_id
             WHERE m.branch_id = :b GROUP BY m.batch_id ORDER BY m.batch_id DESC LIMIT 8'
        );
        $recent->execute(['b' => $b]);

        View::render('products/stock', [
            'rows'     => $stmt->fetchAll(),
            'kpi'      => $kpi,
            'show'     => $show,
            'q'        => $q,
            'canMove'  => Auth::can('stock.move'),
            'canLabel' => Auth::can('labels.print'),
            'canCost'  => $canCost,
            'recent'   => $recent->fetchAll(),
            'done'     => (int) ($_GET['done'] ?? 0),
            'dir'      => ($_GET['dir'] ?? '') === Stock::WAREHOUSE ? Stock::WAREHOUSE : Stock::SHOP,
        ]);
    }

    /**
     * POST /products/stock/move — переместить отмеченные товары: to = shop (склад → магазин) или warehouse
     * (магазин → склад), items[ID][on] и items[ID][qty]. Одна транзакция (Stock::move): больше, чем есть, — ничего
     * не перемещается и показывается, чего не хватило.
     */
    public function move(): void
    {
        Auth::requirePermission('stock.move');
        Csrf::requireValid();
        FormOnce::redirectIfReplayed();

        $to = ($_POST['to'] ?? '') === Stock::WAREHOUSE ? Stock::WAREHOUSE : Stock::SHOP;
        $back = DebtController::safeRedirect($_POST['redirect'] ?? '', '/products/stock');
        $items = [];
        foreach ((array) ($_POST['items'] ?? []) as $id => $row) {
            if (!is_array($row) || empty($row['on'])) {
                continue;
            }
            $qty = (int) ($row['qty'] ?? 0);
            if ((int) $id > 0 && $qty > 0) {
                $items[(int) $id] = $qty;
            }
        }
        if (!$items) {
            $_SESSION['flash_error'] = t('err.move_empty');
            header('Location: ' . $back);
            exit;
        }
        try {
            $res = Stock::move(Database::connection(), Auth::branchId(), Auth::userId(), $items, $to);
        } catch (FinanceException $e) {
            $_SESSION['flash_error'] = $e->message();
            header('Location: ' . $back);
            exit;
        }
        foreach ($res['lines'] as $l) {
            Activity::log('stock_move', 'product', $l['id'], "to={$to}, qty={$l['qty']}, batch={$res['batch']}");
        }
        $_SESSION['flash_success'] = t($to === Stock::SHOP ? 'st.done_shop' : 'st.done_wh', ['n' => $res['qty']]);
        $sep = str_contains($back, '?') ? '&' : '?';
        $go = isset($_POST['print_labels']) && Auth::can('labels.print')
            ? '/barcodes?move=' . $res['batch']
            : $back . $sep . 'done=' . $res['batch'];
        FormOnce::remember($go);
        header('Location: ' . $go);
        exit;
    }

    /** GET /products/stock/{batch}/labels — наклейки на перемещённое: на каждый товар столько, сколько перемещено. */
    public function labels(int $batch): void
    {
        Auth::requirePermission('labels.print');
        $stmt = Database::connection()->prepare('SELECT m.id FROM stock_moves m WHERE m.batch_id = :id AND m.branch_id = :b LIMIT 1');
        $stmt->execute(['id' => $batch, 'b' => Auth::branchId()]);
        if (!$stmt->fetch()) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }
        header('Location: /barcodes?move=' . $batch);
        exit;
    }
}
