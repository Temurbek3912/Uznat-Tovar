<?php

namespace App\Core;

use App\Services\BackupService;

/**
 * Копия данных для ручного скачивания («Настройки» → «Скачать резервную копию») и для облачной папки
 * (CloudBackup). Сам формат, отсутствие секретов и восстановление — в App\Services\BackupService.
 */
class BackupGenerator
{
    public static function generate(): string
    {
        return (new BackupService(Database::connection()))
            ->export(I18n::t('backup.file_comment', ['date' => date('Y-m-d H:i')]));
    }

    /** Папка страховочных копий перед восстановлением (вне public/, в git не попадает). */
    public static function safetyDir(): string
    {
        // QARZ_BACKUP_DIR — для тестов (tests/security_test.php), чтобы не трогать настоящие страховочные копии.
        return getenv('QARZ_BACKUP_DIR') ?: Paths::storage() . '/backups';
    }

    /** Самая свежая страховочная копия или null. */
    public static function latestSafetyCopy(): ?string
    {
        $files = glob(self::safetyDir() . '/before_restore_*.sql') ?: [];
        if (!$files) {
            return null;
        }
        sort($files);
        return end($files);
    }

    /** Сохраняет текущие данные перед восстановлением; хранит последние 10 таких копий. */
    public static function saveSafetyCopy(): string
    {
        $dir = self::safetyDir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('cannot create ' . $dir);
        }
        $path = $dir . '/before_restore_' . date('Y-m-d_H-i-s') . sprintf('_%06d', (int) (fmod(microtime(true), 1) * 1e6)) . '.sql';
        if (@file_put_contents($path, self::generate()) === false) {
            throw new \RuntimeException('cannot write ' . $path);
        }
        $files = glob($dir . '/before_restore_*.sql') ?: [];
        sort($files);
        foreach (array_slice($files, 0, max(0, count($files) - 10)) as $old) {
            @unlink($old);
        }
        return $path;
    }
}
