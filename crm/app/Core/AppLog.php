<?php

namespace App\Core;

/**
 * Обычный error_log() пишет туда, куда настроен PHP на конкретном сервере —
 * это может быть где угодно, и заранее неизвестно где именно на чужом
 * XAMPP/OpenServer. Чтобы «Настройки → Здоровье системы» могли надёжно
 * показать последние ошибки, программа параллельно ведёт СВОЙ файл лога
 * по известному пути — его мы точно можем прочитать обратно.
 */
class AppLog
{
    private const MAX_BYTES = 2 * 1024 * 1024; // 2 МБ — после этого начинаем заново, не даём расти бесконечно

    /** Путь к своему файлу журнала — его кладёт в отчёт для поддержки App\Services\SupportReport. */
    public static function file(): string
    {
        return self::path();
    }

    private static function path(): string
    {
        $dir = Paths::storage() . '/logs';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir . '/app.log';
    }

    public static function write(string $message): void
    {
        $message = self::redact($message);
        try {
            if (file_exists(self::path()) && filesize(self::path()) > self::MAX_BYTES) {
                @unlink(self::path());
            }
            $line = '[' . date('Y-m-d H:i:s') . '] ' . $message . PHP_EOL;
            @file_put_contents(self::path(), $line, FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
            // Логирование не должно само по себе ронять программу.
        }

        // Плюс обычный системный error_log — как было раньше, дублируем на
        // случай, если кто-то уже привык смотреть его.
        error_log($message);
    }

    /**
     * Токен Telegram-бота в тексте ошибки (адрес api.telegram.org/bot<токен>/… попадает в сообщения
     * cURL и PHP) заменяется на «***»: лог виден в «Состоянии системы» и уходит в отчёт лаунчера.
     */
    public static function redact(string $message): string
    {
        return (string) preg_replace('/\b(bot)?\d{6,12}:[A-Za-z0-9_-]{30,}/', '$1***', $message);
    }

    /** @return string[] Последние $limit строк лога, самые новые первыми. */
    public static function recentLines(int $limit = 30): array
    {
        if (!file_exists(self::path())) {
            return [];
        }

        $lines = @file(self::path(), FILE_IGNORE_NEW_LINES);
        if (!$lines) {
            return [];
        }

        return array_reverse(array_slice($lines, -$limit));
    }
}
