<?php

declare(strict_types=1);

/**
 * Обновляет структуру базы до текущей версии программы (см. App\Core\Migrator).
 *
 *     php scripts/migrate.php              — создать структуру в пустой базе / применить новые миграции
 *     php scripts/migrate.php --seed-demo  — то же, и если база была пустой — загрузить демо-данные
 *
 * Настройки подключения берутся из config/config.php (или файла из переменной QARZ_CONFIG).
 * Безопасно запускать сколько угодно раз: уже применённое не повторяется.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Только из командной строки.\n");
}

require dirname(__DIR__) . '/app/autoload.php';

use App\Core\Config;
use App\Core\Migrator;

$seedDemo = in_array('--seed-demo', $argv, true) || getenv('QARZ_SEED_DEMO') === '1';
$db = Config::get('db');

$pdo = null;
for ($attempt = 1; $attempt <= 20; $attempt++) {
    try {
        $pdo = new PDO(
            sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $db['host'], $db['port'], $db['database'], $db['charset']),
            $db['user'],
            $db['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        break;
    } catch (PDOException $e) {
        if ($attempt === 20) {
            fwrite(STDERR, '[ОШИБКА] Нет подключения к базе: ' . $e->getMessage() . "\n");
            exit(1);
        }
        sleep(1); // база может ещё запускаться
    }
}

$databaseDir = dirname(__DIR__) . '/database';
$migrator = new Migrator($pdo, $databaseDir, static fn(string $line) => print("  {$line}\n"));

try {
    $applied = $migrator->run($seedDemo ? static function (Migrator $m) use ($databaseDir): void {
        echo "  Загружаю демо-данные (database/seed_demo.sql)\n";
        $m->execFile($databaseDir . '/seed_demo.sql');
    } : null);
    // Графики платежей для планов, у которых их ещё нет (старые планы и демо-данные после миграции 009).
    $built = (new App\Services\DebtService($pdo))->ensureSchedules();
    if ($built > 0) {
        echo "  Построены графики платежей: {$built}\n";
    }
    // Фото клиентов из публичной папки — в storage/uploads/clients (этап 5.5).
    $movedPhotos = App\Core\Upload::migrateLegacyClientPhotos();
    if ($movedPhotos > 0) {
        echo "  Фото клиентов перенесены из public/uploads/clients: {$movedPhotos}\n";
    }
} catch (Throwable $e) {
    fwrite(STDERR, '[ОШИБКА] Миграция не выполнена: ' . $e->getMessage() . "\n");
    exit(1);
}

echo $applied ? "[OK] База обновлена.\n" : "[OK] База уже в актуальном состоянии.\n";
