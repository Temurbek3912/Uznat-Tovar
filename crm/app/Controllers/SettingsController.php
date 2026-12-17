<?php

namespace App\Controllers;

use App\Core\Activity;
use App\Core\AdminBotService;
use App\Core\AppLog;
use App\Core\AppVersion;
use App\Core\Auth;
use App\Core\Bytes;
use App\Core\BotLinks;
use App\Core\BackupGenerator;
use App\Core\ClientBotService;
use App\Core\CloudBackup;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\I18n;
use App\Core\Permissions;
use App\Core\Settings;
use App\Core\TelegramNotifier;
use App\Core\View;
use App\Core\StaffLogin;
use App\Services\ActivityLogService;
use App\Services\BackupService;
use App\Services\FinanceException;
use App\Services\SupportReport;

class SettingsController
{
    public function index(): void
    {
        Auth::requireLogin();
        $db = Database::connection();
        $isOwner = Auth::role() === 'owner';

        $users = [];
        if ($isOwner) {
            $stmt = $db->prepare(
                'SELECT id, full_name, username, phone, role, is_active, last_login_at, telegram_chat_id,
                        password_hash = :nopass AS needs_password, pin_hash IS NOT NULL AS has_pin
                 FROM users WHERE branch_id = :b ORDER BY full_name'
            );
            $stmt->execute(['b' => Auth::branchId(), 'nopass' => BackupService::NO_PASSWORD_HASH]);
            $users = $stmt->fetchAll();
            // Права каждого сотрудника (этап 7.8): отличия от набора роли одним запросом на весь филиал.
            $overrides = [];
            try {
                $perm = $db->prepare('SELECT up.user_id, up.ability, up.allowed FROM user_permissions up JOIN users u ON u.id = up.user_id WHERE u.branch_id = :b');
                $perm->execute(['b' => Auth::branchId()]);
                foreach ($perm->fetchAll() as $row) {
                    if (Permissions::isGrantable((string) $row['ability'])) {
                        $overrides[(int) $row['user_id']][(string) $row['ability']] = (int) $row['allowed'] === 1;
                    }
                }
            } catch (\PDOException) {
                // база ещё без миграции 016 — у всех набор роли
            }
            foreach ($users as &$u) {
                $u['overrides'] = $u['role'] === 'owner' ? [] : ($overrides[(int) $u['id']] ?? []);
                $u['effective'] = $u['role'] === 'owner' ? Permissions::grantable() : Permissions::effective((string) $u['role'], $u['overrides']);
            }
            unset($u);
        }

        $myUser = $db->prepare('SELECT telegram_chat_id, language FROM users WHERE id = :id');
        $myUser->execute(['id' => Auth::userId()]);
        $myTelegram = $myUser->fetch();

        $safety = $isOwner ? BackupGenerator::latestSafetyCopy() : null;
        $restoreReport = $_SESSION['restore_report'] ?? null;
        unset($_SESSION['restore_report']);

        View::render('settings/index', [
            'isOwner'            => $isOwner,
            'users'              => $users,
            // Токены ботов видит только владелец; остальным — лишь «бот подключён или нет».
            'clientBotToken'     => $isOwner ? Settings::get('telegram_client_bot_token', '') : (Settings::get('telegram_client_bot_token') ? '1' : ''),
            'clientBotUser'      => Settings::get('telegram_client_bot_username', ''),
            'staffBotToken'      => $isOwner ? Settings::get('telegram_staff_bot_token', '') : (Settings::get('telegram_staff_bot_token') ? '1' : ''),
            'staffBotUser'       => Settings::get('telegram_staff_bot_username', ''),
            'staffBotLang'       => I18n::normalize(Settings::get('telegram_staff_bot_lang')),
            'linkedClients'      => $this->countLinkedClients(),
            'myTelegramLinked'   => !empty($myTelegram['telegram_chat_id']),
            'myBotLang'          => (string) ($myTelegram['language'] ?? ''),
            'myTelegramLinkUrl'  => BotLinks::staffLink((int) Auth::userId()),
            'cloudBackupFolder'  => CloudBackup::folderPath() ?? '',
            'cloudBackupLastAt'  => CloudBackup::lastBackupAt(),
            'safetyCopyAt'       => $safety ? date('Y-m-d H:i:s', (int) filemtime($safety)) : null,
            'restoreReport'      => $restoreReport,
            'healthLog'          => $isOwner ? AppLog::recentLines(30) : [],
            // Размер данных — из information_schema, а не генерацией полного дампа при каждом открытии страницы.
            'healthDataSize'     => $isOwner ? Bytes::format((new BackupService($db))->databaseSize()) : null,
            'healthAppVersion'   => AppVersion::label(),
            'healthPhpVersion'   => PHP_VERSION,
            'healthCurl'         => function_exists('curl_init'),
            'errors'             => [],
            'creditLimitDefault' => (float) (Settings::get('credit_limit_default') ?? 0),
            'shopInfo'           => \App\Core\ShopInfo::all(),
            'botWorkerAlive'     => TelegramNotifier::workerAlive(),
            'privacyAutoHide'    => \App\Core\Privacy::autoHideMinutes(),
            'privacyPin'         => \App\Core\Privacy::pinRequired(),
        ]);
    }

