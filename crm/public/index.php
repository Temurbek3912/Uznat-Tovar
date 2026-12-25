<?php

use App\Controllers\AuthController;
use App\Controllers\BarcodeController;
use App\Controllers\BroadcastController;
use App\Controllers\CashController;
use App\Controllers\CategoryController;
use App\Controllers\ClientController;
use App\Controllers\DashboardController;
use App\Controllers\DebtController;
use App\Controllers\DevController;
use App\Controllers\DeviceController;
use App\Controllers\ProductController;
use App\Controllers\ReportController;
use App\Controllers\ReturnController;
use App\Controllers\SaleController;
use App\Controllers\SettingsController;
use App\Controllers\SetupController;
use App\Controllers\StockController;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\DeviceGate;
use App\Core\I18n;
use App\Core\Router;

require dirname(__DIR__) . '/app/autoload.php';
require dirname(__DIR__) . '/app/helpers.php';

error_reporting(E_ALL);
ini_set('display_errors', '0'); // ошибки пишутся в лог сервера, не показываются посетителю

// Заголовки безопасности. Строгий CSP: скрипты — только файлы с нашего сайта (script-src 'self'), без встроенных
// <script> и обработчиков on*= (данные страниц — в <script type="application/json">, см. View::data), без плагинов.
// Плюс: нельзя встроить программу в чужую страницу (кликджекинг), нельзя подменить адрес форм, браузер не «угадывает»
// тип файлов, камера — только у нас. Стили пока не ограничены: в шаблонах много style="…" (этап 3 — редизайн).
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
header("Content-Security-Policy: script-src 'self'; object-src 'none'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
header('Permissions-Policy: camera=(self), microphone=(), geolocation=()');

// Этап 7.14: по сети — только разрешённые устройства. До сеанса и маршрутов: чужое устройство не доходит даже до входа.
// Сервер-сервер запросы из «Узнать товар» (/api/uznat/*) с верным X-Integration-Token пропускаем (в Docker они идут по внутренней сети).
$__reqPath = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '');
if (!str_starts_with($__reqPath, '/api/uznat/') || !\App\Services\Uznat::tokenMatches($_SERVER['HTTP_X_INTEGRATION_TOKEN'] ?? null)) {
    DeviceGate::enforce();
}

Auth::start();
I18n::init();

$router = new Router();

// -- Язык интерфейса -------------------------------------------------------
$router->post('/lang/{code}', function (string $code) {
    Csrf::requireValid();
    I18n::setLang($code);
    $back = $_POST['redirect'] ?? ($_SERVER['HTTP_REFERER'] ?? '/dashboard');
    // Разрешаем редирект только на свой же сайт — защита от open redirect
    // через подделанный заголовок Referer/поле формы.
    if (!is_string($back) || $back === '' || $back[0] !== '/' || str_starts_with($back, '//')) {
        $back = '/dashboard';
    }
    header('Location: ' . $back);
    exit;
});

// -- Manifest с названием и значком магазина (white-label, этап 6) — без входа, как и страница входа ----------
$router->get('/manifest.json', function () {
    header('Content-Type: application/manifest+json; charset=utf-8');
    header('Cache-Control: no-cache');
    echo json_encode(\App\Core\Brand::manifest(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
});

// -- Квадрат с инициалами магазина (этап 7.10): логотип, пока свой не загружен. Без входа — нужен на странице входа.
$router->get('/brand/mark.svg', function () {
    header('Content-Type: image/svg+xml; charset=utf-8');
    header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=86400');
    echo \App\Core\Brand::markSvg();
});

// -- Мастер первого запуска (только пока в базе нет ни одного сотрудника) ----
$setup = new SetupController();
$router->get('/setup', [$setup, 'show']);
$router->post('/setup', [$setup, 'store']);

// -- Объединённый режим с «Узнать товар»: единая регистрация и бесшовный переход (SSO) ----
$uznat = new \App\Controllers\UznatController();
$router->get('/api/uznat/setup-status', [$uznat, 'setupStatus']);
$router->post('/api/uznat/setup', [$uznat, 'provisionSetup']);
$router->post('/api/uznat/sso-ticket', [$uznat, 'issueSsoTicket']);
$router->get('/auth/sso', [$uznat, 'consumeSso']);

// -- Авторизация -------------------------------------------------------
$auth = new AuthController();
$router->get('/login', [$auth, 'showLogin']);
$router->post('/login', [$auth, 'login']);
$router->post('/logout', [$auth, 'logout']);
// Старая ссылка/закладка /logout: безопасно (без выхода) уводим на главную — выход теперь только POST с токеном.
$router->get('/logout', function () {
    header('Location: /');
    exit;
});

// -- Продление сеанса: страница зовёт, пока сотрудник работает (assets/js/app.js). Auth::start() уже отметил активность.
$router->get('/session/ping', function () {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!Auth::check()) {
        http_response_code(401);
        echo json_encode(['ok' => false]);
        exit;
    }
    echo json_encode(['ok' => true, 'timeout' => Auth::idleTimeoutSeconds()]);
    exit;
});
// -- Сколько осталось до выхода — без продления (Auth::enforceIdleTimeout пропускает этот адрес).
$router->get('/session/status', function () {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    if (!Auth::check()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'remaining' => 0]);
        exit;
    }
    echo json_encode(['ok' => true, 'remaining' => Auth::idleRemainingSeconds(), 'timeout' => Auth::idleTimeoutSeconds()]);
    exit;
});

