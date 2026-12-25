<?php

namespace App\Controllers;

use App\Core\Activity;
use App\Core\AppLog;
use App\Core\Auth;
use App\Core\Brand;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\Paths;
use App\Core\Upload;
use App\Services\BrandIcon;
use App\Services\Uznat;

/**
 * Связка с «Узнать товар» (app/Services/Uznat.php):
 *   POST /sales/identify-photo   снимок с кассы → номера товаров CRM (JSON), дальше касса берёт их через /products/search?ids=
 *   POST /settings/uznat/sync    выгрузить все товары филиала (владелец, «Настройки → Копии данных»)
 *   GET  /api/uznat/setup-status нужна ли первичная регистрация CRM (сервер-сервер, X-Integration-Token)
 *   POST /api/uznat/setup        единая регистрация: создать магазин и владельца в пустой CRM (X-Integration-Token)
 *   POST /api/uznat/sso-ticket   выдать одноразовый 60-сек билет бесшовного входа в CRM (X-Integration-Token)
 *   GET  /auth/sso?ticket=…      обменять билет на сеанс CRM и открыть /dashboard
 * Секрет связки живёт только на сервере: браузер кассира ходит в CRM, а не в «Узнать товар» напрямую.
 */
class UznatController
{
    private const FRAME_TYPES = [IMAGETYPE_JPEG => 'image/jpeg', IMAGETYPE_PNG => 'image/png', IMAGETYPE_WEBP => 'image/webp'];
    private const SSO_TTL_SECONDS = 60;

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

    // --------------------------------------------------------- единая регистрация и бесшовный вход (SSO)

    private function jsonResponse(int $code, array $payload): void
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function requireIntegrationToken(): bool
    {
        if (!Uznat::enabled()) {
            $this->jsonResponse(503, ['ok' => false, 'code' => 'integration_disabled']);
            return false;
        }
        $given = $_SERVER['HTTP_X_INTEGRATION_TOKEN'] ?? null;
        if (!Uznat::tokenMatches(is_string($given) ? $given : null)) {
            $this->jsonResponse(401, ['ok' => false, 'code' => 'invalid_token']);
            return false;
        }
        return true;
    }

    public function setupStatus(): void
    {
        if (!$this->requireIntegrationToken()) {
            return;
        }
        $this->jsonResponse(200, ['ok' => true, 'setup_needed' => SetupController::isNeeded()]);
    }

    public function provisionSetup(): void
    {
        if (!$this->requireIntegrationToken()) {
            return;
        }
        $clean = static fn (string $raw, int $max): string =>
            mb_substr(trim((string) preg_replace('/[\x00-\x1F]/u', '', $raw)), 0, $max);

        $shopName = $clean((string) ($_POST['shop_name'] ?? ''), 100);
        $fullName = $clean((string) ($_POST['full_name'] ?? ''), 120);
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $contacts = [
            'shop_phone'   => $clean((string) ($_POST['shop_phone'] ?? ''), 255),
            'shop_address' => $clean((string) ($_POST['shop_address'] ?? ''), 255),
        ];
        $currency = mb_substr(trim((string) preg_replace('/[\x00-\x1F<>]/u', '', (string) ($_POST['currency_label'] ?? ''))), 0, 12);

        $errors = [];
        if ($shopName === '') {
            $errors[] = t('err.setup_shop_name');
        }
        if ($fullName === '' || $username === '') {
            $errors[] = t('err.staff_name_login_required');
        }
        if ($username !== '' && !preg_match('/^[a-zA-Z0-9_.]{3,50}$/', $username)) {
            $errors[] = t('err.staff_login_format');
        }
        if (mb_strlen($password) < Auth::MIN_PASSWORD_LENGTH) {
            $errors[] = t('err.staff_password_short', ['n' => Auth::MIN_PASSWORD_LENGTH]);
        }
        if ($errors) {
            $this->jsonResponse(422, ['ok' => false, 'code' => 'validation_error', 'message' => implode(' ', $errors)]);
            return;
        }

        $logoUrl = null;
        $logoFile = $_FILES['shop_logo'] ?? null;
        if (is_array($logoFile) && ($logoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            [$ok, $result] = Upload::logo($logoFile);
            if (!$ok) {
                $this->jsonResponse(422, ['ok' => false, 'code' => 'logo_invalid', 'message' => (string) $result]);
                return;
            }
            $logoUrl = $result;
        }

        $db = Database::connection();
        $db->beginTransaction();
        try {
            $count = (int) $db->query('SELECT COUNT(*) FROM users FOR UPDATE')->fetchColumn();
            if ($count > 0) {
                $db->rollBack();
                if (($file = Brand::uploadedFile($logoUrl)) !== null) {
                    @unlink($file);
                }
                $this->jsonResponse(409, ['ok' => false, 'code' => 'already_configured']);
                return;
            }

            $branchId = (int) $db->query('SELECT id FROM branches ORDER BY id LIMIT 1')->fetchColumn();
            if ($branchId === 0) {
                $db->prepare('INSERT INTO branches (name) VALUES (:n)')->execute(['n' => $shopName]);
                $branchId = (int) $db->lastInsertId();
            } else {
                $db->prepare("UPDATE branches SET name = :n WHERE id = :id AND name IN ('', 'ShopBase', 'Qarz Pro', 'Made in Moda')")
                    ->execute(['n' => $shopName, 'id' => $branchId]);
            }

            $setting = $db->prepare(
                'INSERT INTO app_settings (setting_key, setting_value) VALUES (:k, :v)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
            );
            $setting->execute(['k' => 'shop_name', 'v' => $shopName]);
            foreach ($contacts as $key => $value) {
                if ($value !== '') {
                    $setting->execute(['k' => $key, 'v' => $value]);
                }
            }
            if ($currency !== '') {
                $setting->execute(['k' => 'currency_label', 'v' => $currency]);
            }
            if ($logoUrl !== null) {
                $setting->execute(['k' => Brand::SETTING_LOGO, 'v' => $logoUrl]);
            }

            $db->prepare(
                "INSERT INTO users (branch_id, full_name, username, phone, password_hash, role, is_active, created_at)
                 VALUES (:branch_id, :full_name, :username, '', :hash, 'owner', 1, NOW())"
            )->execute([
                'branch_id' => $branchId,
                'full_name' => $fullName,
                'username'  => $username,
                'hash'      => password_hash($password, PASSWORD_DEFAULT),
            ]);
            $userId = (int) $db->lastInsertId();
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            AppLog::write('Uznat unified setup failed: ' . $e->getMessage());
            if (($file = Brand::uploadedFile($logoUrl)) !== null) {
                @unlink($file);
            }
            $this->jsonResponse(500, ['ok' => false, 'code' => 'setup_failed']);
            return;
        }

        Brand::reset();
        BrandIcon::sync();
        Activity::logAs($userId, 'create', 'user', $userId, 'unified setup from uznat');
        $this->jsonResponse(201, ['ok' => true, 'username' => $username]);
    }

    private static function ssoDir(): string
    {
        $dir = Paths::storage() . '/run/sso';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir;
    }

    private static function pruneSsoTickets(string $dir): void
    {
        $now = time();
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            if (@filemtime($file) < $now - self::SSO_TTL_SECONDS * 2) {
                @unlink($file);
            }
        }
    }

