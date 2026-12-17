<?php

declare(strict_types=1);

/**
 * Тесты этапа 2 «Права и безопасность» на настоящей MySQL/MariaDB — во временной базе qarz_security_test,
 * рабочая база и настоящие страховочные копии не трогаются.
 *     docker compose exec app php tests/security_test.php
 * Нужен пользователь с правом CREATE/DROP DATABASE: QARZ_TEST_DB_USER / QARZ_TEST_DB_PASSWORD (по умолчанию root/root).
 *
 * Покрыто: матрица прав, тайм-аут сеанса, бэкап без секретов (хеши паролей, токены ботов), строгий разбор файла
 * (инъекции, чужие таблицы/колонки, старый формат, другая версия схемы), «бэкап → порча → восстановление → данные
 * совпадают», пароли и владелец после восстановления, неудачное восстановление ничего не меняет (транзакция),
 * страховочная копия и откат из неё, журнал действий (фильтры, страницы), View::data не даёт закрыть </script>.
 */

if (PHP_SAPI !== 'cli') {
    exit("Только из командной строки.\n");
}

require dirname(__DIR__) . '/app/autoload.php';
require dirname(__DIR__) . '/app/helpers.php';

use App\Core\Auth;
use App\Core\AdminBotService;
use App\Core\BackupGenerator;
use App\Core\BotLinks;
use App\Core\Broadcasts;
use App\Core\ClientBotService;
use App\Core\ContractTemplate;
use App\Core\Database;
use App\Core\I18n;
use App\Core\Migrator;
use App\Core\NotificationQueue;
use App\Core\Permissions;
use App\Core\Privacy;
use App\Core\ReminderService;
use App\Core\TelegramNotifier;
use App\Core\View;
use App\Services\ActivityLogService;
use App\Services\BackupService;
use App\Services\LabelSettings;
use App\Services\DebtService;
use App\Services\FinanceException;
use App\Services\PaymentService;
use App\Services\SaleService;

$host = getenv('QARZ_TEST_DB_HOST') ?: 'db';
$user = getenv('QARZ_TEST_DB_USER') ?: 'root';
$pass = getenv('QARZ_TEST_DB_PASSWORD') ?: 'root';
$name = 'qarz_security_test';
$dir  = dirname(__DIR__) . '/database';

$passed = 0;
$failed = 0;
function check(string $title, bool $ok, mixed $details = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    if (!is_string($details)) {
        $details = json_encode($details, JSON_UNESCAPED_UNICODE);
    }
    echo ($ok ? '  [OK]  ' : '  [FAIL] ') . $title . ($ok || $details === '' ? '' : " — {$details}") . "\n";
}
/** Ожидаем FinanceException с ключом $key. */
function expectError(string $title, string $key, callable $fn): void
{
    try {
        $fn();
        check($title, false, 'ошибки не было');
    } catch (FinanceException $e) {
        check($title, $e->key === $key, $e->key);
    }
}
function rows(PDO $db, string $sql, array $p = []): array
{
    $st = $db->prepare($sql);
    $st->execute($p);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}
function val(PDO $db, string $sql, array $p = []): mixed
{
    $st = $db->prepare($sql);
    $st->execute($p);
    return $st->fetchColumn();
}

/** Снимок всех данных (кроме хешей паролей) — чтобы сравнить «до» и «после». */
function snapshot(PDO $db, array $skip = []): array
{
    $out = [];
    foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $t) {
        if ($t === 'schema_migrations' || in_array($t, $skip, true)) {
            continue;
        }
        $rows = $db->query("SELECT * FROM `{$t}`")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            unset($r['password_hash']);
            ksort($r);
        }
        unset($r);
        usort($rows, fn($a, $b) => strcmp(json_encode($a), json_encode($b)));
        $out[$t] = $rows;
    }
    ksort($out);
    return $out;
}
function diffTables(array $a, array $b): array
{
    $bad = [];
    foreach (array_unique(array_merge(array_keys($a), array_keys($b))) as $t) {
        if (($a[$t] ?? null) !== ($b[$t] ?? null)) {
            $bad[] = $t;
        }
    }
    return $bad;
}

// =====================================================================================================
echo "== Права: наборы ролей (этап 7.8 — выдаёт владелец)\n";
foreach (['returns.manage', 'products.manage', 'products.receive', 'products.view_cost', 'stock.move', 'sales.change_price', 'activity.view', 'backup.restore', 'backup.download', 'staff.manage', 'cash.pay_out', 'cash.history', 'sales.exceed_limit', 'clients.credit_limit', 'clients.telegram_reset', 'debts.mass_remind', 'clients.broadcast', 'reports.view', 'clients.delete', 'hide.show_without_pin'] as $ab) {
    check("кассир по умолчанию: нет «{$ab}»", !Permissions::allows('cashier', $ab));
}
foreach (['sales.create', 'clients.create', 'cash.shift', 'labels.print'] as $ab) {
    check("кассир по умолчанию: есть «{$ab}»", Permissions::allows('cashier', $ab));
}
foreach (['returns.manage', 'products.manage', 'sales.change_price', 'cash.pay_out', 'cash.history', 'sales.exceed_limit', 'clients.credit_limit', 'debts.mass_remind', 'clients.broadcast', 'reports.view', 'products.view_cost', 'stock.move'] as $ab) {
    check("менеджер по умолчанию: есть «{$ab}»", Permissions::allows('manager', $ab));
}
foreach (Permissions::OWNER_ONLY as $ab) {
    check("менеджер: нет «{$ab}» (только владелец)", !Permissions::allows('manager', $ab));
}
$ownerAll = true;
foreach (array_merge(Permissions::grantable(), Permissions::OWNER_ONLY) as $ab) {
    $ownerAll = $ownerAll && Permissions::allows('owner', $ab) && Permissions::allows('owner', $ab, [$ab => false]);
}
check('владелец: все права, и отличия его не ограничивают', $ownerAll);
check('неизвестное право запрещено даже владельцу', !Permissions::allows('owner', 'returns.manag'));
check('без роли (не вошёл) — ничего нельзя', !Permissions::allows(null, 'returns.manage', ['returns.manage' => true]));
check('неизвестная роль — ничего нельзя', !Permissions::allows('admin', 'sales.create', ['sales.create' => true]));
check('переключателей на экране 19, 4 группы', count(Permissions::grantable()) === 19 && array_keys(Permissions::GRANTABLE) === ['sales', 'goods', 'clients', 'cash']);
check('новые права из плана есть: закупка, склад, наклейки, суммы без PIN', Permissions::isGrantable('products.view_cost')
    && Permissions::isGrantable('stock.move') && Permissions::isGrantable('labels.print') && Permissions::isGrantable('hide.show_without_pin'));
check('«только владелец» нельзя выдать: их нет среди переключателей', array_intersect(Permissions::OWNER_ONLY, Permissions::grantable()) === []);
$grantOk = true;
$revokeOk = true;
foreach (Permissions::grantable() as $ab) {
    $grantOk = $grantOk && Permissions::allows('cashier', $ab, [$ab => true]) && Permissions::allows('manager', $ab, [$ab => true]);
    $revokeOk = $revokeOk && !Permissions::allows('cashier', $ab, [$ab => false]) && !Permissions::allows('manager', $ab, [$ab => false]);
}
check('каждое право: выдано сотруднику — можно', $grantOk);
check('каждое право: отобрано — нельзя', $revokeOk);
$ownerOnlyBlocked = true;
foreach (Permissions::OWNER_ONLY as $ab) {
    $ownerOnlyBlocked = $ownerOnlyBlocked && !Permissions::allows('manager', $ab, [$ab => true]) && !Permissions::allows('cashier', $ab, [$ab => true]);
}
check('«только владелец» не действует, даже если записано в отличиях', $ownerOnlyBlocked);
check('diff: только отличия от набора, «только владелец» и мусор отбрасываются',
    Permissions::diff('cashier', array_merge(Permissions::preset('cashier'), ['returns.manage', 'staff.manage', 'backup.restore', 'nope'])) === ['returns.manage' => true]
    && Permissions::diff('manager', Permissions::preset('manager')) === []
    && Permissions::diff('cashier', []) === ['sales.create' => false, 'labels.print' => false, 'clients.create' => false, 'cash.shift' => false]);
$routesSrc = '';
foreach (glob(dirname(__DIR__) . '/app/Controllers/*.php') as $f) {
    $routesSrc .= (string) file_get_contents($f);
}
$unused = [];
foreach (Permissions::grantable() as $ab) {
    // hide.show_without_pin — скрытие сумм появится в 7.3; до того права нет ни на одном адресе.
    if ($ab !== 'hide.show_without_pin' && !str_contains($routesSrc, "requirePermission('{$ab}')") && !str_contains($routesSrc, "Auth::can('{$ab}')")) {
        $unused[] = $ab;
    }
}
check('каждое право проверяет сервер (requirePermission или Auth::can в контроллере)', $unused === [], implode(', ', $unused));
check('в контроллерах не осталось проверок по роли вместо права', !preg_match("/requireRole\\(\\['owner', 'manager'\\]\\)/", $routesSrc));

echo "== Тайм-аут сеанса\n";
$now = 1_000_000;
check('по умолчанию 30 минут', Auth::IDLE_MINUTES_DEFAULT === 30);
check('29 мин без действий — сеанс жив', !Auth::isIdleExpired($now - 29 * 60, $now, 1800));
check('ровно 30 мин — ещё жив', !Auth::isIdleExpired($now - 1800, $now, 1800));
check('31 мин — сеанс истёк', Auth::isIdleExpired($now - 31 * 60, $now, 1800));
check('нет отметки активности (старая сессия) — не выкидываем', !Auth::isIdleExpired(null, $now, 1800));

echo "== View::data: строка из базы не закрывает </script>\n";
$html = View::data('x', ['name' => '</script><script>alert(1)</script>', 'q' => "O'Hara \"x\" & <b>"]);
check('нет «</script>» внутри данных', substr_count($html, '</script>') === 1, $html);
$json = substr($html, strpos($html, '>') + 1, -strlen('</script>'));
check('JSON читается обратно без потерь', json_decode($json, true) === ['name' => '</script><script>alert(1)</script>', 'q' => "O'Hara \"x\" & <b>"]);