// -- Режим скрытности (этап 7.3): кнопка-глаз в шапке и F8 — показать / скрыть суммы (состояние в сеансе) ----
$privacy = new \App\Controllers\PrivacyController();
$router->post('/privacy/show', [$privacy, 'show']);
$router->post('/privacy/hide', [$privacy, 'hide']);

// -- Главная -------------------------------------------------------------
$router->get('/', function () {
    header('Location: ' . (Auth::check() ? '/dashboard' : '/login'));
    exit;
});

// -- Главный экран (только иконки) и показатели дохода ---------------------
$dashboard = new DashboardController();
$router->get('/dashboard', [$dashboard, 'home']);
$router->get('/reports/income', [$dashboard, 'overview']);   // было /dashboard/overview (этап 7.2)
$router->get('/dashboard/chart-data', [$dashboard, 'chartData']);
$router->get('/search', [$dashboard, 'search']);
$router->post('/dashboard/telegram-check', [$dashboard, 'telegramCheck']);

// -- Товары ------------------------------------------------------------
$products = new ProductController();
$router->get('/products', [$products, 'index']);
$router->get('/products/create', [$products, 'create']);
$router->post('/products', [$products, 'store']);
$router->get('/products/{id}/barcode', function (string $id) use ($products) {
    $products->barcodeLabel((int) $id);
});
$router->get('/products/search', [$products, 'search']);
// «Штрихкоды» (этап 7.11): массовая печать наклеек; старые /products/{id}/barcode и …/labels ведут сюда (302).
$barcodes = new BarcodeController();
$router->get('/barcodes', [$barcodes, 'index']);
$router->get('/barcodes/print', [$barcodes, 'print']);
$router->post('/barcodes/settings', [$barcodes, 'saveSettings']);
$router->post('/barcodes/generate', [$barcodes, 'generate']);
$router->get('/products/{id}/edit', function (string $id) use ($products) {
    $products->edit((int) $id);
});
$router->post('/products/{id}/update', function (string $id) use ($products) {
    $products->update((int) $id);
});
$router->get('/products/{id}/receive', function (string $id) use ($products) {
    $products->receive((int) $id);
});
$router->post('/products/{id}/receive', function (string $id) use ($products) {
    $products->receiveStore((int) $id);
});
// «Приход» списком (этап 7.6): экран, поиск товара для прихода, провести, наклейки на весь приход.
$router->get('/products/receive', [$products, 'receivePage']);
$router->post('/products/receive', [$products, 'receiveSubmit']);
$router->get('/products/receive/search', [$products, 'receiveSearch']);
$router->get('/products/receive/{id}/labels', function (string $id) use ($products) {
    $products->receiptLabels((int) $id);
});
$router->post('/products/{id}/move', function (string $id) use ($products) {
    $products->moveLocation((int) $id);
});
// «Склад» (этап 7.7): два остатка у товара и перемещение склад ↔ магазин; старое ?loc=warehouse → сюда (302).
$stock = new StockController();
$router->get('/products/stock', [$stock, 'index']);
$router->post('/products/stock/move', [$stock, 'move']);
$router->get('/products/stock/{id}/labels', function (string $id) use ($stock) {
    $stock->labels((int) $id);
});

