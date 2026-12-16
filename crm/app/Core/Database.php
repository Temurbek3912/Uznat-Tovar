<?php

namespace App\Core;

use PDO;
use PDOException;

/**
 * Единое подключение к базе данных.
 * Везде используется PDO с подготовленными выражениями — SQL-инъекции
 * в новой версии структурно невозможны, если следовать этому классу
 * и никогда не склеивать SQL-строки вручную.
 */
class Database
{
    private static ?PDO $instance = null;

    public static function connection(): PDO
    {
        if (self::$instance === null) {
            $config = Config::get('db');

            $dsn = sprintf(
                'mysql:host=%s;port=%d;dbname=%s;charset=%s',
                $config['host'],
                $config['port'],
                $config['database'],
                $config['charset']
            );

            try {
                self::$instance = new PDO($dsn, $config['user'], $config['password'], [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE  => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES    => false,
                ]);
            } catch (PDOException $e) {
                // Не показываем детали подключения пользователю — только в лог.
                AppLog::write('DB connection failed: ' . $e->getMessage());
                if (PHP_SAPI === 'cli') {
                    // Консоль (фоновый бот, миграции): без HTTP-ответа; бот поймает и повторит подключение.
                    throw new DatabaseUnavailable(I18n::t('fatal.db_connect'));
                }
                http_response_code(500);
                die(I18n::t('fatal.db_connect'));
            }
            // Часовой пояс магазина — для PHP и для этой сессии базы (этап 6).
            Clock::apply(self::$instance);
        }

        return self::$instance;
    }

    /** Забыть подключение: следующий connection() откроет новое (долгоживущий фоновый процесс после обрыва связи с базой). */
    public static function reset(): void
    {
        self::$instance = null;
    }
}