// =====================================================================================================
echo "== Подготовка: чистая база, продажи, платежи, «неудобные» строки\n";
$root = new PDO("mysql:host={$host};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$root->exec("DROP DATABASE IF EXISTS `{$name}`");
$root->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4");
$db = new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$db->exec("SET time_zone = '+05:00'");
(new Migrator($db, $dir))->run();
// BackupGenerator и контроллер берут Database::connection() — подставляем тестовую базу.
(new ReflectionProperty(Database::class, 'instance'))->setValue(null, $db);
$tmpDir = sys_get_temp_dir() . '/qarz_security_test_' . getmypid();
putenv('QARZ_BACKUP_DIR=' . $tmpDir);

$ownerHash = password_hash('owner-pass-1', PASSWORD_DEFAULT);
$cashHash = password_hash('cash-pass-1', PASSWORD_DEFAULT);
$db->exec("INSERT INTO branches (id, name) VALUES (2, 'Второй филиал')");
$db->prepare("INSERT INTO users (id, branch_id, full_name, username, password_hash, role) VALUES
    (1, 1, 'Владелец', 'owner', ?, 'owner'), (2, 1, 'Кассир Один', 'cash1', ?, 'cashier'), (3, 2, 'Менеджер Два', 'man2', 'h3', 'manager')")
    ->execute([$ownerHash, $cashHash]);
$tricky = "O'Brien \\ \"кавычки\"\nвторая строка; DROP TABLE users; -- \x1a конец";
$db->prepare("INSERT INTO clients (id, branch_id, full_name, note) VALUES (1, 1, 'Клиент Один', ?), (2, 1, ?, NULL)")
    ->execute(["'); DELETE FROM users; --", $tricky]);
$db->exec("INSERT INTO categories (id, name) VALUES (1, 'Платья')");
$db->exec("INSERT INTO products (id, branch_id, category_id, model, purchase_price, sale_price, qty_in_stock) VALUES
           (1, 1, 1, 'Платье', 60000, 100000, 20), (2, 1, NULL, 'Шарф', 20000.5, 50000.25, 20)");
$db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES
           ('telegram_client_bot_token', 'SECRET-CLIENT-TOKEN'), ('telegram_staff_bot_token', 'SECRET-STAFF-TOKEN'),
           ('telegram_client_bot_username', 'shop_bot')");

$debts = new DebtService($db, date('Y-m-d'));
$sales = new SaleService($db, $debts);
$s = $sales->create([
    'branch_id' => 1, 'user_id' => 2, 'client_id' => 1, 'months' => 3, 'down_payment' => 10000, 'cash_method' => 'cash',
    'can_change_price' => false,
    'cart' => [['product_id' => 1, 'quantity' => 1, 'payment_method' => 'installment'], ['product_id' => 2, 'quantity' => 2, 'payment_method' => 'cash']],
]);
(new PaymentService($db, $debts))->accept((int) $s['plan_id'], 1, 20000, 'card', 1, 'тест');
$db->exec("INSERT INTO activity_log (user_id, action, entity_type, entity_id, details, ip_address, created_at) VALUES
           (1, 'login', 'user', 1, NULL, '127.0.0.1', '2026-11-01 09:00:00'),
           (2, 'login', 'user', 2, NULL, '127.0.0.1', '2026-11-02 09:00:00'),
           (3, 'update', 'product', 1, 'цена', '127.0.0.1', '2026-11-03 09:00:00')");
check('есть график и журнал денег (их раньше не было в копии)',
    (int) val($db, 'SELECT COUNT(*) FROM installment_schedule') === 3 && (int) val($db, 'SELECT COUNT(*) FROM cash_movements') >= 3);

// =====================================================================================================
echo "== Копия без секретов\n";
$svc = new BackupService($db);
$backup = $svc->export('комментарий');
check('версия схемы — последняя миграция, не «none»', $svc->schemaVersion() === (string) val($db, 'SELECT MAX(version) FROM schema_migrations')
    && $svc->schemaVersion() !== 'none', $svc->schemaVersion());
check('шапка: формат 2 и версия схемы', str_contains($backup, '-- qarz-backup-format: 2') && str_contains($backup, '-- qarz-schema: ' . $svc->schemaVersion()));
check('нет колонки password_hash в данных', !preg_match('/^INSERT INTO `users` \([^)]*password_hash/m', $backup) && str_contains($backup, 'INSERT INTO `users`'));
check('нет хешей паролей', !str_contains($backup, $ownerHash) && !str_contains($backup, $cashHash));
check('нет токенов ботов', !str_contains($backup, 'SECRET-CLIENT-TOKEN') && !str_contains($backup, 'SECRET-STAFF-TOKEN'));
check('обычные настройки на месте', str_contains($backup, 'shop_bot'));
foreach (['installment_schedule', 'cash_movements', 'installment_payments', 'activity_log'] as $t) {
    check("таблица {$t} в копии", str_contains($backup, "INSERT INTO `{$t}`"));
}
check('служебная schema_migrations не выгружается', !str_contains($backup, 'INSERT INTO `schema_migrations`'));
$before = snapshot($db);

// =====================================================================================================
echo "== Строгий разбор файла\n";
$hdr = "-- qarz-backup-format: 2\n-- qarz-schema: " . $svc->schemaVersion() . "\n";
expectError('DROP TABLE в файле — ошибка', 'backup.bad_line', fn() => $svc->validate($backup . "\nDROP TABLE users;\n"));
expectError('UPDATE в файле — ошибка', 'backup.bad_line', fn() => $svc->validate($backup . "\nUPDATE users SET role='owner';\n"));
expectError('второй оператор после INSERT — ошибка', 'backup.bad_line',
    fn() => $svc->validate($hdr . "INSERT INTO `branches` (`id`, `name`) VALUES ('9', 'x'); DELETE FROM users;\n"));
expectError('значение без кавычек (функция SQL) — ошибка', 'backup.bad_line',
    fn() => $svc->validate($hdr . "INSERT INTO `branches` (`id`, `name`) VALUES (9, SLEEP(5));\n"));
expectError('незакрытая строка — ошибка', 'backup.bad_line',
    fn() => $svc->validate($hdr . "INSERT INTO `branches` (`id`, `name`) VALUES ('9', 'x);\n"));
expectError('файл без шапки (старый формат)', 'backup.old_format', fn() => $svc->validate(preg_replace('/^-- qarz-.*$/m', '', $backup)));
expectError('другой номер формата', 'backup.unknown_format', fn() => $svc->validate(str_replace('qarz-backup-format: 2', 'qarz-backup-format: 3', $backup)));
expectError('другая версия схемы', 'backup.schema_mismatch', fn() => $svc->validate(str_replace('-- qarz-schema: ' . $svc->schemaVersion(), '-- qarz-schema: 001_old', $backup)));
expectError('чужая таблица', 'backup.unknown_table', fn() => $svc->validate($backup . "INSERT INTO `evil` (`id`) VALUES ('1');\n"));
expectError('чужая колонка', 'backup.unknown_column', fn() => $svc->validate($hdr . "INSERT INTO `branches` (`id`, `evil`) VALUES ('9', '1');\n"));
expectError('password_hash в файле не принимается', 'backup.unknown_column',
    fn() => $svc->validate($hdr . "INSERT INTO `users` (`id`, `password_hash`) VALUES ('9', 'x');\n"));
expectError('только шапка — пустой файл', 'backup.empty', fn() => $svc->validate($hdr));
expectError('нет сотрудников — не полная копия', 'backup.no_users', fn() => $svc->validate($hdr . "INSERT INTO `categories` (`id`, `name`) VALUES ('5', 'x');\n"));
$parsed = BackupService::parse($backup);
$names = array_column($parsed['tables']['clients']['rows'], 2);
check('строка с кавычками, \\ и переводом строки разобрана без потерь', in_array($tricky, $names, true), $names);
check('BOM в начале файла не мешает', BackupService::parse("\xEF\xBB\xBF" . $backup)['tables'] == $parsed['tables']);

// =====================================================================================================
echo "== Бэкап → порча данных → восстановление → данные совпадают\n";
$db->exec("DELETE FROM clients WHERE id = 2");
$db->exec("UPDATE products SET sale_price = 1, model = 'испорчено' WHERE id = 1");
$db->exec("INSERT INTO categories (id, name) VALUES (7, 'лишняя')");
$db->exec("DELETE FROM installment_schedule");
$db->exec("UPDATE app_settings SET setting_value = 'NEW-TOKEN' WHERE setting_key = 'telegram_client_bot_token'");
$newOwnerHash = password_hash('owner-pass-2', PASSWORD_DEFAULT);
$db->prepare("UPDATE users SET password_hash = ? WHERE username = 'owner'")->execute([$newOwnerHash]);
$db->exec("DELETE FROM users WHERE username = 'man2'");      // в базе его нет — после восстановления он будет без пароля
check('данные действительно испорчены', diffTables($before, snapshot($db)) !== []);

$report = $svc->restore($backup, 'owner');
$after = snapshot($db, []);
// Токены — текущие (NEW-TOKEN), а в снимке «до» был старый: сравниваем всё, кроме app_settings, и его — отдельно.
$cmpBefore = $before;
$cmpAfter = $after;
unset($cmpBefore['app_settings'], $cmpAfter['app_settings']);
check('все таблицы совпадают с копией', diffTables($cmpBefore, $cmpAfter) === [], diffTables($cmpBefore, $cmpAfter));
check('«неудобная» строка восстановлена байт в байт', val($db, 'SELECT note FROM clients WHERE id = 2') === null
    && val($db, 'SELECT full_name FROM clients WHERE id = 2') === $tricky);
check('копейки в ценах сохранились', val($db, 'SELECT sale_price FROM products WHERE id = 2') === '50000.25');
check('токен бота — текущий, не из файла', val($db, "SELECT setting_value FROM app_settings WHERE setting_key = 'telegram_client_bot_token'") === 'NEW-TOKEN');
check('второй токен тоже сохранён', val($db, "SELECT setting_value FROM app_settings WHERE setting_key = 'telegram_staff_bot_token'") === 'SECRET-STAFF-TOKEN');
check('обычная настройка — из файла', val($db, "SELECT setting_value FROM app_settings WHERE setting_key = 'telegram_client_bot_username'") === 'shop_bot');
check('владелец входит с ТЕКУЩИМ паролем', password_verify('owner-pass-2', (string) val($db, "SELECT password_hash FROM users WHERE username = 'owner'")));
check('кассир сохранил свой пароль', password_verify('cash-pass-1', (string) val($db, "SELECT password_hash FROM users WHERE username = 'cash1'")));
check('сотрудник только из файла — без пароля, войти нельзя',
    val($db, "SELECT password_hash FROM users WHERE username = 'man2'") === BackupService::NO_PASSWORD_HASH
    && !password_verify('', BackupService::NO_PASSWORD_HASH) && !password_verify('h3', BackupService::NO_PASSWORD_HASH));
check('отчёт: без пароля — man2', $report['no_password'] === ['man2'], $report['no_password']);
check('отчёт: число записей по таблицам', ($report['tables']['installment_schedule'] ?? 0) === 3 && ($report['tables']['clients'] ?? 0) === 2, $report['tables']);
check('отчёт: восстанавливающий — владелец', $report['user']['username'] === 'owner' && $report['user']['role'] === 'owner');
check('лишняя категория исчезла', (int) val($db, 'SELECT COUNT(*) FROM categories WHERE id = 7') === 0);
check('внешние ключи снова включены', (int) val($db, 'SELECT @@FOREIGN_KEY_CHECKS') === 1);

echo "== Владелец, которого нет в файле, не теряет доступ\n";
$db->prepare("INSERT INTO users (branch_id, full_name, username, password_hash, role) VALUES (1, 'Новый владелец', 'boss2', ?, 'owner')")
    ->execute([password_hash('boss-pass', PASSWORD_DEFAULT)]);
$r2 = $svc->restore($backup, 'boss2');
check('boss2 добавлен владельцем с прежним паролем', $r2['user']['role'] === 'owner'
    && password_verify('boss-pass', (string) val($db, "SELECT password_hash FROM users WHERE username = 'boss2'")));
$db->exec("UPDATE users SET role = 'cashier' WHERE username = 'owner'");
$db->exec("UPDATE users SET is_active = 0 WHERE username = 'cash1'");
$r3 = $svc->restore($backup, 'cash1');      // в файле cash1 — кассир: восстанавливающий должен остаться владельцем и активным
check('восстанавливающий-кассир по файлу остаётся владельцем и активным', $r3['user']['role'] === 'owner'
    && (int) val($db, "SELECT is_active FROM users WHERE username = 'cash1'") === 1);
$svc->restore($backup, 'owner');           // вернём как было для следующих проверок

echo "== Неудачное восстановление ничего не меняет\n";
$stable = snapshot($db);
// Два одинаковых id в одной таблице: разбор проходит, вставка падает посреди транзакции.
// Колонки — как в копии (с этапа 7.6 у категории есть цвет, значок, фото, «быстрая кнопка»).
$dup = $backup . "INSERT INTO `categories` (`id`, `name`, `color`, `icon`, `photo`, `quick`) VALUES ('1', 'дубль', 'goods', 'tag', NULL, '1');\n";
try {
    $svc->restore($dup, 'owner');
    check('ошибка вставки → исключение', false, 'ошибки не было');
} catch (FinanceException $e) {
    check('ошибка вставки → исключение', false, $e->key);
} catch (Throwable $e) {
    check('ошибка вставки → исключение', true);
}
check('после ошибки данные прежние (откат транзакции)', diffTables($stable, snapshot($db)) === [], diffTables($stable, snapshot($db)));
check('внешние ключи включены и после ошибки', (int) val($db, 'SELECT @@FOREIGN_KEY_CHECKS') === 1);
try {
    $svc->restore($backup . "DROP TABLE users;\n", 'owner');
} catch (FinanceException) {
}
check('битый файл ничего не трогает', diffTables($stable, snapshot($db)) === []);

// =====================================================================================================
echo "== Страховочная копия и откат\n";
check('страховочных копий пока нет', BackupGenerator::latestSafetyCopy() === null);
$db->exec("INSERT INTO clients (id, branch_id, full_name) VALUES (50, 1, 'Добавлен после копии')");
$stateA = snapshot($db);
$safety = BackupGenerator::saveSafetyCopy();
check('страховочная копия записана в папку QARZ_BACKUP_DIR', is_file($safety) && str_starts_with($safety, $tmpDir));
check('в страховочной копии тоже нет хешей', !str_contains((string) file_get_contents($safety), $newOwnerHash));
$svc->restore($backup, 'owner');                 // «восстановили не тот файл»: клиента 50 нет
check('после восстановления клиента 50 нет', (int) val($db, 'SELECT COUNT(*) FROM clients WHERE id = 50') === 0);
$latest = BackupGenerator::latestSafetyCopy();
check('последняя страховочная — та самая', $latest === $safety);
$svc->restore((string) file_get_contents($latest), 'owner');
check('откат вернул данные к состоянию до восстановления', diffTables($stateA, snapshot($db)) === [], diffTables($stateA, snapshot($db)));
check('пароль владельца после отката прежний', password_verify('owner-pass-2', (string) val($db, "SELECT password_hash FROM users WHERE username = 'owner'")));
for ($i = 0; $i < 12; $i++) {
    BackupGenerator::saveSafetyCopy();
}
check('хранятся только 10 последних страховочных копий', count(glob($tmpDir . '/before_restore_*.sql')) === 10);

// =====================================================================================================
echo "== Журнал действий: фильтры и страницы\n";
$db->exec("DELETE FROM activity_log");
$db->exec("INSERT INTO activity_log (user_id, action, entity_type, created_at) VALUES
           (1, 'login', 'user', '2026-11-01 09:00:00'), (2, 'login', 'user', '2026-11-02 09:00:00'),
           (3, 'update', 'product', '2026-11-03 23:59:59'), (NULL, 'backup_cloud', 'system', '2026-11-04 01:00:00')");
$log = new ActivityLogService($db);
check('без фильтра — все 4', $log->search([])['total'] === 4);
check('филиал 2 — только менеджер', array_column($log->search(['branch_id' => 2])['rows'], 'username') === ['man2']);
check('сотрудник 2', $log->search(['user_id' => 2])['total'] === 1);
check('действие login', $log->search(['action' => 'login'])['total'] === 2);
check('даты включительно: 02.11–03.11 (с 23:59:59)', $log->search(['from' => '2026-11-02', 'to' => '2026-11-03'])['total'] === 2);
check('кривая дата игнорируется', $log->search(['from' => "2026-11-02' OR 1=1 --"])['total'] === 4);
$p = $log->search([], 2, 3);
check('страница 2 по 3 — одна запись, всего 2 страницы', count($p['rows']) === 1 && $p['pages'] === 2 && $p['page'] === 2, $p);
check('страница за пределами — последняя', $log->search([], 99, 3)['page'] === 2);
check('новые сверху', $log->search([])['rows'][0]['action'] === 'backup_cloud');
check('список действий для фильтра', $log->actions() === ['backup_cloud', 'login', 'update'], $log->actions());
check('подпись действия переведена', ActivityLogService::actionLabel('backup_restore') !== 'backup_restore'
    && ActivityLogService::actionLabel('нет_такого') === 'нет_такого');

// =====================================================================================================
echo "== Ссылки на ботов: случайный ключ вместо номера (этап 4.3)\n";
// Без токенов sendMessage ничего не отправляет в сеть — проверяем только привязку.
$db->exec("DELETE FROM app_settings WHERE setting_key IN ('telegram_client_bot_token', 'telegram_staff_bot_token')");
check('/start 15 — старая ссылка с номером', BotLinks::parseStart('/start 15') === ['legacy' => true]);
check('/start@shop_bot <ключ> — ключ', BotLinks::parseStart('/start@shop_bot cAbCdEfGh12_-') === ['key' => 'cAbCdEfGh12_-']);
check('обычный текст и /start без параметра — не привязка', BotLinks::parseStart('привет') === null && BotLinks::parseStart('/start') === null);
check('мусор в ключе не проходит', BotLinks::parseStart("/start c';DROP--") === ['key' => '']);
$k1 = BotLinks::clientKey(1);
check('ключ клиента: «c» + 20 символов, повторный вызов — тот же', (bool) preg_match('/^c[A-Za-z0-9_-]{20}$/', $k1) && BotLinks::clientKey(1) === $k1, $k1);
check('у другого клиента другой ключ', BotLinks::clientKey(2) !== $k1);
$upd = fn(string $text, int $chat = 555) => ['message' => ['text' => $text, 'chat' => ['id' => $chat]]];
check('/start 1 (перебор номеров) не привязывает', !ClientBotService::handleUpdate($upd('/start 1')) && val($db, 'SELECT telegram_chat_id FROM clients WHERE id = 1') === null);
check('подделанный ключ не привязывает', !ClientBotService::handleUpdate($upd('/start cAAAAAAAAAAAAAAAAAAAA')) && val($db, 'SELECT telegram_chat_id FROM clients WHERE id = 1') === null);
check('ключ из QR привязывает чат к своей карточке', ClientBotService::handleUpdate($upd('/start ' . $k1)) && val($db, 'SELECT telegram_chat_id FROM clients WHERE id = 1') === '555');
BotLinks::rotateClient(1);
check('перевыпуск: новый ключ, чат отвязан', BotLinks::clientKey(1) !== $k1 && val($db, 'SELECT telegram_chat_id FROM clients WHERE id = 1') === null);
check('старый QR после перевыпуска не работает', !ClientBotService::handleUpdate($upd('/start ' . $k1, 777)) && val($db, 'SELECT telegram_chat_id FROM clients WHERE id = 1') === null);
$linkStaff = new ReflectionMethod(AdminBotService::class, 'linkStaff');
$s2 = BotLinks::staffKey(2);
check('ключ сотрудника начинается с «s»', str_starts_with($s2, 's') && $s2 !== BotLinks::staffKey(1));
check('сотрудник: /start 2 не привязывает', !$linkStaff->invoke(null, BotLinks::parseStart('/start 2'), '900') && val($db, 'SELECT telegram_chat_id FROM users WHERE id = 2') === null);
check('сотрудник: свой ключ привязывает', $linkStaff->invoke(null, BotLinks::parseStart('/start ' . $s2), '900') && val($db, 'SELECT telegram_chat_id FROM users WHERE id = 2') === '900');
$db->exec('UPDATE users SET is_active = 0 WHERE id = 3');
check('отключённый сотрудник по своему ключу не привязывается', !$linkStaff->invoke(null, BotLinks::parseStart('/start ' . BotLinks::staffKey(3)), '901'));
$backup = (new BackupService($db))->export('ключи');
check('в копии нет ключей сотрудников', !str_contains($backup, $s2) && !preg_match('/^INSERT INTO `users` \([^)]*telegram_key/m', $backup));
check('ключи клиентов в копии есть (QR у клиентов после восстановления работают)', str_contains($backup, BotLinks::clientKey(1)));

// =====================================================================================================
echo "== Клиентский бот: кнопки, долг, график, история, язык, новости, отключение (этап 4.4)\n";
$db->exec("UPDATE clients SET telegram_chat_id = '700', language = 'ru', news_opt_out = 0 WHERE id IN (1, 2)");
check('кнопки понимаются на обоих языках и /командами', ClientBotService::command('💰 Мой долг') === 'debt'
    && ClientBotService::command('💰 Mening qarzim') === 'debt' && ClientBotService::command('/schedule@shop_bot') === 'schedule'
    && ClientBotService::command('🌐 Русский') === 'lang' && ClientBotService::command('что-то') === 'unknown');
$chat = ClientBotService::clientsOfChat('700');
check('один чат — две карточки (семья)', count($chat) === 2);
$receipt = (string) val($db, 'SELECT receipt_number FROM sales WHERE id = ?', [$s['sale_id']]);
$remaining = (new DebtService($db))->remaining((int) $s['plan_id']);
[$debtText] = ClientBotService::reply('debt', '700', $chat);
check('«Мой долг»: чек, остаток, итог; по имени — раз карточек несколько', str_contains($debtText, $receipt)
    && str_contains($debtText, number_format($remaining, 0, '.', ' ')) && str_contains($debtText, 'Клиент Один') && str_contains($debtText, 'Всего к оплате'), $debtText);
check('паспортных данных и примечаний в ответе нет', !str_contains($debtText, 'DELETE FROM'));
[$sched] = ClientBotService::reply('schedule', '700', $chat);
check('«График»: 3 строки по чеку', substr_count($sched, "\n") >= 3 && str_contains($sched, $receipt), $sched);
[$hist] = ClientBotService::reply('history', '700', $chat);
check('«История»: платёж 20 000 картой и покупка', str_contains($hist, '20 000') && str_contains($hist, 'Карта') && str_contains($hist, $receipt), $hist);
[$txt, $lang] = ClientBotService::reply('lang', '700', $chat);
check('язык переключён на узбекский для всех карточек чата', $lang === 'uz' && (int) val($db, "SELECT COUNT(*) FROM clients WHERE telegram_chat_id = '700' AND language = 'uz'") === 2);
[$debtUz] = ClientBotService::reply('debt', '700', ClientBotService::clientsOfChat('700'));
check('ответ на узбекском', str_contains($debtUz, 'Jami'), $debtUz);
ClientBotService::reply('lang', '700', ClientBotService::clientsOfChat('700'));
$kb = ClientBotService::keyboard('ru', '700');
check('клавиатура: 4 ряда, кнопка «Не присылать новости»', count($kb['keyboard']) === 4 && $kb['keyboard'][2][0]['text'] === '🔕 Не присылать новости');
ClientBotService::reply('news_off', '700', $chat);
check('отписка от новостей — на обе карточки, кнопка меняется', (int) val($db, "SELECT SUM(news_opt_out) FROM clients WHERE telegram_chat_id = '700'") === 2
    && ClientBotService::keyboard('ru', '700')['keyboard'][2][0]['text'] === '🔔 Присылать новости');
ClientBotService::reply('news_on', '700', $chat);
$db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('shop_name', 'Тест-Мода'), ('shop_address', 'ул. Навои 1')");
check('«Магазин»: название и адрес из настроек', str_contains(ClientBotService::shopText('ru'), 'Тест-Мода') && str_contains(ClientBotService::shopText('ru'), 'ул. Навои 1'));
check('неподключённый чат не видит ничего', ClientBotService::clientsOfChat('999') === []);

echo "== Напоминания по графику и массовое напоминание\n";
$db->prepare('UPDATE installment_plans SET start_date = ? WHERE id = ?')->execute([date('Y-m-d', strtotime('-40 days')), $s['plan_id']]);
(new DebtService($db))->rebuildSchedule((int) $s['plan_id']);
$cand = ReminderService::reminderCandidates(1);
check('клиент с просрочкой попал в напоминания', count($cand) === 1 && $cand[0]['overdue_amount'] > 0 && !$cand[0]['reminded_today'], $cand);
check('ночью автонапоминания не пишутся', ReminderService::sendDueReminders(1, 23) === 0);
$text = ReminderService::reminderText($cand[0], 'overdue');
check('текст напоминания: имя, сумма, магазин', str_contains($text, 'Тест-Мода') && str_contains($text, number_format($cand[0]['overdue_amount'], 0, '.', ' ')), $text);
$r = ReminderService::queueMass(1, 'overdue');
check('массовое: 1 в очередь', $r['queued'] === 1 && $r['skipped'] === 0 && $r['no_telegram'] === [], $r);
$r = ReminderService::queueMass(1, 'overdue');
check('повтор в тот же день — пропуск (не чаще раза в день)', $r['queued'] === 0 && $r['skipped'] === 1, $r);
$db->exec("UPDATE clients SET telegram_chat_id = NULL WHERE id = 1");
check('без Telegram — в список «позвонить»', count(ReminderService::queueMass(1, 'overdue')['no_telegram']) === 1);
$db->exec("UPDATE clients SET telegram_chat_id = '700' WHERE id = 1");
check('в группе «платят сегодня» — никого', ReminderService::massGroup(1, 'today') === []);
check('очередь: 1 сообщение ждёт, без токена бота не отправляется', NotificationQueue::pending() === 1 && NotificationQueue::drain() === 0 && NotificationQueue::pending() === 1);

echo "== Рассылка «поступление / акция»\n";
check('получатели: один чат — одно сообщение', count(Broadcasts::recipients(1)) === 1);
$bcErr = function (string $kind, string $ru, string $uz): string {
    try { Broadcasts::create(1, 1, $kind, $ru, $uz); return 'нет ошибки'; } catch (\DomainException $e) { return $e->getMessage(); }
};
check('пустой текст — нельзя', $bcErr('arrival', ' ', '') === 'err.broadcast_empty');
check('неизвестный повод — нельзя', $bcErr('sale', 'x', '') === 'err.broadcast_kind');
check('слишком длинный — нельзя', $bcErr('promo', str_repeat('а', Broadcasts::MAX_LENGTH + 1), '') === 'err.broadcast_too_long');
$bc = Broadcasts::create(1, 1, 'arrival', 'Новое поступление!', '');
$msg = (string) val($db, 'SELECT message FROM notifications_log WHERE broadcast_id = ?', [$bc['id']]);
check('рассылка в очереди: текст, подпись магазина, как отписаться', $bc['recipients'] === 1 && str_contains($msg, 'Новое поступление!') && str_contains($msg, 'Тест-Мода') && str_contains($msg, 'Не присылать новости'), $msg);
check('узбекский текст пустой — берётся русский', (string) val($db, 'SELECT text_uz FROM broadcasts WHERE id = ?', [$bc['id']]) === 'Новое поступление!');
check('вторая рассылка раньше чем через 3 дня — нельзя', $bcErr('promo', 'Акция', '') === 'err.broadcast_too_often' && Broadcasts::nextAllowedAt(1) !== null);
$db->exec('UPDATE broadcasts SET created_at = NOW() - INTERVAL 4 DAY');
$db->exec("UPDATE clients SET news_opt_out = 1 WHERE telegram_chat_id = '700'");
check('отписавшиеся не получают', Broadcasts::recipients(1) === [] && $bcErr('promo', 'Акция', '') === 'err.broadcast_no_recipients');
[$stopTxt] = ClientBotService::reply('stop_yes', '700', ClientBotService::clientsOfChat('700'));
check('«Да, отключить» отвязывает все карточки чата', ClientBotService::clientsOfChat('700') === []);

// =====================================================================================================
echo "== Бот персонала по ролям (этап 4.5)\n";
$db->exec("UPDATE users SET telegram_chat_id = '901', language = 'ru' WHERE id = 1");
$owner = AdminBotService::findStaff('901');
$cashier = AdminBotService::findStaff('900');
check('бот узнаёт роль по чату', ($owner['role'] ?? '') === 'owner' && ($cashier['role'] ?? '') === 'cashier' && AdminBotService::findStaff('12345') === null);
check('кнопки: владельцу 3 ряда, кассиру 1', count(AdminBotService::keyboard('owner', 'ru')['keyboard']) === 3 && count(AdminBotService::keyboard('cashier', 'ru')['keyboard']) === 1);
check('кассиру «Сегодня» и «Касса» недоступны', AdminBotService::reply('📊 Сегодня', $cashier) === I18n::tIn('ru', 'tg.staff.no_access')
    && AdminBotService::reply('/cash', $cashier) === I18n::tIn('ru', 'tg.staff.no_access'));
$todayTxt = (string) AdminBotService::reply('📊 Сегодня', $owner);
check('владельцу «Сегодня»: продажи, касса, просрочка', str_contains($todayTxt, 'Итог дня') && str_contains($todayTxt, 'Просрочено сейчас'), $todayTxt);
check('«Касса» без смены', AdminBotService::reply('💵 Касса', $owner) === I18n::tIn('ru', 'tg.staff.cash_closed'));
check('«Должники»: клиент с просрочкой', str_contains((string) AdminBotService::reply('⏰ Должники', $owner), 'Клиент Один'));
check('остаток товара по слову «остаток» и по-узбекски', str_contains((string) AdminBotService::reply('остаток Плат', $cashier), 'Платье')
    && str_contains((string) AdminBotService::reply('qoldiq Шарф', $cashier), 'Шарф'));
check('любой другой текст — поиск клиента своего филиала', str_contains((string) AdminBotService::reply('Клиент', $cashier), 'Клиент Один'));
$db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('telegram_staff_bot_token', 'TEST-NOT-REAL')");
$staffQ = fn(string $kind) => rows($db, "SELECT user_id, chat_id, message FROM notifications_log WHERE audience = 'staff' AND kind = ? AND status = 'queued'", [$kind]);
AdminBotService::notifyOwner(1, 'cash_out', ['amount' => '30 000', 'note' => 'пакеты', 'user' => 'Кассир'], ['reason' => 'shift.reason_expense']);
$q = $staffQ('event_cash_out');
check('выдача из кассы — только владельцу, причина переведена', count($q) === 1 && $q[0]['chat_id'] === '901' && str_contains($q[0]['message'], 'Расход') && str_contains($q[0]['message'], 'пакеты'), $q);
$shiftSvc = new \App\Services\ShiftService($db);
$shiftSvc->open(1, 2, 100000);
$closedShift = $shiftSvc->close(1, 2, 90000);
AdminBotService::notifyShiftClosed(1, $closedShift['shift_id']);
$q = $staffQ('z_report');
check('Z-отчёт владельцу с тревогой о недостаче', count($q) === 1 && str_contains($q[0]['message'], '⚠️') && str_contains($q[0]['message'], '-10 000'), $q);
check('утренний список — кассиру, не владельцу', AdminBotService::sendMorningList(1) === 1 && array_column($staffQ('morning_list'), 'user_id') === [2]);
check('итог дня — владельцу', AdminBotService::sendDailySummary(1, date('Y-m-d')) === 1 && array_column($staffQ('daily_summary'), 'user_id') === [1]);
check('отключённый сотрудник ничего не получает', (int) val($db, "SELECT COUNT(*) FROM notifications_log WHERE audience = 'staff' AND user_id = 3") === 0);
$db->exec("DELETE FROM app_settings WHERE setting_key = 'telegram_staff_bot_token'");

// =====================================================================================================
echo "== Договор файлом для Telegram (этап 4.6)\n";
$planRow = rows($db, 'SELECT * FROM installment_plans WHERE id = ?', [$s['plan_id']])[0];
$db->exec("UPDATE clients SET passport_series = 'AA', passport_number = '1234567', address = 'Фаргона' WHERE id = 1");
$docData = [
    'sale'      => rows($db, 'SELECT * FROM sales WHERE id = ?', [$s['sale_id']])[0],
    'plan'      => $planRow,
    'client'    => rows($db, 'SELECT * FROM clients WHERE id = 1')[0],
    'items'     => rows($db, "SELECT si.quantity, si.unit_price, si.line_total, p.model FROM sale_items si JOIN products p ON p.id = si.product_id WHERE si.sale_id = ? AND si.payment_method = 'installment'", [$s['sale_id']]),
    'schedule'  => (new DebtService($db))->schedules([(int) $s['plan_id']])[(int) $s['plan_id']],
    'remaining' => 0.0,
    'shop'      => \App\Core\ShopInfo::all(),
];
$html = \App\Controllers\SaleController::contractHtml($docData + ['docLang' => 'ru', 'standalone' => true]);
check('договор: номер, покупатель с паспортом, товар в рассрочку, все сроки', str_contains($html, $receipt) && str_contains($html, 'AA 1234567')
    && str_contains($html, 'Платье') && !str_contains($html, 'Шарф') && substr_count($html, '<tr><td>') >= 3 + 1, mb_substr(strip_tags($html), 0, 300));
check('файл самодостаточный: стили внутри, без скриптов и кнопок', str_contains($html, '.print-doc') && !preg_match('/<script|<link |<form/i', $html));
check('имя клиента с кавычками экранируется', !str_contains(\App\Controllers\SaleController::contractHtml(array_replace_recursive($docData, ['client' => ['full_name' => '<b>x</b>']]) + ['docLang' => 'ru', 'standalone' => true]), '<b>x</b>'));
$htmlUz = \App\Controllers\SaleController::contractHtml($docData + ['docLang' => 'uz', 'standalone' => true]);
check('договор на узбекском', str_contains($htmlUz, 'SHARTNOMASI'));
check('без токена бота договор не отправляется', TelegramNotifier::sendDocument(TelegramNotifier::CLIENT, '700', 'd.html', $html) === false);

// =====================================================================================================
echo "\n== Свой текст договора из настроек (этап 5.2)\n";
$contract = fn(string $lang, array $over = []) => \App\Controllers\SaleController::contractHtml(array_replace_recursive($docData, $over) + ['docLang' => $lang, 'standalone' => true]);
check('пустое поле — текст по умолчанию', ContractTemplate::custom('ru') === null && $contract('ru') === $html);
$db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('contract_template_ru', '   \n  ')");
check('поле из одних пробелов — тоже текст по умолчанию', ContractTemplate::custom('ru') === null && $contract('ru') === $html);
$tpl = "Мы, {seller}, и <script>alert(1)</script> {client}, паспорт {passport}, чек {receipt} от {date}.\n"
    . "## Раздел <b>жирный</b>\n{schedule}\nСумма {total} {cur}, взнос {down}, срок {months} мес., ИНН {inn}. {unknown}";
$db->prepare("UPDATE app_settings SET setting_value = ? WHERE setting_key = 'contract_template_ru'")->execute([$tpl]);
$own = $contract('ru', ['client' => ['full_name' => '<img src=x onerror=alert(2)>{receipt}']]);
check('свой текст: подстановки на месте', str_contains($own, 'AA 1234567') && str_contains($own, (string) $receipt)
    && str_contains($own, date('d.m.Y', strtotime($docData['sale']['created_at']))) && str_contains($own, 'мес., ИНН ____________'), strip_tags($own));
check('свой текст: HTML владельца экранирован', !str_contains($own, '<script>alert') && str_contains($own, '&lt;script&gt;alert(1)&lt;/script&gt;')
    && str_contains($own, '<h3>Раздел &lt;b&gt;жирный&lt;/b&gt;</h3>'));
check('свой текст: имя клиента экранировано и не раскрывает подстановки', !str_contains($own, '<img src=x') && str_contains($own, '&lt;img src=x onerror=alert(2)&gt;{receipt}'));
check('свой текст: неизвестная подстановка остаётся как есть', str_contains($own, '{unknown}'));
check('свой текст: график на месте строки {schedule}, таблица товаров добавлена в конец', strpos($own, 'Раздел') < strpos($own, '<th>№</th>')
    && strpos($own, '<th>№</th>') < strpos($own, 'Сумма') && strpos($own, 'Сумма') < strpos($own, 'Платье'));
check('свой текст: стандартных пунктов нет, заголовок и подписи есть', !str_contains($own, I18n::tIn('ru', 'contract.p3_1'))
    && str_contains($own, I18n::tIn('ru', 'contract.title', ['n' => $receipt])) && str_contains($own, 'doc-sign'));
check('узбекский без своего текста — по умолчанию', $contract('uz') === $htmlUz);
check('образец в настройках — текст по умолчанию с подстановками', str_contains(ContractTemplate::defaultText('ru'), '{client}')
    && str_contains(ContractTemplate::defaultText('uz'), '{schedule}') && str_contains(ContractTemplate::defaultText('uz'), I18n::tIn('uz', 'contract.p4_2')));
$sample = ContractTemplate::render(ContractTemplate::defaultText('ru'), ['client' => 'Клиент Один'], ['items' => '<table id="i"></table>', 'schedule' => '<table id="s"></table>']);
check('образец рендерится: таблицы по одному разу', substr_count($sample, 'id="i"') === 1 && substr_count($sample, 'id="s"') === 1 && str_contains($sample, 'Клиент Один'));
check('текст договора меняет только владелец (settings.manage)', Permissions::allows('owner', 'settings.manage')
    && !Permissions::allows('manager', 'settings.manage') && !Permissions::allows('cashier', 'settings.manage'));
$db->exec("DELETE FROM app_settings WHERE setting_key = 'contract_template_ru'");

// =====================================================================================================
echo "\n== База недоступна в командной строке (этап 5: старт бота раньше базы)\n";
// Отдельный процесс PHP с недоступной базой (порт 1): раньше Database делал http_response_code() + die(),
// бот завершался с кодом 0, а в лог шло «headers already sent»; теперь — исключение, которое бот ловит и повторяет.
$runPhp = function (array $args) use ($tmpDir): array {
    $env = getenv() + [];
    $env['QARZ_DB_HOST'] = '127.0.0.1';
    $env['QARZ_DB_PORT'] = '1';
    $env['QARZ_RUN_DIR'] = $tmpDir;
    $p = proc_open(array_merge([PHP_BINARY, '-d', 'display_errors=stderr'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__), $env);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($p), $out];
};
[$code, $out] = $runPhp(['-r', 'require "app/autoload.php"; try { App\Core\Database::connection(); echo "CONNECTED"; }'
    . ' catch (App\Core\DatabaseUnavailable $e) { echo "UNAVAILABLE:" . $e->getMessage() . "<<"; }']);
check('Database в CLI бросает DatabaseUnavailable, а не завершает процесс', str_starts_with($out, 'UNAVAILABLE:'), $out);
check('без HTTP-ответа и предупреждений', !preg_match('/Warning|headers already sent|http_response_code/i', $out), $out);
// Подробности (SQLSTATE) уходят только в лог (AppLog; без файла лога — в stderr), в текст исключения — нет.
$excText = preg_match('/UNAVAILABLE:(.*?)<</s', $out, $m) ? $m[1] : '';
check('в тексте исключения нет подробностей подключения', $excText === I18n::t('fatal.db_connect'), $excText);
[$code, $out] = $runPhp(['scripts/bot_worker.php', '--once']);
check('бот --once без базы: код 1 и понятная ошибка', $code === 1 && str_contains($out, 'Ошибка:'), "код {$code}: {$out}");
check('бот --once без базы: без «headers already sent»', !preg_match('/Warning|headers already sent/i', $out), $out);

// =====================================================================================================
echo "== Аудит 5.4: повтор денежной формы, токены в логе, подпись пароля\n";
$savedSession = $_SESSION ?? [];
$savedPost = $_POST;
$_SESSION = [];
$_SERVER['REQUEST_URI'] = '/debts/5/pay';
preg_match('/value="([a-f0-9]{32})"/', App\Core\FormOnce::field(), $mm);
$once = $mm[1] ?? '';
check('FormOnce::field — случайный ключ из 32 hex', strlen($once) === 32 && $once !== (preg_match('/value="([a-f0-9]{32})"/', App\Core\FormOnce::field(), $m2) ? $m2[1] : ''));
$_POST = ['_csrf' => 'a', '_once' => $once, 'amount' => '10 000', 'payment_method' => 'cash'];
check('новая форма — не повтор', App\Core\FormOnce::replayed() === null);
App\Core\FormOnce::remember('/debts');
check('та же форма второй раз — повтор, перенаправление туда же', App\Core\FormOnce::replayed() === '/debts');
$_POST['_csrf'] = 'b';
check('другой CSRF-токен (после повторного входа) не мешает узнать повтор', App\Core\FormOnce::replayed() === '/debts');
$_POST['amount'] = '5 000';
check('тот же ключ, но другая сумма («Назад» и другой платёж) — проводится', App\Core\FormOnce::replayed() === null);
$_POST['amount'] = '10 000';
$_SERVER['REQUEST_URI'] = '/debts/6/pay';
check('тот же ключ, другой план — проводится', App\Core\FormOnce::replayed() === null);
$_POST = ['amount' => '10 000'];
App\Core\FormOnce::remember('/x');
check('без ключа (старая вкладка, скрипт) — без проверки, как раньше', App\Core\FormOnce::replayed() === null && count($_SESSION['form_once']) === 1);
$_POST = ['_once' => '../../etc', 'amount' => '1'];
check('ключ не hex — не принимается', App\Core\FormOnce::replayed() === null);
for ($i = 0; $i < 70; $i++) {
    $_POST = ['_once' => str_pad(dechex($i), 32, '0', STR_PAD_LEFT)];
    App\Core\FormOnce::remember('/cash');
}
check('в сеансе хранится не больше 50 ключей', count($_SESSION['form_once']) === 50);
$_SESSION = $savedSession;
$_POST = $savedPost;

$tok = '1234567890:AAH' . str_repeat('x', 32);
check('токен бота в тексте ошибки лога заменён', !str_contains(App\Core\AppLog::redact("cURL error for https://api.telegram.org/bot{$tok}/getUpdates"), 'AAH')
    && str_contains(App\Core\AppLog::redact("https://api.telegram.org/bot{$tok}/x"), 'bot***/x')
    && !str_contains(App\Core\AppLog::redact("token {$tok}"), 'AAH'));
check('обычный текст лога не меняется', App\Core\AppLog::redact('Sale create failed: 12:30 sold out') === 'Sale create failed: 12:30 sold out');
$h1 = password_hash('one-password', PASSWORD_DEFAULT);
check('подпись пароля: та же для того же хеша, другая после смены, сам хеш не виден',
    Auth::passwordSignature($h1) === Auth::passwordSignature($h1) && Auth::passwordSignature($h1) !== Auth::passwordSignature(password_hash('one-password', PASSWORD_DEFAULT))
    && !str_contains($h1, Auth::passwordSignature($h1)) && strlen(Auth::passwordSignature($h1)) === 16);

// =====================================================================================================
echo "== Фото клиентов: только вошедшему сотруднику своего филиала (этап 5.5)\n";
/** Решение маршрута GET /uploads/clients/{file} в этом же процессе: [код ответа, байты файла, который отдали бы]. */
$fetchPhoto = function (string $file, ?array $session): array {
    $saved = $_SESSION ?? [];
    $_SESSION = $session ?? [];
    [$code, $path, $mime] = App\Controllers\ClientController::resolvePhoto($file);
    $_SESSION = $saved;
    return [$code, $path !== null ? (string) file_get_contents($path) : '', $mime];
};
$jpeg = function (string $path): void {
    $im = imagecreatetruecolor(4, 4);
    imagejpeg($im, $path);
    imagedestroy($im);
};
$storeDir = App\Core\Upload::dirFor('clients');
$legacyDir = App\Core\Upload::legacyClientDir();
@mkdir($storeDir, 0755, true);
@mkdir($legacyDir, 0755, true);
$tag = 'sectest_' . getmypid();
$jpeg("{$storeDir}/{$tag}_a.jpg");
$db->prepare('UPDATE clients SET photo = ? WHERE id = 1')->execute(["/uploads/clients/{$tag}_a.jpg"]);
$cashierSess = ['user_id' => 2, 'role' => 'cashier', 'branch_id' => 1];
$otherBranch = ['user_id' => 3, 'role' => 'manager', 'branch_id' => 2];

check('фото клиентов сохраняются вне public/', !str_contains(str_replace('\\', '/', $storeDir), '/public/') && str_ends_with(str_replace('\\', '/', $storeDir), '/storage/uploads/clients'));
check('фото товаров остаются в public/uploads/products', str_ends_with(str_replace('\\', '/', App\Core\Upload::dirFor('products')), '/public/uploads/products'));
[$c, $b] = $fetchPhoto("{$tag}_a.jpg", null);
check('без входа → 403, файл не отдан', $c === 403 && !str_starts_with($b, "\xFF\xD8"), $c);
[$c, $b] = $fetchPhoto("{$tag}_a.jpg", $cashierSess);
check('кассиру своего филиала → 200, это JPEG', $c === 200 && str_starts_with($b, "\xFF\xD8"), $c);
[$c, $b] = $fetchPhoto("{$tag}_a.jpg", $otherBranch);
check('сотруднику чужого филиала → 404', $c === 404 && !str_starts_with($b, "\xFF\xD8"), $c);
$jpeg("{$storeDir}/{$tag}_free.jpg");
[$c] = $fetchPhoto("{$tag}_free.jpg", $cashierSess);
check('файл, не привязанный ни к одному клиенту, → 404', $c === 404, $c);
foreach (['../../config/config.php', '..\\..\\x.jpg', "{$tag}_a.php", "{$tag}_a.jpg.php", '.htaccess', ''] as $bad) {
    [$c] = $fetchPhoto($bad, $cashierSess);
    check('имя «' . $bad . '» не принимается → 404', $c === 404, $c);
}
check('Upload::safeName — только имена, которые создаёт загрузка', App\Core\Upload::safeName('a1b2c3.jpg') === 'a1b2c3.jpg'
    && App\Core\Upload::safeName('demo_01.webp') === 'demo_01.webp' && App\Core\Upload::safeName('a/b.jpg') === null && App\Core\Upload::safeName('x.svg') === null);
// Файл, оставшийся в старой публичной папке: при первом показе переносится в storage и больше не лежит в public/.
$jpeg("{$legacyDir}/{$tag}_old.jpg");
$db->prepare('UPDATE clients SET photo = ? WHERE id = 2')->execute(["/uploads/clients/{$tag}_old.jpg"]);
[$c, $b] = $fetchPhoto("{$tag}_old.jpg", $cashierSess);
check('старое фото из public/uploads/clients отдаётся и переносится в storage', $c === 200 && str_starts_with($b, "\xFF\xD8")
    && is_file("{$storeDir}/{$tag}_old.jpg") && !is_file("{$legacyDir}/{$tag}_old.jpg"), $c);
$jpeg("{$legacyDir}/{$tag}_m1.jpg");
$jpeg("{$legacyDir}/{$tag}_m2.png");
file_put_contents("{$legacyDir}/{$tag}_evil.php", '<?php echo 1;');
$moved = App\Core\Upload::migrateLegacyClientPhotos();
check('перенос при запуске (migrate.php/setup.php): фото переехали, чужие файлы не тронуты', $moved === 2
    && is_file("{$storeDir}/{$tag}_m1.jpg") && is_file("{$storeDir}/{$tag}_m2.png") && !is_file("{$legacyDir}/{$tag}_m1.jpg")
    && is_file("{$legacyDir}/{$tag}_evil.php") && !is_file("{$storeDir}/{$tag}_evil.php"), $moved);
check('повторный перенос ничего не делает', App\Core\Upload::migrateLegacyClientPhotos() === 0);
@unlink("{$legacyDir}/{$tag}_evil.php");
$routerSrc = (string) file_get_contents(dirname(__DIR__) . '/scripts/router.php');
check('scripts/router.php не отдаёт /uploads/clients/ как статический файл', str_contains($routerSrc, "'/uploads/clients/'") && str_contains($routerSrc, '!$isClientPhoto'));
check('.htaccess и web.config ведут /uploads/clients/ в index.php',
    str_contains((string) file_get_contents(dirname(__DIR__) . '/public/.htaccess'), 'RewriteRule ^uploads/clients/ index.php')
    && str_contains((string) file_get_contents(dirname(__DIR__) . '/public/web.config'), '<match url="^uploads/clients/.*" />'));
check('путь в базе прежний — бэкап и восстановление не меняются', str_starts_with((string) val($db, 'SELECT photo FROM clients WHERE id = 1'), '/uploads/clients/'));
foreach (glob("{$storeDir}/{$tag}_*") ?: [] as $f) {
    @unlink($f);
}
$db->exec('UPDATE clients SET photo = NULL WHERE id IN (1, 2)');

// =====================================================================================================
echo "\n== Этап 5.6: предупреждение о HTTP в локальной сети\n";
$srvBackup = $_SERVER;
$lan = function (string $host, ?string $https = null): bool {
    $_SERVER['HTTP_HOST'] = $host;
    unset($_SERVER['HTTPS']);
    if ($https !== null) {
        $_SERVER['HTTPS'] = $https;
    }
    return App\Core\Auth::insecureNetworkAccess();
};
check('HTTP с этого же компьютера (localhost, 127.0.0.1, [::1], порт) — без предупреждения',
    !$lan('localhost') && !$lan('localhost:8080') && !$lan('127.0.0.1:8000') && !$lan('[::1]:8080') && !$lan('qarz.localhost'));
check('HTTP по адресу в сети (192.168.1.50, имя компьютера) — предупреждение', $lan('192.168.1.50') && $lan('192.168.1.50:8080') && $lan('shop-pc'));
check('HTTPS по сети — без предупреждения; HTTPS=off считается HTTP', !$lan('192.168.1.50', 'on') && $lan('192.168.1.50', 'off'));
check('командная строка без Host — без предупреждения', !$lan(''));
check('cookie сеанса Secure — тот же признак HTTPS', (function () use ($lan) { $lan('192.168.1.50', 'on'); return App\Core\Auth::isSecureRequest(); })()
    && (function () use ($lan) { $lan('192.168.1.50'); return !App\Core\Auth::isSecureRequest(); })());
$_SERVER = $srvBackup;
$loginView = (string) file_get_contents(dirname(__DIR__) . '/app/Views/auth/login.php');
$layoutView = (string) file_get_contents(dirname(__DIR__) . '/app/Views/layout.php');
$settingsView = (string) file_get_contents(dirname(__DIR__) . '/app/Views/settings/index.php');
// Этап 7.2: баннеры над страницами убраны — предупреждение владельцу строкой в «Настройках».
check('предупреждение на странице входа и владельцу в настройках', str_contains($loginView, 'insecureNetworkAccess()')
    && str_contains($settingsView, "Auth::role() === 'owner' && Auth::insecureNetworkAccess()"));
check('баннера открытия смены в каркасе больше нет — чип смены ведёт в «Кассу»',
    !str_contains($layoutView, 'shift-banner') && (bool) preg_match('#<a href="/cash" class="ui-chip shell-shift#', $layoutView));

// =====================================================================================================
echo "\n== Этап 6: white-label (название, логотип, валюта, пояс) и данные вне папки программы\n";
use App\Core\Brand;
use App\Core\Clock;
use App\Core\Paths;
use App\Core\Settings;
use App\Core\Upload;

$uploadsTmp = $tmpDir . '/uploads';
@mkdir($uploadsTmp, 0775, true);
putenv('QARZ_UPLOADS_DIR=' . $uploadsTmp);
check('Paths: загрузки из QARZ_UPLOADS_DIR (desktop держит их вне программы)', Paths::uploads() === str_replace('\\', '/', $uploadsTmp)
    && Paths::uploadsOutsidePublic() && Upload::dirFor('products') === Paths::uploads() . '/products');
putenv('QARZ_STORAGE_DIR=' . $tmpDir . '/storage');
check('Paths: storage и фото клиентов из QARZ_STORAGE_DIR', Upload::dirFor('clients') === str_replace('\\', '/', $tmpDir) . '/storage/uploads/clients');
putenv('QARZ_STORAGE_DIR');

$db->exec("DELETE FROM app_settings WHERE setting_key IN ('shop_name', 'shop_logo', 'currency_label', 'timezone')");
Brand::reset();
I18n::resetCurrency();
check('по умолчанию — нейтральное название продукта, не чужой магазин', Brand::name() === 'ShopBase' || Brand::name() === (string) (App\Core\Config::get('company', [])['name'] ?? ''), Brand::name());
check('по умолчанию — значок программы', Brand::customLogo() === null && Brand::logoUrl() === Brand::DEFAULT_LOGO && is_file(dirname(__DIR__) . '/public' . Brand::DEFAULT_LOGO));
Settings::set('shop_name', 'Лавка «Ромашка»');
Brand::reset();
check('название из настроек — Brand::name()', Brand::name() === 'Лавка «Ромашка»');
check('{shop} в текстах ботов подставляется сам (ru и uz)', str_contains(I18n::tIn('ru', 'tg.client.reminder_default', ['name' => 'Али']), 'Лавка «Ромашка»')
    && str_contains(I18n::tIn('uz', 'tg.client.overdue', ['name' => 'Ali', 'remaining' => '1', 'cur' => 'x']), 'Лавка «Ромашка»'));
check('явно переданный shop важнее', str_contains(I18n::tIn('ru', 'tg.bot.menu', ['shop' => 'Другой']), 'Другой'));
check('manifest — название магазина и квадрат с инициалами (без логотипа значка «ShopBase» нет, 7.10)', Brand::manifest()['name'] === 'Лавка «Ромашка»'
    && Brand::manifest()['icons'][0]['src'] === Brand::markUrl() && Brand::logoUrl() === Brand::markUrl() && Brand::iconType() === 'image/svg+xml');

// Нигде в программе не зашит чужой магазин.
$hard = [];
foreach (array_merge(glob(dirname(__DIR__) . '/app/Views/*/*.php') ?: [], glob(dirname(__DIR__) . '/app/Views/*.php') ?: [],
                     glob(dirname(__DIR__) . '/lang/*.php') ?: [], glob(dirname(__DIR__) . '/app/Core/*.php') ?: []) as $f) {
    $txt = (string) file_get_contents($f);
    if (stripos($txt, 'made in moda') !== false || stripos($txt, 'madeinmoda') !== false || str_contains($txt, 'logo.gif')) {
        $hard[] = basename($f);
    }
}
check('«Made in Moda» и logo.gif не зашиты в шаблонах, переводах и ядре', $hard === [], $hard);
$viewsUsingBrand = 0;
foreach (['layout.php', 'auth/login.php', 'auth/setup.php', 'sales/receipt.php', 'sales/contract.php', 'sales/schedule.php', 'cash/report.php'] as $v) {
    $txt = (string) file_get_contents(dirname(__DIR__) . '/app/Views/' . $v);
    $viewsUsingBrand += (str_contains($txt, 'Brand::') || str_contains($txt, "\$shop['shop_name']")) ? 1 : 0;
}
check('шапка, вход, мастер, чек, договор, график и Z-отчёт берут название/логотип магазина', $viewsUsingBrand === 7, $viewsUsingBrand);

// Валюта и часовой пояс.
check('валюта по умолчанию — из языкового файла', I18n::t('common.currency') === I18n::defaultCurrency());
Settings::set('currency_label', '₸');
I18n::resetCurrency();
check('своя валюта — во всём интерфейсе и в сообщениях', I18n::t('common.currency') === '₸' && I18n::tIn('uz', 'common.currency') === '₸'
    && View::money(1500) === '1 500 ₸');
Settings::set('currency_label', null);
I18n::resetCurrency();
Settings::set('timezone', 'Asia/Almaty');
Clock::apply($db);
check('часовой пояс из настроек — для PHP и сессии базы', date_default_timezone_get() === 'Asia/Almaty'
    && $db->query('SELECT @@session.time_zone')->fetchColumn() === (new DateTimeImmutable('now', new DateTimeZone('Asia/Almaty')))->format('P'));
Settings::set('timezone', 'Mars/Olympus');
Clock::apply($db);
check('неизвестный пояс в базе — не применяется (пояс по умолчанию)', date_default_timezone_get() === Clock::DEFAULT);
$db->exec("DELETE FROM app_settings WHERE setting_key = 'timezone'");
Clock::apply($db);
$db->exec("SET time_zone = '+05:00'");

// Загрузка логотипа: проверка содержимого, размеры, перекодирование в PNG, SVG — нет.
$mkFile = function (string $name, string $bytes) use ($tmpDir): array {
    $path = $tmpDir . '/' . $name;
    file_put_contents($path, $bytes);
    return ['name' => $name, 'type' => 'image/png', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)];
};
$png = function (int $w, int $h): string {
    $im = imagecreatetruecolor($w, $h);
    imagefilledrectangle($im, 0, 0, $w, $h, imagecolorallocate($im, 20, 120, 60));
    ob_start();
    imagepng($im);
    return (string) ob_get_clean();
};
[$ok, $url] = Upload::logo($mkFile('wide.png', $png(1200, 400)));
$saved = $ok ? $uploadsTmp . '/brand/' . basename($url) : '';
$sz = $ok ? getimagesize($saved) : false;
check('PNG принимается: /uploads/brand/logo_….png, уменьшен до 512 px', $ok && (bool) preg_match('#^/uploads/brand/logo_[0-9a-f]{20}\.png$#', $url)
    && $sz !== false && $sz[0] === 512 && $sz[1] === 171 && $sz[2] === IMAGETYPE_PNG, [$ok, $url, $sz]);
$svg = '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(2)</script><rect width="10" height="10"/></svg>';
[$ok2, $err2] = Upload::logo($mkFile('logo.svg', $svg));
check('SVG (может нести скрипт) не принимается', !$ok2 && $err2 === I18n::t('upload.logo_bad_type'), $err2);
[$ok3] = Upload::logo($mkFile('fake.png', "<?php echo 'pwned'; ?>"));
check('PHP-код под видом .png не принимается', !$ok3);
$gifPoly = "GIF89a\x10\x00\x10\x00\x80\x00\x00\xff\xff\xff\x00\x00\x00!\xf9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x10\x00\x10\x00\x00\x02\x0e\x84\x8f\xa9\xcb\xed\x0f\xa3\x9c\xb4\xda\x8b\xb3\xde\xbc\x00;"
    . "<?php system('id'); ?>";
[$ok4, $url4] = Upload::logo($mkFile('poly.gif', $gifPoly));
$bytes4 = $ok4 ? (string) file_get_contents($uploadsTmp . '/brand/' . basename($url4)) : '';
check('GIF с приклеенным PHP — перерисован в чистый PNG, кода в файле нет', $ok4 && str_starts_with($bytes4, "\x89PNG") && !str_contains($bytes4, '<?php'), [$ok4, $url4]);
[$ok5, $err5] = Upload::logo($mkFile('tiny.png', $png(8, 8)));
check('слишком маленькая картинка — отказ', !$ok5 && $err5 === I18n::t('upload.logo_bad_size'));
$big = $mkFile('big.png', $png(20, 20));
$big['size'] = 3 * 1024 * 1024;
[$ok6, $err6] = Upload::logo($big);
check('больше 2 МБ — отказ', !$ok6 && $err6 === I18n::t('upload.logo_too_big'));
[$ok7] = Upload::logo(['error' => UPLOAD_ERR_NO_FILE]);
check('без файла — не «успех»', !$ok7);

Settings::set('shop_logo', $url);
Brand::reset();
check('логотип из настроек — в шапке, favicon и manifest', Brand::logoUrl() === $url && Brand::iconUrl() === $url && Brand::iconType() === 'image/png'
    && Brand::manifest()['icons'][0]['src'] === $url);
foreach (['/uploads/brand/../../config/config.php', '/uploads/brand/x.php', 'https://evil.example/logo.png', '/uploads/clients/a.png',
          'javascript:alert(1)', '/assets/img/../../../config/config.php', '/uploads/brand/nope_missing.png'] as $badUrl) {
    Settings::set('shop_logo', $badUrl);
    Brand::reset();
    if (Brand::customLogo() !== null) {
        check('чужой/опасный адрес логотипа отброшен: ' . $badUrl, false);
    }
}
check('чужие и опасные адреса логотипа в настройках не используются (подставляются инициалы магазина)', Brand::customLogo() === null && Brand::logoUrl() === Brand::markUrl());
check('файл старого логотипа находится для удаления, чужой путь — нет', Brand::uploadedFile($url) !== null && Brand::uploadedFile('/uploads/brand/../x.png') === null);

// Роутер desktop-версии отдаёт загрузки из папки данных, но только картинки и только из неё.
$router = (string) file_get_contents(dirname(__DIR__) . '/scripts/router.php');
check('роутер: /uploads/ из QARZ_UPLOADS_DIR, только картинки, без выхода из папки, фото клиентов — мимо',
    str_contains($router, "getenv('QARZ_UPLOADS_DIR')") && str_contains($router, '!$isClientPhoto') && str_contains($router, "str_starts_with(\$file, \$base . DIRECTORY_SEPARATOR)")
    && !str_contains($router, "'svg'"));
putenv('QARZ_UPLOADS_DIR');
$db->exec("DELETE FROM app_settings WHERE setting_key IN ('shop_name', 'shop_logo')");
Brand::reset();
foreach (glob($uploadsTmp . '/brand/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($uploadsTmp . '/brand');
@rmdir($uploadsTmp);

// =====================================================================================================
echo "\n== Этап 7.1: тема оформления, режим разработки, печать всегда светлая\n";
$themeCol = rows($db, "SELECT COLUMN_TYPE, COLUMN_DEFAULT, IS_NULLABLE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users' AND COLUMN_NAME = 'theme'")[0] ?? [];
check('users.theme — ENUM(light, dark), NOT NULL, по умолчанию light',
    ($themeCol['COLUMN_TYPE'] ?? '') === "enum('light','dark')" && trim((string) ($themeCol['COLUMN_DEFAULT'] ?? ''), "'") === 'light'
    && ($themeCol['IS_NULLABLE'] ?? '') === 'NO', $themeCol);
$db->prepare("INSERT INTO users (branch_id, full_name, username, password_hash, role) VALUES (1, 'Тема', 'theme_new', 'x', 'cashier')")->execute();
check('новый пользователь получает светлую тему', val($db, "SELECT theme FROM users WHERE username = 'theme_new'") === 'light');
$db->exec("DELETE FROM users WHERE username = 'theme_new'");
$normOk = Auth::normalizeTheme('dark') === 'dark';
foreach (['light', 'DARK', ' dark', 'system', '', null, 1, true, ['dark'], 'auto'] as $v) {
    $normOk = $normOk && Auth::normalizeTheme($v) === 'light';
}
check("Auth::normalizeTheme: только 'dark' → dark, всё остальное → light", $normOk);
$savedSession = $_SESSION ?? [];
$_SESSION = ['theme' => 'dark'];
check('Auth::theme() без входа — светлая (даже если в сеансе dark)', Auth::theme() === 'light');
$_SESSION = ['user_id' => 1, 'theme' => 'dark'];
check('Auth::theme() у вошедшего с dark — dark', Auth::theme() === 'dark');
$_SESSION = ['user_id' => 1, 'theme' => 'evil"><script>'];
check('Auth::theme() с мусором в сеансе — light', Auth::theme() === 'light');
$_SESSION = $savedSession;

$prevDebug = getenv('APP_DEBUG');
putenv('APP_DEBUG=0');
check('Config::debug() при APP_DEBUG=0 — выключен', App\Core\Config::debug() === false);
putenv('APP_DEBUG=1');
check('Config::debug() при APP_DEBUG=1 — включён', App\Core\Config::debug() === true);
putenv('APP_DEBUG=0');
ob_start();
@(new App\Controllers\DevController())->ui();        // http_response_code() в CLI после вывода — только предупреждение
$devOut = (string) ob_get_clean();
check('DevController::ui при выключенном debug — страница 404, образца компонентов нет',
    str_contains($devOut, I18n::t('errors.not_found')) && !str_contains($devOut, 'dev-ui__sheet'), mb_substr($devOut, 0, 200));
$prevDebug === false ? putenv('APP_DEBUG') : putenv('APP_DEBUG=' . $prevDebug);
$cfgInstaller = (string) @file_get_contents(dirname(__DIR__) . '/config/config.example.php');
check('в образце настроек установщика нет app_debug', !str_contains($cfgInstaller, "'app_debug'") || str_contains($cfgInstaller, "'app_debug' => false"));

$css = (string) file_get_contents(dirname(__DIR__) . '/public/assets/css/app.css');
check('app.css не следует теме Windows (нет @media prefers-color-scheme)', !str_contains((string) preg_replace('#/\*.*?\*/#s', '', $css), 'prefers-color-scheme'));
check('app.css: тёмная палитра только по [data-theme="dark"]', str_contains($css, '[data-theme="dark"]'));
$printViews = ['sales/receipt', 'sales/contract', 'sales/schedule', 'cash/report', 'barcodes/print', 'auth/login', 'auth/setup'];
$withTheme = [];
foreach ($printViews as $pv) {
    $f = dirname(__DIR__) . '/app/Views/' . $pv . '.php';
    if (!is_file($f)) {
        $withTheme[] = $pv . ' (нет файла)';
    } elseif (str_contains((string) file_get_contents($f), 'data-theme')) {
        $withTheme[] = $pv;
    }
}
check('печатные шаблоны, вход и мастер — без data-theme (всегда светлые)', $withTheme === [], $withTheme);

// =====================================================================================================
echo "\n== Этап 7.2: меню из 8 разделов, вкладки, старые адреса\n";
use App\Core\Nav;
$navAs = function (?string $role): array {
    $_SESSION['role'] = $role;
    $keys = array_keys(Nav::sections());
    unset($_SESSION['role']);
    return $keys;
};
check('владелец видит 8 разделов по порядку', $navAs('owner') === ['home', 'sell', 'clients', 'goods', 'codes', 'cash', 'reports', 'settings'], $navAs('owner'));
check('кассир видит те же 8 разделов (у каждого есть доступная вкладка)', count($navAs('cashier')) === 8, $navAs('cashier'));
$hrefAs = function (string $role, string $key): string {
    $_SESSION['role'] = $role;
    $h = Nav::sections()[$key]['href'] ?? '';
    unset($_SESSION['role']);
    return $h;
};
check('«Отчёты»: владельцу — «Деньги», кассиру — «Чеки» (нет права reports.view — нет вкладки)',
    $hrefAs('owner', 'reports') === '/reports/income' && $hrefAs('cashier', 'reports') === '/reports/sales');
$tabsAs = function (string $role, string $path, array $q = []): array {
    $_SESSION['role'] = $role;
    $t = Nav::tabs($path, $q);
    unset($_SESSION['role']);
    return array_map(fn ($x) => $x['href'] . ($x['current'] ? '*' : ''), $t);
};
check('вкладки «Отчётов» у владельца: Деньги, Чеки, Возвраты, Товары и клиенты',
    $tabsAs('owner', '/reports/sales') === ['/reports/income', '/reports/sales*', '/reports/returns', '/reports'], $tabsAs('owner', '/reports/sales'));
check('у кассира в «Отчётах» одна вкладка — полосы вкладок нет', $tabsAs('cashier', '/reports/sales') === [], $tabsAs('cashier', '/reports/sales'));
check('у кассира в «Товарах» нет вкладок «Приход» и «Категории»', $tabsAs('cashier', '/products') === ['/products*', '/products/stock'], $tabsAs('cashier', '/products'));
check('«Склад» (7.7) — /products/stock, «Категории» — на /products/categories, «Приход» (7.6) — на /products/receive',
    $tabsAs('owner', '/products/stock') === ['/products', '/products/receive', '/products/stock*', '/products/categories']
    && $tabsAs('owner', '/products/stock/5/labels') === ['/products', '/products/receive', '/products/stock*', '/products/categories']
    && $tabsAs('owner', '/products/categories') === ['/products', '/products/receive', '/products/stock', '/products/categories*']
    && $tabsAs('owner', '/products/receive') === ['/products', '/products/receive*', '/products/stock', '/products/categories']
    && $tabsAs('owner', '/products/receive/3/labels') === ['/products', '/products/receive*', '/products/stock', '/products/categories'],
    json_encode([$tabsAs('owner', '/products/stock'), $tabsAs('owner', '/products/receive')]));
check('«Клиенты и долги» — один экран (7.5): полосы вкладок раздела нет ни на списке, ни в карточке, ни на «Напомнить всем»',
    $tabsAs('owner', '/clients/5') === [] && $tabsAs('owner', '/clients/debts') === [] && $tabsAs('owner', '/debts/mass') === []
    && $hrefAs('cashier', 'clients') === '/clients');
check('раздел по адресу: /sales/create — «Продать», чек — «Отчёты», /dashboard — «Главная»',
    Nav::activeSection('/sales/create') === 'sell' && Nav::activeSection('/sales/12/receipt') === 'reports'
    && Nav::activeSection('/dashboard') === 'home' && Nav::activeSection('/dashboard/overview') === 'reports' && Nav::activeSection('/settings/activity') === 'settings');
check('старые адреса → новые места, запрос сохраняется',
    Nav::movedTo('/debts?status=overdue&q=a') === '/clients/debts?status=overdue&q=a' && Nav::movedTo('/dashboard/overview') === '/reports/income'
    && Nav::movedTo('/sales') === '/reports/sales' && Nav::movedTo('/returns/') === '/reports/returns' && Nav::movedTo('/categories') === '/products/categories'
    && Nav::movedTo('/sales/create') === null && Nav::movedTo('/clients') === null);
$indexPhp = (string) file_get_contents(dirname(__DIR__) . '/public/index.php');
check('формы на старых адресах не тронуты: POST /sales, /categories, /debts/{id}/pay',
    str_contains($indexPhp, "\$router->post('/sales', [\$sales, 'store'])") && str_contains($indexPhp, "\$router->post('/categories', [\$categories, 'store'])")
    && str_contains($indexPhp, "\$router->post('/debts/{id}/pay'"));
check('новые страницы закрыты теми же правами (контроллеры не менялись): возвраты, категории, отчёты',
    str_contains((string) file_get_contents(dirname(__DIR__) . '/app/Controllers/ReturnController.php'), "requirePermission('returns.manage')")
    && str_contains((string) file_get_contents(dirname(__DIR__) . '/app/Controllers/CategoryController.php'), "requirePermission('products.manage')"));
check('переключатель темы — в шапке, а не в боковом меню',
    (bool) preg_match('#<header class="shell-top">.*?action="/settings/theme" class="ui-mode".*?</header>#s', $layoutView)
    && !preg_match('#<aside class="sidebar".*?ui-mode.*?</aside>#s', $layoutView));

// =====================================================================================================
echo "\n== Этап 7.8: права выдаёт владелец\n";
check('миграция 016: таблица user_permissions', (bool) val($db, "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'user_permissions'"));
check('без отличий — права как у набора роли', Permissions::overridesFor(2) === []
    && Permissions::effective('cashier', []) === Permissions::preset('cashier'));
$changes = Permissions::saveFor(2, 'cashier', array_merge(Permissions::preset('cashier'), ['returns.manage', 'products.view_cost', 'staff.manage', 'backup.download']));
check('выдал кассиру «Возвраты» и «Закупку»: в базе ровно 2 отличия', rows($db, 'SELECT ability, allowed FROM user_permissions WHERE user_id = 2 ORDER BY ability')
    === [['ability' => 'products.view_cost', 'allowed' => 1], ['ability' => 'returns.manage', 'allowed' => 1]], json_encode(rows($db, 'SELECT * FROM user_permissions')));
check('журнал получает, что изменилось', $changes === ['+returns.manage', '+products.view_cost'], json_encode($changes));
check('«только владелец» прямым списком не выдаются', !in_array('staff.manage', array_keys(Permissions::overridesFor(2)), true)
    && !Permissions::allowsUser(2, 'cashier', 'staff.manage') && !Permissions::allowsUser(2, 'cashier', 'backup.download'));
$db->exec("INSERT INTO user_permissions (user_id, ability, allowed) VALUES (2, 'backup.restore', 1), (2, 'settings.manage', 1)");
check('записанное вручную в базу «только владелец» не действует и не читается', !Permissions::allowsUser(2, 'cashier', 'backup.restore')
    && !Permissions::allowsUser(2, 'cashier', 'settings.manage') && !array_key_exists('backup.restore', Permissions::overridesFor(2)));
$db->exec("DELETE FROM user_permissions WHERE ability IN ('backup.restore', 'settings.manage')");

// Права действуют на уже вошедшего сотрудника со следующего запроса: Auth сверяет сеанс с базой на каждом запросе.
$sync = new ReflectionMethod(Auth::class, 'syncWithDatabase');
$savedSess = $_SESSION ?? [];
$_SESSION = ['user_id' => 2, 'role' => 'cashier', 'branch_id' => 1, 'pw_sig' => Auth::passwordSignature((string) val($db, 'SELECT password_hash FROM users WHERE id = 2'))];
$sync->invoke(null);
$canReturns = Auth::can('returns.manage');
Permissions::saveFor(2, 'cashier', Permissions::preset('cashier'));
$stillCached = Auth::can('returns.manage');
$sync->invoke(null);
check('вошедший кассир: выдано — может; отозвали — со следующего запроса нельзя', $canReturns && $stillCached && !Auth::can('returns.manage'));
Permissions::saveFor(2, 'cashier', array_diff(Permissions::preset('cashier'), ['sales.create']));
$sync->invoke(null);
check('отобрали «Продавать» — нет права и нет раздела «Продать» в меню', !Auth::can('sales.create') && !array_key_exists('sell', App\Core\Nav::sections()));
Permissions::saveFor(2, 'manager', Permissions::preset('manager'));
$sync->invoke(null);
check('набор «Менеджер» → роль в базе и в сеансе manager, отличий нет', val($db, 'SELECT role FROM users WHERE id = 2') === 'manager'
    && Auth::role() === 'manager' && Permissions::overridesFor(2) === [] && Auth::can('reports.view'));
$_SESSION = ['user_id' => 1, 'role' => 'owner', 'branch_id' => 1, 'pw_sig' => Auth::passwordSignature((string) val($db, 'SELECT password_hash FROM users WHERE id = 1'))];
$db->exec("INSERT INTO user_permissions (user_id, ability, allowed) VALUES (1, 'reports.view', 0)");
$sync->invoke(null);
check('владельца отличия не ограничивают (даже записанные вручную)', Auth::can('reports.view') && Auth::can('staff.manage') && Auth::can('backup.restore'));
$db->exec('DELETE FROM user_permissions WHERE user_id = 1');
$threw = false;
try {
    Permissions::saveFor(1, 'cashier', []);
} catch (InvalidArgumentException) {
    $threw = true;
}
check('владелец не может сам себя ограничить: saveFor для владельца — отказ, роль прежняя', $threw && val($db, 'SELECT role FROM users WHERE id = 1') === 'owner');
$threw = false;
try {
    Permissions::saveFor(2, 'owner', []);
} catch (InvalidArgumentException) {
    $threw = true;
}
check('сотруднику нельзя дать набор «владелец»', $threw && val($db, 'SELECT role FROM users WHERE id = 2') === 'manager');
$_SESSION = $savedSess;
Permissions::saveFor(2, 'cashier', Permissions::preset('cashier'));
$settingsSrc = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/SettingsController.php');
check('сохранение прав: только staff.manage, CSRF, журнал действий', (bool) preg_match("/function savePermissions.*?requirePermission\\('staff\\.manage'\\).*?Csrf::requireValid\\(\\).*?Activity::log\\('permissions_change'/s", $settingsSrc));
$productViews = '';
// Этап 7.6: «Новый товар» — панель в products/index.php ($canCost), приход — products/receive.php ($canCost из контроллера).
foreach (['index', 'edit'] as $v) {
    $productViews .= (string) file_get_contents(dirname(__DIR__) . "/app/Views/products/{$v}.php");
}
check('поле закупки в формах товара — только при products.view_cost', substr_count($productViews, "Auth::can('products.view_cost')") === 2
    && str_contains($productViews, '<?php if ($canCost): ')
    && str_contains((string) file_get_contents(dirname(__DIR__) . '/app/Views/products/receive.php'), '<?php if ($canCost): ?>'));
check('бот сотрудников берёт права из «Сотрудники»: выдали кассиру отчёты — кнопок 3 ряда',
    count(AdminBotService::keyboard('cashier', 'ru', true)['keyboard']) === 3 && count(AdminBotService::keyboard('manager', 'ru', false)['keyboard']) === 1);
check('журнал: подпись действия ru и uz', I18n::t('log.permissions_change') !== 'log.permissions_change');

// =====================================================================================================
echo "\n== Этап 7.3: главная и режим скрытности\n";
$savedSess = $_SESSION ?? [];
$ownerSess = ['user_id' => 1, 'role' => 'owner', 'branch_id' => 1, 'full_name' => 'Владелец', 'perm_overrides' => []];
$cashSess = ['user_id' => 2, 'role' => 'cashier', 'branch_id' => 1, 'full_name' => 'Кассир Один', 'perm_overrides' => []];
// Пароли и блокировки могли поменять блоки выше (восстановление копии) — задаём известные.
$db->prepare("UPDATE users SET username = 'owner', password_hash = ?, role = 'owner', is_active = 1, failed_logins = 0, locked_until = NULL WHERE id = 1")
    ->execute([password_hash('owner-pass-1', PASSWORD_DEFAULT)]);
$db->prepare("UPDATE users SET password_hash = ? WHERE id = 2")->execute([password_hash('cash-pass-1', PASSWORD_DEFAULT)]);
$db->exec("UPDATE users SET is_active = 0 WHERE role = 'owner' AND branch_id = 1 AND id <> 1");
// Должник с просрочкой: первый платёж графика — 10 дней назад.
$planId = (int) val($db, 'SELECT id FROM installment_plans ORDER BY id LIMIT 1');
$db->prepare('UPDATE installment_schedule SET due_date = DATE_SUB(CURDATE(), INTERVAL 10 DAY) WHERE plan_id = ? ORDER BY due_date LIMIT 1')->execute([$planId]);
$clientName = (string) val($db, 'SELECT c.full_name FROM installment_plans ip JOIN clients c ON c.id = ip.client_id WHERE ip.id = ?', [$planId]);
$lateAmount = (float) val($db, 'SELECT SUM(amount_due - amount_paid) FROM installment_schedule WHERE due_date < CURDATE() AND amount_paid + 0.005 < amount_due');
$fmt = fn(float $v): string => number_format($v, 0, '.', ' ');
/** Страница в этом же процессе: сеанс, адрес, вывод контроллера (layout тоже). */
$page = function (array $sess, string $uri, callable $fn): string {
    $_SESSION = $sess;
    $_SERVER['REQUEST_URI'] = $uri;
    Privacy::resetZone();
    ob_start();
    @$fn();
    $out = (string) ob_get_clean();
    Privacy::resetZone();
    return $out;
};
$mainOf = function (string $html): string {
    $a = strpos($html, '<main');
    $b = strpos($html, '</main>');
    return $a !== false && $b !== false ? substr($html, $a, $b - $a) : $html;
};
$dash = fn(array $s): string => $page($s, '/dashboard', fn() => (new App\Controllers\DashboardController())->home());

$_SESSION = $ownerSess;
check('по умолчанию суммы скрыты (в сеансе ничего нет)', Privacy::hidden() && !Privacy::shown());
$hiddenHtml = $dash($ownerSess);
$hiddenMain = $mainOf($hiddenHtml);
check('скрыто: в ответе /dashboard нет имени должника', $clientName !== '' && !str_contains($hiddenHtml, $clientName), $clientName);
check('скрыто: в ответе /dashboard нет сумм (ни одного числа «1 234»), есть «• • •»',
    !preg_match('/\d{1,3}(?: \d{3})+/u', $hiddenMain) && substr_count($hiddenMain, 'ui-mask') >= 4 && !str_contains($hiddenMain, 'data-pay-plan'),
    preg_match('/\d{1,3}(?: \d{3})+/u', $hiddenMain, $m) ? $m[0] : '');
check('скрыто: панель «Суммы и долги скрыты» и кнопка «Показать»', str_contains($hiddenMain, 'ui-veil') && str_contains($hiddenHtml, 'action="/privacy/show"')
    && str_contains($hiddenHtml, 'data-amounts="hidden"'));
$shownSess = $ownerSess + ['amounts_shown' => true, 'amounts_seen_at' => time()];
$shownHtml = $dash($shownSess);
check('показано: должник одной строкой и его сумма есть (проверка сама себя)', str_contains($shownHtml, $clientName)
    && str_contains($shownHtml, $fmt($lateAmount)) && substr_count($shownHtml, 'class="home-row"') >= 1 && str_contains($shownHtml, 'action="/privacy/hide"'), $fmt($lateAmount));
check('показано: вкладки Сегодня / Просрочили / На неделе, открыта «Просрочили»', str_contains($shownHtml, 'id="dueTab-today"')
    && str_contains($shownHtml, 'id="dueTab-week"') && (bool) preg_match('/id="dueTab-late"[^>]*aria-selected="true"/', $shownHtml));

// Первый /dashboard после входа всегда скрыт — даже если до выхода суммы были показаны.
$_SESSION = $shownSess;
$loginOk = @Auth::attempt('owner', 'owner-pass-1');
check('вход сбрасывает показ: после входа скрыто', ($loginOk[0] ?? false) === true && Privacy::hidden());
$afterLogin = $dash($_SESSION);
check('первый /dashboard после входа — скрыт (нет имени и сумм)', !str_contains($afterLogin, $clientName) && !preg_match('/\d{1,3}(?: \d{3})+/u', $mainOf($afterLogin)));
$db->exec('DELETE FROM activity_log WHERE action = \'login\' AND created_at >= CURDATE()');

// Остальные «зоны»: касса, отчёты, «Клиенты и долги» — имени должника и сумм нет; показано — есть.
$zones = [
    '/clients' => fn() => (new App\Controllers\ClientController())->index(),
    '/clients/debts' => fn() => (new App\Controllers\DebtController())->index(),
    '/reports' => fn() => (new App\Controllers\ReportController())->index(),
    '/reports/income' => fn() => (new App\Controllers\DashboardController())->overview(),
    '/reports/sales' => fn() => (new App\Controllers\SaleController())->index(),
    '/cash' => fn() => (new App\Controllers\CashController())->index(),
];
$leaks = [];
$shownOk = [];
foreach ($zones as $uri => $fn) {
    $h = $mainOf($page($ownerSess, $uri, $fn));
    if (str_contains($h, $clientName) || preg_match('/\d{1,3}(?: \d{3})+/u', $h)) {
        $leaks[] = $uri;
    }
    $s = $mainOf($page($shownSess, $uri, $fn));
    $shownOk[$uri] = (bool) preg_match('/\d{1,3}(?: \d{3})+/u', $s) || str_contains($s, $clientName);
}
check('скрыто: касса, отчёты, чеки, «Клиенты и долги» — без имён должников и сумм', $leaks === [], $leaks);
check('показано: на тех же страницах суммы есть (проверка сама себя)', !in_array(false, $shownOk, true), $shownOk);
$chart = $page($ownerSess, '/dashboard/chart-data', fn() => (new App\Controllers\DashboardController())->chartData());
check('скрыто: данные графика (/dashboard/chart-data) не отдаются', str_contains($chart, '"hidden":true') && !preg_match('/\d{4,}/', $chart), $chart);
$_SESSION = $ownerSess;
Privacy::resetZone();
check('не «зона» (чек, окно платежа, карточка) — суммы видны и при скрытии', View::money(1500000) === '1 500 000 ' . I18n::t('common.currency'));
$reportSrc = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/ReportController.php');
check('выгрузка CSV при скрытых суммах не отдаётся', (bool) preg_match('/function exportCsv.*?Privacy::hidden\(\).*?Location: \/reports/s', $reportSrc));
$saleSrc = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/SaleController.php');
check('после продажи главная снова скрыта (Privacy::hide в store)', (bool) preg_match('/function store.*?->create\(.*?Privacy::hide\(\);.*?receipt/s', $saleSrc));

// Автоскрытие: сервер прячет, если запросов не было дольше срока (+ запас на /session/ping раз в минуту).
check('Privacy::isExpired: 2 мин — через 3,5 мин скрыто, через 1 мин нет; «никогда» — нет',
    Privacy::isExpired(1000, 1000 + 210, 2) && !Privacy::isExpired(1000, 1000 + 60, 2) && !Privacy::isExpired(1000, 1000 + 99999, 0));
check('Privacy::normalizeAutoHide: только 1/2/5/0, остальное — 2', Privacy::normalizeAutoHide('5') === 5 && Privacy::normalizeAutoHide('0') === 0
    && Privacy::normalizeAutoHide('3') === 2 && Privacy::normalizeAutoHide(null) === 2 && Privacy::normalizeAutoHide('x') === 2 && Privacy::normalizeAutoHide(-1) === 2);
$_SESSION = $ownerSess + ['amounts_shown' => true, 'amounts_seen_at' => time() - 600];
Privacy::onRequest('/dashboard');
$expired = Privacy::hidden();
$_SESSION = $ownerSess + ['amounts_shown' => true, 'amounts_seen_at' => time() - 30];
Privacy::onRequest('/session/ping');
check('запрос после 10 мин простоя — скрыто; через 30 с — показано и простой отсчитывается заново',
    $expired && Privacy::shown() && (int) $_SESSION['amounts_seen_at'] >= time() - 1);
$db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('privacy_autohide_minutes', '0')");
$_SESSION = $ownerSess + ['amounts_shown' => true, 'amounts_seen_at' => time() - 99999];
Privacy::onRequest('/dashboard');
check('«никогда» — не прячется само', Privacy::shown());
$db->exec("DELETE FROM app_settings WHERE setting_key = 'privacy_autohide_minutes'");

// «Показывать только по PIN владельца» и право hide.show_without_pin (этап 7.8 → 7.3).
$_SESSION = $cashSess;
check('настройка выключена (по умолчанию) — кассиру PIN не нужен', !Privacy::pinRequired() && !Privacy::needsPin());
$db->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('privacy_require_pin', '1')");
check('включена — кассиру без права нужен пароль владельца', Privacy::pinRequired() && Privacy::needsPin());
$_SESSION = $cashSess + ['perm_overrides' => ['hide.show_without_pin' => true]];
$_SESSION['perm_overrides'] = ['hide.show_without_pin' => true];
check('выдали «Видеть суммы без пароля владельца» — пароль не нужен', !Privacy::needsPin());
$_SESSION = $ownerSess;
check('владельцу пароль не нужен никогда', !Privacy::needsPin());
$_SESSION = $cashSess;
check('пароль кассира не подходит, пароль владельца — подходит', !Privacy::checkOwnerPin('cash-pass-1') && !Privacy::checkOwnerPin('')
    && Privacy::checkOwnerPin('owner-pass-1'));
for ($i = 0; $i < 5; $i++) {
    Privacy::checkOwnerPin('wrong-' . $i);
}
check('5 неверных подряд — пауза 5 минут, даже верный пароль не принимается', Privacy::pinLockedFor() > 240 && !Privacy::checkOwnerPin('owner-pass-1'));
$_SESSION = ['user_id' => 3, 'role' => 'manager', 'branch_id' => 2, 'full_name' => 'Менеджер Два', 'perm_overrides' => ['hide.show_without_pin' => false]];
check('владелец другого филиала не подтверждает (пароль владельца филиала 1 в филиале 2 не подходит)', !Privacy::checkOwnerPin('owner-pass-1'));
$db->exec("DELETE FROM app_settings WHERE setting_key = 'privacy_require_pin'");
$privSrc = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/PrivacyController.php');
$indexSrc = (string) file_get_contents(dirname(__DIR__) . '/public/index.php');
check('/privacy/show и /privacy/hide — только POST, вход и CSRF; PIN проверяется на сервере',
    str_contains($indexSrc, "\$router->post('/privacy/show'") && str_contains($indexSrc, "\$router->post('/privacy/hide'")
    && !str_contains($indexSrc, "\$router->get('/privacy/") && substr_count($privSrc, 'Csrf::requireValid()') === 2
    && (bool) preg_match('/function show.*?needsPin\(\).*?checkOwnerPin.*?Privacy::show\(\)/s', $privSrc));
check('настройка «Скрытие сумм» — только владелец (settings.manage) и CSRF', (bool) preg_match("/function savePrivacy.*?requirePermission\\('settings\\.manage'\\).*?Csrf::requireValid\\(\\)/s", $settingsSrc)
    && str_contains($indexSrc, "\$router->post('/settings/privacy'"));
check('переводы режима скрытности ru и uz', I18n::t('privacy.veil_title') !== 'privacy.veil_title' && I18n::t('shell.show') !== 'shell.show');
// =====================================================================================================
echo "\n== Этап 7.5: «Клиенты и долги» — один раздел, строка на клиента\n";
use App\Services\ClientDebts;
$cdRows = (new ClientDebts($db))->rows(1);
$oldDebts = $db->query(
    "SELECT COALESCE(SUM(GREATEST(ip.total_amount - COALESCE(paid.total_paid,0), 0)), 0) AS r, COALESCE(SUM(COALESCE(od.overdue_amount, 0)), 0) AS o
     FROM installment_plans ip JOIN clients c ON c.id = ip.client_id JOIN sales s ON s.id = ip.sale_id
     LEFT JOIN (SELECT plan_id, SUM(amount) AS total_paid FROM installment_payments GROUP BY plan_id) paid ON paid.plan_id = ip.id
     " . App\Services\DebtService::SCHEDULE_JOIN . " WHERE s.branch_id = 1 AND ip.status IN ('active','overdue')"
)->fetch();
$newDebt = round(array_sum(array_column($cdRows, 'debt')), 2);
$newLate = round(array_sum(array_column($cdRows, 'overdue')), 2);
check('сверка с прежними «Долгами»: долг и просрочка по клиентам = суммам по планам (тот же запрос, что был)',
    $newDebt > 0 && abs($newDebt - (float) $oldDebts['r']) < 0.01 && abs($newLate - (float) $oldDebts['o']) < 0.01,
    "new {$newDebt}/{$newLate}, old {$oldDebts['r']}/{$oldDebts['o']}");
check('одна строка на клиента (без повторов)', count($cdRows) === count(array_unique(array_column($cdRows, 'id')))
    && count($cdRows) === (int) val($db, 'SELECT COUNT(*) FROM clients WHERE branch_id = 1'));
$dueCnt = $db->query(
    "SELECT COUNT(DISTINCT CASE WHEN sch.due_date = CURDATE() THEN c.id END) AS today,
            COUNT(DISTINCT CASE WHEN sch.due_date < CURDATE() THEN c.id END) AS late,
            COUNT(DISTINCT CASE WHEN sch.due_date > CURDATE() AND sch.due_date <= DATE_ADD(CURDATE(), INTERVAL 7 DAY) THEN c.id END) AS week
     FROM installment_schedule sch JOIN installment_plans ip ON ip.id = sch.plan_id JOIN sales s ON s.id = ip.sale_id JOIN clients c ON c.id = ip.client_id
     WHERE s.branch_id = 1 AND ip.status IN ('active','overdue') AND sch.amount_paid + 0.005 < sch.amount_due"
)->fetch();
$tabCnt = fn(string $t): int => count(array_filter($cdRows, fn($r) => ClientDebts::inTab($r, $t)));
check('вкладки Просрочили / Платят сегодня / На неделе считают клиентов так же, как «Кто должен заплатить» на главной',
    $tabCnt('overdue') === (int) $dueCnt['late'] && $tabCnt('today') === (int) $dueCnt['today'] && $tabCnt('week') === (int) $dueCnt['week'] && $tabCnt('overdue') >= 1,
    [$tabCnt('overdue'), $tabCnt('today'), $tabCnt('week'), $dueCnt]);
$lateRow = array_values(array_filter($cdRows, fn($r) => $r['overdue'] > 0))[0] ?? null;
$lateClientPlans = $lateRow ? ((new ClientDebts($db))->openPlans(1, [(int) $lateRow['id']])[(int) $lateRow['id']] ?? []) : [];
check('открытые планы клиента: остаток в сумме = долгу строки, «по графику» = просрочке, плитки графика',
    $lateRow && abs(array_sum(array_column($lateClientPlans, 'remaining')) - $lateRow['debt']) < 0.01
    && abs(array_sum(array_column($lateClientPlans, 'due')) - $lateRow['overdue']) < 0.01
    && in_array('late', array_column($lateClientPlans[0]['tiles'] ?? [], 'state'), true));

$clientsPage = fn(array $s, string $uri = '/clients') => $page($s, $uri, fn() => (new App\Controllers\ClientController())->index());
$cl = $mainOf($clientsPage($shownSess));
$ids = [];
preg_match_all('/<tr data-client="(\d+)"/', $cl, $ids);
check('показано: таблица по клиентам, в строке «Принять» с планами клиента, панель справа и данные панели',
    count($ids[1]) === count($cdRows) && count($ids[1]) === count(array_unique($ids[1])) && str_contains($cl, 'data-pay-plans=')
    && str_contains($cl, 'id="clientPanel"') && str_contains($cl, 'id="clients-data"') && str_contains($cl, $fmt($newDebt)), count($ids[1]));
$clOver = $mainOf($page($shownSess, '/clients?tab=overdue', function () { $_GET = ['tab' => 'overdue']; (new App\Controllers\ClientController())->index(); $_GET = []; }));
check('вкладка «Просрочили»: только клиенты с просрочкой, вкладка отмечена',
    substr_count($clOver, '<tr data-client=') === $tabCnt('overdue') && (bool) preg_match('/data-tab="overdue" aria-current="page"/', $clOver));
$clDebts = $mainOf($page($shownSess, '/clients/debts', fn() => (new App\Controllers\DebtController())->index()));
check('/clients/debts (было /debts) — тот же экран на «Должниках»; старое ?status=overdue понимается',
    (bool) preg_match('/data-tab="debtors" aria-current="page"/', $clDebts) && substr_count($clDebts, '<tr data-client=') === $tabCnt('debtors')
    && (bool) preg_match('/data-tab="overdue" aria-current="page"/', $mainOf($page($shownSess, '/clients/debts?status=overdue',
        function () { $_GET = ['status' => 'overdue']; (new App\Controllers\DebtController())->index(); $_GET = []; }))));
$clHidden = $mainOf($clientsPage($ownerSess));
check('скрыто: на /clients нет ни таблицы, ни панели, ни имён, ни сумм — панель «Суммы и долги скрыты»',
    str_contains($clHidden, 'ui-veil') && !str_contains($clHidden, 'data-client') && !str_contains($clHidden, 'clients-data') && !str_contains($clHidden, $clientName)
    && !preg_match('/\d{1,3}(?: \d{3})+/u', $clHidden));
$noPaySess = $cashSess + ['amounts_shown' => true, 'amounts_seen_at' => time()];
$noPaySess['perm_overrides'] = ['sales.create' => false, 'clients.create' => false];
$clCash = $mainOf($clientsPage($noPaySess));
check('кнопки по правам: без «Продавать» нет «Принять» и «Продать», без «Добавлять клиентов» — «Новый клиент» и «Сменить фото»',
    !str_contains($clCash, 'data-pay-plans=') && !str_contains($clCash, 'data-panel-pay') && !str_contains($clCash, 'data-panel-sell')
    && !str_contains($clCash, 'href="/clients/create"') && !str_contains($clCash, 'data-photo-open') && str_contains($clCash, '<tr data-client='));
$clientSrc = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/ClientController.php');
check('«Сменить фото»: только POST /clients/{id}/photo, право clients.create, CSRF, свой филиал',
    str_contains($indexSrc, "\$router->post('/clients/{id}/photo'") && !str_contains($indexSrc, "\$router->get('/clients/{id}/photo'")
    && (bool) preg_match("/function updatePhoto.*?requirePermission\\('clients\\.create'\\).*?Csrf::requireValid\\(\\).*?branch_id = :b.*?Upload::image/s", $clientSrc));
$_SESSION = $ownerSess;
check('меню: «Клиенты и долги» — один раздел без полосы вкладок, ведёт на /clients',
    (Nav::sections()['clients']['href'] ?? '') === '/clients' && Nav::tabs('/clients') === [] && Nav::tabs('/clients/debts') === []
    && Nav::activeSection('/clients/debts') === 'clients' && Nav::activeSection('/debts/mass') === 'clients');
check('переводы 7.5 ru и uz', I18n::t('cl.tab_week') !== 'cl.tab_week' && I18n::t('cl.photo_change') !== 'cl.photo_change');
$_SESSION = $savedSess;
unset($_SERVER['REQUEST_URI']);

// =====================================================================================================
echo "== Этап 7.6: товары, категории, приход; одни правила сжатия фото\n";
$photoDir = sys_get_temp_dir() . '/qarz_photo_' . bin2hex(random_bytes(4));
@mkdir($photoDir, 0777, true);
putenv('QARZ_UPLOADS_DIR=' . $photoDir . '/uploads');
putenv('QARZ_STORAGE_DIR=' . $photoDir . '/storage');
$phone = $photoDir . '/phone.jpg';
file_put_contents($phone, (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/make_test_photo.php')));
$phoneBytes = (string) file_get_contents($phone);
check('тестовый снимок: 4000×3000, EXIF с поворотом 6 и «GPS»', (getimagesize($phone)[0] ?? 0) === 4000
    && Upload::jpegOrientation($phoneBytes) === 6 && Upload::hasMetadata($phoneBytes, IMAGETYPE_JPEG) && str_contains($phoneBytes, 'QARZ-GPS'));
$upload = static function (string $path, string $subdir): array {
    $copy = $path . '.' . bin2hex(random_bytes(3));
    copy($path, $copy);
    return Upload::image(['error' => UPLOAD_ERR_OK, 'size' => filesize($copy), 'tmp_name' => $copy], $subdir);
};
$fileOf = static fn (string $url): string => str_starts_with($url, '/uploads/clients/')
    ? Upload::dirFor('clients') . '/' . basename($url) : Paths::uploads() . substr($url, strlen('/uploads'));
$webp = function_exists('imagewebp');
foreach (['products' => 1600, 'clients' => 1280, 'categories' => 1000] as $sub => $side) {
    [$ok, $url] = $upload($phone, $sub);
    $f = $ok ? $fileOf($url) : '';
    $info = $ok ? @getimagesize($f) : false;
    $bytes = $ok ? (string) file_get_contents($f) : '';
    $thumb = $ok ? Upload::thumbPath($f) : '';
    $tinfo = $ok ? @getimagesize($thumb) : false;
    check("{$sub}: 4000×3000 → длинная сторона {$side}, повёрнут по EXIF (портрет), ≤ 400 КБ, " . ($webp ? 'WebP' : 'JPEG'),
        $ok && $info !== false && max($info[0], $info[1]) === $side && $info[1] > $info[0] && strlen($bytes) <= 400 * 1024
        && $info[2] === ($webp ? IMAGETYPE_WEBP : IMAGETYPE_JPEG), json_encode([$url, $info[0] ?? 0, $info[1] ?? 0, strlen($bytes)]));
    check("{$sub}: без EXIF/XMP — «координат» в файле нет", $ok && !Upload::hasMetadata($bytes, $info[2] ?? 0) && !str_contains($bytes, 'QARZ-GPS') && !str_contains($bytes, 'Exif'));
    check("{$sub}: маленькая копия 320 px рядом, thumbUrl отдаёт её", $tinfo !== false && max($tinfo[0], $tinfo[1]) === Upload::THUMB_SIDE
        && Upload::thumbUrl($url) === preg_replace('/\.(\w+)$/', '_t.$1', $url));
}
check('фото клиентов (и копия) — вне public/, в storage', str_starts_with(Upload::dirFor('clients'), str_replace('\\', '/', $photoDir) . '/storage'));
// Маленький JPEG без метаданных — сохраняется как есть (не пережимается), копии 320 не нужно.
$small = imagecreatetruecolor(300, 200);
imagefill($small, 0, 0, imagecolorallocate($small, 30, 140, 90));
imagejpeg($small, $photoDir . '/small.jpg', 80);
$smallBytes = (string) file_get_contents($photoDir . '/small.jpg');
[$ok, $url] = $upload($photoDir . '/small.jpg', 'products');
check('маленький JPEG без EXIF не пережимается (те же байты), копии нет', $ok && str_ends_with($url, '.jpg')
    && file_get_contents($fileOf($url)) === $smallBytes && Upload::thumbUrl($url) === $url);
// Маленький, но с EXIF — пережимается (метаданные снимаются).
$withExif = "\xFF\xD8" . substr($phoneBytes, 2, 2 + ((ord($phoneBytes[4]) << 8) | ord($phoneBytes[5]))) . substr($smallBytes, 2);
file_put_contents($photoDir . '/small_exif.jpg', $withExif);
[$ok, $url] = $upload($photoDir . '/small_exif.jpg', 'products');
check('маленький, но с EXIF — пережимается без метаданных', $ok && Upload::hasMetadata($withExif, IMAGETYPE_JPEG)
    && !Upload::hasMetadata((string) file_get_contents($fileOf($url)), $webp ? IMAGETYPE_WEBP : IMAGETYPE_JPEG));
// PNG с прозрачностью → WebP (прозрачность сохраняется) или JPEG на белом.
$png = imagecreatetruecolor(1200, 800);
imagesavealpha($png, true);
imagefill($png, 0, 0, imagecolorallocatealpha($png, 0, 0, 0, 127));
imagefilledellipse($png, 600, 400, 500, 500, imagecolorallocate($png, 200, 40, 40));
imagepng($png, $photoDir . '/logo.png');
[$ok, $url] = $upload($photoDir . '/logo.png', 'categories');
$pinfo = $ok ? getimagesize($fileOf($url)) : [0, 0, 0];
check('PNG → ' . ($webp ? 'WebP' : 'JPEG') . ' 1000 px (категория)', $ok && $pinfo[0] === 1000 && $pinfo[2] === ($webp ? IMAGETYPE_WEBP : IMAGETYPE_JPEG));
file_put_contents($photoDir . '/fake.jpg', '<?php echo 1;');
[$ok] = Upload::image(['error' => UPLOAD_ERR_OK, 'size' => 13, 'tmp_name' => $photoDir . '/fake.jpg'], 'products');
check('не картинка — отказ по содержимому', !$ok);
file_put_contents(Paths::uploads() . '/keep.jpg', 'x');
Upload::deleteByUrl('/uploads/products/../keep.jpg');
check('deleteByUrl не выходит из папки раздела', is_file(Paths::uploads() . '/keep.jpg'));
[$ok, $url] = $upload($phone, 'products');
Upload::deleteByUrl($url);
check('deleteByUrl удаляет фото и маленькую копию', $ok && !is_file($fileOf($url)) && !is_file(Upload::thumbPath($fileOf($url))));
putenv('QARZ_UPLOADS_DIR');
putenv('QARZ_STORAGE_DIR');
$rm = static function (string $dir) use (&$rm): void {
    foreach (glob($dir . '/*') ?: [] as $f) {
        is_dir($f) ? $rm($f) : @unlink($f);
    }
    @rmdir($dir);
};
$rm($photoDir);
$uploadSrc = (string) file_get_contents(dirname(__DIR__) . '/app/Core/Upload.php');
check('правила сжатия в одном месте: стороны 1600/1280/1000, WebP 82, JPEG 85, копия 320',
    Upload::MAX_SIDE === ['products' => 1600, 'clients' => 1280, 'categories' => 1000] && Upload::THUMB_SIDE === 320
    && str_contains($uploadSrc, 'WEBP_QUALITY = 82') && str_contains($uploadSrc, 'JPEG_QUALITY = 85'));
check('фото клиента: маленькая копия «_t» отдаётся по фото-владельцу (проверка входа и филиала та же)',
    str_contains($clientSrc, "preg_replace('/_t\\.(jpg|jpeg|png|webp)\$/', '.\$1', \$name)"));

// Размеры с количеством — теперь остаток у каждого (этап 7.17, блок ниже).

// Права и адреса.
$productSrc = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/ProductController.php');
$categorySrc = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/CategoryController.php');
foreach (['store', 'quickStore', 'update', 'delete', 'index'] as $fn) {
    check("категории: {$fn} — только products.manage" . ($fn !== 'index' ? ', CSRF' : ''),
        (bool) preg_match("/function {$fn}\\(.*?\\{\\s*Auth::requirePermission\\('products\\.manage'\\);" . ($fn !== 'index' ? "\\s*Csrf::requireValid\\(\\);" : '') . "/s", $categorySrc));
}
foreach (['receivePage' => false, 'receiveSearch' => false, 'receiveSubmit' => true, 'receive' => false, 'receiveStore' => true] as $fn => $post) {
    check("приход: {$fn} — только products.receive" . ($post ? ', CSRF, без повтора' : ''),
        (bool) preg_match("/function {$fn}\\(.*?\\{\\s*Auth::requirePermission\\('products\\.receive'\\);" . ($post ? "\\s*Csrf::requireValid\\(\\);\\s*FormOnce::redirectIfReplayed\\(\\);" : '') . "/s", $productSrc));
}
check('наклейки на приход — labels.print, только свой филиал', (bool) preg_match("/function receiptLabels\\(.*?requirePermission\\('labels\\.print'\\).*?r\\.branch_id = :b/s", $productSrc));
check('приход — одна транзакция, строки товара блокируются (FOR UPDATE), чужой филиал — откат',
    (bool) preg_match('/function applyReceipt.*?beginTransaction.*?FOR UPDATE.*?rollBack\(\);\s*return null;.*?commit/s', $productSrc));
check('закупка в поиске прихода — только с products.view_cost', (bool) preg_match("/function receiveRows.*?\\\$canCost = Auth::can\\('products\\.view_cost'\\).*?if \\(\\\$canCost\\) \\{\\s*\\\$row\\['cost'\\]/s", $productSrc));
check('закупка при создании и приходе — только с products.view_cost', substr_count($productSrc, "Auth::can('products.view_cost')") >= 4);
check('кассир по умолчанию: не создаёт категории и товары, не проводит приход, не видит закупку',
    !Permissions::allows('cashier', 'products.manage', []) && !Permissions::allows('cashier', 'products.receive', [])
    && !Permissions::allows('cashier', 'products.view_cost', []) && Permissions::allows('manager', 'products.receive', []));
check('новые адреса 7.6 в роутере, старые работают (редирект)', str_contains($indexSrc, "\$router->get('/products/receive', [\$products, 'receivePage'])")
    && str_contains($indexSrc, "\$router->post('/products/receive', [\$products, 'receiveSubmit'])")
    && str_contains($indexSrc, "\$router->post('/categories/quick'") && str_contains($indexSrc, "\$router->get('/products/{id}/receive'")
    && str_contains($indexSrc, "\$router->post('/products/{id}/receive'") && str_contains($productSrc, "header('Location: /products?new=1');"));
check('код с бирки: формат, не «200…» и не «201…» из 13 цифр (7.17), не занят', str_contains($productSrc, "preg_match('/^20[01]\\d{10}\$/', \$code)")
    && str_contains($productSrc, "preg_match('/^[0-9A-Za-z\\-]{4,50}\$/', \$code)"));
$mig = (string) file_get_contents(dirname(__DIR__) . '/database/migrations/017_goods_categories_receipts.sql');
check('миграция 017: categories.color/icon/photo/quick, products.sizes, журнал прихода', str_contains($mig, 'ADD COLUMN quick')
    && str_contains($mig, 'ADD COLUMN photo') && str_contains($mig, 'ADD COLUMN sizes') && str_contains($mig, 'CREATE TABLE IF NOT EXISTS stock_receipt_items'));
check('«Продать»: быстрые категории — только с галочкой quick', str_contains((string) file_get_contents(dirname(__DIR__) . '/app/Controllers/SaleController.php'), 'WHERE c.quick = 1'));
check('переводы 7.6 ru и uz', I18n::t('rcv.submit') !== 'rcv.submit' && I18n::t('gd.sizes') !== 'gd.sizes' && I18n::t('cat.quick') !== 'cat.quick');

// =====================================================================================================
echo "\n== Этап 7.7: склад — два остатка и перемещение\n";
$stockCtl = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/StockController.php');
$stockSvc = (string) file_get_contents(dirname(__DIR__) . '/app/Services/Stock.php');
$saleSvc = (string) file_get_contents(dirname(__DIR__) . '/app/Services/SaleService.php');
$stockView = (string) file_get_contents(dirname(__DIR__) . '/app/Views/products/stock.php');
$productSrc = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/ProductController.php');
check('перемещение: только stock.move, CSRF, без повтора', (bool) preg_match("/function move\\(\\): void\\s*\\{\\s*Auth::requirePermission\\('stock\\.move'\\);\\s*Csrf::requireValid\\(\\);\\s*FormOnce::redirectIfReplayed\\(\\);/s", $stockCtl));
check('старое POST /products/{id}/move — stock.move, CSRF, только свой филиал, через общий Stock::move',
    (bool) preg_match("/function moveLocation\\(int \\\$id\\): void\\s*\\{\\s*Auth::requirePermission\\('stock\\.move'\\);\\s*Csrf::requireValid\\(\\);.*?findOwnedProduct.*?Stock::move\\(/s", $productSrc));
check('наклейки на перемещённое — labels.print, только свой филиал', (bool) preg_match("/function labels\\(int \\\$batch\\).*?requirePermission\\('labels\\.print'\\).*?m\\.branch_id = :b/s", $stockCtl));
check('экран «Склад» — после входа; панель «Переместить» только с Auth::can(stock.move)', (bool) preg_match("/function index\\(\\): void\\s*\\{\\s*Auth::requireLogin\\(\\);/", $stockCtl)
    && str_contains($stockCtl, "'canMove'  => Auth::can('stock.move')") && str_contains($stockView, '<?php if ($canMove): ?><?= Csrf::field() ?>'));
check('закупка склада — только с products.view_cost и при показанных суммах (7.3)', str_contains($stockCtl, "Auth::can('products.view_cost')")
    && str_contains($stockView, '<?php if ($canCost): ?>') && str_contains($stockView, 'Privacy::shown() ?'));
check('Stock::move: одна транзакция, товары по возрастанию id, блокировка товара и строки склада, откат при ошибке',
    (bool) preg_match('/function move\(.*?ksort\(\$clean\).*?beginTransaction.*?FOR UPDATE.*?warehouseQty\(\$db, \$id, true\).*?rollBack/s', $stockSvc)
    && str_contains($stockSvc, "? ' FOR UPDATE' : ''"));
check('больше, чем есть, переместить нельзя (магазин и склад)', str_contains($stockSvc, "'err.move_too_much_wh'") && str_contains($stockSvc, "'err.move_too_much_shop'")
    && str_contains($stockSvc, 'if ($qty > $have)'));
check('продажа: только магазин (общий − склад), «перенесите в магазин», в транзакции — под блокировкой товара',
    str_contains($saleSvc, "'err.sale_in_warehouse'") && (bool) preg_match('/SELECT qty_in_stock FROM products WHERE id = :id FOR UPDATE.*?warehouseQty\(\$this->db, \(int\) \$l\[.product.\]\[.id.\], true\)/s', $saleSvc));
$appSrc = '';
foreach (array_merge(glob(dirname(__DIR__) . '/app/Controllers/*.php'), glob(dirname(__DIR__) . '/app/Services/*.php'), glob(dirname(__DIR__) . '/app/Views/*/*.php')) as $f) {
    $appSrc .= (string) file_get_contents($f);
}
check('products.location больше не читается (колонка оставлена до 7.16 для отката)', !str_contains($appSrc, "location = 'shop'")
    && !str_contains($appSrc, "p.location = :loc") && !str_contains($appSrc, "['location'] === 'warehouse'") && !str_contains($appSrc, "\$product['location']"));
check('кассир по умолчанию не перемещает, менеджер — да', !Permissions::allows('cashier', 'stock.move', []) && Permissions::allows('manager', 'stock.move', []));
check('адреса 7.7 в роутере; старое ?loc=warehouse → /products/stock', str_contains($indexSrc, "\$router->get('/products/stock', [\$stock, 'index'])")
    && str_contains($indexSrc, "\$router->post('/products/stock/move', [\$stock, 'move'])") && str_contains($indexSrc, "\$router->get('/products/stock/{id}/labels'")
    && str_contains($indexSrc, "\$router->post('/products/{id}/move'") && str_contains($productSrc, "header('Location: /products/stock'"));
$mig18 = (string) file_get_contents(dirname(__DIR__) . '/database/migrations/018_stock_locations.sql');
check('миграция 018: product_stock, stock_moves, приход с местом, перенос «дома» в склад', str_contains($mig18, 'CREATE TABLE IF NOT EXISTS product_stock')
    && str_contains($mig18, 'CREATE TABLE IF NOT EXISTS stock_moves') && str_contains($mig18, 'ALTER TABLE stock_receipts ADD COLUMN location')
    && str_contains($mig18, "WHERE location = 'warehouse' AND qty_in_stock > 0"));
check('переводы 7.7 ru и uz', I18n::t('st.panel') !== 'st.panel' && I18n::t('err.sale_in_warehouse') !== 'err.sale_in_warehouse' && I18n::t('rcv.to_wh') !== 'rcv.to_wh');

// =====================================================================================================
echo "\n== Этап 7.10: название и значок магазина для Windows (BrandIcon, brand.json, квадрат с инициалами)\n";
use App\Services\BrandIcon;

check('инициалы: «Made in Moda» → MM, «Лавка «Ромашка»» → ЛР, одно слово — одна буква, без букв — «?»',
    Brand::initials('Made in Moda') === 'MM' && Brand::initials('Лавка «Ромашка»') === 'ЛР' && Brand::initials('zara') === 'Z'
    && Brand::initials('7 Kun') === '7K' && Brand::initials('«»!!') === '?');
$db->exec("DELETE FROM app_settings WHERE setting_key IN ('shop_name', 'shop_logo', 'brand_shortcuts')");
Settings::set('shop_name', '<script>alert(1)</script> "Q&A" Shop');
Brand::reset();
$markSvg = Brand::markSvg();
$markXml = @simplexml_load_string($markSvg);
check('/brand/mark.svg: из названия в SVG попадают только буквы инициалов — ни тегов, ни кавычек; SVG разбирается',
    $markXml !== false && !str_contains($markSvg, '<script') && !str_contains($markSvg, 'alert') && !str_contains($markSvg, 'onload')
    && (string) $markXml->text === Brand::initials(), $markSvg);
check('адрес квадрата меняется вместе с инициалами (браузер не держит старый)', Brand::markUrl() !== (function () {
    Settings::set('shop_name', 'Другое Имя');
    Brand::reset();
    return Brand::markUrl();
})());
check('/brand/mark.svg в роутере: без входа, свой CSP default-src \'none\', nosniff', str_contains($indexSrc, "\$router->get('/brand/mark.svg'")
    && str_contains($indexSrc, "Content-Security-Policy: default-src 'none'") && str_contains($indexSrc, 'X-Content-Type-Options: nosniff'));

putenv('QARZ_BRAND_DIR=' . $tmpDir . '/brandenv');
check('Paths::brand(): из QARZ_BRAND_DIR (лаунчер — <данные>\\brand), иначе storage/brand', Paths::brand() === str_replace('\\', '/', $tmpDir) . '/brandenv');
putenv('QARZ_BRAND_DIR');
check('Paths::brand() по умолчанию — storage/brand', Paths::brand() === Paths::storage() . '/brand');

$brandDir = $tmpDir . '/brand710';
Settings::set('shop_name', 'Лавка «Ромашка»');
$b1 = BrandIcon::write($brandDir);
$ico1 = BrandIcon::parse((string) file_get_contents($brandDir . '/shop.ico'));
check('название без логотипа → shop.ico из инициалов: валидный ICO, кадры 16/24/32/48/64/256 в PNG', $ico1 !== null
    && array_map(fn($f) => $f[0] . 'x' . $f[1], $ico1) === ['16x16', '24x24', '32x32', '48x48', '64x64', '256x256']);
$bj1 = json_decode((string) file_get_contents($brandDir . '/brand.json'), true);
check('brand.json: только название, имя ярлыка, значок, отпечаток, выключатель, версия — без секретов', is_array($bj1)
    && array_keys($bj1) === ['version', 'custom', 'name', 'shortcut', 'icon', 'fingerprint', 'shortcuts', 'updated_at']
    && $bj1['custom'] === true && $bj1['name'] === 'Лавка «Ромашка»' && $bj1['icon'] === 'shop.ico' && $bj1['shortcuts'] === true && $bj1 == $b1, $bj1);
$b2 = BrandIcon::write($brandDir);
check('то же название ещё раз — тот же отпечаток (ярлыки не пересоздаются зря)', $b2['fingerprint'] === $b1['fingerprint']);
Settings::set('shop_name', 'Лавка «Василёк»');
Settings::set(BrandIcon::SETTING_SHORTCUTS, '0');
$b3 = BrandIcon::write($brandDir);
check('новое название — новый отпечаток; выключатель ярлыков попадает в brand.json', $b3['fingerprint'] !== $b1['fingerprint'] && $b3['shortcuts'] === false);
Settings::set(BrandIcon::SETTING_SHORTCUTS, null);

// Логотип: кадры из картинки, широкая вписывается в квадрат с прозрачными полями (не обрезается).
$wide = $tmpDir . '/wide710.png';
$im = imagecreatetruecolor(400, 100);
imagefilledrectangle($im, 0, 0, 400, 100, imagecolorallocate($im, 200, 30, 30));
imagepng($im, $wide);
$frames = BrandIcon::frames($wide, 'X');
$f256 = imagecreatefromstring($frames[5]);
$corner = imagecolorat($f256, 0, 0);
$center = imagecolorat($f256, 128, 128);
check('логотип → кадры значка: широкий вписан в квадрат (поля прозрачные, середина — логотип)', count($frames) === 6
    && (($corner >> 24) & 0x7F) === 127 && (($center >> 16) & 0xFF) > 150 && (($center >> 24) & 0x7F) === 0);
$logoFp = BrandIcon::write($brandDir)['fingerprint'];
check('ICO из PNG-кадров: упаковка и разбор сходятся; не-PNG кадр и мусор — отказ', count(BrandIcon::parse(BrandIcon::ico($frames)) ?? []) === 6
    && BrandIcon::parse('not an icon') === null && BrandIcon::parse("\0\0\1\0\1\0" . str_repeat("\0", 16)) === null
    && (function () { try { BrandIcon::ico(['GIF89a']); return false; } catch (\InvalidArgumentException $e) { return true; } })());

// Ничего не задано — brand.json «не своё», shop.ico удаляется: лаунчер оставит значок программы.
$db->exec("DELETE FROM app_settings WHERE setting_key IN ('shop_name', 'shop_logo')");
$b4 = BrandIcon::write($brandDir);
check('название и логотип не заданы → custom=false, без shop.ico (лаунчер берёт значок программы)', $b4['custom'] === false && $b4['icon'] === ''
    && !is_file($brandDir . '/shop.ico') && $b4['name'] === Brand::name() && $logoFp !== $b4['fingerprint']);
check('имя ярлыка: без \\ / : * ? " < > |, без точек по краям, не длиннее 60; запретные имена Windows → ShopBase',
    BrandIcon::shortcutName('A/B: "c"*? <d>|.') === 'A B c d' && BrandIcon::shortcutName('con') === 'ShopBase' && BrandIcon::shortcutName(' ... ') === 'ShopBase'
    && mb_strlen(BrandIcon::shortcutName(str_repeat('Я', 100))) === 60 && BrandIcon::shortcutName('Made in Moda') === 'Made in Moda');
check('сбой записи значка не ломает сохранение настроек (sync ловит ошибку)', (function () use ($tmpDir) {
    file_put_contents($tmpDir . '/notadir', 'x');
    putenv('QARZ_BRAND_DIR=' . $tmpDir . '/notadir');
    putenv('QARZ_STORAGE_DIR=' . $tmpDir . '/storage710'); // запись в журнал — не в настоящий storage/logs
    $r = BrandIcon::sync();
    putenv('QARZ_BRAND_DIR');
    putenv('QARZ_STORAGE_DIR');
    foreach (glob($tmpDir . '/storage710/logs/*') ?: [] as $f) {
        @unlink($f);
    }
    @rmdir($tmpDir . '/storage710/logs');
    @rmdir($tmpDir . '/storage710');
    return $r === null;
})());
$settingsSrc = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/SettingsController.php');
$setupSrc = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/SetupController.php');
check('«Магазин и логотип» (только settings.manage + CSRF) и мастер пишут brand-файлы; мастер берёт логотип через Upload::logo (SVG нет)',
    (bool) preg_match("/function saveShop\(\): void\s*\{\s*Auth::requirePermission\('settings.manage'\);\s*Csrf::requireValid\(\);/", $settingsSrc)
    && substr_count($settingsSrc, 'BrandIcon::sync()') === 2 && str_contains($setupSrc, 'Upload::logo($logoFile)') && str_contains($setupSrc, 'BrandIcon::sync()'));
check('make_icon.php (значок программы для установщика) упаковывает ICO тем же кодом', str_contains((string) file_get_contents(dirname(__DIR__) . '/installer/tools/make_icon.php'), 'BrandIcon::ico($frames)'));
check('переводы 7.10 ru и uz', I18n::tIn('uz', 'bf.title') !== 'bf.title' && I18n::tIn('ru', 'bp.tray_tip') !== 'bp.tray_tip' && I18n::tIn('uz', 'setup.step_shop') !== 'setup.step_shop');
foreach ([$brandDir . '/shop.ico', $brandDir . '/brand.json', $wide, $tmpDir . '/notadir'] as $f) {
    @unlink($f);
}
@rmdir($brandDir);
Brand::reset();

echo "\n== Этап 7.10b: магазин и логотип в Windows (лаунчер, ярлыки, удаление)\n";
// brand_sync.php — то, что лаунчер зовёт при каждом запуске (старые установки без brand-файлов).
$syncDir = $tmpDir . '/brandsync';
$syncOut = [];
$syncCode = 1;
exec('QARZ_BRAND_DIR=' . escapeshellarg($syncDir) . ' ' . escapeshellarg(PHP_BINARY) . ' '
    . escapeshellarg(dirname(__DIR__) . '/scripts/brand_sync.php') . ' 2>&1', $syncOut, $syncCode);
$syncJson = is_file($syncDir . '/brand.json') ? json_decode((string) file_get_contents($syncDir . '/brand.json'), true) : null;
check('scripts/brand_sync.php пишет brand.json (и shop.ico, если название/логотип заданы) в QARZ_BRAND_DIR, код 0',
    $syncCode === 0 && is_array($syncJson) && isset($syncJson['fingerprint'], $syncJson['shortcut'])
    && (!$syncJson['custom'] || BrandIcon::parse((string) @file_get_contents($syncDir . '/shop.ico')) !== null));
$fp1 = $syncJson['fingerprint'] ?? '';
exec('QARZ_BRAND_DIR=' . escapeshellarg($syncDir) . ' ' . escapeshellarg(PHP_BINARY) . ' '
    . escapeshellarg(dirname(__DIR__) . '/scripts/brand_sync.php') . ' 2>&1', $syncOut, $syncCode);
$syncJson2 = json_decode((string) @file_get_contents($syncDir . '/brand.json'), true);
check('повторный запуск brand_sync.php — тот же отпечаток (ярлыки не пересоздаются каждый раз)', $fp1 !== '' && ($syncJson2['fingerprint'] ?? '') === $fp1);
check('brand_sync.php — только из командной строки', str_contains((string) file_get_contents(dirname(__DIR__) . '/scripts/brand_sync.php'), "PHP_SAPI !== 'cli'"));
foreach (glob($syncDir . '/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($syncDir);

$launch = (string) file_get_contents(dirname(__DIR__) . '/installer/launcher/launch.ps1');
$iss = (string) file_get_contents(dirname(__DIR__) . '/installer/shopbase.iss');
check('лаунчер: QARZ_BRAND_DIR = <данные>\\brand, папка создаётся при запуске',
    str_contains($launch, "\$BrandDir   = Join-Path \$DataDir 'brand'") && str_contains($launch, '$env:QARZ_BRAND_DIR   = $BrandDir')
    && (bool) preg_match('/function Get-DataSubdirs \{[^}]*\$BrandDir, /s', $launch));
check('лаунчер: brand_sync.php после setup.php, затем Read-Brand и ярлыки; сбой ярлыков не ломает запуск',
    (bool) preg_match('/setup\.out\.log.*?Sync-Brand\s+Read-Brand.*?Update-ShortcutsSafe/s', $launch)
    && (bool) preg_match('/function Update-ShortcutsSafe \{\s*try \{ Update-Shortcuts \} catch/', $launch));
check('лаунчер: трей, окно «Запускаем…» и сообщения — с названием магазина, без «ShopBase» в тексте',
    str_contains($launch, "\$script:BrandName + ' работает'") && str_contains($launch, '$f.Text = $script:BrandName')
    && str_contains($launch, 'MessageBox]::Show($Text, $script:BrandName') && !str_contains($launch, "'Открыть окно ShopBase'")
    && !str_contains($launch, "'ShopBase работает'") && str_contains($launch, 'Substring(0, 60)'));
check('лаунчер: ярлыки по отпечатку, имя из brand.json shortcut, значок — копия shop.ico, список в shortcuts.txt, SHChangeNotify',
    str_contains($launch, "\$old.Fingerprint -ne \$fp") && str_contains($launch, '$b.shortcut') && str_contains($launch, "'shortcut-' + \$fp + '.ico'")
    && str_contains($launch, "'fingerprint=' + \$fp") && str_contains($launch, 'SHChangeNotify(0x08000000') && str_contains($launch, 'WScript.Shell'));
check('лаунчер: старые «ShopBase.lnk» установщика убираются; выключатель brand_shortcuts уважается',
    str_contains($launch, "(Join-Path \$Desktop 'ShopBase.lnk')") && str_contains($launch, "'Остановить ShopBase'")
    && str_contains($launch, "\$b.PSObject.Properties['shortcuts'] -and (-not \$b.shortcuts)"));
// --- 7.14b: доступ с телефона в лаунчере и установщике. Сами функции проверяет Windows PowerShell 5.1 (см. план),
// здесь — чтобы защита не пропала при правках.
$fnPs = function (string $name) use ($launch): string {
    return preg_match('/^function ' . preg_quote($name, '/') . '\b.*?^\}/sm', $launch, $m) ? $m[0] : '';
};
check('лаунчер: QARZ_NET_DIR = <данные>\\net, папка создаётся при запуске',
    str_contains($launch, "\$NetDir     = Join-Path \$DataDir 'net'") && str_contains($launch, '$env:QARZ_NET_DIR     = $NetDir')
    && (bool) preg_match('/function Get-DataSubdirs \{[^}]*\$NetDir\)/s', $launch));
$readLan = $fnPs('Read-LanConfig');
check('лаунчер: доступ включает только version 1 (число) и enabled true; иначе выключено',
    str_contains($readLan, '$c.version -is [int] -and $c.version -eq 1') && str_contains($readLan, '$c.enabled -is [bool] -and $c.enabled')
    && substr_count($readLan, 'Enabled = $true') === 1 && str_contains($readLan, '$off = @{ Enabled = $false'));
$plan = $fnPs('Get-LanPlan');
check('лаунчер: по умолчанию 127.0.0.1; 0.0.0.0 — только после проверок «включено», «правило есть», «сеть не общественная»',
    str_contains($plan, "\$plan = @{ Bind = '127.0.0.1'; Error = ''; Ask = \$false }")
    && strpos($plan, 'if (-not $Enabled) { return $plan }') < strpos($plan, "if (\$Firewall -ne 'ok')")
    && strpos($plan, "if (\$Firewall -ne 'ok')") < strpos($plan, "\$plan.Bind = '0.0.0.0'")
    && (bool) preg_match("/network -ne 'public'[^\\n]*\\\$plan\\.Bind = '0\\.0\\.0\\.0'/", $plan)
    && substr_count($launch, "Bind = '0.0.0.0'") === 2);
check('лаунчер: база — только 127.0.0.1, окно и проверка готовности — тоже', str_contains($launch, "'bind-address=127.0.0.1'")
    && str_contains($fnPs('Test-PortOpen'), "BeginConnect('127.0.0.1'") && str_contains($launch, "\$url = 'http://127.0.0.1:{0}/' -f \$appPort")
    && !preg_match('#http://(?!127\.0\.0\.1)\d#', $launch));
check('лаунчер: порт по сети проверяет по таблице Windows, сам 0.0.0.0 не открывает', !str_contains($launch, 'IPAddress]::Any')
    && str_contains($fnPs('Get-FreePort'), 'Get-PortListeners') && str_contains($fnPs('Switch-AppServer'), 'Get-PortListeners'));
check('лаунчер: не вышло на 0.0.0.0 — обратно на 127.0.0.1', (bool) preg_match("/Failed = 'start_failed'.*Open-AppServer '127\\.0\\.0\\.1'/s", $fnPs('Open-AppServerOrLocal')));
$switch = $fnPs('Switch-AppServer');
check('лаунчер: перезапуск — под замком, только php -S и только когда нет незаконченных запросов', str_contains($switch, 'Enter-ServerLock 0')
    && !preg_match('/dbPid|botPid|Mysqld/', $switch) && str_contains($fnPs('Update-Lan'), 'Get-ActiveRequests') && str_contains($fnPs('Stop-All'), 'Enter-ServerLock'));
check('лаунчер: status.json — через временный файл, при старте и остановке убирается', (bool) preg_match('/\$tmp = \$NetStatus \+ .*File\]::Replace\(\$tmp/s', $fnPs('Write-NetStatus'))
    && substr_count($fnPs('Stop-All'), 'Clear-NetStatus') === 2 && (bool) preg_match('/\$owns = \$true\s+Clear-NetStatus/', $launch));
$fwCmd = $fnPs('Get-FirewallCommand');
check('брандмауэр: одно узкое правило — наш php.exe, TCP-порт, «Частная», своя подсеть', substr_count($launch, 'add rule name=') === 1
    && str_contains($fwCmd, 'dir=in action=allow enable=yes profile=private remoteip=localsubnet protocol=TCP localport={2} program="{3}"')
    && !preg_match('/profile=(any|public|domain)|set (allprofiles|\w+profile)|Set-NetConnectionProfile|Set-NetFirewall/i', $launch));
check('брандмауэр: порт и путь проверяются до команды, запреты Windows на наш php.exe убираются', str_contains($fwCmd, '[int]$Port')
    && strpos($fwCmd, 'return $null') < strpos($fwCmd, '$steps') && str_contains($fwCmd, 'Test-FirewallPath $app') && str_contains($fwCmd, 'delete rule name=all dir=in program=')
    && str_contains($fnPs('Test-FirewallPath'), "'\\A[A-Za-z]:(\\\\[A-Za-z0-9_.-]+)+\\z'") && str_contains($fnPs('Test-FirewallPath'), 'Test-SamePath $Path $Php'));
check('брандмауэр: права администратора просит одно место и только после ответа «Продолжить»', substr_count($launch, '-Verb RunAs') === 1
    && str_contains($fnPs('Invoke-FirewallSetup'), '-Verb RunAs') && substr_count($launch, 'Invoke-FirewallSetup') === 2
    && (bool) preg_match("/Write-TextFile \\\$FwAsked \\\$key.*if \\(\\\$answer -eq 'yes'\\).*Invoke-FirewallSetup \\\$cmd/s", $fnPs('Update-Lan')));
check('брандмауэр: отказ запоминается для этого включения, порта, папки и компьютера', str_contains($fnPs('Get-FirewallAskKey'), '$Stamp, $Port, $PhpPath, $env:COMPUTERNAME')
    && str_contains($fnPs('Update-Lan'), '-not (Test-FirewallAsked $key)'));
check('пробный режим -FirewallShow только печатает', str_contains($launch, 'if ($FirewallShow) { Show-FirewallPlan; exit 0 }')
    && !preg_match('/Start-Process|Invoke-|Write-TextFile|New-Item|Remove-Item/', $fnPs('Show-FirewallPlan')));
check('удаление: правило убирается после остановки; прав не просит, если правила нет; имя то же, что в лаунчере',
    str_contains($launch, "\$FwRuleName = 'ShopBase LAN'") && str_contains($iss, '#define FwRule "ShopBase LAN"') && str_contains($iss, 'PrivilegesRequired=lowest')
    && (bool) preg_match("/if not FirewallRuleExists then\\s+Exit;\\s+ShellExec\\('runas'/", $iss) && substr_count($iss, "'runas'") === 1
    && (bool) preg_match('/CurUninstallStep = usPostUninstall then\s+RemoveFirewallRule;/', $iss)
    && str_contains($iss, "'{sys}\\netsh.exe'") && str_contains($iss, "'net\\firewall-asked.txt'"));
check('удаление программы убирает ярлыки из brand\\shortcuts.txt (только .lnk), папку данных не стирает',
    str_contains($iss, "'brand\\shortcuts.txt'") && str_contains($iss, "CompareText(ExtractFileExt(F), '.lnk') = 0")
    && (bool) preg_match('/CurUninstallStep = usUninstall then\s+RemoveBrandShortcuts;/', $iss)
    && !preg_match('/\[UninstallDelete\][^\[]*(commonappdata|DataDir)/', $iss));

// =====================================================================================================
echo "\n== Этап 7.11: «Штрихкоды» — массовая печать наклеек\n";
$bcSrc = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/BarcodeController.php');
$indexSrc711 = (string) file_get_contents(dirname(__DIR__) . '/public/index.php');
foreach (['index', 'print', 'saveSettings', 'generate'] as $fn) {
    check("штрихкоды: {$fn} — сначала право labels.print",
        (bool) preg_match("/function {$fn}\\(\\): void\\s*\\{\\s*Auth::requirePermission\\('labels\\.print'\\);/", $bcSrc));
}
check('штрихкоды: настройки наклейки — с CSRF', (bool) preg_match("/function saveSettings\\(\\): void\\s*\\{[^}]*?Csrf::requireValid\\(\\);/s", $bcSrc));
check('«Создать коды» — ещё и products.manage, CSRF, только свой филиал и только товары без кода',
    (bool) preg_match("/function generate\\(\\): void\\s*\\{\\s*Auth::requirePermission\\('labels\\.print'\\);\\s*Auth::requirePermission\\('products\\.manage'\\);\\s*Csrf::requireValid\\(\\);/", $bcSrc)
    && str_contains($bcSrc, "branch_id = ? AND is_active = 1 AND (barcode IS NULL OR barcode = '')")
    && str_contains($bcSrc, "WHERE id = :id AND branch_id = :b AND (barcode IS NULL OR barcode = '')"));
check('печать: товары только своего филиала (p.branch_id = ?), не больше 500 наклеек',
    str_contains($bcSrc, 'WHERE p.branch_id = ? AND p.id IN') && str_contains($bcSrc, '$left = LabelSettings::MAX_LABELS;') && LabelSettings::MAX_LABELS === 500);
check('экран: список, приход, перемещение и ?pick — только свой филиал',
    str_contains($bcSrc, 'WHERE p.branch_id = :b AND p.is_active = 1') && str_contains($bcSrc, 'WHERE r.id = :id AND r.branch_id = :b')
    && str_contains($bcSrc, 'm.branch_id = :b AND p.branch_id = :b2') && str_contains($bcSrc, 'WHERE branch_id = ? AND is_active = 1 AND id IN'));
check('адреса 7.11 в роутере', str_contains($indexSrc711, "\$router->get('/barcodes', [\$barcodes, 'index'])")
    && str_contains($indexSrc711, "\$router->get('/barcodes/print', [\$barcodes, 'print'])")
    && str_contains($indexSrc711, "\$router->post('/barcodes/settings', [\$barcodes, 'saveSettings'])")
    && str_contains($indexSrc711, "\$router->post('/barcodes/generate', [\$barcodes, 'generate'])"));
check('кассиру — по решению владельца: без права labels.print «Штрихкоды» закрыты (403)',
    Permissions::isGrantable('labels.print') && !Permissions::allows('cashier', 'labels.print', ['labels.print' => false])
    && Permissions::allows('manager', 'labels.print', []) && Permissions::allows('owner', 'labels.print', ['labels.print' => false]));
$sizesOk = [];
foreach (LabelSettings::SIZES as $key => $sz) {
    $fixed = 2 * $sz['pad'] + $sz['head'] + 2 * $sz['gap'] + $sz['name'] + $sz['digits'] + $sz['air'] + $sz['price'];
    $bars = $sz['h'] - $fixed;
    $sizesOk[$key] = abs($bars - $sz['bars']) < 0.01 && $sz['air'] >= 2.0 && $sz['module'] >= 0.33 && 113 * $sz['module'] <= $sz['w'];
}
check('раскладка наклеек: строки + поля = высота, воздух цифры → цена ≥ 2 мм, модуль ≥ 0,33 мм, EAN-13 с полями тишины влезает',
    !in_array(false, $sizesOk, true), $sizesOk);
check('полосы: 50 × 30 — ≥ 9 мм, 58 × 40 — ≥ 15 мм; по умолчанию 50 × 30', LabelSettings::SIZES['50x30']['bars'] >= 9 && LabelSettings::SIZES['58x40']['bars'] >= 15
    && LabelSettings::DEFAULT_SIZE === '50x30');
check('поля наклейки: только известные, в постоянном порядке', LabelSettings::cleanFields(['price', 'evil', 'logo', 'price']) === ['logo', 'price']);
check('выключенная шапка отдаёт высоту полосам (--l-head:0mm), лента 34 × 50 × 30 ≈ 1,1 м',
    str_contains(LabelSettings::cssVars('50x30', ['name']), '--l-head:0mm;') && str_contains(LabelSettings::cssVars('50x30', ['logo']), '--l-head:3.6mm;')
    && LabelSettings::tapeMeters('50x30', 34) === 1.1);
$genOk = true;
foreach ([1, 7, 123456789] as $pid) {
    $c = \App\Core\Barcode::generateForProduct($pid);
    $sum = 0;
    for ($i = 0; $i < 12; $i++) {
        $sum += (int) $c[$i] * ($i % 2 ? 3 : 1);
    }
    $genOk = $genOk && strlen($c) === 13 && str_starts_with($c, '200') && (10 - $sum % 10) % 10 === (int) $c[12];
}
check('созданный код — EAN-13 с префиксом 200 и верной контрольной цифрой', $genOk);
$labelView = (string) file_get_contents(dirname(__DIR__) . '/app/Views/barcodes/_label.php');
$printView = (string) file_get_contents(dirname(__DIR__) . '/app/Views/barcodes/print.php');
check('наклейка: всё выводится через View::e, @page по размеру наклейки, без data-theme',
    substr_count($labelView, '<?= View::e(') >= 8 && !preg_match('/<\?=\s*\$l\[/', $labelView)
    && str_contains($printView, "@page { size: <?= \$spec['w'] ?>mm <?= \$spec['h'] ?>mm; margin: 0; }") && !str_contains($printView, 'data-theme'));
$renderJs = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/barcode-render.js');
check('штрихкоды без интернета: Code 128 для чужих кодов, нет внешних скриптов', str_contains($renderJs, 'function code128Values')
    && !preg_match('#https?://(?!www\.w3\.org/2000/svg)#', $renderJs) && !str_contains($printView, 'http'));

// =====================================================================================================
echo "\n== Этап 7.12: «Принтер и наклейки» — бумага по умолчанию, проверка принтера\n";
$setSrc712 = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/SettingsController.php');
check('бумага по умолчанию: только settings.manage и CSRF',
    (bool) preg_match("/function savePrinter\\(\\): void\\s*\\{\\s*Auth::requirePermission\\('settings\\.manage'\\);\\s*Csrf::requireValid\\(\\);/", $setSrc712)
    && in_array('settings.manage', Permissions::OWNER_ONLY, true));
check('наклейки из настроек: labels.print и CSRF (как на «Штрихкодах»)',
    (bool) preg_match("/function saveLabels\\(\\): void\\s*\\{\\s*Auth::requirePermission\\('labels\\.print'\\);\\s*Csrf::requireValid\\(\\);/", $setSrc712));
check('проверка принтера: после входа, наклейка — labels.print',
    (bool) preg_match("/function printerTest\\(\\): void\\s*\\{\\s*Auth::requireLogin\\(\\);.*?if \\(\\\$kind === 'label'\\) \\{\\s*Auth::requirePermission\\('labels\\.print'\\);/s", $setSrc712));
$indexSrc712 = (string) file_get_contents(dirname(__DIR__) . '/public/index.php');
check('адреса 7.12 в роутере', str_contains($indexSrc712, "\$router->post('/settings/printer', [\$settings, 'savePrinter'])")
    && str_contains($indexSrc712, "\$router->post('/settings/labels', [\$settings, 'saveLabels'])")
    && str_contains($indexSrc712, "\$router->get('/settings/printer/test', [\$settings, 'printerTest'])"));
$db->exec("DELETE FROM app_settings WHERE setting_key IN ('paper_receipt', 'paper_zreport', 'paper_contract')");
$def712 = \App\Services\PrintSettings::all();
$ch712 = \App\Services\PrintSettings::save(['receipt' => '80', 'zreport' => 'evil', 'contract' => 'a4', 'other' => '58']);
check('бумага: по умолчанию Авто / Авто / A4; сохраняется только известное и изменённое',
    $def712 === ['receipt' => 'auto', 'zreport' => 'auto', 'contract' => 'a4'] && $ch712 === ['paper_receipt=80']
    && \App\Services\PrintSettings::paper('receipt') === '80' && \App\Services\PrintSettings::paper('schedule') === '80'
    && \App\Services\PrintSettings::paper('zreport') === 'auto' && \App\Services\PrintSettings::paper('contract') === 'a4', [$def712, $ch712]);
\App\Core\Settings::set('paper_zreport', '<script>');
check('испорченное значение в базе → умолчание', \App\Services\PrintSettings::paper('zreport') === 'auto');
$barSrc = (string) file_get_contents(dirname(__DIR__) . '/app/Views/partials/print_bar.php');
$ptView = (string) file_get_contents(dirname(__DIR__) . '/app/Views/settings/printer_test.php');
$pfJs = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/print-format.js');
check('печатные страницы берут бумагу из настроек; выбор компьютера привязан к умолчанию',
    str_contains($barSrc, 'PrintSettings::paper($printDoc)') && str_contains($pfJs, "'qarz.paper.' + bar.getAttribute('data-print-doc') + '.' + fallback")
    && !preg_match("/\\\$printDefault = '/", (string) file_get_contents(dirname(__DIR__) . '/app/Views/sales/receipt.php')));
check('тестовая страница: без data-theme, текст через View::e/t, без внешних адресов',
    !str_contains($ptView, 'data-theme') && !preg_match('#https?://#', $ptView) && !preg_match('/<\?=\s*\$shop\b/', $ptView));

// =====================================================================================================
echo "\n== Этап 7.13: вход «Владелец / Сотрудник», PIN, смена пользователя\n";
use App\Core\LocalAccess;
use App\Core\StaffLogin;

$la = fn(string $ip, string $host = 'localhost:8080', array $more = [], array $trusted = []): bool
    => LocalAccess::check(['REMOTE_ADDR' => $ip, 'HTTP_HOST' => $host] + $more, $trusted);
check('этот компьютер: 127.0.0.1, 127.x, ::1, IPv4 в записи IPv6', $la('127.0.0.1') && $la('127.5.0.1') && $la('::1', '[::1]:8080') && $la('::ffff:127.0.0.1', '127.0.0.1:8000'));
check('не этот компьютер: адреса сети, шлюз Docker без разрешения, пусто, мусор',
    !$la('192.168.1.50') && !$la('10.0.0.2') && !$la('172.21.0.1') && !$la('::ffff:192.168.1.5') && !$la('') && !$la('127.evil') && !$la('127.0.0.1, 8.8.8.8'));
$spoof = [];
foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_FORWARDED', 'HTTP_CLIENT_IP', 'HTTP_VIA', 'HTTP_CF_CONNECTING_IP', 'HTTP_X_FORWARDED_HOST'] as $h) {
    if ($la('192.168.1.50', 'localhost', [$h => '127.0.0.1']) || $la('127.0.0.1', 'localhost', [$h => '127.0.0.1'])) {
        $spoof[] = $h;
    }
}
check('заголовки клиента доступ не открывают, а заголовок посредника закрывает', $spoof === [] && !$la('192.168.1.50', 'localhost') && !$la('192.168.1.50', '127.0.0.1'), $spoof);
check('чужое имя в Host (DNS rebinding), адрес в сети, пустой Host — не этот компьютер',
    !$la('127.0.0.1', 'evil.example') && !$la('127.0.0.1', '192.168.1.10:8000') && !$la('127.0.0.1', '') && !$la('127.0.0.1', 'localhost.evil.com')
    && !$la('127.0.0.1', '127.0.0.1.evil.com') && !$la('127.0.0.1', "127.0.0.1\n") && !$la('127.0.0.1', '[::1].evil.com'));
check('доверенный адрес из config — точное совпадение, не подсеть', $la('172.21.0.1', 'localhost', [], ['172.21.0.1'])
    && !$la('172.21.0.10', 'localhost', [], ['172.21.0.1']) && !$la('172.21.0.1', 'evil.example', [], ['172.21.0.1']));
$dockerCfg = dirname(__DIR__) . '/docker/config.docker.php';
$bindWas = getenv('QARZ_PUBLISH_BIND');
$cfgWith = function (?string $bind) use ($dockerCfg): array {
    putenv($bind === null ? 'QARZ_PUBLISH_BIND' : 'QARZ_PUBLISH_BIND=' . $bind);
    return (require $dockerCfg)['local_clients'];
};
$gw = $cfgWith('127.0.0.1');
check('Docker: доверяем только шлюзу и только при пробросе на 127.0.0.1', count($gw) <= 1 && $cfgWith('0.0.0.0') === [] && $cfgWith('') === [] && $cfgWith(null) === [], $gw);
putenv($bindWas === false ? 'QARZ_PUBLISH_BIND' : 'QARZ_PUBLISH_BIND=' . $bindWas);
$compose = (string) file_get_contents(dirname(__DIR__) . '/docker-compose.yml');
check('Docker: проброс порта и доверие — одна переменная', str_contains($compose, '"${QARZ_PUBLISH_BIND:-127.0.0.1}:8080:8000"') && str_contains($compose, 'QARZ_PUBLISH_BIND: "${QARZ_PUBLISH_BIND:-127.0.0.1}"'));
check('у установленной программы доверенных адресов нет', !str_contains((string) file_get_contents(dirname(__DIR__) . '/config/config.example.php')
    . (string) file_get_contents(dirname(__DIR__) . '/installer/launcher/launch.ps1'), 'local_clients'));

$srv713 = $_SERVER;
$sess713 = $_SESSION ?? [];
$here = function (string $ip = '127.0.0.1', string $host = 'localhost:8080'): void {
    $_SERVER['REMOTE_ADDR'] = $ip;
    $_SERVER['HTTP_HOST'] = $host;
};
$col = fn(string $c) => rows($db, "SELECT {$c} AS v FROM users WHERE id = 2")[0]['v'];
$db->exec("DELETE FROM users WHERE id NOT IN (1, 2) AND id NOT IN (SELECT DISTINCT user_id FROM sales)");
$db->exec("UPDATE users SET is_active = 0 WHERE id NOT IN (1, 2)");
$db->prepare("UPDATE users SET role = 'owner', is_active = 1, branch_id = 1, username = 'owner', full_name = 'Владелец Секрет', pin_hash = NULL, password_hash = ? WHERE id = 1")
    ->execute([password_hash('owner-pass-1', PASSWORD_DEFAULT)]);
$db->prepare("UPDATE users SET role = 'cashier', is_active = 1, branch_id = 1, username = 'cash_login', full_name = 'Кассир Плитка', failed_logins = 0, locked_until = NULL, password_hash = ? WHERE id = 2")
    ->execute([password_hash('cash-pass-1', PASSWORD_DEFAULT)]);

$here();
$ppl = StaffLogin::people();
check('плитки: только активные сотрудники, без владельца', array_column($ppl, 'id') === [2] && !$ppl[0]['has_pin'], $ppl);
$here('192.168.1.50');
$lanEmpty = StaffLogin::people() === [] && StaffLogin::find(2) === null;
$here('127.0.0.1', 'evil.example');
check('по сети и с чужим Host список имён пуст, сотрудник по номеру не находится', $lanEmpty && StaffLogin::people() === [] && StaffLogin::find(2) === null);
$here();
$db->exec("INSERT INTO users (branch_id, full_name, username, password_hash, role) VALUES (2, 'Чужой Филиал', 'other_branch', 'x', 'cashier')");
$otherId = (int) $db->lastInsertId();
check('сотрудники в разных филиалах — имён не показываем (до входа филиал неизвестен)', StaffLogin::people() === [] && StaffLogin::find(2) === null);
$db->exec("DELETE FROM users WHERE id = {$otherId}");

$loginPage = function (string $query) use ($page): string {
    parse_str($query, $_GET);
    $out = $page([], '/login?' . $query, fn() => (new \App\Controllers\AuthController())->showLogin());
    $_GET = [];
    return $out;
};
$step1 = $loginPage('');
$step2 = $loginPage('as=staff&u=2');
$ownerStep = $loginPage('as=owner');
check('шаг 1: две плитки, ни имён, ни поля пароля', substr_count($step1, 'class="login-role ') === 2 && !str_contains($step1, 'Плитка') && !str_contains($step1, 'type="password"'));
check('шаг 2: имя есть, логина и имени владельца на странице нет', str_contains($step2, 'Кассир Плитка') && str_contains($step2, 'name="user_id" value="2"')
    && !str_contains($step2, 'cash_login') && !str_contains($step2, 'Секрет') && !str_contains($step2, 'name="pin"'));
check('«Владелец»: логин и пароль, имён нет, PIN нет', str_contains($ownerStep, 'id="username"') && !str_contains($ownerStep, 'Секрет') && !str_contains($ownerStep, 'Плитка') && !str_contains($ownerStep, 'name="pin"'));
$here('192.168.1.50', '192.168.1.10:8000');
$lanPages = $loginPage('') . $loginPage('as=staff') . $loginPage('as=staff&u=2') . $loginPage('as=owner') . $loginPage('as=staff&u=other');
$here('192.168.1.50', 'localhost');
$lanPages .= $loginPage('as=staff&u=2');
check('по сети на любой шаг — только логин и пароль, ни одного имени', !str_contains($lanPages, 'Плитка') && !str_contains($lanPages, 'login-role') && !str_contains($lanPages, 'login-person')
    && !str_contains($lanPages, 'user_id') && substr_count($lanPages, 'id="username"') === 6);
check('подсказка логина не выдаёт настоящий логин', !str_contains(I18n::tIn('ru', 'login.username_placeholder') . I18n::tIn('uz', 'login.username_placeholder'), 'nishonova'));

$here();
check('PIN: 4–6 цифр; простые нельзя', StaffLogin::pinError('2580') === null && StaffLogin::pinError('904715') === null
    && array_unique(array_map([StaffLogin::class, 'pinError'], ['', '123', '1234567', '12a4', ' 2580', "2580\n", '٢٥٨٠'])) === ['err.pin_format']
    && array_unique(array_map([StaffLogin::class, 'pinError'], ['1111', '1234', '4321', '123456', '543210', '000000'])) === ['err.pin_simple']);
check('без PIN в базе вход по PIN закрыт (и с пустым PIN)', !@Auth::attemptPin(2, '')[0] && !@Auth::attemptPin(2, '2580')[0] && (int) $col('pin_failed') === 0);
StaffLogin::setPin(1, '2580');
check('владельцу PIN не записывается', rows($db, 'SELECT pin_hash AS v FROM users WHERE id = 1')[0]['v'] === null);
StaffLogin::setPin(2, '2580');
$hash713 = (string) $col('pin_hash');
check('PIN хранится bcrypt-хешем, плитка знает, что PIN есть', str_starts_with($hash713, '$2y$') && password_verify('2580', $hash713) && StaffLogin::find(2)['has_pin'] === true);
$step2 = $loginPage('as=staff&u=2');
check('у сотрудника с PIN — поле PIN; «по паролю» — поле пароля; хеша на странице нет', str_contains($step2, 'name="pin"') && !str_contains($step2, 'name="password"')
    && !str_contains($step2, '$2y$') && str_contains($loginPage('as=staff&u=2&by=password'), 'name="password"'));

$_SESSION = [];
$here('192.168.1.50');
[$okLan] = @Auth::attemptPin(2, '2580');
$here('192.168.1.50', 'localhost');
$_SERVER['HTTP_X_FORWARDED_FOR'] = '127.0.0.1';
[$okSpoof] = @Auth::attemptPin(2, '2580');
unset($_SERVER['HTTP_X_FORWARDED_FOR']);
$here('127.0.0.1', 'evil.example');
[$okHost] = @Auth::attemptPin(2, '2580');
check('верный PIN по сети, с поддельным заголовком и чужим Host — не входит, попытки не тратятся', !$okLan && !$okSpoof && !$okHost && !Auth::check() && (int) $col('pin_failed') === 0);
$here();
$_SESSION = ['amounts_shown' => true, 'amounts_seen_at' => time()];
[$okPin] = @Auth::attemptPin(2, '2580');
check('верный PIN на этом компьютере: вошёл кассиром, суммы скрыты, журнал «login · pin» без самого PIN', $okPin && Auth::userId() === 2 && Auth::role() === 'cashier'
    && Privacy::hidden() && !Auth::can('settings.manage') && rows($db, 'SELECT action, details FROM activity_log ORDER BY id DESC LIMIT 1')[0] === ['action' => 'login', 'details' => 'pin']);

$_SESSION = [];
$msgs = [];
for ($i = 1; $i <= 5; $i++) {
    [$okBad, $msgs[$i]] = @Auth::attemptPin(2, '9999');
}
check('5 ошибок подряд — PIN закрыт на 5 минут, запись в журнале', $msgs[1] === I18n::t('auth.bad_pin') && $msgs[4] === I18n::t('auth.bad_pin')
    && $msgs[5] === I18n::t('auth.pin_locked', ['minutes' => 5]) && (int) $col('pin_failed') === 5
    && val($db, "SELECT COUNT(*) FROM activity_log WHERE action = 'pin_locked' AND user_id = 2") == 1, $msgs);
check('срок паузы — 5 минут', abs((int) val($db, 'SELECT TIMESTAMPDIFF(SECOND, NOW(), pin_locked_until) FROM users WHERE id = 2') - 300) <= 5);
check('во время паузы не входит и верный PIN (и новый сеанс не помогает), счётчик не растёт', !@Auth::attemptPin(2, '2580')[0] && !Auth::check() && (int) $col('pin_failed') === 5);
[$okPw] = @Auth::attempt('cash_login', 'cash-pass-1');
check('паролем во время паузы войти можно — счётчик PIN обнулён', $okPw && Auth::userId() === 2 && (int) $col('pin_failed') === 0 && $col('pin_locked_until') === null);
$_SESSION = [];
for ($i = 1; $i <= 20; $i++) {
    $db->exec('UPDATE users SET pin_locked_until = NULL WHERE id = 2');   // будто каждую паузу переждали
    [, $last713] = @Auth::attemptPin(2, '9999');
}
$db->exec('UPDATE users SET pin_locked_until = NULL WHERE id = 2');
$closed = @Auth::attemptPin(2, '2580');
check('20 ошибок без верного входа — PIN закрыт совсем, пока не войдут паролем', $last713 === I18n::t('auth.pin_closed') && !$closed[0] && $closed[1] === I18n::t('auth.pin_closed') && (int) $col('pin_failed') === 20);
StaffLogin::setPin(2, '7413');
check('новый PIN от владельца — снова работает, старый нет', !@Auth::attemptPin(2, '2580')[0] && @Auth::attemptPin(2, '7413')[0]);
$_SESSION = [];
$db->exec('UPDATE users SET locked_until = DATE_ADD(NOW(), INTERVAL 10 MINUTE), failed_logins = 5 WHERE id = 2');
check('блокировка за подбор пароля действует и на PIN', !@Auth::attemptPin(2, '7413')[0]);
$db->exec('UPDATE users SET locked_until = NULL, failed_logins = 3 WHERE id = 2');
$okAfter = @Auth::attemptPin(2, '7413')[0];
check('вход по PIN не сбрасывает ошибки пароля', $okAfter && (int) $col('failed_logins') === 3);
$_SESSION = [];
$db->exec('UPDATE users SET is_active = 0 WHERE id = 2');
$off = @Auth::attemptPin(2, '7413')[0];
$db->exec("UPDATE users SET is_active = 1, role = 'owner' WHERE id = 2");
$asOwner = @Auth::attemptPin(2, '7413')[0];
$db->exec("UPDATE users SET role = 'cashier', failed_logins = 0 WHERE id = 2");
check('отключённый сотрудник и владелец (даже с хешем, записанным вручную) по PIN не входят', !$off && !$asOwner && !Auth::check());

// Роль — из базы: что выбрано на экране входа, прав не даёт.
$authSrc = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/AuthController.php');
$_SESSION = [];
$_POST = ['as' => 'owner'];
[$okRole] = @Auth::attempt('cash_login', 'cash-pass-1');
check('выбрал «Владелец», вошёл логином кассира — остался кассиром', $okRole && Auth::role() === 'cashier' && !Auth::can('staff.manage') && !Auth::can('settings.manage')
    && !str_contains((string) file_get_contents(dirname(__DIR__) . '/app/Core/Auth.php'), "'as'"));
$_POST = [];
check('вход и номер сотрудника: CSRF, сотрудник — только через StaffLogin::find', (bool) preg_match('/function login\(\): void\s*\{\s*Csrf::requireValid\(\);/', $authSrc)
    && str_contains($authSrc, "StaffLogin::find((int) \$field('user_id'))"));

// Смена пользователя и выход: от прежнего сотрудника ничего не остаётся, кроме языка.
$_SESSION['lang'] = 'uz';
$_SESSION['restore_report'] = ['x'];
$_SESSION['privacy_pin_fails'] = 2;
Privacy::show();
@Auth::attempt('owner', 'owner-pass-1');
check('вошёл другой поверх сеанса — данные прежнего стёрты, суммы скрыты, язык остался', Auth::role() === 'owner' && !isset($_SESSION['restore_report'], $_SESSION['privacy_pin_fails'])
    && Privacy::hidden() && $_SESSION['lang'] === 'uz');
$_SESSION['form_once'] = ['x'];
@Auth::logout();
check('выход (и «Сменить пользователя») очищает сеанс, язык остаётся', $_SESSION === ['lang' => 'uz'], $_SESSION);
$_SESSION = ['user_id' => 2, 'lang' => 'uz', 'last_activity' => time() - Auth::idleTimeoutSeconds() - 5, 'amounts_shown' => true];
$idle = new ReflectionMethod(Auth::class, 'enforceIdleTimeout');
@$idle->invoke(null);
check('тайм-аут ведёт на тот же вход: сеанс пуст, остались язык и сообщение', array_keys($_SESSION) === ['lang', 'login_error']);
$_SESSION = [];
check('«Сменить пользователя» — POST /logout с CSRF', (bool) preg_match('#<form method="post" action="/logout">\s*<\?= Csrf::field\(\) \?>\s*<button type="submit" class="switch-user">#', $layoutView713 = (string) file_get_contents(dirname(__DIR__) . '/app/Views/layout.php')));

// Настройки: PIN задаёт только владелец.
$setSrc713 = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/SettingsController.php');
check('PIN задаёт только staff.manage, CSRF, свой филиал, не владельцу; сам PIN в журнал не идёт',
    (bool) preg_match("/function saveUserPin\\(int \\\$id\\): void\\s*\\{\\s*Auth::requirePermission\\('staff\\.manage'\\);\\s*Csrf::requireValid\\(\\);.*?branch_id = :b.*?'owner' \\? 'err\\.pin_owner'.*?Activity::log\\(\\\$remove \\? 'pin_removed' : 'pin_set', 'user', \\\$id\\);/s", $setSrc713)
    && str_contains((string) file_get_contents(dirname(__DIR__) . '/public/index.php'), "\$router->post('/settings/users/{id}/pin'"));
check('показ сумм — по-прежнему паролем владельца, PIN сотрудника не подходит', (function () use ($cashSess): bool {
    $_SESSION = $cashSess;
    $res = !Privacy::checkOwnerPin('7413') && Privacy::checkOwnerPin('owner-pass-1');
    $_SESSION = [];
    return $res;
})());

// Резервная копия: PIN — секрет, после восстановления остаётся текущим; владелец с PIN не появляется.
$copy713 = $svc->export();
check('в копии нет PIN: ни хеша, ни колонок', !str_contains($copy713, 'pin_hash') && !str_contains($copy713, (string) $col('pin_hash')) && !str_contains($copy713, 'pin_locked_until'));
expectError('pin_hash в файле не принимается', 'backup.unknown_column', fn() => $svc->validate($hdr . "INSERT INTO `users` (`id`, `pin_hash`) VALUES ('9', 'x');\n"));
StaffLogin::setPin(2, '8642');
$db->exec('UPDATE users SET pin_failed = 4 WHERE id = 2');
$pinNow = (string) $col('pin_hash');
$svc->restore($copy713, 'owner');
check('после восстановления у сотрудника текущий PIN и счётчик ошибок, у владельца PIN нет', (string) $col('pin_hash') === $pinNow && password_verify('8642', $pinNow) && (int) $col('pin_failed') === 4
    && (int) val($db, "SELECT COUNT(*) FROM users WHERE role = 'owner' AND pin_hash IS NOT NULL") === 0);
$db->exec("UPDATE users SET username = 'cash_renamed' WHERE id = 2");
$svc->restore($copy713, 'owner');
check('сотрудник, которого сейчас нет, после восстановления без PIN', $col('pin_hash') === null && $col('username') === 'cash_login');

// Незаконченная корзина: только тому же сотруднику, свежие цены с сервера, отправленная не возвращается.
$saleJs = (string) file_get_contents(dirname(__DIR__) . '/public/assets/js/pages/sale-create.js');
check('корзина: ключ и проверка сотрудника, отправленная — только после отказа, хранилище вкладки',
    str_contains($saleJs, "'qarz.cart.' + D.userId") && str_contains($saleJs, 'd.user === D.userId')
    && str_contains($saleJs, 'D.saleFailed || (d.sent ? D.refused.indexOf(d.once) >= 0 : d.mark !== D.loginMark)')
    && str_contains($saleJs, 'saveDraft(true);') && !str_contains($saleJs, 'localStorage'));
check('в хранилище браузера — только номера и количество, без имени и долга клиента', (bool) preg_match('/sessionStorage\.setItem\(DRAFT_KEY, JSON\.stringify\(\{(.*?)\}\)\);/s', $saleJs, $mDraft)
    && !preg_match('/full_name|phone|debt|model|photo/', $mDraft[1]));
$db->exec("INSERT INTO products (id, branch_id, model, purchase_price, sale_price, qty_in_stock) VALUES (9713, 2, 'Чужой товар', 1, 2, 3)");
$db->exec("INSERT INTO clients (id, branch_id, full_name) VALUES (9713, 2, 'Чужой клиент')");
$json713 = function (string $query, callable $fn) use ($page, $cashSess): mixed {
    parse_str($query, $_GET);
    $out = $page($cashSess, '/x?' . $query, $fn);
    $_GET = [];
    return json_decode($out, true);
};
$prods = $json713('ids=1,9713,abc', fn() => (new \App\Controllers\ProductController())->search());
$evil = $json713('ids=' . rawurlencode('0) OR (1=1'), fn() => (new \App\Controllers\ProductController())->search());
$evil2 = $json713('ids[]=1', fn() => (new \App\Controllers\ProductController())->search());
check('товары корзины по номерам: только свой филиал, вместо номеров — ничего, закупки нет', is_array($prods) && array_map('intval', array_column($prods, 'id')) === [1]
    && !isset($prods[0]['purchase_price']) && $evil === [] && $evil2 === [], [$prods, $evil, $evil2]);
$own = $json713('id=1', fn() => (new \App\Controllers\ClientController())->search());
$alien = $json713('id=9713', fn() => (new \App\Controllers\ClientController())->search());
check('покупатель корзины по номеру: только своего филиала', is_array($own) && count($own) === 1 && (int) $own[0]['id'] === 1 && $alien === [], [$own, $alien]);
// Корзина возвращается только после нового входа (другая метка) или отказа сервера — иначе товары чужого чека.
$saleData = function (array $sess) use ($page): array {
    $html = $page($sess, '/sales/create', fn() => (new \App\Controllers\SaleController())->create());
    return preg_match('~id="sale-data"[^>]*>(.*?)</script>~s', $html, $m) ? (array) json_decode($m[1], true) : [];
};
// После восстановления копии выше у сотрудника может быть другой пароль — задаём известный.
$db->prepare('UPDATE users SET password_hash = ?, is_active = 1, failed_logins = 0, locked_until = NULL WHERE id = 2')
   ->execute([password_hash('cash-pass-1', PASSWORD_DEFAULT)]);
$_SESSION = [];
[$okCart] = @Auth::attempt('cash_login', 'cash-pass-1');
check('корзина: тестовый кассир вошёл', $okCart === true);
$mark1 = Auth::loginMark();
$first = $saleData($_SESSION);
$again = $saleData($_SESSION);
@Auth::logout();
$afterLogout = $_SESSION;
@Auth::attempt('cash_login', 'cash-pass-1');
$second = $saleData($_SESSION);
check('метка входа: на каждой странице одна и та же, после нового входа другая, выход её стирает', preg_match('/^[a-f0-9]{16}$/', $mark1) === 1
    && ($first['loginMark'] ?? '') === $mark1 && ($again['loginMark'] ?? '') === $mark1 && !isset($afterLogout['login_mark'])
    && preg_match('/^[a-f0-9]{16}$/', $second['loginMark'] ?? '') === 1 && $second['loginMark'] !== $mark1, [$mark1, $first['loginMark'] ?? null, $second['loginMark'] ?? null]);
check('обычное открытие «Продать»: отказов нет', ($first['refused'] ?? null) === [] && ($first['saleFailed'] ?? null) === false);

$post713 = $_POST;
$_SERVER['REQUEST_URI'] = '/sales';
$key = fn(int $n): string => str_pad(dechex($n), 32, '0', STR_PAD_LEFT);
$_SESSION = [];
$_POST = ['_once' => $key(1), 'cart_json' => '[]'];
\App\Core\FormOnce::refuse();
$_POST = ['_once' => '../../etc'];
\App\Core\FormOnce::refuse();
@Auth::attempt('owner', 'x-wrong');
@Auth::attempt('cash_login', 'cash-pass-1');
@Auth::logout();
$keptKeys = array_keys($_SESSION);
@Auth::attempt('cash_login', 'cash-pass-1');
check('отказ до продажи помнится через вход и выход (кроме него и языка — ничего), ключ не hex не принят', $keptKeys === ['form_refused']
    && ($saleData($_SESSION)['refused'] ?? null) === [$key(1)], [$keptKeys, $_SESSION['form_refused'] ?? null]);
$_POST = ['_once' => $key(1), 'cart_json' => '[]'];
\App\Core\FormOnce::remember('/sales/1/receipt');
$afterSale = \App\Core\FormOnce::refused();
\App\Core\FormOnce::refuse();
check('форма всё же прошла — это не отказ, и повтор проданной отказом не становится', $afterSale === [] && \App\Core\FormOnce::refused() === []);
for ($i = 100; $i < 130; $i++) {
    $_POST = ['_once' => $key($i)];
    \App\Core\FormOnce::refuse();
}
check('в сеансе не больше 10 отказов, последние', count(\App\Core\FormOnce::refused()) === 10 && \App\Core\FormOnce::refused()[9] === $key(129));
$_POST = $post713;
$_SERVER = $srv713;
$_SESSION = $sess713;

echo "\n== Этап 7.14: доступ с телефона — только разрешённые устройства\n";
use App\Core\DeviceGate;
use App\Core\Devices;
use App\Services\LanAccess;

$bad714 = array_filter(['10.0.0.1', '10.255.255.255', '172.16.0.1', '172.31.255.254', '192.168.1.50', '169.254.7.7', '::ffff:192.168.1.5'], fn($ip) => !DeviceGate::isPrivateAddress($ip));
$open714 = array_filter(['9.255.255.255', '11.0.0.1', '172.15.255.255', '172.32.0.1', '192.167.1.1', '192.169.0.1', '169.253.1.1', '169.255.0.1', '8.8.8.8', '100.64.0.1',
    '127.0.0.1', '0.0.0.0', '::1', 'fe80::1', 'fd00::1', '::ffff:8.8.8.8', '', 'x', '192.168.1', '192.168.1.5, 8.8.8.8', "192.168.1.5\n", ' 192.168.1.5', '3232235777'], [DeviceGate::class, 'isPrivateAddress']);
check('частные адреса 10/8, 172.16/12, 192.168/16, 169.254/16 — и только они (границы, IPv6, мусор)', $bad714 === [] && $open714 === [], [$bad714, $open714]);

$srv714 = $_SERVER;
$cookie714 = $_COOKIE;
$sess714 = $_SESSION ?? [];
putenv('QARZ_NET_DIR=' . $tmpDir . '/net');
@mkdir($tmpDir . '/net', 0755, true);
$from = function (string $ip, string $host = '192.168.1.10:8000', array $more = [], mixed $key = null) use ($srv714): string {
    $_SERVER = array_diff_key($srv714, ['HTTP_X_FORWARDED_FOR' => 1]) + [];
    $_SERVER['REMOTE_ADDR'] = $ip;
    $_SERVER['HTTP_HOST'] = $host;
    $_SERVER = $more + $_SERVER;
    $_COOKIE = $key === null ? [] : [DeviceGate::COOKIE => $key];
    return DeviceGate::state()[0];
};
$db->exec('DELETE FROM devices');
$db->exec("DELETE FROM app_settings WHERE setting_key = 'lan_enabled'");
check('по умолчанию выключено: по сети — «выключено», на этом компьютере — как раньше',
    $from('192.168.1.50') === 'off' && $from('127.0.0.1', 'localhost:8000') === 'local' && $from('::1', '[::1]:8000') === 'local');
$early = Devices::request('192.168.1.50', 'iPhone');
Devices::allow((int) $early['device']['id'], $early['device']['code']);
$earlyKey = (string) Devices::claim((array) Devices::byKey($early['key']));
check('выключено — не пускаем даже разрешённое устройство', $from('192.168.1.50', key: $earlyKey) === 'off' && !DeviceGate::fileAllowed('/assets/css/app.css'));
$db->exec('DELETE FROM devices');

LanAccess::set(true);
$lanFile = fn(): mixed => json_decode((string) file_get_contents($tmpDir . '/net/lan.json'), true)['enabled'] ?? null;
check('включено: настройка и net/lan.json для лаунчера', LanAccess::enabled() && $lanFile() === true && !is_file($tmpDir . '/net/lan.json.tmp'));
check('без ключа по сети — «новое», файлы закрыты, кроме скрипта страницы ожидания', $from('192.168.1.50') === 'new'
    && !DeviceGate::fileAllowed('/assets/css/app.css') && !DeviceGate::fileAllowed('/uploads/products/demo_1.jpg') && !DeviceGate::fileAllowed('/assets/js/app.js')
    && DeviceGate::fileAllowed('/assets/js/device-wait.js') && !DeviceGate::fileAllowed('/assets/js/../js/device-wait.js'));
check('не частный адрес — «чужой», какие бы заголовки ни прислали', $from('8.8.8.8') === 'foreign' && $from('8.8.8.8', 'localhost') === 'foreign'
    && $from('8.8.8.8', '192.168.1.10') === 'foreign' && $from('2001:db8::5') === 'foreign'
    && $from('8.8.8.8', 'localhost', ['HTTP_X_FORWARDED_FOR' => '192.168.1.5', 'HTTP_X_REAL_IP' => '127.0.0.1', 'HTTP_CLIENT_IP' => '10.0.0.1', 'HTTP_FORWARDED' => 'for=127.0.0.1']) === 'foreign');
check('127.0.0.1 через посредника или с чужим Host (туннель, DNS rebinding) — тоже «чужой»',
    $from('127.0.0.1', 'evil.example') === 'foreign' && $from('127.0.0.1', 'localhost', ['HTTP_X_FORWARDED_FOR' => '192.168.1.5']) === 'foreign'
    && $from('127.0.0.1', '192.168.1.10:8000') === 'foreign');
check('сосед по сети с Host: localhost этим компьютером не становится', $from('192.168.1.50', 'localhost:8000') === 'new' && $from('192.168.1.50', '127.0.0.1') === 'new');

$ua = fn(string $s): array => Devices::describe($s);
check('имя устройства по User-Agent', $ua('Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X)') === ['phone', 'iPhone']
    && $ua('Mozilla/5.0 (Linux; Android 13; SM-A515F Build/TP1A) AppleWebKit Chrome/120 Mobile') === ['phone', 'Android · SM-A515F']
    && $ua('Mozilla/5.0 (Linux; Android 10; K) Chrome/130') === ['phone', 'Android']
    && $ua('Mozilla/5.0 (Windows NT 10.0; Win64) Chrome/130 Safari/537 Edg/130') === ['computer', 'Windows · Edge'] && $ua('') === ['computer', '']
    && !preg_match('/[<>]/', $ua('Android 1; <script>alert(1)</script>' . str_repeat('я', 200))[1]));

$req = Devices::request('192.168.1.50', 'iPhone');
$dev = $req['device'];
$raw = rows($db, 'SELECT * FROM devices WHERE id = ' . (int) $dev['id'])[0];
check('заявка: ключ 64 знака, в базе только sha256, четыре цифры', preg_match('/^[a-f0-9]{64}$/', $req['key']) === 1
    && $raw['key_hash'] === hash('sha256', $req['key']) && !str_contains(json_encode($raw), $req['key']) && preg_match('/^[1-9]\d{3}$/', $raw['code']) === 1);
check('временный ключ ничего не открывает: состояние «ждём», файлы закрыты', $from('192.168.1.50', key: $req['key']) === 'pending' && !DeviceGate::fileAllowed('/assets/css/app.css'));
check('чужой, испорченный и «хитрый» ключ — «новое устройство»', $from('192.168.1.50', key: str_repeat('a', 64)) === 'new' && $from('192.168.1.50', key: $raw['key_hash']) === 'new'
    && $from('192.168.1.50', key: ['x' => 1]) === 'new' && $from('192.168.1.50', key: "' OR 1=1 -- ") === 'new' && $from('192.168.1.50', key: $req['key'] . "\n") === 'new');
$id714 = (int) $dev['id'];
$wrong = $raw['code'] === '9999' ? '9998' : '9999';
check('«Разрешить» с другими цифрами не срабатывает (заявку сменили)', !Devices::allow($id714, $wrong) && !Devices::allow($id714, '') && $from('192.168.1.50', key: $req['key']) === 'pending');
check('ключ до разрешения не обменять', Devices::claim((array) Devices::byKey($req['key'])) === null);
check('«Разрешить» с верными цифрами', Devices::allow($id714, $raw['code']) && !Devices::allow($id714, $raw['code']));
check('разрешено, но ключ ещё не обменян — файлы закрыты', $from('192.168.1.50', key: $req['key']) === 'allowed' && !DeviceGate::fileAllowed('/assets/css/app.css'));
$row714 = (array) Devices::byKey($req['key']);
$key714 = Devices::claim($row714);
$second = Devices::claim($row714);
check('постоянный ключ выдаётся один раз, временный после этого не действует', is_string($key714) && $second === null && $key714 !== $req['key']
    && $from('192.168.1.50', key: $req['key']) === 'new' && $from('192.168.1.50', key: $key714) === 'allowed' && DeviceGate::fileAllowed('/assets/css/app.css'));
check('ключ с чужого (не частного) адреса не действует', $from('8.8.8.8', key: $key714) === 'foreign' && !DeviceGate::fileAllowed('/assets/css/app.css'));

// Разрешённое устройство — не «этот компьютер» (7.13).
$from('192.168.1.50', 'localhost', [], $key714);
$_SESSION = [];
$pinTry = Auth::attemptPin(2, '7413');
check('разрешённому телефону имена сотрудников и PIN не открываются', !LocalAccess::isThisComputer() && StaffLogin::people() === [] && StaffLogin::find(2) === null
    && $pinTry[0] === false && !isset($_SESSION['user_id']));
$ownerSess714 = ['user_id' => 1, 'branch_id' => 1, 'role' => 'owner', 'full_name' => 'Владелец', 'lang' => 'ru'];
$_SESSION = $ownerSess714;
$watch = \App\Controllers\DeviceController::watching();
$phoneTab = $page($ownerSess714, '/settings?tab=phone', function () { $_GET = ['tab' => 'phone']; (new \App\Controllers\SettingsController())->index(); $_GET = []; });
$askPhone = Devices::request('192.168.1.60', 'Android');
$phoneTab2 = $page($ownerSess714, '/settings?tab=phone', function () { $_GET = ['tab' => 'phone']; (new \App\Controllers\SettingsController())->index(); $_GET = []; });
check('владелец с телефона: окна заявок и кнопки «Разрешить» нет, «Отключить» и «Выключить» есть', $watch === false && !str_contains($phoneTab2, 'id="deviceAsk"')
    && !str_contains($phoneTab2, '/allow"') && str_contains($phoneTab2, "/settings/devices/{$id714}/block") && str_contains($phoneTab, 'name="on" value="0"') && !str_contains($phoneTab, 'name="on" value="1"'));
check('ключей и их хешей в «Настройках» нет', !str_contains($phoneTab2, (string) $key714) && !str_contains($phoneTab2, hash('sha256', (string) $key714)) && !str_contains($phoneTab2, $askPhone['key']));
$from('127.0.0.1', 'localhost:8000');
$_SESSION = $ownerSess714;
$watchOwner = \App\Controllers\DeviceController::watching();
$pcTab = $page($ownerSess714, '/settings?tab=phone', function () { $_GET = ['tab' => 'phone']; (new \App\Controllers\SettingsController())->index(); $_GET = []; });
$_SESSION = ['user_id' => 2, 'branch_id' => 1, 'role' => 'cashier', 'full_name' => 'Кассир'];
$watchCash = \App\Controllers\DeviceController::watching();
$cashTab = $page($_SESSION, '/settings?tab=phone', function () { $_GET = ['tab' => 'phone']; (new \App\Controllers\SettingsController())->index(); $_GET = []; });
check('на компьютере магазина: владелец видит заявку, цифры и «Разрешить»; кассир — ничего', $watchOwner && !$watchCash && str_contains($pcTab, 'id="deviceAsk"')
    && str_contains($pcTab, 'value="' . $askPhone['device']['code'] . '"') && str_contains($pcTab, '/allow"') && !str_contains($cashTab, 'dev-row') && !str_contains($cashTab, 'deviceAsk'));
Devices::block((int) $askPhone['device']['id']);

// Сеанс привязан к устройству.
$setId = function (int $v): void {
    (new ReflectionProperty(DeviceGate::class, 'deviceId'))->setValue(null, $v);
};
$setId(0);
$localOk = DeviceGate::sessionMatches([]) && DeviceGate::sessionMatches(['device_id' => 0]) && !DeviceGate::sessionMatches(['device_id' => 5]);
$setId(5);
$_SESSION = [];
@Auth::attempt('owner', 'owner-pass-1');
check('сеанс действует только на своём устройстве (старый, без метки, — на компьютере магазина)', $localOk && !DeviceGate::sessionMatches([])
    && DeviceGate::sessionMatches(['device_id' => 5]) && !DeviceGate::sessionMatches(['device_id' => 6]) && ($_SESSION['device_id'] ?? null) === 5, $_SESSION['device_id'] ?? null);
$setId(0);
$_SESSION = [];
$_SESSION['last_activity'] = $_SESSION['amounts_seen_at'] = time() - 60;
$_SESSION['amounts_shown'] = true;
Privacy::onRequest('/settings/devices/pending');
$seenQuiet = time() - (int) $_SESSION['amounts_seen_at'] >= 59;
Privacy::onRequest('/dashboard');
check('опрос заявок не продлевает ни показ сумм, ни сеанс', $seenQuiet && time() - (int) $_SESSION['amounts_seen_at'] < 5 && in_array('/settings/devices/pending', Auth::PASSIVE_PATHS, true));

// Отключение, повторная просьба, ограничения.
check('«Отключить» действует сразу: следующий запрос закрыт, файлы тоже', Devices::block($id714) && $from('192.168.1.50', key: $key714) === 'blocked' && !DeviceGate::fileAllowed('/assets/css/app.css'));
check('сразу попросить снова нельзя', Devices::requestAgain((array) Devices::byKey($key714), '192.168.1.50') === null);
$db->exec("UPDATE devices SET decided_at = NOW() - INTERVAL 11 MINUTE WHERE id = {$id714}");
$stale = (array) Devices::byKey($key714);
$again714 = Devices::requestAgain($stale, '192.168.1.50');
$db->exec("UPDATE devices SET code = '4321' WHERE id = {$id714}");
check('через 10 минут — новая заявка с новым временным ключом; старый ключ мёртв, дважды по одной строке нельзя', is_string($again714) && $again714 !== $key714
    && $from('192.168.1.50', key: $key714) === 'new' && $from('192.168.1.50', key: $again714) === 'pending' && Devices::requestAgain($stale, '192.168.1.50') === null);
check('старыми цифрами новую заявку не разрешить', !Devices::allow($id714, $raw['code'] === '4321' ? '4322' : $raw['code']));
$db->exec('DELETE FROM devices');
$a = Devices::request('192.168.1.70', 'iPhone');
Devices::block((int) $a['device']['id']);
check('отклонили новое устройство — с этого адреса 10 минут заявок нет (очистка cookie не помогает), с других можно', Devices::ipCooling('192.168.1.70') && !Devices::ipCooling('192.168.1.71'));
check('работавшее и отключённое устройство адрес не закрывает', (function () use ($db) {
    $d = Devices::request('192.168.1.72', 'iPhone');
    Devices::allow((int) $d['device']['id'], $d['device']['code']);
    Devices::claim((array) Devices::byKey($d['key']));
    Devices::block((int) $d['device']['id']);
    return !Devices::ipCooling('192.168.1.72');
})());
$db->exec('DELETE FROM devices');
$perIp = 0;
for ($i = 0; $i < 6; $i++) {
    $perIp += Devices::request('192.168.1.80', 'x') !== null ? 1 : 0;
}
$total = $perIp;
for ($i = 0; $i < 20; $i++) {
    $total += Devices::request('192.168.2.' . ($i + 1), 'x') !== null ? 1 : 0;
}
$codes = array_column(Devices::pending(), 'code');
check('не больше 3 заявок с адреса и 10 всего, цифры у всех разные', $perIp === Devices::MAX_PENDING_PER_IP && $total === Devices::MAX_PENDING && count(array_unique($codes)) === 10, [$perIp, $total]);
$old = rows($db, 'SELECT id, code FROM devices ORDER BY id LIMIT 1')[0];
$db->exec('UPDATE devices SET requested_at = NOW() - INTERVAL 31 MINUTE');
$expired = Devices::pending() === [] && !Devices::allow((int) $old['id'], $old['code']);
$fresh = Devices::request('192.168.1.80', 'iPhone');
check('через 30 минут заявки просрочены: не видны, не разрешаются, место освобождается', $expired && $fresh !== null && (int) val($db, 'SELECT COUNT(*) FROM devices') === 1);
Devices::allow((int) $fresh['device']['id'], $fresh['device']['code']);
$db->exec('UPDATE devices SET decided_at = NOW() - INTERVAL 25 HOUR');
check('разрешение, которое за сутки не забрали, сгорает', $from('192.168.1.80', key: $fresh['key']) === 'new' && Devices::all() === []);
$db->exec('DELETE FROM devices');
$n714 = Devices::request('192.168.1.90', 'iPhone');
$nid = (int) $n714['device']['id'];
check('имя: обрезается, без < > и управляющих символов; пустое не принято; убрать из списка можно только отключённое',
    Devices::rename($nid, "  Телефон <b>\x07 Нигоры  " . str_repeat('я', 100)) && mb_strlen((string) Devices::find($nid)['name']) === Devices::NAME_MAX
    && !preg_match('/[<>\x00-\x1F]/', (string) Devices::find($nid)['name']) && !Devices::rename($nid, " \n ") && !Devices::rename(999999, 'x')
    && !Devices::delete($nid) && Devices::block($nid) && Devices::delete($nid));

// Копия данных.
$keep = Devices::request('192.168.1.91', 'iPhone');
Devices::allow((int) $keep['device']['id'], $keep['device']['code']);
$keepKey = (string) Devices::claim((array) Devices::byKey($keep['key']));
$svc714 = new BackupService($db);
$dump714 = $svc714->export('x');
check('копия данных: без устройств и без выключателя сети', !str_contains($dump714, 'INSERT INTO `devices`') && !str_contains($dump714, 'lan_enabled') && !in_array('devices', $svc714->tables(), true));
expectError('копия с таблицей devices не принимается (подсунутый ключ)', 'backup.unknown_table',
    fn() => $svc714->validate($dump714 . "\nINSERT INTO `devices` (`name`, `status`, `key_hash`) VALUES ('x', 'allowed', '" . hash('sha256', str_repeat('a', 64)) . "');\n"));
Devices::block((int) $keep['device']['id']);
$svc714->restore($dump714 . "\nINSERT INTO `app_settings` (`setting_key`, `setting_value`) VALUES ('lan_enabled', '0');\n", 'owner');
check('восстановление старой копии не возвращает доступ отключённому и не трогает выключатель', LanAccess::enabled() && $from('192.168.1.91', key: $keepKey) === 'blocked');

// Что сообщил лаунчер.
$statusFile = $tmpDir . '/net/status.json';
$put = fn(mixed $v) => file_put_contents($statusFile, is_string($v) ? $v : json_encode($v));
$none = LanAccess::status();
$put("\xEF\xBB\xBF" . json_encode(['version' => 1, 'listening' => true, 'port' => 8000, 'addresses' => [['ip' => '192.168.1.50', 'name' => 'Wi-Fi', 'network' => 'private'],
    ['ip' => '8.8.8.8'], ['ip' => '10.0.0.5', 'name' => 'Ethernet', 'network' => 'public'], 'x', ['ip' => ['a']]], 'firewall' => 'missing', 'error' => 'E']));
$st714 = LanAccess::status();
$ad714 = LanAccess::addresses($st714);
check('status.json лаунчера: BOM, только частные адреса, тип сети, брандмауэр', $none === null && $st714['listening'] && $st714['firewall'] === 'missing' && $st714['error'] === 'E'
    && array_column($ad714, 'url') === ['http://192.168.1.50:8000/', 'http://10.0.0.5:8000/'] && array_column($ad714, 'network') === ['private', 'public'], $ad714);
$junk = [];
foreach (['', 'x', '[]', '{"version":2,"listening":true}', 'null'] as $j) {
    $put($j);
    $junk[] = LanAccess::status();
}
$put(['version' => 1, 'listening' => true, 'port' => '8000; x', 'addresses' => 'x']);
check('испорченный status.json — как будто его нет; без порта адреса не показываем', array_filter($junk) === [] && LanAccess::status()['listening'] === false && LanAccess::addresses(LanAccess::status()) === []);
// 7.14b: коды ошибок лаунчера — у каждого свой текст на обоих языках; чужой текст — как есть; отпечаток меняется с ответом.
$launch714 = (string) file_get_contents(dirname(__DIR__) . '/installer/launcher/launch.ps1');
preg_match_all("/(?:Error|Failed) = '([a-z_]+)'/", $launch714, $mCodes);
$codes714 = array_values(array_unique($mCodes[1]));
sort($codes714);
$langDir = dirname(__DIR__) . '/lang/';
$noText = [];
foreach ($codes714 as $c) {
    if ($c !== 'no_network' && (LanAccess::errorText($c) === $c || !str_contains((string) file_get_contents($langDir . 'uz.php'), "'dev.err_{$c}'"))) {
        $noText[] = $c;
    }
}
check('коды ошибок лаунчера: все известны программе, текст на ru и uz', $noText === []
    && $codes714 === ['bad_path', 'fw_unreadable', 'no_network', 'no_window', 'port_busy', 'start_failed'], [$codes714, $noText]);
check('незнакомая ошибка — как есть, «нет сети» — без второго текста', LanAccess::errorText('Сбой') === 'Сбой' && LanAccess::errorText('') === '' && LanAccess::errorText('no_network') === '');
$put(['version' => 1, 'listening' => false, 'port' => 8000, 'addresses' => [['ip' => '192.168.1.50', 'name' => '', 'network' => 'public']], 'firewall' => 'missing', 'error' => '']);
$mark1 = LanAccess::mark();
check('сеть не слушается — адрес не показываем, но тип сети и брандмауэр известны', LanAccess::addresses(LanAccess::status()) === []
    && LanAccess::status()['addresses'][0]['network'] === 'public' && LanAccess::status()['firewall'] === 'missing');
$put(['version' => 1, 'listening' => true, 'port' => 8000, 'addresses' => [], 'firewall' => 'ok', 'error' => '']);
check('ответ лаунчера изменился — изменился и отпечаток', $mark1 !== LanAccess::mark() && LanAccess::mark() === LanAccess::mark());
LanAccess::set(false);
check('выключили: lan.json = false, настройки нет, по сети снова «выключено»', $lanFile() === false && val($db, "SELECT setting_value FROM app_settings WHERE setting_key = 'lan_enabled'") === null
    && $from('192.168.1.50', key: $keepKey) === 'off');

// device_approval = false — только явное значение в config.
$cfgProp = new ReflectionProperty(\App\Core\Config::class, 'data');
$cfg714 = $cfgProp->getValue();
$opens = [];
foreach ([false, 0, '', null, 'false', true] as $v) {
    $cfgProp->setValue(null, ['device_approval' => $v] + $cfg714);
    $opens[] = $from('8.8.8.8') === 'open';
}
$cfgProp->setValue(null, $cfg714);
check('проверку устройств выключает только явное device_approval = false', $opens === [true, false, false, false, false, false] && $from('8.8.8.8') === 'foreign', $opens);
$confFiles = '';
foreach (['docker/config.docker.php', 'scripts/setup.php', 'installer/launcher/launch.ps1', 'docker-compose.yml'] as $f) {
    $confFiles .= (string) file_get_contents(dirname(__DIR__) . '/' . $f);
}
check('установщик и Docker проверку устройств не выключают', !str_contains($confFiles, 'device_approval'));
$front = (string) file_get_contents(dirname(__DIR__) . '/public/index.php');
$router714 = (string) file_get_contents(dirname(__DIR__) . '/scripts/router.php');
check('проверка стоит раньше сеанса и маршрутов, а для файлов — раньше их отдачи', strpos($front, 'DeviceGate::enforce()') < strpos($front, 'Auth::start()')
    && strpos($router714, 'fileAllowed($path)') < strpos($router714, 'readfile(') && strpos($router714, 'fileAllowed($path)') < strpos($router714, 'return false'));
$db->exec('RENAME TABLE devices TO devices_off');
$db->exec("REPLACE INTO app_settings (setting_key, setting_value) VALUES ('lan_enabled', '1')");
$noTable = null;
try {
    $from('192.168.1.50', key: $keepKey);
} catch (\PDOException $e) {
    $noTable = DeviceGate::fileAllowed('/assets/css/app.css');
}
check('нет таблицы devices — по сети закрыто, этот компьютер работает', $noTable === false && $from('127.0.0.1', 'localhost') === 'local');
$db->exec('RENAME TABLE devices_off TO devices');
@unlink($statusFile);
@unlink($tmpDir . '/net/lan.json');
@rmdir($tmpDir . '/net');
putenv('QARZ_NET_DIR');
$_SERVER = $srv714;
$_COOKIE = $cookie714;
$_SESSION = $sess714;

// =====================================================================================================
echo "\n== Этап 7.17: размеры товара — остаток у каждого\n";
$varSvc = (string) file_get_contents(dirname(__DIR__) . '/app/Services/Variants.php');
$saleSvc717 = (string) file_get_contents(dirname(__DIR__) . '/app/Services/SaleService.php');
$retSvc717 = (string) file_get_contents(dirname(__DIR__) . '/app/Services/ReturnService.php');
$prodSrc717 = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/ProductController.php');
$mig21 = (string) file_get_contents(dirname(__DIR__) . '/database/migrations/021_product_variants.sql');
check('миграция 021: product_variants, variant_id в строках чека и прихода, уникальный штрихкод размера',
    str_contains($mig21, 'CREATE TABLE IF NOT EXISTS product_variants')
    && str_contains($mig21, 'ALTER TABLE sale_items') && str_contains($mig21, 'ALTER TABLE stock_receipt_items')
    && str_contains($mig21, 'UNIQUE KEY uq_product_variants_barcode (barcode)')
    && str_contains($mig21, 'UNIQUE KEY uq_product_variants_name (product_id, name)'));
check('миграция 021 ничего не переносит: нынешние товары остаются без размеров',
    !preg_match('/INSERT INTO product_variants/i', $mig21));
check('продажа размера: остаток размера под блокировкой его строки и только внутри транзакции продажи',
    str_contains($varSvc, 'FOR UPDATE') && (bool) preg_match('/Variants::lockOne\(\$this->db, \$l\[.variant_id.\].*?Variants::addQty\(\$this->db, \$l\[.variant_id.\], -\$l\[.quantity.\]\)/s', $saleSvc717));
check('товар с размерами нельзя продать без размера, чужой размер и нехватку размера сервер отклоняет',
    str_contains($saleSvc717, "'err.sale_variant_required'") && str_contains($saleSvc717, "'err.sale_variant_missing'")
    && str_contains($saleSvc717, "'err.sale_variant_short'") && str_contains($saleSvc717, "'err.sale_variant_sold_out'"));
check('возврат возвращает штуки в тот же размер (в той же транзакции)',
    (bool) preg_match('/UPDATE products SET qty_in_stock = qty_in_stock \+ :q.*?Variants::lockOne\(\$this->db, \$variantId, \(int\) \$item\[.product_id.\]\).*?Variants::addQty\(\$this->db, \$variantId, \$qty\)/s', $retSvc717));
check('остаток размера не уходит в минус (условие прямо в UPDATE)',
    str_contains($varSvc, 'SET qty = qty + :d WHERE id = :id AND qty + :d2 >= 0'));
check('приход: строка на размер под блокировкой, товару с размерами приход без размера не проводится',
    (bool) preg_match('/Variants::lockOne\(\$db, \$variantId, \$id\) === null/', $prodSrc717)
    && (bool) preg_match('/\$variantId === null && Variants::has\(\$db, \$id\)/', $prodSrc717)
    && str_contains($prodSrc717, 'INSERT INTO stock_receipt_items (receipt_id, product_id, variant_id, qty, qty_before, unit_cost)'));
check('штрихкод размера — свой диапазон «201…», код с бирки из диапазонов программы не берут',
    strlen(\App\Core\Barcode::generateForVariant(7)) === 13 && str_starts_with(\App\Core\Barcode::generateForVariant(7), '201')
    && \App\Core\Barcode::generateForVariant(7) !== \App\Core\Barcode::generateForProduct(7)
    && str_contains($prodSrc717, "preg_match('/^20[01]\\d{10}$/', \$code)")
    && str_contains($prodSrc717, 'SELECT id FROM product_variants WHERE barcode = :c'));
check('сканер ищет размер только в своём филиале и только уактивного товара',
    (bool) preg_match('/FROM product_variants v\s*JOIN products p ON p\.id = v\.product_id\s*WHERE v\.barcode = :c AND p\.branch_id = :b AND p\.is_active = 1/s', $varSvc));
check('размеры в «Продать» и в приходе отдаются только своего филиала (прежние запросы не меняли)',
    str_contains($prodSrc717, "Variants::findByBarcode(Database::connection(), \$q, Auth::branchId())")
    && str_contains($prodSrc717, "Variants::findByBarcode(\$db, \$q, Auth::branchId())"));
check('новых прав и адресов 7.17 не появилось: размеры идут прежними правами и маршрутами',
    !str_contains($prodSrc717, "'products.variants'") && !str_contains($indexSrc, '/products/variants')
    && (bool) preg_match("/function store\\(\\): void\\s*\\{\\s*Auth::requirePermission\\('products\\.manage'\\);\\s*Csrf::requireValid\\(\\);/s", $prodSrc717));
check('размеры S·2, M·3 → остатки по размерам; без количества и повторы не считаются',
    App\Services\Variants::readForm(['S', 'M', 'L', 's'], ['2', '3', '0', '4']) === ['S' => 2, 'M' => 3]
    && App\Services\Variants::readForm(['XL'], ['0']) === []
    && App\Services\Variants::readForm('x', []) === []
    && App\Services\Variants::readForm([' 26–32 '], ['-5']) === []);
check('название размера: не длиннее 16, запятые и переводы строк убираются',
    App\Services\Variants::normalizeName("  42 \n, 44 ") === '42 44'
    && mb_strlen(App\Services\Variants::normalizeName(str_repeat('X', 40))) === 16);
check('переводы 7.17 ru и uz', I18n::t('err.sale_variant_required') !== 'err.sale_variant_required'
    && I18n::t('sell.pick_size') !== 'sell.pick_size' && I18n::t('gd.sizes_stock_hint') !== 'gd.sizes_stock_hint');

// =====================================================================================================
echo "\n== После аудита, совет 3: номер версии программы\n";
$verFile = dirname(__DIR__) . '/' . App\Core\AppVersion::FILE;
$verSaved = is_file($verFile) ? (string) file_get_contents($verFile) : null;
check('version.txt: номер читается, пробелы и BOM не мешают',
    App\Core\AppVersion::parse('1.0.4') === '1.0.4' && App\Core\AppVersion::parse("  1.0.4\r\n") === '1.0.4'
    && App\Core\AppVersion::parse("\xEF\xBB\xBF1.0") === '1.0' && App\Core\AppVersion::parse('2') === '2'
    && App\Core\AppVersion::parse('1.0.4.2') === '1.0.4.2');
check('version.txt: мусор, пустота и слишком длинное — как будто файла нет',
    App\Core\AppVersion::parse('') === null && App\Core\AppVersion::parse('<?php echo 1;') === null
    && App\Core\AppVersion::parse('1.0.4-beta') === null && App\Core\AppVersion::parse('99999.1') === null
    && App\Core\AppVersion::parse('1.0.4.2.1') === null && App\Core\AppVersion::parse(str_repeat('1', 40)) === null);
try {
    @unlink($verFile);
    App\Core\AppVersion::resetCache();
    check('без version.txt (Docker, свой хостинг) — версии нет и в интерфейсе «не из установщика»',
        App\Core\AppVersion::number() === null && App\Core\AppVersion::label() === I18n::t('settings.app_version_dev')
        && I18n::t('settings.app_version_dev') !== 'settings.app_version_dev');
    file_put_contents($verFile, "9.9.9\n");
    App\Core\AppVersion::resetCache();
    check('version.txt от сборки — этот номер и показываем', App\Core\AppVersion::number() === '9.9.9'
        && App\Core\AppVersion::label() === '9.9.9');
    file_put_contents($verFile, 'rm -rf /');
    App\Core\AppVersion::resetCache();
    check('подменённый version.txt не попадает в интерфейс', App\Core\AppVersion::number() === null);
} finally {
    @unlink($verFile);
    if ($verSaved !== null) {
        file_put_contents($verFile, $verSaved);
    }
    App\Core\AppVersion::resetCache();
}
$setSrcV = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/SettingsController.php');
$setViewV = (string) file_get_contents(dirname(__DIR__) . '/app/Views/settings/index.php');
check('«Настройки → О программе» показывает версию первой строкой',
    str_contains($setSrcV, "'healthAppVersion'   => AppVersion::label(),")
    && (bool) preg_match("/t\('settings\.app_version'\).*data-app-version.*\n.*t\('settings\.data_size'\)/", $setViewV));
check('номер версии в сборку кладёт installer\build_installer.ps1, он же проверяет его формат',
    str_contains($buildPs = (string) file_get_contents(dirname(__DIR__) . '/installer/build_installer.ps1'), "Join-Path \$projectDest 'version.txt'")
    && str_contains($buildPs, 'WriteAllText($versionFile, $Version')
    && str_contains($buildPs, 'if ($Version -notmatch ') && str_contains($buildPs, '^\d{1,4}(\.\d{1,4}){0,3}$'));
check('переводы версии ru и uz', I18n::t('settings.app_version') !== 'settings.app_version');

// =====================================================================================================
echo "\n== После аудита, совет 5: отчёт для поддержки\n";
$zipText = str_repeat("строка отчёта\n", 200);
$zipW = new App\Core\ZipWriter();
$zipW->add('a.txt', $zipText);
$zipW->add('b.txt', 'x');
$zipBytes = $zipW->build(1764930000);
check('zip собирается без расширения zip: подпись, оба файла и конец архива на месте',
    str_starts_with($zipBytes, "PK\x03\x04") && str_contains($zipBytes, "PK\x05\x06")
    && substr_count($zipBytes, "PK\x01\x02") === 2 && str_contains($zipBytes, 'a.txt') && str_contains($zipBytes, 'b.txt'));
check('zip: число записей в конце архива совпадает с числом файлов',
    str_contains($zipBytes, "PK\x05\x06" . pack('vvvv', 0, 0, 2, 2)));
$zipEntries = [];
$pos = 0;
while (($pos = strpos($zipBytes, "PK\x03\x04", $pos)) !== false) {
    $head = unpack('vver/vflag/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnamelen/vextralen', substr($zipBytes, $pos + 4, 26));
    $name = substr($zipBytes, $pos + 30, (int) $head['namelen']);
    $body = substr($zipBytes, $pos + 30 + (int) $head['namelen'] + (int) $head['extralen'], (int) $head['csize']);
    $zipEntries[$name] = ['raw' => (int) $head['method'] === 8 ? (string) gzinflate($body) : $body,
                          'crc' => (int) $head['crc'], 'usize' => (int) $head['usize']];
    $pos += 30;
}
check('zip: файл распаковывается обратно байт в байт, crc32 и размер сходятся',
    count($zipEntries) === 2 && ($zipEntries['a.txt']['raw'] ?? '') === $zipText
    && ($zipEntries['a.txt']['crc'] ?? 0) === crc32($zipText)
    && ($zipEntries['a.txt']['usize'] ?? 0) === strlen($zipText)
    && ($zipEntries['b.txt']['raw'] ?? '') === 'x');
$zipBadNames = 0;
foreach (['../x.txt', 'dir/x.txt', 'отчёт.txt', '', str_repeat('a', 90)] as $zipName) {
    try {
        (new App\Core\ZipWriter())->add($zipName, 'x');
    } catch (\InvalidArgumentException) {
        $zipBadNames++;
    }
}
check('zip: имя с папкой, кириллицей, пустое или слишком длинное отвергается', $zipBadNames === 5);

check('отчёт для поддержки — право «только владелец», сотруднику его не выдать',
    in_array('support.report', Permissions::OWNER_ONLY, true) && Permissions::isKnown('support.report')
    && !Permissions::isGrantable('support.report') && !Permissions::allows('manager', 'support.report', ['support.report' => true])
    && Permissions::allows('owner', 'support.report'));
$setSrcS = (string) file_get_contents(dirname(__DIR__) . '/app/Controllers/SettingsController.php');
check('скачивание отчёта: только POST с CSRF-токеном и правом support.report',
    (bool) preg_match("/function supportReport\(\): void\s*\{\s*Auth::requirePermission\('support\.report'\);\s*Csrf::requireValid\(\);/s", $setSrcS)
    && str_contains($indexSrc, "\$router->post('/settings/support-report', [\$settings, 'supportReport']);")
    && !str_contains($indexSrc, "get('/settings/support-report"));

$scrubbed = App\Services\SupportReport::scrub(
    "api.telegram.org/bot123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw/sendMessage\n"
    . "db password = Hq8s2ZxvQ1\nPIN: 4821\ntoken=abcdefghij\n"
);
check('чистка журнала: токен бота, пароль и PIN заменяются на ***',
    !str_contains($scrubbed, 'AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw') && !str_contains($scrubbed, 'Hq8s2ZxvQ1')
    && !str_contains($scrubbed, '4821') && !str_contains($scrubbed, 'abcdefghij')
    && str_contains($scrubbed, 'api.telegram.org/bot***'));

// Заданный токен бота в отчёт попасть не должен — только «задан»; незаданный секрет — «не задан».
App\Core\Settings::set('telegram_client_bot_token', 'SECRET-CLIENT-TOKEN');
App\Core\Settings::set('telegram_staff_bot_token', 'SECRET-STAFF-TOKEN');
App\Core\Settings::set('backup_cloud_folder', null);
App\Core\Settings::set('telegram_client_bot_username', 'shop_bot');
$supText = App\Services\SupportReport::summary($db, 1764930000);
check('в отчёте нет токенов ботов — только «задан / не задан»',
    !str_contains($supText, 'SECRET-CLIENT-TOKEN') && !str_contains($supText, 'SECRET-STAFF-TOKEN')
    && str_contains($supText, 'telegram_client_bot_token: ' . I18n::t('support.secret_set'))
    && str_contains($supText, 'telegram_staff_bot_token: ' . I18n::t('support.secret_set'))
    && str_contains($supText, 'backup_cloud_folder: ' . I18n::t('support.secret_unset')));
check('в отчёте нет хешей паролей, PIN-кодов и имён клиентов — только числа записей',
    !str_contains($supText, '$2y$') && !str_contains($supText, 'password_hash') && !str_contains($supText, 'pin_hash')
    && !str_contains($supText, "O'Brien") && !str_contains($supText, 'Клиент Один')
    && (bool) preg_match('/\n  clients: \d+/', $supText));
check('в отчёте есть версии, миграции и настройки без секретов',
    str_contains($supText, I18n::t('support.title'))
    && str_contains($supText, I18n::t('settings.php_version') . ': ' . PHP_VERSION)
    && str_contains($supText, I18n::t('settings.app_version') . ': ')
    && str_contains($supText, '021_product_variants')
    && str_contains($supText, '  currency_label = ')
    && str_contains($supText, '  telegram_client_bot_username = shop_bot')
    && str_contains($supText, I18n::t('support.privacy_note')));
check('список безопасных настроек и список секретов не пересекаются',
    array_intersect(App\Services\SupportReport::SAFE_SETTINGS, App\Services\SupportReport::SECRET_SETTINGS) === []);
$supZip = App\Services\SupportReport::build($db, 1764930000);
check('готовый отчёт — настоящий zip, внутри otchet.txt и app.log',
    str_starts_with($supZip, "PK\x03\x04") && str_contains($supZip, 'otchet.txt') && str_contains($supZip, 'app.log')
    && (bool) preg_match('/^shopbase-support-\d{4}-\d{2}-\d{2}_\d{2}-\d{2}\.zip$/', App\Services\SupportReport::filename(1764930000)));
putenv('QARZ_LAUNCHER_LOG_DIR=C:/ProgramData/ShopBase/logs');
$supLauncher = App\Services\SupportReport::launcherFiles();
putenv('QARZ_LAUNCHER_LOG_DIR');
putenv('QARZ_STORAGE_DIR=C:/ProgramData/ShopBase/storage');
$supLogDir = App\Core\Paths::launcherLogs();
putenv('QARZ_STORAGE_DIR');
check('журналы лаунчера Windows берутся из папки данных, в Docker их просто нет',
    App\Core\Paths::launcherLogs() === null && App\Services\SupportReport::launcherFiles() === []
    && $supLauncher === ['launcher.log' => 'C:/ProgramData/ShopBase/logs/launcher.log',
                         'check.txt' => 'C:/ProgramData/ShopBase/logs/check.txt']
    && $supLogDir === 'C:/ProgramData/ShopBase/logs');
check('размер данных одним видом и в настройках, и в отчёте',
    App\Core\Bytes::format(512) === '512 ' . I18n::t('unit.b')
    && App\Core\Bytes::format(2048) === '2 ' . I18n::t('unit.kb')
    && App\Core\Bytes::format(3 * 1024 * 1024) === '3 ' . I18n::t('unit.mb'));
check('переводы отчёта ru и uz', I18n::t('settings.support_btn') !== 'settings.support_btn'
    && I18n::t('log.support_report') !== 'log.support_report' && I18n::t('support.sec_app') !== 'support.sec_app');

// =====================================================================================================
echo "\n== После аудита, совет 1: сборка готова к цифровой подписи (сертификата нет — проверяем текстом)\n";
$signPs = (string) file_get_contents(dirname(__DIR__) . '/installer/build_installer.ps1');
$signMake = (string) file_get_contents(dirname(__DIR__) . '/installer/make_installer.ps1');
check('у сборки есть необязательные параметры подписи, по умолчанию пустые',
    str_contains($signPs, "[string]\$CertThumbprint = ''") && str_contains($signPs, "[string]\$SignTool = ''")
    && str_contains($signPs, "[string]\$SignDlib = ''") && str_contains($signPs, "[string]\$SignMetadata = ''")
    && str_contains($signPs, "[string]\$TimestampUrl = ''")
    && str_contains($signPs, "[string]\$SignDescription = 'ShopBase'"));
check('без параметров подписи ничего не подписывается (сборка как раньше)',
    (bool) preg_match('/function Invoke-CodeSign\(\[string\]\$Path\) \{\s*if \(-not \$script:SignMode\) \{ return \}/', $signPs)
    && (bool) preg_match("/\\\$script:SignMode = ''\s*\n\\\$script:SignToolPath = ''/", $signPs));
check('подписываются оба файла: ShopBase.exe до сборки установщика и сам установщик',
    (bool) preg_match('/Не удалось собрать ShopBase\.exe.*?Invoke-CodeSign \$exeOut.*?Собираю установщик/s', $signPs)
    && str_contains($signPs, 'Invoke-CodeSign $exe'));
check('обычный сертификат подписывается через /sha1 с SHA-256 и меткой времени',
    str_contains($signPs, 'sign /fd SHA256 /sha1 $CertThumbprint')
    && str_contains($signPs, '/tr $script:SignTimestampUrl /td SHA256 /d $SignDescription $Path')
    && str_contains($signPs, 'verify /pa /q $Path'));
check('облачная подпись Microsoft вызывается через /dlib и /dmdf, а не через /sha1',
    str_contains($signPs, "if (\$script:SignMode -eq 'dlib') {")
    && str_contains($signPs, 'sign /fd SHA256 /dlib $SignDlib /dmdf $SignMetadata'));
check('у каждого способа своя служба меток времени по умолчанию (у Microsoft сертификат живёт 3 дня)',
    str_contains($signPs, "\$script:SignTimestampUrl = 'http://timestamp.acs.microsoft.com'")
    && str_contains($signPs, "\$script:SignTimestampUrl = 'http://timestamp.digicert.com'"));
check('ошибка подписи останавливает сборку — неподписанный установщик молча не уедет',
    substr_count($signPs, 'if ($LASTEXITCODE -ne 0) {') >= 2
    && str_contains($signPs, 'Не удалось подписать ') && str_contains($signPs, 'Подпись легла, но Windows её не принимает'));
check('кривой отпечаток и пропавший signtool.exe ловятся до сборки',
    str_contains($signPs, "if (\$CertThumbprint -notmatch '^[0-9A-Fa-f]{40}\$')")
    && str_contains($signPs, 'Не найден signtool.exe'));
check('два способа сразу и -SignMetadata без -SignDlib отбиваются до сборки',
    str_contains($signPs, 'if ($CertThumbprint -and $SignDlib) {')
    && str_contains($signPs, 'if ($SignMetadata -and -not $SignDlib) {'));
check('для облачной подписи проверяются библиотека и три обязательных поля metadata.json',
    str_contains($signPs, "(Split-Path -Leaf \$SignDlib) -ne 'Azure.CodeSigning.Dlib.dll'")
    && str_contains($signPs, "foreach (\$key in @('Endpoint', 'CodeSigningAccountName', 'CertificateProfileName'))")
    && str_contains($signPs, 'ConvertFrom-Json'));
check('пустой -TimestampUrl, заданный явно, останавливает сборку',
    str_contains($signPs, "\$PSBoundParameters.ContainsKey('TimestampUrl') -and (-not \$TimestampUrl)"));
check('make_installer.ps1 передаёт оба способа подписи дальше',
    str_contains($signMake, 'if ($CertThumbprint) { $buildArgs.CertThumbprint = $CertThumbprint }')
    && str_contains($signMake, 'if ($SignDlib) { $buildArgs.SignDlib = $SignDlib }')
    && str_contains($signMake, 'if ($SignMetadata) { $buildArgs.SignMetadata = $SignMetadata }')
    && str_contains($signMake, 'if ($SignTool) { $buildArgs.SignTool = $SignTool }'));
check('в docs/INSTALLER.md остался короткий раздел про подпись со ссылкой на подробный файл',
    str_contains($signDoc = (string) file_get_contents(dirname(__DIR__) . '/docs/INSTALLER.md'), '## 2а. Цифровая подпись')
    && str_contains($signDoc, '[docs/CODE_SIGNING.md](CODE_SIGNING.md)')
    && str_contains($signDoc, '-CertThumbprint') && str_contains($signDoc, '-SignDlib')
    && str_contains($signDoc, 'Метка времени обязательна'));
$signGuide = (string) file_get_contents(dirname(__DIR__) . '/docs/CODE_SIGNING.md');
check('docs/CODE_SIGNING.md разбирает выбор: Trusted Signing Узбекистану недоступен, EV покупать не нужно',
    str_contains($signGuide, 'Trusted Signing') && str_contains($signGuide, 'Artifact Signing')
    && str_contains($signGuide, 'Узбекистана в списке нет')
    && str_contains($signGuide, '## 4. Почему EV покупать не нужно')
    && str_contains($signGuide, 'Certum') && str_contains($signGuide, 'SSL.com'));
check('docs/CODE_SIGNING.md говорит, что делать бесплатно и пошагово ведёт к покупке',
    str_contains($signGuide, '## 2. Пока сертификата нет: что делать бесплатно')
    && str_contains($signGuide, '**Шаг 1.') && str_contains($signGuide, '**Шаг 7.')
    && str_contains($signGuide, 'signtool verify /pa /v')
    && str_contains($signGuide, '## 10. Когда сертификат кончается'));
check('docs/CODE_SIGNING.md честно пишет, что настоящей подписью ничего не проверено, и даёт источники',
    str_contains($signGuide, 'ни разу не выполнялись с живым ключом')
    && str_contains($signGuide, '## Источники')
    && str_contains($signGuide, 'learn.microsoft.com'));

// =====================================================================================================
foreach (glob($tmpDir . '/*') ?: [] as $f) {
    @unlink($f);
}
@rmdir($tmpDir);
$root->exec("DROP DATABASE IF EXISTS `{$name}`");

echo "\nПройдено: {$passed}, упало: {$failed}\n";
exit($failed ? 1 : 0);