// -- Категории товаров ---------------------------------------------------
$categories = new CategoryController();
$router->get('/products/categories', [$categories, 'index']);   // было /categories
$router->post('/categories', [$categories, 'store']);
$router->post('/categories/quick', [$categories, 'quickStore']);   // «+ новая категория» из панели «Новый товар» (этап 7.6), JSON
$router->post('/categories/{id}/update', function (string $id) use ($categories) {
    $categories->update((int) $id);
});
$router->post('/categories/{id}/delete', function (string $id) use ($categories) {
    $categories->delete((int) $id);
});

// -- Клиенты -----------------------------------------------------------
$clients = new ClientController();
$router->get('/clients', [$clients, 'index']);
$router->get('/clients/search', [$clients, 'search']);
$router->get('/clients/check-duplicate', [$clients, 'checkDuplicate']);
$router->get('/clients/create', [$clients, 'create']);
$router->post('/clients', [$clients, 'store']);
$router->post('/clients/quick', [$clients, 'quickStore']);   // новый клиент из окна «Продать» (этап 7.4), JSON
// Фото клиентов — только через проверку входа и филиала (файлы в storage/uploads/clients, не в public/).
$router->get('/uploads/clients/{file}', function (string $file) use ($clients) {
    $clients->photo($file);
});
$router->get('/clients/{id}', function (string $id) use ($clients) {
    $clients->show((int) $id);
});
$router->get('/clients/{id}/edit', function (string $id) use ($clients) {
    $clients->edit((int) $id);
});
$router->post('/clients/{id}/update', function (string $id) use ($clients) {
    $clients->update((int) $id);
});
$router->post('/clients/{id}/photo', function (string $id) use ($clients) {   // «Сменить фото» (этап 7.5)
    $clients->updatePhoto((int) $id);
});
$router->post('/clients/{id}/delete', function (string $id) use ($clients) {
    $clients->delete((int) $id);
});
$router->post('/clients/{id}/telegram-reset', function (string $id) use ($clients) {
    $clients->resetTelegram((int) $id);
});
$router->post('/clients/{id}/remind', function (string $id) use ($clients) {
    $clients->sendReminder((int) $id);
});

// -- Продажи -----------------------------------------------------------
$sales = new SaleController();
$router->get('/reports/sales', [$sales, 'index']);   // было /sales (POST /sales — продажа — на месте)
$router->get('/sales/create', [$sales, 'create']);
$router->post('/sales', [$sales, 'store']);
// Связка с «Узнать товар»: товар по фото на «Продать» и выгрузка всех товаров (app/Services/Uznat.php)
$uznat = new \App\Controllers\UznatController();
$router->post('/sales/identify-photo', [$uznat, 'identifyPhoto']);
$router->post('/settings/uznat/sync', [$uznat, 'syncAll']);
$router->get('/sales/{id}/receipt', function (string $id) use ($sales) {
    $sales->receipt((int) $id);
});
$router->get('/sales/{id}/schedule', function (string $id) use ($sales) {
    $sales->schedule((int) $id);
});
$router->get('/sales/{id}/contract', function (string $id) use ($sales) {
    $sales->contract((int) $id);
});
$router->post('/sales/{id}/contract/send', function (string $id) use ($sales) {
    $sales->sendContract((int) $id);
});
$router->post('/sales/{id}/notify', function (string $id) use ($sales) {
    $sales->notify((int) $id);
});

// -- Возвраты ------------------------------------------------------------
$returns = new ReturnController();
$router->get('/reports/returns', [$returns, 'index']);   // было /returns
$router->get('/sales/{id}/return', function (string $id) use ($returns) {
    $returns->form((int) $id);
});
$router->post('/sales/{id}/return', function (string $id) use ($returns) {
    $returns->store((int) $id);
});

// -- Долги ---------------------------------------------------------------
$debts = new DebtController();
$router->get('/clients/debts', [$debts, 'index']);   // было /debts
$router->get('/debts/mass', [$debts, 'remindForm']);
$router->post('/debts/mass', [$debts, 'remindSend']);
$router->post('/debts/{id}/pay', function (string $id) use ($debts) {
    $debts->pay((int) $id);
});
$router->post('/debts/{id}/notify-payment', function (string $id) use ($debts) {
    $debts->notifyPayment((int) $id);
});

// -- Рассылка клиентам «новое поступление» / «акция» (этап 4.4) ------------------
$broadcast = new BroadcastController();
$router->get('/broadcast', [$broadcast, 'index']);
$router->post('/broadcast', [$broadcast, 'send']);

