<?php

namespace App\Controllers;

use App\Core\Activity;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Database;
use App\Services\Uznat;

/**
 * Связка с «Узнать товар» (app/Services/Uznat.php):
 *   POST /sales/identify-photo   снимок с кассы → номера товаров CRM (JSON), дальше касса берёт их через /products/search?ids=
 *   POST /settings/uznat/sync    выгрузить все товары филиала (владелец, «Настройки → Копии данных»)
 * Секрет связки живёт только на сервере: браузер кассира ходит в CRM, а не в «Узнать товар» напрямую.
 */
class UznatController
{
    private const FRAME_TYPES = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];

    public function identifyPhoto(): void
    {
        Auth::requirePermission('sales.create');
        header('Content-Type: application/json; charset=utf-8');
        if (!Csrf::verify($_POST['_csrf'] ?? '')) {
            http_response_code(419);
            echo json_encode(['status' => 'error', 'reason' => 'csrf']);
            return;
        }
        if (!Uznat::enabled()) {
            http_response_code(503);
            echo json_encode(['status' => 'error', 'reason' => 'disabled']);
            return;
        }
        $file = $_FILES['photo'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || (int) $file['size'] <= 0
            || (int) $file['size'] > Uznat::MAX_FRAME) {
            http_response_code(422);
            echo json_encode(['status' => 'error', 'reason' => 'photo']);
            return;
        }
        // Тип — по содержимому, а не по имени файла (как в App\Core\Upload); кадр не сохраняется на диск CRM.
        $info = @getimagesize($file['tmp_name']);
        if ($info === false || !isset(self::FRAME_TYPES[$info[2]])) {
            http_response_code(422);
            echo json_encode(['status' => 'error', 'reason' => 'photo']);
            return;
        }
        $result = Uznat::identify((string) file_get_contents($file['tmp_name']), self::FRAME_TYPES[$info[2]]);
        // Отдаём только товары своего филиала, которые продаются (тот же фильтр, что у /products/search).
        $ids = $result['ids'];
        if ($ids) {
            $in = implode(',', array_map('intval', $ids));
            $stmt = Database::connection()->prepare("SELECT id FROM products WHERE branch_id = :b AND is_active = 1 AND id IN ({$in})");
            $stmt->execute(['b' => Auth::branchId()]);
            $own = array_map('intval', array_column($stmt->fetchAll(), 'id'));
            $ids = array_values(array_filter($ids, static fn(int $i): bool => in_array($i, $own, true)));
            if (!$ids && in_array($result['status'], ['matched', 'uncertain'], true)) {
                $result['status'] = 'unknown';
            }
        }
        echo json_encode(['status' => $result['status'], 'ids' => $ids]);
    }

    public function syncAll(): void
    {
        Auth::requirePermission('products.manage');
        Csrf::requireValid();
        if (!Uznat::enabled()) {
            $_SESSION['flash_error'] = t('uznat.off');
            header('Location: /settings?tab=backup');
            exit;
        }
        @set_time_limit(0);                       // сотни товаров с фото — это минуты
        $sum = Uznat::pushAll(Database::connection(), Auth::branchId());
        Activity::log('sync', 'uznat', 0, "sent={$sum['sent']}, queued={$sum['queued']}, failed={$sum['failed']}");
        $message = t('uznat.sync_done', array_diff_key($sum, ['errors' => 1]));
        if ($sum['errors']) {
            $message .= ' ' . t('uznat.sync_errors') . ' ' . implode('; ', array_slice($sum['errors'], 0, 5));
        }
        $_SESSION[$sum['failed'] ? 'flash_error' : 'flash_success'] = $message;
        header('Location: /settings?tab=backup');
        exit;
    }
}
