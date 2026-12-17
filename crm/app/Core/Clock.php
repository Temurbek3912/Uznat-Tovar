<?php

declare(strict_types=1);

namespace App\Core;

use PDO;

/**
 * Часовой пояс магазина (этап 6). Раньше Ташкент был зашит в php.ini и настройках базы; теперь владелец выбирает
 * пояс в «Настройки → Магазин», а PHP и сессия базы получают его при каждом подключении — сроки рассрочек,
 * «сегодня» в отчётах и время в чеках совпадают у программы и у базы при любых настройках Windows.
 */
final class Clock
{
    public const DEFAULT = 'Asia/Tashkent';

    /** Пояса, которые предлагаются в настройках (страны, где программой реально могут пользоваться, плюс UTC). */
    public const CHOICES = [
        'Asia/Tashkent', 'Asia/Dushanbe', 'Asia/Almaty', 'Asia/Bishkek', 'Asia/Ashgabat', 'Asia/Baku',
        'Asia/Tbilisi', 'Asia/Yerevan', 'Europe/Moscow', 'Europe/Samara', 'Asia/Yekaterinburg', 'Asia/Omsk',
        'Asia/Novosibirsk', 'Asia/Krasnoyarsk', 'Europe/Minsk', 'Europe/Kiev', 'Europe/Istanbul', 'Asia/Dubai', 'UTC',
    ];

    private static ?string $zone = null;

    public static function zone(): string
    {
        return self::$zone ?? self::fallback();
    }

    /** Применяет пояс к PHP и к сессии базы. Вызывается из Database::connection() сразу после подключения. */
    public static function apply(PDO $db): void
    {
        $zone = self::fallback();
        try {
            $stmt = $db->prepare("SELECT setting_value FROM app_settings WHERE setting_key = 'timezone'");
            $stmt->execute();
            $saved = $stmt->fetchColumn();
            if (is_string($saved) && in_array($saved, self::CHOICES, true)) {
                $zone = $saved;
            }
        } catch (\Throwable $e) {
            // Таблицы настроек ещё нет (первая установка) — пояс по умолчанию.
        }
        self::$zone = $zone;
        date_default_timezone_set($zone);
        try {
            $db->exec("SET time_zone = '" . date('P') . "'");
        } catch (\Throwable $e) {
            AppLog::write('SET time_zone failed: ' . $e->getMessage());
        }
    }

    /** Подпись для списка: «Asia/Tashkent (UTC+05:00)». */
    public static function label(string $zone): string
    {
        try {
            $offset = (new \DateTimeImmutable('now', new \DateTimeZone($zone)))->format('P');
        } catch (\Throwable $e) {
            return $zone;
        }
        return $zone . ' (UTC' . $offset . ')';
    }

    private static function fallback(): string
    {
        $configured = (string) (Config::get('timezone') ?? '');
        return in_array($configured, self::CHOICES, true) ? $configured : self::DEFAULT;
    }
}
