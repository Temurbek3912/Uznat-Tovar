<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Где программа хранит изменяемые данные (этап 6).
 *
 * На сервере и в Docker всё как раньше — рядом с кодом (storage/, public/uploads/). Установленная desktop-версия
 * держит данные ВНЕ папки программы, чтобы они переживали переустановку и обновление: лаунчер задаёт
 * QARZ_STORAGE_DIR и QARZ_UPLOADS_DIR (а config.php — через QARZ_CONFIG), см. installer/launcher/launch.ps1.
 */
final class Paths
{
    public static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /** storage/: журналы, замки бота, резервные копии, фото клиентов (закрытые). */
    public static function storage(): string
    {
        return self::fromEnv('QARZ_STORAGE_DIR') ?? self::root() . '/storage';
    }

    /** Публичные загрузки (фото товаров, логотип магазина) — адреса /uploads/… */
    public static function uploads(): string
    {
        return self::fromEnv('QARZ_UPLOADS_DIR') ?? self::root() . '/public/uploads';
    }

    /** Загрузки лежат вне public/ (desktop): тогда их отдаёт scripts/router.php, а не веб-сервер сам. */
    public static function uploadsOutsidePublic(): bool
    {
        return self::fromEnv('QARZ_UPLOADS_DIR') !== null;
    }

    /**
     * Файлы для Windows (этап 7.10): brand/shop.ico и brand/brand.json — их читает лаунчер, чтобы ярлыки, трей и окно
     * «Запускаем…» были с названием и значком магазина. В desktop-версии лаунчер задаёт QARZ_BRAND_DIR
     * (<папка данных>\brand), иначе — storage/brand.
     */
    public static function brand(): string
    {
        return self::fromEnv('QARZ_BRAND_DIR') ?? self::storage() . '/brand';
    }

    /**
     * Обмен с лаунчером Windows про доступ по сети (этап 7.14): net/lan.json пишет программа («включено»),
     * net/status.json — лаунчер (адреса, тип сети, брандмауэр). Формат — App\Services\LanAccess. В desktop-версии
     * лаунчер задаёт QARZ_NET_DIR (<папка данных>\net), иначе — storage/net.
     */
    public static function net(): string
    {
        return self::fromEnv('QARZ_NET_DIR') ?? self::storage() . '/net';
    }

    /**
     * Журналы лаунчера Windows: launcher.log и check.txt («Проверка ShopBase»). Их пишет не программа, а
     * installer\launcher\launch.ps1 — в <папка данных>\logs, рядом с storage (QARZ_STORAGE_DIR). Лаунчер
     * задаёт QARZ_LAUNCHER_LOG_DIR; у установок до этого (1.0.4 и раньше) переменной нет, поэтому берём
     * папку рядом со storage. В Docker и на своём хостинге лаунчера нет — тогда null.
     */
    public static function launcherLogs(): ?string
    {
        $explicit = self::fromEnv('QARZ_LAUNCHER_LOG_DIR');
        if ($explicit !== null) {
            return $explicit;
        }
        $storage = self::fromEnv('QARZ_STORAGE_DIR');
        return $storage === null ? null : dirname($storage) . '/logs';
    }

    private static function fromEnv(string $name): ?string
    {
        $value = getenv($name);
        if ($value === false || trim($value) === '') {
            return null;
        }
        return rtrim(str_replace('\\', '/', $value), '/');
    }
}