    /** Вкладка «Магазин» (этап 4): общий лимит долга и т. п. — только владелец. */
    public function saveShop(): void
    {
        Auth::requirePermission('settings.manage');
        Csrf::requireValid();

        // Контакты и реквизиты магазина: кнопка «Магазин» в клиентском боте, шапка договора и печатных форм.
        $changed = [];
        // Свой текст договора (этап 5.2), ru и uz; пусто — текст по умолчанию. Экранируется при печати.
        $contractTexts = [];
        foreach (['ru', 'uz'] as $lang) {
            $key = \App\Core\ContractTemplate::settingKey($lang);
            if (!array_key_exists($key, $_POST)) {
                continue;
            }
            // mb_scrub: битый UTF-8 (не та кодировка в запросе) не должен ронять сохранение ошибкой базы.
            $text = is_string($_POST[$key]) ? trim(str_replace("\r\n", "\n", mb_scrub($_POST[$key], 'UTF-8'))) : '';
            if (mb_strlen($text) > \App\Core\ContractTemplate::MAX_LENGTH) {
                $_SESSION['flash_error'] = t('settings.contract_too_long', ['n' => \App\Core\ContractTemplate::MAX_LENGTH]);
                header('Location: /settings?tab=shop');
                exit;
            }
            $contractTexts[$key] = $text;
        }
        foreach ($contractTexts as $key => $text) {
            if ($text !== (string) Settings::get($key, '')) {
                Settings::set($key, $text !== '' ? $text : null);
                $changed[] = $key;
            }
        }
        foreach (array_keys(\App\Core\ShopInfo::FIELDS) as $key) {
            if (!array_key_exists($key, $_POST)) {
                continue;
            }
            $value = mb_substr(trim((string) $_POST[$key]), 0, 255);
            if ($value !== (string) Settings::get($key, '')) {
                Settings::set($key, $value !== '' ? $value : null);
                $changed[] = $key;
            }
        }
        // Валюта и часовой пояс (этап 6): программа не привязана к Узбекистану.
        if (array_key_exists('currency_label', $_POST)) {
            $cur = mb_substr(trim(preg_replace('/[\x00-\x1F<>]/u', '', (string) $_POST['currency_label'])), 0, 12);
            if ($cur !== (string) Settings::get('currency_label', '')) {
                Settings::set('currency_label', $cur !== '' ? $cur : null);
                $changed[] = 'currency_label';
            }
        }
        if (isset($_POST['timezone']) && is_string($_POST['timezone']) && in_array($_POST['timezone'], \App\Core\Clock::CHOICES, true)
            && $_POST['timezone'] !== \App\Core\Clock::zone()) {
            Settings::set('timezone', $_POST['timezone']);
            $changed[] = 'timezone';
        }
        // Логотип магазина (этап 6): новый файл заменяет старый, галочка «Убрать» возвращает значок программы.
        $oldLogo = (string) Settings::get(\App\Core\Brand::SETTING_LOGO, '');
        $logoFile = $_FILES['shop_logo'] ?? null;
        if (is_array($logoFile) && ($logoFile['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            [$ok, $result] = \App\Core\Upload::logo($logoFile);
            if (!$ok) {
                if ($changed) {
                    Activity::log('update', 'settings', null, implode(',', $changed));
                }
                \App\Services\BrandIcon::sync(); // название могло уже сохраниться
                $_SESSION['flash_error'] = $result;
                header('Location: /settings?tab=shop');
                exit;
            }
            Settings::set(\App\Core\Brand::SETTING_LOGO, $result);
            $changed[] = 'shop_logo';
        } elseif (!empty($_POST['shop_logo_remove']) && $oldLogo !== '') {
            Settings::set(\App\Core\Brand::SETTING_LOGO, null);
            $changed[] = 'shop_logo';
        }
        if (in_array('shop_logo', $changed, true) && ($oldFile = \App\Core\Brand::uploadedFile($oldLogo)) !== null) {
            @unlink($oldFile);
        }
        // Обновлять ли ярлыки Windows названием и значком магазина (этап 7.10; выключатель в форме, по умолчанию — да).
        if (array_key_exists(\App\Services\BrandIcon::SETTING_SHORTCUTS, $_POST)) {
            $on = (string) $_POST[\App\Services\BrandIcon::SETTING_SHORTCUTS] === '1';
            if ($on !== \App\Services\BrandIcon::shortcutsEnabled()) {
                Settings::set(\App\Services\BrandIcon::SETTING_SHORTCUTS, $on ? null : '0');
                $changed[] = \App\Services\BrandIcon::SETTING_SHORTCUTS;
            }
        }
        \App\Core\Brand::reset();
        \App\Core\I18n::resetCurrency();
        // Значок и название для лаунчера Windows (brand\shop.ico, brand\brand.json) — при каждом сохранении: дёшево,
        // и заодно чинит папку, если её удалили.
        \App\Services\BrandIcon::sync();
        if ($changed) {
            Activity::log('update', 'settings', null, implode(',', $changed));
        }

        $limit = max(0.0, \App\Core\Money::parse($_POST['credit_limit_default'] ?? '0'));
        $old = (float) (Settings::get('credit_limit_default') ?? 0);
        Settings::set('credit_limit_default', $limit > 0 ? (string) round($limit, 2) : null);
        if (abs($old - $limit) >= 0.005) {
            Activity::log('update', 'settings', null, 'credit_limit_default=' . $limit);
        }
        $_SESSION['flash_success'] = t('flash.settings_saved');
        header('Location: /settings?tab=shop');
        exit;
    }

    /** Журнал действий — только владельцу (решение владельца), с фильтрами и постраничным выводом. */
    public function activity(): void
    {
        Auth::requirePermission('activity.view');
        $db = Database::connection();

        $str = static fn(string $k): ?string => (is_string($_GET[$k] ?? null) && $_GET[$k] !== '') ? $_GET[$k] : null;
        $filters = [
            'branch_id' => (int) ($_GET['branch'] ?? 0) ?: null,
            'user_id'   => (int) ($_GET['user'] ?? 0) ?: null,
            'action'    => $str('action'),
            'from'      => $str('from'),
            'to'        => $str('to'),
        ];
        $service = new ActivityLogService($db);
        $result = $service->search($filters, (int) ($_GET['page'] ?? 1));

        View::render('settings/activity', [
            'filters'  => $filters,
            'result'   => $result,
            'actions'  => $service->actions(),
            'branches' => $db->query('SELECT id, name FROM branches ORDER BY name')->fetchAll(),
            'staff'    => $db->query('SELECT id, full_name FROM users ORDER BY full_name')->fetchAll(),
        ]);
    }

    private function countLinkedClients(): int
    {
        $stmt = Database::connection()->prepare(
            'SELECT COUNT(*) AS c FROM clients WHERE branch_id = :b AND telegram_chat_id IS NOT NULL'
        );
        $stmt->execute(['b' => Auth::branchId()]);
        return (int) $stmt->fetch()['c'];
    }

    public function saveTelegramClient(): void
    {
        Auth::requireRole(['owner']);
        Csrf::requireValid();

        $token = trim($_POST['telegram_bot_token'] ?? '');
        $username = trim(ltrim($_POST['telegram_bot_username'] ?? '', '@'));

        Settings::set('telegram_client_bot_token', $token ?: null);
        Settings::set('telegram_client_bot_username', $username ?: null);
        Settings::set('telegram_client_update_offset', '0'); // токен мог смениться на другого бота

        Activity::log('update', 'settings', null, 'telegram_client_bot_configured=' . ($token ? '1' : '0'));
        $_SESSION['flash_success'] = $token ? t('flash.client_bot_on') : t('flash.client_bot_off');
        header('Location: /settings');
        exit;
    }

    public function saveTelegramStaff(): void
    {
        Auth::requireRole(['owner']);
        Csrf::requireValid();

        $token = trim($_POST['telegram_bot_token'] ?? '');
        $username = trim(ltrim($_POST['telegram_bot_username'] ?? '', '@'));

        Settings::set('telegram_staff_bot_token', $token ?: null);
        Settings::set('telegram_staff_bot_username', $username ?: null);
        Settings::set('telegram_staff_bot_lang', I18n::normalize($_POST['telegram_bot_lang'] ?? null));
        Settings::set('telegram_staff_update_offset', '0');

        Activity::log('update', 'settings', null, 'telegram_staff_bot_configured=' . ($token ? '1' : '0'));
        $_SESSION['flash_success'] = $token ? t('flash.staff_bot_on') : t('flash.staff_bot_off');
        header('Location: /settings');
        exit;
    }

    /** Сотрудник отвязывает свой Telegram и получает новую ссылку (старая перестаёт работать). */
    public function resetMyTelegram(): void
    {
        Auth::requireLogin();
        Csrf::requireValid();
        BotLinks::rotateStaff((int) Auth::userId());
        Activity::log('user.telegram_reset', 'user', Auth::userId());
        $_SESSION['flash_success'] = t('flash.telegram_reset');
        header('Location: /settings');
        exit;
    }

    public function checkClientBotNow(): void
    {
        Auth::requireRole(['owner']);
        Csrf::requireValid();

        $linked = ClientBotService::pollAndLink();
        $_SESSION['flash_success'] = $linked > 0
            ? t('flash.linked_clients', ['n' => $linked])
            : t('flash.no_new_links');

        header('Location: /settings');
        exit;
    }

    /**
     * Доступно любому сотруднику — язык, на котором бот для персонала пишет
     * лично ему. Пустое/неизвестное значение = «как в настройках магазина» (NULL).
     */
    public function saveMyBotLanguage(): void
    {
        Auth::requireLogin();
        Csrf::requireValid();

        $raw  = $_POST['bot_lang'] ?? '';
        $lang = (is_string($raw) && array_key_exists($raw, I18n::AVAILABLE)) ? $raw : null;

        Database::connection()
            ->prepare('UPDATE users SET language = :lang WHERE id = :id')
            ->execute(['lang' => $lang, 'id' => Auth::userId()]);

        Activity::log('update', 'user', Auth::userId(), 'telegram_lang=' . ($lang ?? 'default'));
        $_SESSION['flash_success'] = t('flash.my_bot_lang_saved');
        header('Location: /settings');
        exit;
    }

    /**
     * Тема оформления («солнце / луна» в шапке) — у каждого пользователя своя, хранится в users.theme (этап 7.1).
     * Только 'light' и 'dark'; всё остальное — светлая. Возвращает туда, откуда нажали (только свой сайт).
     */
    public function saveTheme(): void
    {
        Auth::requireLogin();
        Csrf::requireValid();

        $theme = Auth::normalizeTheme($_POST['theme'] ?? null);
        Database::connection()
            ->prepare('UPDATE users SET theme = :theme WHERE id = :id')
            ->execute(['theme' => $theme, 'id' => Auth::userId()]);
        $_SESSION['theme'] = $theme;

        $back = $_POST['redirect'] ?? '/dashboard';
        if (!is_string($back) || $back === '' || $back[0] !== '/' || str_starts_with($back, '//') || str_contains($back, '\\')) {
            $back = '/dashboard';
        }
        header('Location: ' . $back);
        exit;
    }

    /**
     * «Скрытие сумм» (этап 7.3): через сколько минут суммы прячутся сами (1/2/5, 0 — никогда) и «показывать только
     * по PIN владельца». Что главная открывается скрытой — не настройка (решение владельца). Только владелец.
     */
    public function savePrivacy(): void
    {
        Auth::requirePermission('settings.manage');
        Csrf::requireValid();

        $minutes = \App\Core\Privacy::normalizeAutoHide($_POST['autohide'] ?? null);
        $pin = !empty($_POST['require_pin']) ? '1' : '0';
        $changed = [];
        if ($minutes !== \App\Core\Privacy::autoHideMinutes()) {
            Settings::set('privacy_autohide_minutes', (string) $minutes);
            $changed[] = 'privacy_autohide_minutes=' . $minutes;
        }
        if (($pin === '1') !== \App\Core\Privacy::pinRequired()) {
            Settings::set('privacy_require_pin', $pin);
            $changed[] = 'privacy_require_pin=' . $pin;
        }
        if ($changed) {
            Activity::log('update', 'settings', null, implode(',', $changed));
        }
        $_SESSION['flash_success'] = t('flash.settings_saved');
        header('Location: /settings?tab=privacy');
        exit;
    }

    /** POST /settings/printer — бумага по умолчанию для чеков, отчёта по смене и договора (этап 7.12). */
    public function savePrinter(): void
    {
        Auth::requirePermission('settings.manage');
        Csrf::requireValid();
        $changed = \App\Services\PrintSettings::save(is_array($_POST['paper'] ?? null) ? $_POST['paper'] : []);
        if ($changed) {
            Activity::log('update', 'settings', null, implode(',', $changed));
        }
        $_SESSION['flash_success'] = t('flash.settings_saved');
        header('Location: /settings?tab=printer');
        exit;
    }

    /** POST /settings/labels — размер наклейки и что печатать (те же LabelSettings, что на экране «Штрихкоды»). */
    public function saveLabels(): void
    {
        Auth::requirePermission('labels.print');
        Csrf::requireValid();
        $before = [\App\Services\LabelSettings::size(), \App\Services\LabelSettings::fields()];
        \App\Services\LabelSettings::save((string) ($_POST['size'] ?? ''), is_array($_POST['f'] ?? null) ? $_POST['f'] : []);
        $after = [\App\Services\LabelSettings::size(), \App\Services\LabelSettings::fields()];
        if ($after !== $before) {
            Activity::log('update', 'settings', null, 'label_size=' . $after[0] . ',label_fields=' . implode('+', $after[1]));
        }
        $_SESSION['flash_success'] = t('flash.settings_saved');
        header('Location: /settings?tab=printer');
        exit;
    }

    /**
     * GET /settings/printer/test?kind=receipt|label — тестовая страница «Проверить принтер»: линейка в мм, квадрат
     * 20 × 20 мм, штрихкод, логотип. receipt — чековый принтер (бумага как у чека, выбор внизу), label — наклейка
     * текущего размера (@page по наклейке; право labels.print).
     */
    public function printerTest(): void
    {
        Auth::requireLogin();
        $kind = ($_GET['kind'] ?? '') === 'label' ? 'label' : 'receipt';
        if ($kind === 'label') {
            Auth::requirePermission('labels.print');
        }
        View::render('settings/printer_test', [
            'kind' => $kind,
            'size' => \App\Services\LabelSettings::size(),
            'fields' => \App\Services\LabelSettings::fields(),
            'logo' => \App\Core\Brand::customLogo(),
            'shop' => \App\Core\Brand::name(),
            'initials' => \App\Core\Brand::initials(),
        ], withLayout: false);
    }

    /** Доступно любому сотруднику — проверяет, не подключился ли он сам только что через свою ссылку. */
    public function checkStaffBotNow(): void
    {
        Auth::requireLogin();
        Csrf::requireValid();

        $linked = AdminBotService::pollAndHandle();
        $_SESSION['flash_success'] = $linked > 0
            ? t('flash.linked_staff', ['n' => $linked])
            : t('flash.no_new_links');

        header('Location: /settings');
        exit;
    }

    public function updatePassword(): void
    {
        Auth::requireLogin();
        Csrf::requireValid();

        $current = (string) ($_POST['current_password'] ?? '');
        $new     = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['new_password_confirm'] ?? '');

        $db = Database::connection();
        $stmt = $db->prepare('SELECT * FROM users WHERE id = :id');
        $stmt->execute(['id' => Auth::userId()]);
        $user = $stmt->fetch();

        $errors = [];
        if (!$user || !password_verify($current, $user['password_hash'])) {
            $errors[] = t('err.password_current_wrong');
        }
        if (mb_strlen($new) < Auth::MIN_PASSWORD_LENGTH) {
            $errors[] = t('err.password_too_short', ['n' => Auth::MIN_PASSWORD_LENGTH]);
        }
        if ($new !== $confirm) {
            $errors[] = t('err.password_mismatch');
        }

        if ($errors) {
            $_SESSION['flash_error'] = implode(' ', $errors);
            header('Location: /settings');
            exit;
        }

        $hash = password_hash($new, PASSWORD_DEFAULT);
        $db->prepare('UPDATE users SET password_hash = :hash WHERE id = :id')
           ->execute(['hash' => $hash, 'id' => Auth::userId()]);
        // Этот сеанс остаётся, другие сеансы с прежним паролем (чужой компьютер, телефон) — завершатся.
        Auth::refreshPasswordSignature($hash);
        unset($_SESSION['weak_password']);

        Activity::log('password_change', 'user', Auth::userId());
        $_SESSION['flash_success'] = t('flash.password_changed');
        header('Location: /settings');
        exit;
    }

    public function createUser(): void
    {
        Auth::requireRole(['owner']);
        Csrf::requireValid();

        $fullName = trim($_POST['full_name'] ?? '');
        $username = trim($_POST['username'] ?? '');
        $phone    = trim($_POST['phone'] ?? '');
        $role     = in_array($_POST['role'] ?? '', ['manager', 'cashier'], true) ? $_POST['role'] : 'cashier';
        $password = (string) ($_POST['password'] ?? '');

        $errors = [];
        if ($fullName === '' || $username === '') {
            $errors[] = t('err.staff_name_login_required');
        }
        if ($username !== '' && !preg_match('/^[a-zA-Z0-9_.]{3,50}$/', $username)) {
            $errors[] = t('err.staff_login_format');
        }
        if (mb_strlen($password) < Auth::MIN_PASSWORD_LENGTH) {
            $errors[] = t('err.staff_password_short', ['n' => Auth::MIN_PASSWORD_LENGTH]);
        }

        $db = Database::connection();

        if (!$errors) {
            $exists = $db->prepare('SELECT id FROM users WHERE username = :username');
            $exists->execute(['username' => $username]);
            if ($exists->fetch()) {
                $errors[] = t('err.staff_login_taken');
            }
        }

        if ($errors) {
            $_SESSION['flash_error'] = implode(' ', $errors);
            header('Location: /settings');
            exit;
        }

        $db->prepare(
            'INSERT INTO users (branch_id, full_name, username, phone, password_hash, role, is_active, created_at)
             VALUES (:branch_id, :full_name, :username, :phone, :hash, :role, 1, NOW())'
        )->execute([
            'branch_id' => Auth::branchId(),
            'full_name' => $fullName,
            'username'  => $username,
            'phone'     => $phone,
            'hash'      => password_hash($password, PASSWORD_DEFAULT),
            'role'      => $role,
        ]);

        Activity::log('create', 'user', (int) $db->lastInsertId(), "full_name={$fullName}, role={$role}");
        $_SESSION['flash_success'] = t('flash.staff_added');
        header('Location: /settings');
        exit;
    }

    public function toggleUser(int $id): void
    {
        Auth::requireRole(['owner']);
        Csrf::requireValid();

        if ($id === Auth::userId()) {
            $_SESSION['flash_error'] = t('flash.cannot_disable_self');
            header('Location: /settings');
            exit;
        }

        $db = Database::connection();
        $stmt = $db->prepare('SELECT is_active FROM users WHERE id = :id AND branch_id = :b');
        $stmt->execute(['id' => $id, 'b' => Auth::branchId()]);
        $user = $stmt->fetch();

        if (!$user) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }

        $newState = (int) $user['is_active'] === 1 ? 0 : 1;
        $db->prepare('UPDATE users SET is_active = :a WHERE id = :id')->execute(['a' => $newState, 'id' => $id]);

        Activity::log($newState ? 'user_enable' : 'user_disable', 'user', $id);
        header('Location: /settings');
        exit;
    }