    public function issueSsoTicket(): void
    {
        if (!$this->requireIntegrationToken()) {
            return;
        }
        $username = trim((string) ($_POST['username'] ?? ''));
        $isOwner = in_array(strtolower(trim((string) ($_POST['is_owner'] ?? ''))), ['1', 'true', 'yes'], true);

        $db = Database::connection();
        $user = null;
        if ($username !== '') {
            $stmt = $db->prepare('SELECT id, username FROM users WHERE username = :u AND is_active = 1 LIMIT 1');
            $stmt->execute(['u' => $username]);
            $user = $stmt->fetch() ?: null;
        }
        if ($user === null && $isOwner) {
            $stmt = $db->query("SELECT id, username FROM users WHERE role = 'owner' AND is_active = 1 ORDER BY id LIMIT 1");
            $user = $stmt->fetch() ?: null;
        }
        if ($user === null) {
            $this->jsonResponse(404, ['ok' => false, 'code' => 'user_not_found']);
            return;
        }

        $ticket = bin2hex(random_bytes(32));
        $hash = hash('sha256', $ticket);
        $dir = self::ssoDir();
        self::pruneSsoTickets($dir);
        $payload = json_encode(['user_id' => (int) $user['id'], 'exp' => time() + self::SSO_TTL_SECONDS]);
        if (@file_put_contents($dir . '/' . $hash . '.json', (string) $payload, LOCK_EX) === false) {
            $this->jsonResponse(500, ['ok' => false, 'code' => 'ticket_store_failed']);
            return;
        }

        $this->jsonResponse(200, ['ok' => true, 'ticket' => $ticket, 'expires_in' => self::SSO_TTL_SECONDS]);
    }

    public function consumeSso(): void
    {
        if (!Uznat::enabled()) {
            header('Location: /login');
            exit;
        }
        $ticket = is_string($_GET['ticket'] ?? null) ? trim($_GET['ticket']) : '';
        if (!preg_match('/^[a-f0-9]{64}$/', $ticket)) {
            header('Location: /login');
            exit;
        }
        $file = self::ssoDir() . '/' . hash('sha256', $ticket) . '.json';
        if (!is_file($file)) {
            header('Location: /login');
            exit;
        }
        $raw = @file_get_contents($file);
        @unlink($file); // одноразовый билет гасится сразу
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || (int) ($data['exp'] ?? 0) < time() || (int) ($data['user_id'] ?? 0) <= 0) {
            header('Location: /login');
            exit;
        }
        if (!Auth::loginUserById((int) $data['user_id'], 'sso')) {
            header('Location: /login');
            exit;
        }
        header('Location: /dashboard');
        exit;
    }
}
