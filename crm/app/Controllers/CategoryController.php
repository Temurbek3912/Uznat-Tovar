<?php

namespace App\Controllers;

use App\Core\Activity;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Upload;
use App\Core\View;

/**
 * Категории (этап 7.6, макет 6): плитки с цветом и фото или значком, окно «Новая категория» (название, 7 цветов,
 * «Фото / Значок», «быстрая кнопка в Продать»). Создавать и менять — право products.manage. Удалить — только пустую.
 */
class CategoryController
{
    /** Семь цветов разделов (ключ = токен цвета в app.css). */
    public const COLORS = ['reports', 'clients', 'sell', 'cash', 'goods', 'bad', 'codes'];
    /** Значки категорий (App\Core\Icon). */
    public const ICONS = ['dress', 'shirt', 'jeans', 'jacket', 'shoe', 'bag', 'gem', 'tag'];

    public function index(): void
    {
        Auth::requirePermission('products.manage');
        $db = Database::connection();

        $stmt = $db->prepare(
            'SELECT c.id, c.name, c.color, c.icon, c.photo, c.quick, COUNT(p.id) AS product_count,
                    COALESCE(SUM(GREATEST(p.qty_in_stock, 0)), 0) AS qty
             FROM categories c
             LEFT JOIN products p ON p.category_id = c.id AND p.branch_id = :b AND p.is_active = 1
             GROUP BY c.id, c.name, c.color, c.icon, c.photo, c.quick
             ORDER BY c.name'
        );
        $stmt->execute(['b' => Auth::branchId()]);

        View::render('categories/index', ['categories' => $stmt->fetchAll(), 'errors' => []]);
    }

    public function store(): void
    {
        Auth::requirePermission('products.manage');
        Csrf::requireValid();

        [$fields, $error] = self::readForm(null);
        if ($error !== null) {
            self::back(null, $error);
        }

        $db = Database::connection();
        if (self::findByName($fields['name']) !== null) {
            Upload::deleteByUrl($fields['photo']); // только что сжатое фото больше не нужно
            self::back(null, t('err.category_exists'));
        }
        $db->prepare('INSERT INTO categories (name, color, icon, photo, quick) VALUES (:name, :color, :icon, :photo, :quick)')
           ->execute($fields);
        Activity::log('create', 'category', (int) $db->lastInsertId(), "name={$fields['name']}");
        $_SESSION['flash_success'] = t('cat.created', ['name' => $fields['name']]);

        self::back(null, null);
    }

    /**
     * POST /categories/quick — «+ новая категория» прямо из панели «Новый товар» (JSON). Цвет по кругу, значок «ярлык»;
     * та же категория уже есть — 409 и она же (как /clients/quick). Право products.manage, CSRF.
     */
    public function quickStore(): void
    {
        Auth::requirePermission('products.manage');
        Csrf::requireValid();
        header('Content-Type: application/json; charset=utf-8');

        $name = self::cleanName($_POST['name'] ?? '');
        if ($name === '') {
            http_response_code(422);
            echo json_encode(['error' => t('err.category_name_required')], JSON_UNESCAPED_UNICODE);
            return;
        }
        $existing = self::findByName($name);
        if ($existing !== null) {
            http_response_code(409);
            echo json_encode(['error' => t('err.category_exists'), 'category' => $existing], JSON_UNESCAPED_UNICODE);
            return;
        }
        $db = Database::connection();
        $count = (int) $db->query('SELECT COUNT(*) FROM categories')->fetchColumn();
        $color = in_array($_POST['color'] ?? '', self::COLORS, true) ? $_POST['color'] : self::COLORS[$count % count(self::COLORS)];
        $db->prepare("INSERT INTO categories (name, color, icon, quick) VALUES (:name, :color, 'tag', 1)")
           ->execute(['name' => $name, 'color' => $color]);
        $id = (int) $db->lastInsertId();
        Activity::log('create', 'category', $id, "name={$name}");
        echo json_encode(['category' => ['id' => $id, 'name' => $name, 'color' => $color, 'icon' => 'tag']], JSON_UNESCAPED_UNICODE);
    }

    public function update(int $id): void
    {
        Auth::requirePermission('products.manage');
        Csrf::requireValid();

        $db = Database::connection();
        $stmt = $db->prepare('SELECT * FROM categories WHERE id = :id');
        $stmt->execute(['id' => $id]);
        $category = $stmt->fetch();
        if (!$category) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }

