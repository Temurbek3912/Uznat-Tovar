<?php

namespace App\Controllers;

use App\Core\Activity;
use App\Core\AppLog;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\View;

/**
 * Мастер первого запуска: в новой базе нет ни одного сотрудника — владелец сам задаёт себе логин и пароль.
 *
 * Раньше владелец nishonova/543210 создавался прямо в schema.sql, а пароль был написан в README и
 * инструкциях — то есть известен любому, кто их видел. Теперь пароль по умолчанию не существует.
 * Мастер доступен ТОЛЬКО пока в таблице users пусто; как только владелец создан, адрес /setup
 * просто ведёт на вход (повторно «перехватить» программу через него нельзя).
 */
class SetupController
{
    public static function isNeeded(): bool
    {
        return (int) Database::connection()->query('SELECT COUNT(*) FROM users')->fetchColumn() === 0;
    }

    public function show(): void
    {
        if (!self::isNeeded()) {
            header('Location: /login');
            exit;
        }
        $old = $_SESSION['setup_old'] ?? [];
        $errors = $_SESSION['setup_errors'] ?? [];
        unset($_SESSION['setup_old'], $_SESSION['setup_errors']);
        View::render('auth/setup', ['errors' => $errors, 'old' => $old], withLayout: false);
    }

    public function store(): void
    {
        Csrf::requireValid();

        $shopName = mb_substr(trim((string) preg_replace('/[\x00-\x1F]/u', '', (string) ($_POST['shop_name'] ?? ''))), 0, 100);
        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $username = trim((string) ($_POST['username'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $confirm  = (string) ($_POST['password_confirm'] ?? '');
        // Шаг «Ваш магазин» (этап 7.10): телефон и адрес для чека, логотип — по желанию.
        $contacts = [];
        foreach (['shop_phone', 'shop_address'] as $key) {
            $contacts[$key] = mb_substr(trim((string) preg_replace('/[\x00-\x1F]/u', '', (string) ($_POST[$key] ?? ''))), 0, 255);
        }
        // Валюта спрашивается на первом запуске: магазин не в Узбекистане иначе видит «сум» на всех ценах. Проверки
        // те же, что в «Настройки → Магазин» (SettingsController): до 12 знаков, без управляющих символов и угловых скобок.
        // Пусто — остаётся обозначение языка (сум / so'm), как было до этого.
        $currency = mb_substr(trim((string) preg_replace('/[\x00-\x1F<>]/u', '', (string) ($_POST['currency_label'] ?? ''))), 0, 12);
        $old = ['full_name' => $fullName, 'username' => $username, 'shop_name' => $shopName, 'currency_label' => $currency] + $contacts;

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
        } elseif ($password !== $confirm) {
            $errors[] = t('err.setup_password_mismatch');
        }

        if ($errors) {
            $_SESSION['setup_errors'] = $errors;
            $_SESSION['setup_old'] = $old;
            header('Location: /setup');
            exit;
        }

        // Логотип — те же проверки, что в «Настройки → Магазин и логотип» (PNG/JPG/WebP/GIF, перерисовка в PNG, SVG нет).
        $logoUrl = null;
        $logoFile = $_FILES['shop_logo'] ?? null;
        if (is_array($logoFile) && ($logoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            [$ok, $result] = \App\Core\Upload::logo($logoFile);
            if (!$ok) {
                $_SESSION['setup_errors'] = [$result];
                $_SESSION['setup_old'] = $old;
                header('Location: /setup');
                exit;
            }
            $logoUrl = $result;
        }

        $db = Database::connection();
        $db->beginTransaction();
        try {
            // Блокирующее чтение: два одновременных «Создать» не создадут двух владельцев.
            $count = (int) $db->query('SELECT COUNT(*) FROM users FOR UPDATE')->fetchColumn();
            if ($count > 0) {
                $db->rollBack();
                self::dropLogo($logoUrl);
                header('Location: /login');
                exit;
            }

            // Название магазина (white-label, этап 6): в настройки и первому филиалу (у новой базы он безымянный).
            $branchId = (int) $db->query('SELECT id FROM branches ORDER BY id LIMIT 1')->fetchColumn();
            if ($branchId === 0) {
                $db->prepare('INSERT INTO branches (name) VALUES (:n)')->execute(['n' => $shopName]);
                $branchId = (int) $db->lastInsertId();
            } else {
                $db->prepare("UPDATE branches SET name = :n WHERE id = :id AND name IN ('', 'ShopBase', 'Qarz Pro', 'Made in Moda')")
                    ->execute(['n' => $shopName, 'id' => $branchId]);
            }
            $db->prepare(
                'INSERT INTO app_settings (setting_key, setting_value) VALUES (\'shop_name\', :v)
                 ON DUPLICATE KEY UPDATE setting_value = :v2'
            )->execute(['v' => $shopName, 'v2' => $shopName]);
            $setting = $db->prepare(
                'INSERT INTO app_settings (setting_key, setting_value) VALUES (:k, :v)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
            );
            foreach ($contacts as $key => $value) {
                if ($value !== '') {
                    $setting->execute(['k' => $key, 'v' => $value]);
                }
            }
            if ($currency !== '') {
                $setting->execute(['k' => 'currency_label', 'v' => $currency]);
            }
            if ($logoUrl !== null) {
                $setting->execute(['k' => \App\Core\Brand::SETTING_LOGO, 'v' => $logoUrl]);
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
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            AppLog::write('Setup failed: ' . $e->getMessage());
            self::dropLogo($logoUrl);
            $_SESSION['setup_errors'] = [t('err.setup_failed')];
            $_SESSION['setup_old'] = $old;
            header('Location: /setup');
            exit;
        }
        \App\Core\Brand::reset();
        // Значок и название для лаунчера Windows (этап 7.10): ярлыки получат имя магазина уже при следующем запуске.
        \App\Services\BrandIcon::sync();

        // Сразу входим под новым владельцем — тем же путём, что и обычный вход.
        Auth::attempt($username, $password);
        Activity::log('create', 'user', Auth::userId(), 'first-run setup: owner');
        $_SESSION['flash_success'] = t('flash.setup_done');
        header('Location: /dashboard');
        exit;
    }

    /** Загруженный логотип не пригодился (мастер не завершился) — удалить файл. */
    private static function dropLogo(?string $url): void
    {
        if (($file = \App\Core\Brand::uploadedFile($url)) !== null) {
            @unlink($file);
        }
    }
}
