<?php

namespace App\Controllers;

use App\Core\Activity;
use App\Core\Auth;
use App\Core\Barcode;
use App\Core\Brand;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Upload;
use App\Core\View;
use App\Services\LabelSettings;
use PDO;

/**
 * Раздел «Штрихкоды» (этап 7.11, макет 8): массовая печать наклеек.
 *
 * GET  /barcodes            — плитки товаров с галочками и числом наклеек, справа наклейка и «Печать».
 *                             ?pick=1,2[&n=5] — выбранные товары (старый /products/{id}/barcode ведёт сюда),
 *                             ?receipt=ID — товары прихода, ?move=ID — перемещённое со склада (по сколько пришло).
 * GET  /barcodes/print      — печатная страница: p[ID]=N, size, f[] — каждая наклейка своей страницей @page.
 * POST /barcodes/settings   — запомнить размер и что печатать (настройки магазина).
 * POST /barcodes/generate   — создать штрихкоды товарам без кода (право products.manage).
 * Всё — право labels.print и только товары своего филиала.
 */
class BarcodeController
{
    /** Сколько плиток отдаём на экран (фильтры — на месте, без перезагрузки). */
    private const LIST_LIMIT = 2000;

    public function index(): void
    {
        Auth::requirePermission('labels.print');
        $db = Database::connection();
        $b = Auth::branchId();

        // Когда товар «пришёл»: последний приход этого филиала, без приходов — дата создания товара.
        $stmt = $db->prepare(
            "SELECT p.id, p.model, p.barcode, p.sale_price, p.qty_in_stock, p.sizes, p.photo, p.category_id,
                    c.name AS category_name, c.color AS category_color,
                    DATEDIFF(CURDATE(), GREATEST(p.created_at, COALESCE(rr.last_at, p.created_at))) AS age_days
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id
             LEFT JOIN (SELECT i.product_id, MAX(r.created_at) AS last_at FROM stock_receipt_items i
                        JOIN stock_receipts r ON r.id = i.receipt_id WHERE r.branch_id = :b2 GROUP BY i.product_id) rr
                    ON rr.product_id = p.id
             WHERE p.branch_id = :b AND p.is_active = 1
             ORDER BY GREATEST(p.created_at, COALESCE(rr.last_at, p.created_at)) DESC, p.id DESC
             LIMIT " . self::LIST_LIMIT
        );
        $stmt->execute(['b' => $b, 'b2' => $b]);
        $products = $stmt->fetchAll();

        $cats = $db->prepare('SELECT id, name FROM categories ORDER BY name');
        $cats->execute();

        [$preset, $source] = $this->preset($db, $b);

        $items = [];
        foreach ($products as $p) {
            $items[] = [
                'id' => (int) $p['id'],
                'name' => (string) $p['model'],
                'code' => (string) ($p['barcode'] ?? ''),
                'price' => LabelSettings::price($p['sale_price']),
                'qty' => max(0, (int) $p['qty_in_stock']),
                'cat' => (int) ($p['category_id'] ?? 0),
                'catName' => (string) ($p['category_name'] ?? ''),
                'sizes' => (string) ($p['sizes'] ?? ''),
                'age' => (int) $p['age_days'],
            ];
        }

        View::render('barcodes/index', [
            'products' => $products,
            'items' => $items,
            'categories' => $cats->fetchAll(),
            'preset' => $preset,
            'source' => $source,
            'size' => LabelSettings::size(),
            'fields' => LabelSettings::fields(),
            'canGenerate' => Auth::can('products.manage'),
            'thumb' => static fn (?string $photo): ?string => $photo ? Upload::thumbUrl($photo) : null,
        ]);
    }

