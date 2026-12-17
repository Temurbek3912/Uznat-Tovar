<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Activity;
use App\Core\AppLog;
use App\Core\Barcode;
use App\Core\Csrf;
use App\Core\FormOnce;
use App\Core\Database;
use App\Core\Money;
use App\Core\Upload;
use App\Core\View;
use App\Services\FinanceException;
use App\Services\LabelSettings;
use App\Services\Stock;
use App\Services\Variants;
use PDO;

class ProductController
{
    /** Сортировки списка товаров (этап 7.6). */
    public const SORTS = ['new' => 'p.created_at DESC, p.id DESC', 'name' => 'p.model ASC', 'price' => 'p.sale_price DESC',
        'cheap' => 'p.sale_price ASC', 'stock' => 'p.qty_in_stock ASC, p.model ASC'];

    /**
     * «Товары» (этап 7.6, макет 5): поиск, выпадающие фильтры (категория, остаток, сортировка), вид таблица/плитка,
     * категория цветной меткой, остаток бейджем, кнопки «Изменить» и «Наклейки»; «Новый товар» — панель справа
     * (открыта при ?new=1 или после ошибки). ?loc=warehouse — вкладка «Склад» (товары «дома», до 7.7).
     */
    public function index(): void
    {
        Auth::requireLogin();
        // Старая вкладка «Склад» (?loc=warehouse, до 7.7) — теперь свой экран /products/stock.
        if (($_GET['loc'] ?? '') === 'warehouse') {
            $rest = array_diff_key($_GET, ['loc' => 1]);
            header('Location: /products/stock' . ($rest ? '?' . http_build_query($rest) : ''), true, 302);
            exit;
        }
        $db = Database::connection();
        $q = trim((string) ($_GET['q'] ?? ''));
        $categoryId = (int) ($_GET['cat'] ?? 0);
        $stock = in_array($_GET['stock'] ?? '', ['low', 'out', 'yes'], true) ? $_GET['stock'] : 'all';
        $sort = isset(self::SORTS[$_GET['sort'] ?? '']) ? (string) $_GET['sort'] : 'new';
        // Вид «таблица / плитка» запоминаем в сессии: по умолчанию таблица (этап 3).
        if (in_array($_GET['view'] ?? '', ['table', 'grid'], true)) {
            $_SESSION['products_view'] = $_GET['view'];
        }
        $view = $_SESSION['products_view'] ?? 'table';

        // Все товары (этап 7.7): бейдж и фильтр «остаток» — по магазину (то, что можно продать), склад — подписью.
        $where = 'p.branch_id = :b AND p.is_active = 1';
        $params = ['b' => Auth::branchId()];
        $shopQty = Stock::SHOP_QTY;
        if ($q !== '') {
            $where .= ' AND (p.model LIKE :q1 OR p.barcode LIKE :q2)';
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $params += ['q1' => $like, 'q2' => $like];
        }
        if ($categoryId > 0) {
            $where .= ' AND p.category_id = :cat';
            $params['cat'] = $categoryId;
        }
        if ($stock === 'low') {
            $where .= " AND {$shopQty} > 0 AND {$shopQty} <= p.min_stock_alert";
        } elseif ($stock === 'out') {
            $where .= " AND {$shopQty} <= 0";
        } elseif ($stock === 'yes') {
            $where .= " AND {$shopQty} > 0";
        }

        $stmt = $db->prepare(
            "SELECT p.*, c.name AS category_name, c.color AS category_color, c.icon AS category_icon,
                    " . Stock::WH . " AS wh_qty, {$shopQty} AS shop_qty
             FROM products p
             LEFT JOIN categories c ON c.id = p.category_id
             " . Stock::JOIN . "
             WHERE {$where}
             ORDER BY " . self::SORTS[$sort]
        );
        $stmt->execute($params);
        $products = $stmt->fetchAll();
        // Размеры с остатком (этап 7.17): в списке у товара с размерами видно «S · 2», «M · 3».
        $variants = Variants::mapFor($db, array_map('intval', array_column($products, 'id')));

        $form = $_SESSION['product_form'] ?? null;
        unset($_SESSION['product_form']);
        $canManage = Auth::can('products.manage');

        View::render('products/index', [
            'products'   => $products,
            'variants'   => $variants,
            'state'      => ['q' => $q, 'cat' => $categoryId > 0 ? (string) $categoryId : '', 'stock' => $stock === 'all' ? '' : $stock,
                             'sort' => $sort === 'new' ? '' : $sort],
            'view'       => $view,
            'categories' => self::categoryList($db),
            'drawer'     => $canManage ? ['open' => isset($_GET['new']) || $form !== null, 'old' => $form['old'] ?? [], 'errors' => $form['errors'] ?? []] : null,
        ]);
    }