        [$fields, $error] = self::readForm($category);
        if ($error !== null) {
            self::back($id, $error);
        }
        $same = self::findByName($fields['name']);
        if ($same !== null && (int) $same['id'] !== $id) {
            if ($fields['photo'] !== $category['photo']) {
                Upload::deleteByUrl($fields['photo']);
            }
            self::back($id, t('err.category_exists'));
        }

        $db->prepare('UPDATE categories SET name = :name, color = :color, icon = :icon, photo = :photo, quick = :quick WHERE id = :id')
           ->execute($fields + ['id' => $id]);
        if (!empty($category['photo']) && $category['photo'] !== $fields['photo']) {
            Upload::deleteByUrl($category['photo']);
        }
        Activity::log('update', 'category', $id, "name={$fields['name']}");
        $_SESSION['flash_success'] = t('cat.saved', ['name' => $fields['name']]);

        self::back(null, null);
    }

    /** Удалить можно только пустую категорию — иначе у товаров "оторвётся" категория молча. */
    public function delete(int $id): void
    {
        Auth::requirePermission('products.manage');
        Csrf::requireValid();

        $db = Database::connection();
        $count = $db->prepare('SELECT COUNT(*) AS c FROM products WHERE category_id = :id');
        $count->execute(['id' => $id]);

        if ((int) $count->fetch()['c'] > 0) {
            $_SESSION['flash_error'] = t('err.category_has_products');
            header('Location: /products/categories');
            exit;
        }

        $photo = $db->prepare('SELECT photo FROM categories WHERE id = :id');
        $photo->execute(['id' => $id]);
        $url = $photo->fetchColumn();
        $db->prepare('DELETE FROM categories WHERE id = :id')->execute(['id' => $id]);
        if ($url) {
            Upload::deleteByUrl((string) $url);
        }
        Activity::log('delete', 'category', $id);
        $_SESSION['flash_success'] = t('cat.deleted');

        header('Location: /products/categories');
        exit;
    }

    /**
     * Поля формы категории. Фото — только в режиме «Фото»: новый файл (сжатие Upload::image, 1000 px) или прежнее фото;
     * в режиме «Значок» фото снимается.
     * @return array{0: array, 1: ?string}
     */
    private static function readForm(?array $current): array
    {
        $name = self::cleanName($_POST['name'] ?? '');
        if ($name === '') {
            return [[], $current === null ? t('err.category_name_required') : t('err.category_name_empty')];
        }
        $color = in_array($_POST['color'] ?? '', self::COLORS, true) ? $_POST['color'] : ($current['color'] ?? 'goods');
        $icon = in_array($_POST['icon'] ?? '', self::ICONS, true) ? $_POST['icon'] : ($current['icon'] ?? 'tag');
        $mode = ($_POST['look'] ?? 'icon') === 'photo' ? 'photo' : 'icon';
        $photo = null;
        if ($mode === 'photo') {
            [$ok, $pathOrError] = Upload::image($_FILES['photo'] ?? [], 'categories');
            if (!$ok) {
                return [[], $pathOrError];
            }
            $photo = $pathOrError !== '' ? $pathOrError : ($current['photo'] ?? null);
            if ($photo === null) {
                return [[], t('cat.photo_needed')];
            }
        }
        return [['name' => $name, 'color' => $color, 'icon' => $icon, 'photo' => $photo, 'quick' => isset($_POST['quick']) ? 1 : 0], null];
    }

    private static function cleanName(mixed $raw): string
    {
        return mb_substr(trim(preg_replace('/\s+/u', ' ', (string) $raw) ?? ''), 0, 100);
    }

    private static function findByName(string $name): ?array
    {
        $stmt = Database::connection()->prepare('SELECT id, name, color, icon FROM categories WHERE name = :name');
        $stmt->execute(['name' => $name]);
        $row = $stmt->fetch();
        return $row ? ['id' => (int) $row['id'], 'name' => $row['name'], 'color' => $row['color'], 'icon' => $row['icon']] : null;
    }

    /** Назад на «Категории»; с ошибкой — окно этой категории (или новой) откроется снова. */
    private static function back(?int $id, ?string $error): never
    {
        if ($error !== null) {
            $_SESSION['flash_error'] = $error;
        }
        header('Location: /products/categories' . ($error !== null ? '?open=' . ($id ?? 'new') : ''));
        exit;
    }
}