    /**
     * Что выбрать сразу: ?pick=1,2 (&n=N — столько наклеек, иначе по остатку), ?receipt=ID, ?move=ID — по сколько
     * пришло/перенесли. Чужой филиал и несуществующий номер — ничего не выбрано (и подпись источника не показывается).
     *
     * @return array{0: ?array<int,int|null>, 1: ?string}  [id => число или null (по остатку)], подпись источника
     */
    private function preset(PDO $db, int $b): array
    {
        $rows = [];
        $label = null;
        if (isset($_GET['receipt'])) {
            $id = (int) $_GET['receipt'];
            $st = $db->prepare('SELECT i.product_id, SUM(i.qty) AS qty FROM stock_receipt_items i JOIN stock_receipts r ON r.id = i.receipt_id
                                WHERE r.id = :id AND r.branch_id = :b GROUP BY i.product_id ORDER BY MIN(i.id)');
            $st->execute(['id' => $id, 'b' => $b]);
            $rows = $st->fetchAll(PDO::FETCH_KEY_PAIR);
            $label = t('rcv.labels_title', ['id' => $id]);
        } elseif (isset($_GET['move'])) {
            $id = (int) $_GET['move'];
            $st = $db->prepare('SELECT m.product_id, SUM(m.qty) AS qty FROM stock_moves m JOIN products p ON p.id = m.product_id
                                WHERE m.batch_id = :id AND m.branch_id = :b AND p.branch_id = :b2 GROUP BY m.product_id ORDER BY MIN(m.id)');
            $st->execute(['id' => $id, 'b' => $b, 'b2' => $b]);
            $rows = $st->fetchAll(PDO::FETCH_KEY_PAIR);
            $label = t('st.labels_title', ['id' => $id]);
        } elseif (isset($_GET['pick'])) {
            $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', explode(',', (string) $_GET['pick']))))), 0, 500);
            if ($ids) {
                $in = implode(',', array_fill(0, count($ids), '?'));
                $st = $db->prepare("SELECT id FROM products WHERE branch_id = ? AND is_active = 1 AND id IN ({$in})");
                $st->execute(array_merge([$b], $ids));
                $n = isset($_GET['n']) ? max(1, min(LabelSettings::MAX_LABELS, (int) $_GET['n'])) : null;
                foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $pid) {
                    $rows[(int) $pid] = $n;
                }
            }
        }
        if (!$rows) {
            return [null, null];
        }
        $out = [];
        foreach ($rows as $pid => $qty) {
            $out[(int) $pid] = $qty === null ? null : max(1, min(LabelSettings::MAX_LABELS, (int) $qty));
        }
        return [$out, isset($_GET['pick']) ? null : $label];
    }

    /** GET /barcodes/print — p[ID]=N; size=50x30; f[]=logo&f[]=name… (без size/f — из настроек магазина). */
    public function print(): void
    {
        Auth::requirePermission('labels.print');
        $size = (string) ($_GET['size'] ?? '');
        $size = LabelSettings::validSize($size) ? $size : LabelSettings::size();
        $fields = isset($_GET['f']) && is_array($_GET['f']) ? LabelSettings::cleanFields($_GET['f']) : LabelSettings::fields();

        $want = [];
        foreach ((array) ($_GET['p'] ?? []) as $id => $n) {
            $id = (int) $id;
            $n = (int) $n;
            if ($id > 0 && $n > 0) {
                $want[$id] = min(LabelSettings::MAX_LABELS, $n);
            }
        }
        $want = array_slice($want, 0, LabelSettings::MAX_LABELS, true);

        $labels = [];
        $skipped = 0;
        $cut = false;
        if ($want) {
            $ids = array_keys($want);
            $in = implode(',', array_fill(0, count($ids), '?'));
            $st = Database::connection()->prepare(
                "SELECT p.id, p.model, p.barcode, p.sale_price, p.sizes, c.name AS category_name
                 FROM products p LEFT JOIN categories c ON c.id = p.category_id
                 WHERE p.branch_id = ? AND p.id IN ({$in})"
            );
            $st->execute(array_merge([Auth::branchId()], $ids));
            $found = [];
            foreach ($st->fetchAll() as $r) {
                $found[(int) $r['id']] = $r;
            }
            $left = LabelSettings::MAX_LABELS;
            foreach ($want as $id => $n) {
                $r = $found[$id] ?? null;
                if ($r === null || trim((string) $r['barcode']) === '') {
                    $skipped++;
                    continue;
                }
                $take = min($n, $left);
                $cut = $cut || $take < $n;
                if ($take <= 0) {
                    continue;
                }
                $labels[] = [
                    'id' => $id,
                    'name' => (string) $r['model'],
                    'code' => trim((string) $r['barcode']),
                    'price' => LabelSettings::price($r['sale_price']),
                    'category' => (string) ($r['category_name'] ?? ''),
                    'sizes' => (string) ($r['sizes'] ?? ''),
                    'copies' => $take,
                ];
                $left -= $take;
            }
        }

        View::render('barcodes/print', [
            'labels' => $labels,
            'size' => $size,
            'fields' => $fields,
            'skipped' => $skipped,
            'cut' => $cut,
            'auto' => isset($_GET['go']),
            'logo' => Brand::customLogo(),
            'shop' => Brand::name(),
            'initials' => Brand::initials(),
        ], withLayout: false);
    }

    /** POST /barcodes/settings — размер наклейки и что печатать; ответ JSON (экран сохраняет сам при изменении). */
    public function saveSettings(): void
    {
        Auth::requirePermission('labels.print');
        Csrf::requireValid();
        $size = (string) ($_POST['size'] ?? '');
        $fields = is_array($_POST['f'] ?? null) ? $_POST['f'] : [];
        LabelSettings::save($size, $fields);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => true, 'size' => LabelSettings::size(), 'fields' => LabelSettings::fields()]);
    }

    /**
     * POST /barcodes/generate — создать штрихкоды (Barcode::generateForProduct) товарам своего филиала без кода:
     * ids[] — отмеченным, без ids — всем. Код уже занят другим товаром (вписали вручную) — этот товар пропускается.
     */
    public function generate(): void
    {
        Auth::requirePermission('labels.print');
        Auth::requirePermission('products.manage');
        Csrf::requireValid();
        $db = Database::connection();
        $params = [Auth::branchId()];
        $where = "branch_id = ? AND is_active = 1 AND (barcode IS NULL OR barcode = '')";
        $ids = array_values(array_filter(array_map('intval', (array) ($_POST['ids'] ?? []))));
        if ($ids) {
            $where .= ' AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $params = array_merge($params, $ids);
        }
        $st = $db->prepare("SELECT id FROM products WHERE {$where} ORDER BY id LIMIT 1000");
        $st->execute($params);
        $made = [];
        $failed = 0;
        $upd = $db->prepare("UPDATE products SET barcode = :c WHERE id = :id AND branch_id = :b AND (barcode IS NULL OR barcode = '')");
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $code = Barcode::generateForProduct((int) $id);
            try {
                $upd->execute(['c' => $code, 'id' => (int) $id, 'b' => Auth::branchId()]);
                if ($upd->rowCount() === 1) {
                    $made[] = (int) $id;
                    Activity::log('update', 'product', (int) $id, 'barcode=' . $code . ' (labels)');
                }
            } catch (\PDOException $e) {
                $failed++;   // такой код уже у другого товара (уникальный индекс) — не трогаем
            }
        }
        if ($made) {
            $_SESSION['flash_success'] = t('bc.generated', ['n' => count($made)]);
        }
        if ($failed > 0) {
            $_SESSION['flash_error'] = t('bc.generate_failed', ['n' => $failed]);
        }
        header('Location: /barcodes' . ($made ? '?pick=' . implode(',', $made) : ''));
        exit;
    }
}
