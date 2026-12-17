<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Номер версии программы (раздел «После аудита», совет 3 из docs/AUDIT_PLAN.md).
 *
 * Откуда он берётся. Установленная версия знает свой номер из файла version.txt в папке программы — его
 * кладёт сборка (installer\build_installer.ps1 пишет туда значение -Version, то же, что идёт в Inno Setup
 * как AppVersion и в имя ShopBase-Setup-<версия>.exe). Один источник — не разъедется с установщиком.
 *
 * Запуск НЕ из установщика (Docker разработчика, свой хостинг) — файла нет, и это не ошибка: тогда версии
 * нет, интерфейс пишет «не из установщика». Выдумывать номер нельзя: по нему потом будет решаться,
 * предлагать ли обновление.
 */
final class AppVersion
{
    public const FILE = 'version.txt';

    /** Только «1», «1.0», «1.0.4», «1.0.4.2» — чтобы в интерфейс и в отчёт не попал мусор из подменённого файла. */
    private const PATTERN = '/^\d{1,4}(\.\d{1,4}){0,3}$/';

    private static ?string $cached = null;
    private static bool $read = false;

    /** Номер версии или null, если программа запущена не из установщика. */
    public static function number(): ?string
    {
        if (!self::$read) {
            self::$read = true;
            self::$cached = self::readFile(Paths::root() . '/' . self::FILE);
        }
        return self::$cached;
    }

    /** Что показать человеку: номер версии или «не из установщика» на его языке. */
    public static function label(): string
    {
        return self::number() ?? I18n::t('settings.app_version_dev');
    }

    /** Разбор содержимого version.txt: мусор, пустота и слишком длинное — как будто файла нет. Для тестов. */
    public static function parse(string $raw): ?string
    {
        $value = trim(preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? '');
        $value = trim(explode("\n", str_replace("\r", "\n", $value))[0]);
        return preg_match(self::PATTERN, $value) === 1 ? $value : null;
    }

    private static function readFile(string $path): ?string
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $raw = @file_get_contents($path, false, null, 0, 64);
        return is_string($raw) ? self::parse($raw) : null;
    }

    /** Только для тестов: забыть прочитанное. */
    public static function resetCache(): void
    {
        self::$read = false;
        self::$cached = null;
    }
}
