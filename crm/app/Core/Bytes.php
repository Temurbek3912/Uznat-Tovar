<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Размер в байтах человеческими словами: «842 Б», «12,3 КБ», «1,55 МБ».
 * Один вид и в «Настройки → О программе», и в отчёте для поддержки (App\Services\SupportReport).
 */
final class Bytes
{
    public static function format(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' ' . I18n::t('unit.b');
        }
        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 1) . ' ' . I18n::t('unit.kb');
        }
        return round($bytes / (1024 * 1024), 2) . ' ' . I18n::t('unit.mb');
    }
}