    /** @return array<int, array{id:int,name:string,color:string,icon:string}> */
    private static function categoryList(PDO $db): array
    {
        $out = [];
        foreach ($db->query('SELECT id, name, color, icon FROM categories ORDER BY name')->fetchAll() as $c) {
            $out[] = ['id' => (int) $c['id'], 'name' => (string) $c['name'], 'color' => (string) $c['color'], 'icon' => (string) ($c['icon'] ?: 'tag')];
        }
        return $out;
    }

    /** Старый адрес формы «Новый товар» — теперь это панель справа на списке. */
    public function create(): void
    {
        Auth::requirePermission('products.manage');
        header('Location: /products?new=1');
        exit;
    }

    /**
     * Новый товар из панели (этап 7.6): фото (файл или камера), название, категория, цена продажи, закупка (только с
     * products.view_cost), размеры с количеством (S·2, M·3 → один товар, остаток 5, размеры «S, M»), штрихкод «создать
     * сам» или «есть на бирке», «сразу напечатать N наклеек». Ошибка — панель открывается снова с введённым.
     */
    public function store(): void
    {
        Auth::requirePermission('products.manage');
        Csrf::requireValid();
        $db = Database::connection();

        $model          = mb_substr(trim((string) ($_POST['model'] ?? '')), 0, 150);
        $categoryId     = (int) ($_POST['category_id'] ?? 0) ?: null;
        // Закупку задаёт только тот, кому её видно (products.view_cost, этап 7.8); остальным — 0, владелец допишет.
        $purchasePrice  = Auth::can('products.view_cost') ? Money::parse($_POST['purchase_price'] ?? '0') : 0.0;
        $salePrice      = Money::parse($_POST['sale_price'] ?? '0');
        // Размеры с количеством (этап 7.17): S·2, M·3 → у товара два размера со своими остатками, общий остаток 5.
        $sizeQty        = Variants::readForm($_POST['size_name'] ?? [], $_POST['size_qty'] ?? []);
        $sizes          = $sizeQty ? mb_substr(implode(', ', array_keys($sizeQty)), 0, 120) : null;
        $qty            = $sizeQty ? array_sum($sizeQty) : max(0, min(100000, (int) ($_POST['qty_in_stock'] ?? 0)));
        $minStock       = max(0, (int) ($_POST['min_stock_alert'] ?? 2));
        $location       = ($_POST['location'] ?? 'shop') === 'warehouse' ? 'warehouse' : 'shop';
        $ownCode        = ($_POST['barcode_mode'] ?? 'auto') === 'tag' ? trim((string) ($_POST['barcode'] ?? '')) : '';
        $print          = isset($_POST['print_labels']) && Auth::can('labels.print');

        $errors = [];
        if ($model === '') {
            $errors[] = t('err.product_name_required');
        }
        if ($salePrice <= 0) {
            $errors[] = t('err.price_positive');
        }
        if ($salePrice > 0 && $purchasePrice > 0 && $salePrice < $purchasePrice) {
            $errors[] = t('err.price_below_cost');
        }
        if ($categoryId !== null) {
            $exists = $db->prepare('SELECT id FROM categories WHERE id = :id');
            $exists->execute(['id' => $categoryId]);
            $categoryId = $exists->fetchColumn() ? $categoryId : null;
        }
        if (($_POST['barcode_mode'] ?? 'auto') === 'tag') {
            $codeError = self::checkOwnBarcode($db, $ownCode, null);
            if ($codeError !== null) {
                $errors[] = $codeError;
            }
        }

        // Фото — только когда остальное в порядке (иначе сжатый файл остался бы без товара). Необязательно.
        $photo = '';
        if (!$errors) {
            [$photoOk, $photoPathOrError] = Upload::image($_FILES['photo'] ?? [], 'products');
            if ($photoOk) {
                $photo = $photoPathOrError;
            } else {
                $errors[] = $photoPathOrError;
            }
        }

        if ($errors) {
            $old = array_intersect_key($_POST, array_flip(['model', 'category_id', 'sale_price', 'purchase_price', 'qty_in_stock',
                'size_name', 'size_qty', 'barcode_mode', 'barcode', 'print_labels', 'location']));
            if (!Auth::can('products.view_cost')) {
                unset($old['purchase_price']);
            }
            $_SESSION['product_form'] = ['old' => $old, 'errors' => $errors];
            header('Location: /products?new=1');
            exit;
        }

        $db->beginTransaction();
        try {
            $stmt = $db->prepare(
                'INSERT INTO products (branch_id, category_id, barcode, model, sizes, purchase_price, sale_price, qty_in_stock, min_stock_alert, location, photo, created_at)
                 VALUES (:branch_id, :category_id, :barcode, :model, :sizes, :purchase_price, :sale_price, :qty, :min_stock, :location, :photo, NOW())'
            );
            $stmt->execute([
                'branch_id'      => Auth::branchId(),
                'category_id'    => $categoryId,
                'barcode'        => $ownCode !== '' ? $ownCode : null,
                'model'          => $model,
                'sizes'          => $sizes,
                'purchase_price' => $purchasePrice,
                'sale_price'     => $salePrice,
                'qty'            => $qty,
                'min_stock'      => $minStock,
                'location'       => $location,
                'photo'          => $photo ?: null,
            ]);
            $productId = (int) $db->lastInsertId();
            // Размеры (этап 7.17): строка на каждый размер со своим остатком; сумма = общий остаток товара.
            $sort = 0;
            foreach ($sizeQty as $name => $n) {
                Variants::create($db, $productId, (string) $name, (int) $n, $sort++);
            }
            // Новый товар «на складе» — весь остаток строкой склада (этап 7.7), в магазине 0.
            if ($location === Stock::WAREHOUSE && $qty > 0) {
                Stock::addToWarehouse($db, $productId, $qty);
            }

            // Нет кода на бирке — программа даёт свой (внутренний EAN-13 «200…»), вручную придумывать не нужно.
            $barcode = $ownCode;
            if ($barcode === '') {
                $barcode = Barcode::generateForProduct($productId);
                $db->prepare('UPDATE products SET barcode = :code WHERE id = :id')->execute(['code' => $barcode, 'id' => $productId]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            Upload::deleteByUrl($photo);
            AppLog::write('Product create failed: ' . $e->getMessage());
            $_SESSION['product_form'] = ['old' => array_intersect_key($_POST, array_flip(['model', 'category_id', 'sale_price', 'qty_in_stock', 'barcode_mode', 'barcode'])),
                'errors' => [t('err.product_save_failed')]];
            header('Location: /products?new=1');
            exit;
        }

        Activity::log('create', 'product', $productId, "model={$model}, barcode={$barcode}, qty={$qty}");
        // Копия в «Узнать товар» (если связка настроена); без фото там товар не заводится — уйдёт, когда фото добавят.
        \App\Services\Uznat::pushQuietly($db, (int) $productId);

        if ($print && $qty > 0) {
            header('Location: /barcodes?pick=' . $productId . '&n=' . min(LabelSettings::MAX_LABELS, $qty));
            exit;
        }
        $_SESSION['flash_success'] = t('gd.created', ['name' => $model]);
        header('Location: /products');
        exit;
    }

    /** Код с бирки: 4–50 букв/цифр/дефисов, не из диапазона кодов программы («200…» из 13 цифр), не занят. */
    private static function checkOwnBarcode(PDO $db, string $code, ?int $exceptId): ?string
    {
        if (!preg_match('/^[0-9A-Za-z\-]{4,50}$/', $code)) {
            return t('gd.err_barcode_format');
        }
        // «200…» — коды товаров, «201…» — коды размеров (этап 7.17): их программа выдаёт сама.
        if (preg_match('/^20[01]\d{10}$/', $code)) {
            return t('gd.err_barcode_internal');
        }
        $stmt = $db->prepare('SELECT id FROM products WHERE barcode = :c' . ($exceptId !== null ? ' AND id <> :id' : ''));
        $stmt->execute(['c' => $code] + ($exceptId !== null ? ['id' => $exceptId] : []));
        if ($stmt->fetchColumn()) {
            return t('gd.err_barcode_taken');
        }
        $v = $db->prepare('SELECT id FROM product_variants WHERE barcode = :c');
        $v->execute(['c' => $code]);
        return $v->fetchColumn() ? t('gd.err_barcode_taken') : null;
    }

    /** Печатная страница со штрихкодом только что созданного (или любого) товара. */
    /**
     * Старый адрес наклейки одного товара (до 7.11): теперь — раздел «Штрихкоды» с этим товаром (302). ?copies=N —
     * столько наклеек (после «Сразу напечатать» и прихода одного товара), без него — по остатку. Чужой товар — 404.
     */
    public function barcodeLabel(int $id): void
    {
        Auth::requirePermission('labels.print');
        $stmt = Database::connection()->prepare('SELECT id FROM products WHERE id = :id AND branch_id = :b');
        $stmt->execute(['id' => $id, 'b' => Auth::branchId()]);
        if (!$stmt->fetch()) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }
        $n = isset($_GET['copies']) ? max(1, min(LabelSettings::MAX_LABELS, (int) $_GET['copies'])) : null;
        header('Location: /barcodes?pick=' . $id . ($n !== null ? '&n=' . $n : ''));
        exit;
    }

    /** JSON-поиск товара по названию или штрихкоду — используется в корзине продажи. */
    public function search(): void
    {
        Auth::requireLogin();
        $q = trim($_GET['q'] ?? '');
        // Плитка категории на «Продать» (этап 7.4): ?cat=ID — только товары этой категории, их больше в списке.
        $cat = (int) ($_GET['cat'] ?? 0);
        header('Content-Type: application/json; charset=utf-8');

        // Этап 7.7: qty_in_stock в ответе — остаток В МАГАЗИНЕ (сколько можно продать), qty_wh — на складе. Товар, который
        // есть только на складе, тоже находится — «Продать» подскажет «перенесите в магазин» (сервер такую продажу отклонит).
        $where = 'p.branch_id = :b AND p.is_active = 1';
        $params = ['b' => Auth::branchId()];
        if ($cat > 0) {
            $where .= ' AND p.category_id = :cat';
            $params['cat'] = $cat;
        }
        $limit = $cat > 0 ? 24 : 8;
        // Сканер и размеры (этап 7.17): если набранное — штрихкод размера, отдаём его товар и говорим,
        // какой именно размер сканировали, — «Продать» добавит сразу этот размер, без выбора плиткой.
        $pickVariant = 0;
        if ($q !== '' && !isset($_GET['ids'])) {
            $v = Variants::findByBarcode(Database::connection(), $q, Auth::branchId());
            if ($v !== null) {
                $pickVariant = (int) $v['id'];
                $q = '';
                $where .= ' AND p.id = :vp';
                $params['vp'] = (int) $v['product_id'];
            }
        }
        if (isset($_GET['ids'])) {
            // Незаконченная корзина (этап 7.13): свежие цены и остатки этих товаров — по номерам, только своего филиала.
            $ids = is_string($_GET['ids']) ? array_filter(array_map('intval', array_slice(explode(',', $_GET['ids']), 0, 200))) : [];
            $where .= ' AND p.id IN (' . implode(',', $ids ?: [0]) . ')';
            $limit = 200;
        } elseif ($q !== '') {
            $where .= ' AND (p.model LIKE :q OR p.barcode LIKE :q2)';
            $params['q'] = '%' . $q . '%';
            $params['q2'] = $q . '%';
        }
        // Пустой запрос — список по алфавиту, чтобы можно было открыть выпадающий список и выбрать товар, ничего не печатая.
        $stmt = Database::connection()->prepare(
            'SELECT p.id, p.model, p.barcode, p.sale_price, GREATEST(' . Stock::SHOP_QTY . ', 0) AS qty_in_stock, ' . Stock::WH . ' AS qty_wh, p.photo
             FROM products p ' . Stock::JOIN . " WHERE {$where} ORDER BY p.model LIMIT {$limit}"
        );
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        // Размеры с остатком — чтобы «Продать» показало плитки размеров и не дало продать размер, которого нет.
        $variants = Variants::mapFor(Database::connection(), array_map('intval', array_column($rows, 'id')));
        foreach ($rows as &$row) {
            $list = $variants[(int) $row['id']] ?? [];
            $row['variants'] = array_map(
                static fn(array $v): array => ['id' => (int) $v['id'], 'name' => (string) $v['name'], 'qty' => (int) $v['qty']],
                $list
            );
            if ($pickVariant > 0) {
                foreach ($row['variants'] as $v) {
                    if ($v['id'] === $pickVariant) {
                        $row['pick_variant'] = $pickVariant;
                    }
                }
            }
        }
        unset($row);
        echo json_encode($rows, JSON_UNESCAPED_UNICODE);
    }

    /**
     * Старая кнопка «В магазин / Домой» (POST /products/{id}/move, до 7.7): работает как раньше «целиком» — если на
     * складе что-то есть, всё со склада в магазин, иначе весь магазин на склад. Через общий Stock::move (журнал, блокировки).
     */
    public function moveLocation(int $id): void
    {
        Auth::requirePermission('stock.move');
        Csrf::requireValid();

        $db = Database::connection();
        $product = $this->findOwnedProduct($db, $id);
        if (!$product) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }

        $wh = Stock::warehouseQty($db, $id);
        $to = $wh > 0 ? Stock::SHOP : Stock::WAREHOUSE;
        $qty = $wh > 0 ? $wh : max(0, (int) $product['qty_in_stock']);
        $back = DebtController::safeRedirect($_POST['redirect'] ?? '', '/products');
        if ($qty <= 0) {
            $_SESSION['flash_error'] = t('err.move_nothing');
            header('Location: ' . $back);
            exit;
        }
        try {
            $res = Stock::move($db, Auth::branchId(), Auth::userId(), [$id => $qty], $to);
        } catch (FinanceException $e) {
            $_SESSION['flash_error'] = $e->message();
            header('Location: ' . $back);
            exit;
        }
        Activity::log('stock_move', 'product', $id, "to={$to}, qty={$qty}, batch={$res['batch']}");
        $_SESSION['flash_success'] = $to === Stock::SHOP
            ? t('flash.moved_to_store')
            : t('flash.moved_to_warehouse');

        // Только адрес внутри сайта (раньше значение из формы шло в Location как есть — открытый редирект).
        header('Location: ' . $back);
        exit;
    }

