<?php

declare(strict_types=1);

/**
 * Тест App\Core\Migrator на настоящей MySQL/MariaDB (во временной базе qarz_migrator_test, рабочая не трогается).
 *     docker compose exec app php tests/migrator_test.php
 * Нужен пользователь с правом CREATE/DROP DATABASE: QARZ_TEST_DB_USER / QARZ_TEST_DB_PASSWORD (по умолчанию root/root из docker-compose.yml).
 */

if (PHP_SAPI !== 'cli') {
    exit("Только из командной строки.\n");
}

require dirname(__DIR__) . '/app/autoload.php';

use App\Core\Migrator;

$host = getenv('QARZ_TEST_DB_HOST') ?: 'db';
$user = getenv('QARZ_TEST_DB_USER') ?: 'root';
$pass = getenv('QARZ_TEST_DB_PASSWORD') ?: 'root';
$name = 'qarz_migrator_test';
$dir  = dirname(__DIR__) . '/database';

$passed = 0;
$failed = 0;
function check(string $title, bool $ok, string $details = ''): void
{
    global $passed, $failed;
    $ok ? $passed++ : $failed++;
    echo ($ok ? '  [OK]  ' : '  [FAIL] ') . $title . ($ok || $details === '' ? '' : " — {$details}") . "\n";
}

function freshDb(string $host, string $user, string $pass, string $name): PDO
{
    $root = new PDO("mysql:host={$host};charset=utf8mb4", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $root->exec("DROP DATABASE IF EXISTS `{$name}`");
    $root->exec("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4");
    return new PDO("mysql:host={$host};dbname={$name};charset=utf8mb4", $user, $pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function columns(PDO $db, string $table): array
{
    return $db->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_COLUMN);
}

$migrationCount = count(glob($dir . '/migrations/*.sql'));

echo "== Разбор SQL на команды\n";
$parts = Migrator::splitStatements("-- комментарий; с точкой с запятой\nINSERT INTO t VALUES ('a;b', \"c\\\";d\", 'it''s;');\n/* блок; */ SELECT 1;#x;\nSELECT `a;b` FROM t");
check('кавычки, экранирование и комментарии не режут команду', count($parts) === 3, json_encode($parts, JSON_UNESCAPED_UNICODE));
check('строка с ; внутри сохранена целиком', str_contains($parts[0] ?? '', "'a;b'") && str_contains($parts[0] ?? '', "'it''s;'"));

echo "== 1. Пустая база\n";
$db = freshDb($host, $user, $pass, $name);
$seeded = false;
$applied = (new Migrator($db, $dir))->run(function (Migrator $m) use (&$seeded, $db) {
    // Демо-данные грузятся ДО миграций 009+: в этот момент новых таблиц ещё нет.
    $seeded = !in_array('cash_movements', $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), true);
});
$newMigrations = array_values(array_filter(
    array_map(fn($f) => basename($f, '.sql'), glob($dir . '/migrations/*.sql')),
    fn($n) => (int) substr($n, 0, 3) > 8
));
check('создана структура из schema.sql, затем выполнены миграции 009+', $applied === array_merge(['schema'], $newMigrations), json_encode($applied));
check('демо-данные загружаются между schema.sql и миграциями 009+', $seeded);
check('все миграции помечены применёнными', (int) $db->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === $migrationCount);
check('повторный запуск ничего не делает', (new Migrator($db, $dir))->run() === []);

echo "== 2. Старая база (до миграций 007 и 008, без schema_migrations)\n";
$db = freshDb($host, $user, $pass, $name);
(new Migrator($db, $dir))->execFile($dir . '/schema.sql');
$db->exec('ALTER TABLE clients DROP COLUMN language');
$db->exec('ALTER TABLE users DROP COLUMN language');
$applied = (new Migrator($db, $dir))->run();
check('применены только недостающие 007 и 008 (и новые 009+)', $applied === array_merge(['007_client_language', '008_user_language'], $newMigrations), json_encode($applied));
check('колонки вернулись', in_array('language', columns($db, 'clients'), true) && in_array('language', columns($db, 'users'), true));
check('все миграции записаны', (int) $db->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn() === $migrationCount);
check('повторный запуск ничего не делает', (new Migrator($db, $dir))->run() === []);

echo "== 3. Актуальная база без schema_migrations (установка до этого обновления)\n";
$db = freshDb($host, $user, $pass, $name);
(new Migrator($db, $dir))->execFile($dir . '/schema.sql');
$applied = (new Migrator($db, $dir))->run();
$expectNew = array_values(array_filter(
    array_map(fn($f) => basename($f, '.sql'), glob($dir . '/migrations/*.sql')),
    fn($n) => (int) substr($n, 0, 3) > 8
));
check('старые 001–008 не выполняются повторно (нет «Duplicate column»)', $applied === $expectNew, json_encode($applied));

$root = new PDO("mysql:host={$host};charset=utf8mb4", $user, $pass);
$root->exec("DROP DATABASE IF EXISTS `{$name}`");

echo "\nПройдено: {$passed}, упало: {$failed}\n";
exit($failed ? 1 : 0);