    /**
     * Права сотрудника (этап 7.8, макет 15): владелец выбирает набор (Кассир / Менеджер / Своё) и переключатели.
     * В базу пишутся только отличия от набора роли; права «только владелец» не выдаются даже прямым POST
     * (Permissions::diff их отбрасывает, Permissions::allows их не читает). Себя и другого владельца ограничить нельзя.
     * Действует со следующего запроса сотрудника (Auth сверяет права с базой на каждом запросе). Пишется в журнал.
     */
    public function savePermissions(int $id): void
    {
        Auth::requirePermission('staff.manage');
        Csrf::requireValid();

        $db = Database::connection();
        $stmt = $db->prepare('SELECT id, full_name, role FROM users WHERE id = :id AND branch_id = :b');
        $stmt->execute(['id' => $id, 'b' => Auth::branchId()]);
        $user = $stmt->fetch();
        if (!$user) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }
        $back = '/settings?tab=staff&user=' . $id;
        if ($id === Auth::userId() || $user['role'] === 'owner') {
            $_SESSION['flash_error'] = t('flash.cannot_limit_owner');
            header('Location: ' . $back);
            exit;
        }

        $oldRole = (string) $user['role'];
        $preset = (string) ($_POST['preset'] ?? 'custom');
        // «Своё» — роль не меняется (или та, от которой начали правку: base_role); «Кассир»/«Менеджер» — роль = набор.
        $base = (string) ($_POST['base_role'] ?? '');
        $role = in_array($preset, Permissions::STAFF_ROLES, true) ? $preset
            : (in_array($base, Permissions::STAFF_ROLES, true) ? $base : $oldRole);
        $reset = !empty($_POST['reset']);
        $wanted = $reset ? Permissions::preset($role) : (is_array($_POST['perms'] ?? null) ? array_values(array_filter($_POST['perms'], 'is_string')) : []);