    public function edit(int $id): void
    {
        Auth::requirePermission('products.manage');
        $db = Database::connection();

        $product = $this->findOwnedProduct($db, $id);
        if (!$product) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }

        $categories = $db->query('SELECT id, name FROM categories ORDER BY name')->fetchAll();
        View::render('products/edit', ['product' => $product, 'categories' => $categories, 'errors' => [],
            'variants' => Variants::listFor($db, $id)]);
    }

    public function update(int $id): void
    {
        Auth::requirePermission('products.manage');
        Csrf::requireValid();

        $db = Database::connection();
        $product = $this->findOwnedProduct($db, $id);
        if (!$product) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }

        $model         = mb_substr(trim((string) ($_POST['model'] ?? '')), 0, 150);
        $categoryId    = (int) ($_POST['category_id'] ?? 0) ?: null;
        // Размеры: у товара с размерами (этап 7.17) строка собирается из самих размеров и руками не правится —
        // иначе подпись разошлась бы с остатками. У товара без размеров — как в 7.6: справочная строка «S, M, L».
        $variants      = Variants::listFor($db, $id);
        $sizes         = $variants
            ? Variants::sizesLine($variants)
            : mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($_POST['sizes'] ?? '')) ?? '', ' ,'), 0, 120);
        // Без права видеть закупку поле не показывается — прежняя закупка остаётся (этап 7.8).
        $purchasePrice = Auth::can('products.view_cost') ? Money::parse($_POST['purchase_price'] ?? '0') : (float) $product['purchase_price'];
        $salePrice     = Money::parse($_POST['sale_price'] ?? '0');
        $minStock      = (int) ($_POST['min_stock_alert'] ?? 2);
        $isActive      = isset($_POST['is_active']) ? 1 : 0;

        $errors = [];
        if ($model === '') {
            $errors[] = t('err.product_name_required');
        }
        if ($salePrice <= 0) {
            $errors[] = t('err.price_positive');
        }

        [$photoOk, $photoPathOrError] = Upload::image($_FILES['photo'] ?? [], 'products');
        if (!$photoOk) {
            $errors[] = $photoPathOrError;
        }

        if ($errors) {
            $categories = $db->query('SELECT id, name FROM categories ORDER BY name')->fetchAll();
            View::render('products/edit', ['product' => array_merge($product, $_POST), 'categories' => $categories,
                'errors' => $errors, 'variants' => $variants]);
            return;
        }

        $photo = $photoPathOrError ?: $product['photo'];

        $db->prepare(
            'UPDATE products SET model=:model, sizes=:sizes, category_id=:cat, purchase_price=:pp, sale_price=:sp,
                min_stock_alert=:min, is_active=:active, photo=:photo WHERE id=:id'
        )->execute([
            'model'  => $model,
            'sizes'  => $sizes !== '' ? $sizes : null,
            'cat'    => $categoryId,
            'pp'     => $purchasePrice,
            'sp'     => $salePrice,
            'min'    => $minStock,
            'active' => $isActive,
            'photo'  => $photo,
            'id'     => $id,
        ]);

        Activity::log('update', 'product', $id, "model={$model}");
        // Копия в «Узнать товар» (если связка настроена): новое фото — только если его загрузили сейчас.
        \App\Services\Uznat::pushQuietly($db, $id, $photoPathOrError !== '');

        header('Location: /products');
        exit;
    }

    /** Старый адрес «Приход» одного товара — теперь общий экран прихода, этот товар уже в списке. */
    public function receive(int $id): void
    {
        Auth::requirePermission('products.receive');
        header('Location: /products/receive?add=' . $id);
        exit;
    }

    /** Старая форма прихода одного товара (POST /products/{id}/receive) — работает как раньше, но через общий журнал. */
    public function receiveStore(int $id): void
    {
        Auth::requirePermission('products.receive');
        Csrf::requireValid();
        FormOnce::redirectIfReplayed();

        $qty = (int) ($_POST['qty'] ?? 0);
        if ($qty <= 0 || $qty > 100000) {
            $_SESSION['flash_error'] = t('err.receive_qty');
            header('Location: /products/receive?add=' . $id);
            exit;
        }
        $cost = Auth::can('products.view_cost') ? trim((string) ($_POST['purchase_price'] ?? '')) : '';
        $receiptId = $this->applyReceipt(
            [$id . ':0' => ['product_id' => $id, 'variant_id' => null, 'qty' => $qty, 'cost' => $cost !== '' ? Money::parse($cost) : null]],
            null,
            Stock::SHOP
        );
        if ($receiptId === null) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }
        $_SESSION['flash_success'] = t('flash.received', ['qty' => $qty]);
        // Раз товар только что приехал — почти всегда нужны наклейки: сразу на печать с нужным количеством копий.
        FormOnce::remember('/barcodes?pick=' . $id . '&n=' . min(LabelSettings::MAX_LABELS, $qty));
        header('Location: /barcodes?pick=' . $id . '&n=' . min(LabelSettings::MAX_LABELS, $qty));
        exit;
    }

    /**
     * «Товары → Приход» (этап 7.6, макет 7): сканер или поиск → строки «было / пришло / станет», закупка за штуку
     * (только с products.view_cost), поставщик из списка прежних, итог, «Провести приход» и «Напечатать наклейки».
     * Строки собирает assets/js/pages/receive.js; ?add=ID — товар уже в списке, ?done=ID — итог проведённого прихода.
     */
    public function receivePage(): void
    {
        Auth::requirePermission('products.receive');
        $db = Database::connection();
        $b = Auth::branchId();
        $canCost = Auth::can('products.view_cost');

        $add = (int) ($_GET['add'] ?? 0);
        $preload = $add > 0 ? self::receiveRows($db, 'p.id = :id', ['id' => $add], 1) : [];

        $suppliers = $db->prepare("SELECT supplier FROM stock_receipts WHERE branch_id = :b AND supplier IS NOT NULL AND supplier <> ''
                                   GROUP BY supplier ORDER BY MAX(created_at) DESC LIMIT 30");
        $suppliers->execute(['b' => $b]);

        $recent = $db->prepare(
            'SELECT r.id, r.supplier, r.location, r.total_qty, r.total_cost, r.created_at, u.full_name AS user_name,
                    (SELECT COUNT(*) FROM stock_receipt_items i WHERE i.receipt_id = r.id) AS line_count
             FROM stock_receipts r LEFT JOIN users u ON u.id = r.user_id
             WHERE r.branch_id = :b ORDER BY r.id DESC LIMIT 8'
        );
        $recent->execute(['b' => $b]);

        View::render('products/receive', [
            'canCost'   => $canCost,
            'canLabel'  => Auth::can('labels.print'),
            'preload'   => $preload,
            'suppliers' => $suppliers->fetchAll(PDO::FETCH_COLUMN),
            'recent'    => $recent->fetchAll(),
            'done'      => (int) ($_GET['done'] ?? 0),
        ]);
    }

    /** GET /products/receive/search?q= — товары для прихода (и «дома», и в магазине); точный штрихкод — первым. */
    public function receiveSearch(): void
    {
        Auth::requirePermission('products.receive');
        header('Content-Type: application/json; charset=utf-8');
        $q = trim((string) ($_GET['q'] ?? ''));
        if ($q === '') {
            echo '[]';
            return;
        }
        $db = Database::connection();
        // Сканер по штрихкоду размера (этап 7.17): отдаём его товар и помечаем, какой размер сканировали.
        $v = Variants::findByBarcode($db, $q, Auth::branchId());
        if ($v !== null) {
            $rows = self::receiveRows($db, 'p.id = :vp', ['vp' => (int) $v['product_id']], 1);
            if ($rows) {
                $rows[0]['pick_variant'] = (int) $v['id'];
                // Чтобы сканер добавил строку сразу, как при точном коде товара.
                $rows[0]['barcode'] = $q;
            }
            echo json_encode($rows, JSON_UNESCAPED_UNICODE);
            return;
        }
        $like = '%' . addcslashes($q, '%_\\') . '%';
        echo json_encode(self::receiveRows($db, '(p.barcode = :exact OR p.model LIKE :q OR p.barcode LIKE :q2)',
            ['exact' => $q, 'q' => $like, 'q2' => $like], 10, $q), JSON_UNESCAPED_UNICODE);
    }

    /** Строки товаров для экрана прихода; закупка — только тому, кому её видно. */
    private static function receiveRows(PDO $db, string $where, array $params, int $limit, string $exact = ''): array
    {
        $stmt = $db->prepare(
            "SELECT p.id, p.model, p.barcode, p.sizes, p.qty_in_stock, p.purchase_price, p.sale_price, p.photo, " . Stock::WH . " AS wh_qty,
                    c.name AS category_name, c.color AS category_color
             FROM products p LEFT JOIN categories c ON c.id = p.category_id " . Stock::JOIN . "
             WHERE p.branch_id = :b AND p.is_active = 1 AND {$where}
             ORDER BY (p.barcode = :ex) DESC, p.model LIMIT {$limit}"
        );
        $stmt->execute($params + ['b' => Auth::branchId(), 'ex' => $exact]);
        $canCost = Auth::can('products.view_cost');
        $found = $stmt->fetchAll();
        // Размеры с остатком (этап 7.17): у товара с размерами приход — строка на каждый размер.
        $variants = Variants::mapFor($db, array_map('intval', array_column($found, 'id')));
        $out = [];
        foreach ($found as $r) {
            $row = ['id' => (int) $r['id'], 'model' => (string) $r['model'], 'barcode' => (string) $r['barcode'], 'sizes' => (string) ($r['sizes'] ?? ''),
                'qty' => (int) $r['qty_in_stock'], 'cat' => (string) ($r['category_name'] ?? ''), 'color' => (string) ($r['category_color'] ?? 'goods'),
                'thumb' => Upload::thumbUrl($r['photo'] ?? ''), 'ini' => View::initials((string) $r['model'], 2), 'wh' => (int) $r['wh_qty'],
                'variants' => array_map(
                    static fn(array $v): array => ['id' => (int) $v['id'], 'name' => (string) $v['name'], 'qty' => (int) $v['qty']],
                    $variants[(int) $r['id']] ?? []
                )];
            if ($canCost) {
                $row['cost'] = (float) $r['purchase_price'];
            }
            $out[] = $row;
        }
        return $out;
    }

    /** POST /products/receive — провести приход: остатки +пришло, закупка (если указана), запись в журнал прихода. */
    public function receiveSubmit(): void
    {
        Auth::requirePermission('products.receive');
        Csrf::requireValid();
        FormOnce::redirectIfReplayed();

        $canCost = Auth::can('products.view_cost');
        $items = [];
        foreach ((array) ($_POST['items'] ?? []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (int) ($row['id'] ?? 0);
            $qty = (int) ($row['qty'] ?? 0);
            if ($id <= 0 || $qty <= 0) {
                continue;
            }
            // Строка на размер (этап 7.17): ключ — товар и размер, поэтому две строки одного товара с разными
            // размерами складываются каждая в свой размер, а не в одну кучу.
            $variantId = (int) ($row['variant_id'] ?? 0);
            $key = $id . ':' . $variantId;
            $cost = $canCost && trim((string) ($row['cost'] ?? '')) !== '' ? Money::parse($row['cost']) : null;
            $items[$key] = ['product_id' => $id, 'variant_id' => $variantId ?: null,
                'qty' => ($items[$key]['qty'] ?? 0) + $qty, 'cost' => $cost ?? ($items[$key]['cost'] ?? null)];
        }
        foreach ($items as $it) {
            if ($it['qty'] > 100000 || ($it['cost'] !== null && $it['cost'] < 0)) {
                $items = [];
                break;
            }
        }
        if (!$items) {
            $_SESSION['flash_error'] = t('rcv.err_empty');
            header('Location: /products/receive');
            exit;
        }
        $supplier = mb_substr(trim(preg_replace('/\s+/u', ' ', (string) ($_POST['supplier'] ?? '')) ?? ''), 0, 120);

        // Куда пришёл товар (этап 7.7): «в магазин» (по умолчанию, как раньше) или «на склад».
        $location = ($_POST['location'] ?? '') === Stock::WAREHOUSE ? Stock::WAREHOUSE : Stock::SHOP;
        $receiptId = $this->applyReceipt($items, $supplier !== '' ? $supplier : null, $location);
        if ($receiptId === null) {
            $_SESSION['flash_error'] = t('rcv.err_failed');
            header('Location: /products/receive');
            exit;
        }
        $total = array_sum(array_column($items, 'qty'));
        $_SESSION['flash_success'] = t($location === Stock::WAREHOUSE ? 'rcv.done_wh' : 'rcv.done', ['n' => $total]);
        $to = isset($_POST['print_labels']) && Auth::can('labels.print')
            ? '/barcodes?receipt=' . $receiptId
            : '/products/receive?done=' . $receiptId;
        FormOnce::remember($to);
        header('Location: ' . $to);
        exit;
    }

    /**
     * Одна транзакция: каждый товар блокируется (FOR UPDATE), остаток +пришло, новая закупка (если указана и > 0),
     * строка журнала «было → стало» (общий остаток). «На склад» (этап 7.7) — пришедшее ещё и строкой склада: общий
     * остаток растёт так же, магазин не меняется. Хотя бы одного товара нет в этом филиале — ничего не проводится (null).
     *
     * Размеры (этап 7.17): строка прихода с variant_id добавляет штуки и этому размеру — под блокировкой его строки,
     * в той же транзакции, поэтому сумма размеров остаётся равной общему остатку товара. Товару С размерами приход
     * без размера не проводится (ничего не проводится вовсе) — иначе сумма размеров разошлась бы с общим остатком.
     * @param array<string, array{product_id:int, variant_id:?int, qty:int, cost:?float}> $items
     */
    private function applyReceipt(array $items, ?string $supplier, string $location): ?int
    {
        $db = Database::connection();
        $db->beginTransaction();
        try {
            $db->prepare('INSERT INTO stock_receipts (branch_id, user_id, supplier, location, created_at) VALUES (:b, :u, :s, :loc, NOW())')
               ->execute(['b' => Auth::branchId(), 'u' => Auth::userId(), 's' => $supplier, 'loc' => $location]);
            $receiptId = (int) $db->lastInsertId();
            $lock = $db->prepare('SELECT id, qty_in_stock, purchase_price FROM products WHERE id = :id AND branch_id = :b FOR UPDATE');
            $totalQty = 0;
            $totalCost = 0.0;
            foreach ($items as $it) {
                $id = (int) $it['product_id'];
                $lock->execute(['id' => $id, 'b' => Auth::branchId()]);
                $p = $lock->fetch();
                if (!$p) {
                    $db->rollBack();
                    return null;
                }
                // Размер: он должен быть у этого товара, а у товара с размерами строка без размера не принимается.
                $variantId = $it['variant_id'] !== null ? (int) $it['variant_id'] : null;
                if ($variantId !== null && Variants::lockOne($db, $variantId, $id) === null) {
                    $db->rollBack();
                    return null;
                }
                if ($variantId === null && Variants::has($db, $id)) {
                    $db->rollBack();
                    return null;
                }
                $cost = $it['cost'] !== null && $it['cost'] > 0 ? round($it['cost'], 2) : null;
                if ($cost !== null) {
                    // Новая закупка — на будущее; себестоимость уже проданного не меняется.
                    $db->prepare('UPDATE products SET qty_in_stock = qty_in_stock + :qty, purchase_price = :pp WHERE id = :id')
                       ->execute(['qty' => $it['qty'], 'pp' => $cost, 'id' => $id]);
                } else {
                    $db->prepare('UPDATE products SET qty_in_stock = qty_in_stock + :qty WHERE id = :id')
                       ->execute(['qty' => $it['qty'], 'id' => $id]);
                }
                if ($variantId !== null) {
                    Variants::addQty($db, $variantId, $it['qty']);
                }
                if ($location === Stock::WAREHOUSE) {
                    Stock::addToWarehouse($db, $id, $it['qty']);
                }
                $unit = $cost ?? (float) $p['purchase_price'];
                $db->prepare('INSERT INTO stock_receipt_items (receipt_id, product_id, variant_id, qty, qty_before, unit_cost)
                              VALUES (:r, :p, :v, :q, :before, :c)')
                   ->execute(['r' => $receiptId, 'p' => $id, 'v' => $variantId, 'q' => $it['qty'], 'before' => (int) $p['qty_in_stock'], 'c' => $unit]);
                $totalQty += $it['qty'];
                $totalCost += $unit * $it['qty'];
            }
            $db->prepare('UPDATE stock_receipts SET total_qty = :q, total_cost = :c WHERE id = :id')
               ->execute(['q' => $totalQty, 'c' => round($totalCost, 2), 'id' => $receiptId]);
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            AppLog::write('Stock receipt failed: ' . $e->getMessage());
            return null;
        }
        foreach ($items as $it) {
            $size = $it['variant_id'] !== null ? ", variant={$it['variant_id']}" : '';
            Activity::log('stock_receive', 'product', (int) $it['product_id'], "qty=+{$it['qty']}, receipt={$receiptId}, to={$location}{$size}");
        }
        Activity::log('create', 'stock_receipt', $receiptId, 'qty=' . $totalQty . ($supplier !== null ? ", supplier={$supplier}" : ''));
        return $receiptId;
    }

    /** GET /products/receive/{id}/labels — наклейки на весь приход: «Штрихкоды» с товарами прихода (этап 7.11, 302). */
    public function receiptLabels(int $id): void
    {
        Auth::requirePermission('labels.print');
        $stmt = Database::connection()->prepare('SELECT r.id FROM stock_receipts r WHERE r.id = :id AND r.branch_id = :b');
        $stmt->execute(['id' => $id, 'b' => Auth::branchId()]);
        if (!$stmt->fetch()) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }
        header('Location: /barcodes?receipt=' . $id);
        exit;
    }

    private function findOwnedProduct(PDO $db, int $id): ?array
    {
        $stmt = $db->prepare('SELECT * FROM products WHERE id = :id AND branch_id = :b');
        $stmt->execute(['id' => $id, 'b' => Auth::branchId()]);
        $product = $stmt->fetch();
        return $product ?: null;
    }
}