// -- Касса: смены и Z-отчёт (этап 4) ----------------------------------------
$cash = new CashController();
$router->get('/cash', [$cash, 'index']);
$router->post('/cash/open', [$cash, 'open']);
$router->post('/cash/move', [$cash, 'move']);
$router->post('/cash/close', [$cash, 'close']);
$router->post('/cash/payout/{id}', function (string $id) use ($cash) {
    $cash->payout((int) $id);
});
$router->get('/cash/shifts/{id}', function (string $id) use ($cash) {
    $cash->show((int) $id);
});

// -- Отчёты ---------------------------------------------------------------
$reports = new ReportController();
$router->get('/reports', [$reports, 'index']);
$router->get('/reports/export.csv', [$reports, 'exportCsv']);

// -- Настройки -------------------------------------------------------------
$settings = new SettingsController();
$router->get('/settings', [$settings, 'index']);
$router->post('/settings/password', [$settings, 'updatePassword']);
$router->post('/settings/theme', [$settings, 'saveTheme']);
$router->post('/settings/users', [$settings, 'createUser']);
$router->post('/settings/users/{id}/toggle', function (string $id) use ($settings) {
    $settings->toggleUser((int) $id);
});
$router->post('/settings/users/{id}/permissions', function (string $id) use ($settings) {
    $settings->savePermissions((int) $id);
});
$router->post('/settings/users/{id}/pin', function (string $id) use ($settings) {
    $settings->saveUserPin((int) $id);   // PIN для входа на этом компьютере (этап 7.13)
});
$router->post('/settings/users/{id}/reset-password', function (string $id) use ($settings) {
    $settings->resetUserPassword((int) $id);
});
$router->get('/settings/activity', [$settings, 'activity']);
$router->get('/settings/backup.sql', [$settings, 'backup']);
$router->post('/settings/support-report', [$settings, 'supportReport']);   // отчёт для поддержки (после аудита, совет 5)
$router->post('/settings/restore', [$settings, 'restore']);
$router->post('/settings/restore/rollback', [$settings, 'rollbackRestore']);
$router->post('/settings/backup-cloud', [$settings, 'saveCloudBackup']);
$router->post('/settings/shop', [$settings, 'saveShop']);
$router->post('/settings/privacy', [$settings, 'savePrivacy']);   // «Скрытие сумм» (этап 7.3)
$router->post('/settings/printer', [$settings, 'savePrinter']);   // «Принтер и наклейки» (этап 7.12)
$router->post('/settings/labels', [$settings, 'saveLabels']);
$router->get('/settings/printer/test', [$settings, 'printerTest']);
// «Доступ с телефона» (этап 7.14): выключатель, новые устройства, «Разрешить / Отключить».
$devices = new DeviceController();
$router->post('/settings/lan', [$devices, 'saveLan']);
$router->get('/settings/devices/pending', [$devices, 'pending']);
$router->post('/settings/devices/{id}/allow', function (string $id) use ($devices) {
    $devices->allow((int) $id);
});
$router->post('/settings/devices/{id}/block', function (string $id) use ($devices) {
    $devices->block((int) $id);
});
$router->post('/settings/devices/{id}/rename', function (string $id) use ($devices) {
    $devices->rename((int) $id);
});
$router->post('/settings/devices/{id}/delete', function (string $id) use ($devices) {
    $devices->delete((int) $id);
});
$router->post('/settings/backup-cloud/run', [$settings, 'runCloudBackupNow']);
$router->post('/settings/telegram/client', [$settings, 'saveTelegramClient']);
$router->post('/settings/telegram/client/check', [$settings, 'checkClientBotNow']);
$router->post('/settings/telegram/staff', [$settings, 'saveTelegramStaff']);
$router->post('/settings/telegram/staff/check', [$settings, 'checkStaffBotNow']);
$router->post('/settings/telegram/staff/language', [$settings, 'saveMyBotLanguage']);
$router->post('/settings/telegram/staff/reset', [$settings, 'resetMyTelegram']);

// -- Режим разработки (только при APP_DEBUG, иначе 404): образец компонентов дизайн-системы 2.0 -------------
$router->get('/dev/ui', [new DevController(), 'ui']);

// -- Старые адреса (этап 7.2: меню из 8 разделов) — в новые места, с тем же запросом. Закладки и ссылки из Telegram
// продолжают работать; формы (POST) и адреса действий не менялись.
foreach (array_keys(\App\Core\Nav::MOVED) as $old) {
    $router->get($old, function () {
        header('Location: ' . \App\Core\Nav::movedTo($_SERVER['REQUEST_URI'] ?? '/'), true, 302);
        exit;
    });
}

$router->dispatch($_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI']);