        $changes = Permissions::saveFor($id, $role, $wanted);
        Activity::log('permissions_change', 'user', $id, 'user=' . $user['full_name'] . '; ' . ($changes ? implode(', ', $changes) : '—'));

        $_SESSION['flash_success'] = $reset
            ? t('flash.perms_reset', ['name' => $user['full_name'], 'role' => t('role.' . $role)])
            : t('flash.perms_saved', ['name' => $user['full_name']]);
        header('Location: ' . $back);
        exit;
    }

    /**
     * PIN сотрудника для быстрого входа на этом компьютере (этап 7.13): задать или убрать может только владелец.
     * Владельцу PIN не разрешается. Сам PIN нигде не показывается и в журнал не пишется.
     */
    public function saveUserPin(int $id): void
    {
        Auth::requirePermission('staff.manage');
        Csrf::requireValid();

        $db = Database::connection();
        $stmt = $db->prepare('SELECT id, full_name, role FROM users WHERE id = :id AND branch_id = :b');
        $stmt->execute(['id' => $id, 'b' => Auth::branchId()]);
        $user = $stmt->fetch();
        if (!$user) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }
        $back = '/settings?tab=staff&user=' . $id;
        $remove = !empty($_POST['remove']);
        $pin = is_string($_POST['pin'] ?? null) ? trim($_POST['pin']) : '';
        $error = $user['role'] === 'owner' ? 'err.pin_owner' : ($remove ? null : StaffLogin::pinError($pin));
        if ($error !== null) {
            $_SESSION['flash_error'] = t($error, ['min' => StaffLogin::PIN_MIN, 'max' => StaffLogin::PIN_MAX]);
            header('Location: ' . $back);
            exit;
        }

        StaffLogin::setPin($id, $remove ? null : $pin);
        Activity::log($remove ? 'pin_removed' : 'pin_set', 'user', $id);
        $_SESSION['flash_success'] = t($remove ? 'flash.pin_removed' : 'flash.pin_set', ['name' => $user['full_name']]);
        header('Location: ' . $back);
        exit;
    }

    /**
     * Владелец назначает новый пароль сотруднику напрямую, без необходимости
     * знать его текущий пароль — например, если сотрудник его забыл, или при
     * увольнении/подозрении на утечку. Обычная самостоятельная смена пароля
     * (updatePassword() выше) при этом никуда не делась — сотрудник всё
     * равно может сам сменить свой пароль в любой момент.
     */
    public function resetUserPassword(int $id): void
    {
        Auth::requireRole(['owner']);
        Csrf::requireValid();

        $new     = (string) ($_POST['new_password'] ?? '');
        $confirm = (string) ($_POST['new_password_confirm'] ?? '');

        $errors = [];
        if (mb_strlen($new) < Auth::MIN_PASSWORD_LENGTH) {
            $errors[] = t('err.password_too_short', ['n' => Auth::MIN_PASSWORD_LENGTH]);
        }
        if ($new !== $confirm) {
            $errors[] = t('err.password_mismatch');
        }

        $db = Database::connection();
        $stmt = $db->prepare('SELECT id, full_name FROM users WHERE id = :id AND branch_id = :b');
        $stmt->execute(['id' => $id, 'b' => Auth::branchId()]);
        $user = $stmt->fetch();

        if (!$user) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }

        if ($errors) {
            $_SESSION['flash_error'] = implode(' ', $errors);
            header('Location: /settings');
            exit;
        }

        $db->prepare('UPDATE users SET password_hash = :hash, failed_logins = 0, locked_until = NULL WHERE id = :id')
           ->execute(['hash' => password_hash($new, PASSWORD_DEFAULT), 'id' => $id]);

        Activity::log('password_change', 'user', $id, 'reset_by_owner');
        $_SESSION['flash_success'] = t('flash.staff_password_set', ['name' => $user['full_name']]);
        header('Location: /settings');
        exit;
    }

    /**
     * Резервная копия данных (без структуры — структура уже в database/schema.sql
     * и не меняется при обычной работе). Формируется прямо в PHP, без mysqldump —
     * на обычном хостинге доступ к консольным утилитам может быть закрыт,
     * а этот способ работает всегда и в один клик.
     */
    public function saveCloudBackup(): void
    {
        Auth::requireRole(['owner']);
        Csrf::requireValid();

        $folder = trim($_POST['backup_cloud_folder'] ?? '');
        Settings::set('backup_cloud_folder', $folder ?: null);

        if ($folder === '') {
            Activity::log('update', 'settings', null, 'cloud_backup_disabled');
            $_SESSION['flash_success'] = t('flash.cloud_backup_off');
            header('Location: /settings');
            exit;
        }

        Activity::log('update', 'settings', null, 'cloud_backup_folder_set');

        // Сразу пробуем один раз — чтобы владелец увидел результат немедленно,
        // а не ждал сутки до первой автоматической попытки.
        $result = CloudBackup::runNow();
        $_SESSION[$result['ok'] ? 'flash_success' : 'flash_error'] = $result['message'];

        header('Location: /settings');
        exit;
    }

    public function runCloudBackupNow(): void
    {
        Auth::requireRole(['owner']);
        Csrf::requireValid();

        $result = CloudBackup::runNow();
        $_SESSION[$result['ok'] ? 'flash_success' : 'flash_error'] = $result['message'];

        header('Location: /settings');
        exit;
    }

    public function backup(): void
    {
        Auth::requirePermission('backup.download');

        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="qarz_backup_' . date('Y-m-d_H-i') . '.sql"');

        echo BackupGenerator::generate();

        Activity::log('backup_download', 'system');
        exit;
    }

    /**
     * «Собрать отчёт для поддержки» (после аудита, совет 5): один zip для того, кто помогает с программой.
     * Только владелец (право support.report), только POST с CSRF-токеном — чтобы чужая страница не могла
     * выкачать журналы ссылкой или картинкой. Что внутри и чего внутри нет — в App\Services\SupportReport.
     */
    public function supportReport(): void
    {
        Auth::requirePermission('support.report');
        Csrf::requireValid();

        $zip = SupportReport::build(Database::connection());

        Activity::log('support_report', 'system');

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . SupportReport::filename() . '"');
        header('Content-Length: ' . strlen($zip));
        header('X-Content-Type-Options: nosniff');
        echo $zip;
        exit;
    }

    /**
     * Восстановление из файла: только владелец, с его паролем и галочкой «понимаю». Перед заменой данных
     * текущие сохраняются в storage/backups (страховочная копия) — восстановление можно откатить.
     */
    public function restore(): void
    {
        Auth::requirePermission('backup.restore');
        Csrf::requireValid();
        $this->requireRestoreConfirmation();

        $file = $_FILES['backup_file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            $this->restoreFail(t('restore.no_file'));
        }
        if ((int) $file['size'] > 64 * 1024 * 1024) {
            $this->restoreFail(t('restore.too_big'));
        }
        $this->runRestore((string) file_get_contents($file['tmp_name']), 'file=' . basename((string) $file['name']));
    }

    /** Откат: вернуть данные из последней страховочной копии (сделанной перед прошлым восстановлением). */
    public function rollbackRestore(): void
    {
        Auth::requirePermission('backup.restore');
        Csrf::requireValid();
        $this->requireRestoreConfirmation();

        $path = BackupGenerator::latestSafetyCopy();
        if (!$path) {
            $this->restoreFail(t('restore.no_safety_copy'));
        }
        $this->runRestore((string) file_get_contents($path), 'rollback=' . basename($path), $path);
    }

    private function runRestore(string $content, string $logDetails, ?string $consumedSafetyCopy = null): never
    {
        $service = new BackupService(Database::connection());
        try {
            $service->validate($content);            // до страховочной копии: битый файл ничего не трогает
            $safety = BackupGenerator::saveSafetyCopy();
            $report = $service->restore($content, $this->currentUsername());
            if ($consumedSafetyCopy !== null) {
                @unlink($consumedSafetyCopy);         // откатились к ней — следующий откат вернёт данные до отката
            }
        } catch (FinanceException $e) {
            $this->restoreFail($e->message());
        } catch (\Throwable $e) {
            AppLog::write('Restore failed: ' . $e->getMessage());
            $this->restoreFail(t('restore.failed', ['error' => $e->getMessage()]));
        }

        // id сотрудников могли поменяться — перечитываем свою запись.
        session_regenerate_id(true);
        $_SESSION['user_id']   = (int) $report['user']['id'];
        $_SESSION['branch_id'] = (int) $report['user']['branch_id'];
        $_SESSION['role']      = $report['user']['role'];
        $_SESSION['full_name'] = $report['user']['full_name'];

        Activity::log('backup_restore', 'system', null, $logDetails . '; safety=' . basename($safety));
        $_SESSION['restore_report'] = ['tables' => $report['tables'], 'no_password' => $report['no_password']];
        $_SESSION['flash_success'] = t('restore.done', ['n' => array_sum($report['tables'])]);
        header('Location: /settings?tab=backup');
        exit;
    }

    /** Галочка «понимаю, что данные заменятся» и пароль владельца — без них ничего не делаем. */
    private function requireRestoreConfirmation(): void
    {
        if (empty($_POST['confirm_replace'])) {
            $this->restoreFail(t('restore.need_confirm'));
        }
        $stmt = Database::connection()->prepare('SELECT password_hash FROM users WHERE id = :id');
        $stmt->execute(['id' => Auth::userId()]);
        if (!password_verify((string) ($_POST['password'] ?? ''), (string) $stmt->fetchColumn())) {
            Activity::log('backup_restore_denied', 'system', null, 'bad_password');
            $this->restoreFail(t('err.password_current_wrong'));
        }
    }

    private function currentUsername(): string
    {
        $stmt = Database::connection()->prepare('SELECT username FROM users WHERE id = :id');
        $stmt->execute(['id' => Auth::userId()]);
        return (string) $stmt->fetchColumn();
    }

    private function restoreFail(string $message): never
    {
        $_SESSION['flash_error'] = $message;
        header('Location: /settings?tab=backup');
        exit;
    }
}
