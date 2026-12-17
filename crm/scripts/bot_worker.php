<?php

declare(strict_types=1);

/**
 * Фоновый процесс Telegram-ботов (этап 4.3): каждые несколько секунд забирает сообщения клиентского бота и
 * бота персонала и отвечает на них, раз в минуту отмечается (bot_worker_heartbeat), а периодические задачи
 * (напоминания о просрочке и т. п.) выполняет App\Core\BotScheduler.
 *
 *     php scripts/bot_worker.php          работать, пока не остановят (лаунчер, Docker-сервис «bot»)
 *     php scripts/bot_worker.php --once   один проход и выход (проверка)
 *
 * Запускает его лаунчер вместе с программой и останавливает при её закрытии — значит, бот отвечает,
 * пока программа открыта на компьютере магазина. Если процесс не запущен, ботов по-старому опрашивает
 * открытие главной страницы (не чаще раза в 15 минут). Второй экземпляр сразу выходит (замок в storage/run).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Только из командной строки.\n");
}

require dirname(__DIR__) . '/app/autoload.php';
require dirname(__DIR__) . '/app/helpers.php';

use App\Core\AdminBotService;
use App\Core\AppLog;
use App\Core\BotScheduler;
use App\Core\ClientBotService;
use App\Core\Database;
use App\Core\DatabaseUnavailable;
use App\Core\NotificationQueue;
use App\Core\Settings;
use App\Core\TelegramNotifier;

const POLL_SECONDS = 3;
const HEARTBEAT_SECONDS = 60;

$once = in_array('--once', $argv, true);

// QARZ_RUN_DIR — другая папка замка (тесты запускают второй экземпляр рядом с работающим ботом); обычно не задана.
$runDir = getenv('QARZ_RUN_DIR') ?: \App\Core\Paths::storage() . '/run';
if (!is_dir($runDir)) {
    @mkdir($runDir, 0775, true);
}
$lock = fopen($runDir . '/bot_worker.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    echo "Фоновый процесс бота уже запущен — выхожу.\n";
    exit(0);
}

$stop = false;
if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, function () use (&$stop) { $stop = true; });
    pcntl_signal(SIGINT, function () use (&$stop) { $stop = true; });
}

echo date('Y-m-d H:i:s') . " Бот запущен" . ($once ? ' (один проход)' : '') . "\n";
$lastBeat = 0;
$errors = 0;
do {
    try {
        if (time() - $lastBeat >= HEARTBEAT_SECONDS) {
            Settings::set('bot_worker_heartbeat', (string) time());
            $lastBeat = time();
        }
        $linkedClients = TelegramNotifier::isConfigured(TelegramNotifier::CLIENT) ? ClientBotService::pollAndLink() : 0;
        $linkedStaff = TelegramNotifier::isConfigured(TelegramNotifier::STAFF) ? AdminBotService::pollAndHandle() : 0;
        $jobs = BotScheduler::tick();
        // Очередь массовых напоминаний и рассылок — понемногу на каждом проходе (лимиты Telegram).
        if (($queued = NotificationQueue::drain()) > 0) {
            $jobs['queue'] = $queued;
        }
        if ($linkedClients || $linkedStaff || $jobs || $once) {
            echo date('Y-m-d H:i:s') . " клиентов привязано: {$linkedClients}, сотрудников: {$linkedStaff}, задачи: "
                . json_encode($jobs, JSON_UNESCAPED_UNICODE) . "\n";
        }
        if ($errors > 0) {
            echo date('Y-m-d H:i:s') . " связь восстановлена (неудачных попыток: {$errors})\n";
        }
        $errors = 0;
    } catch (\Throwable $e) {
        // База ещё не запущена (старт вместе с компьютером), обрыв связи с базой или сетью:
        // подождать и переподключиться, а не завершаться.
        $errors++;
        Database::reset();
        if ($once) {
            echo 'Ошибка: ' . $e->getMessage() . "\n";
            exit(1);
        }
        $wait = min(60, 5 * $errors);
        if ($errors === 1 || $wait === 60 && $errors % 10 === 0) {
            // Не засорять лог каждой попыткой: первая и затем примерно раз в 10 минут.
            $what = $e instanceof DatabaseUnavailable ? 'база данных недоступна' : $e->getMessage();
            echo date('Y-m-d H:i:s') . " {$what} — повторю через {$wait} с\n";
            if (!$e instanceof DatabaseUnavailable) {
                AppLog::write('Bot worker: ' . $e->getMessage());
            }
        }
        if (!$stop) {
            sleep($wait);
        }
    }
    if (!$once && !$stop) {
        sleep(POLL_SECONDS);
    }
} while (!$once && !$stop);

if (!$once) {
    try {
        Settings::set('bot_worker_heartbeat', '0');
    } catch (\Throwable $e) {
        // База уже остановлена — отметка «не запущен» истечёт сама через 2 минуты.
    }
}
echo date('Y-m-d H:i:s') . " Бот остановлен\n";
