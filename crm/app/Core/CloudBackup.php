<?php

namespace App\Core;

/**
 * "Облачный бэкап" здесь устроен нарочно просто: программа не общается ни
 * с каким облачным API напрямую (это потребовало бы OAuth, отдельного
 * приложения-клиента у Google/Яндекса и т.д. — сложно настраивать и негде
 * проверить без интернета в песочнице разработки). Вместо этого программа
 * просто кладёт файл резервной копии в обычную папку на диске — а сама
 * синхронизацию с облаком делает десктоп-приложение Google Диска, Яндекс.Диска
 * или Dropbox, которое уже установлено и настроено пользователем и умеет
 * это гораздо надёжнее, чем можно было бы написать с нуля.
 *
 * Задача пользователя в «Настройках» — просто указать путь до такой уже
 * синхронизируемой папки на этом компьютере.
 */
class CloudBackup
{
    private const MIN_HOURS_BETWEEN_AUTO_BACKUPS = 24;
    private const KEEP_LAST_N_BACKUPS = 30; // не даём папке расти бесконечно

    public static function isConfigured(): bool
    {
        return (bool) Settings::get('backup_cloud_folder');
    }

    public static function folderPath(): ?string
    {
        return Settings::get('backup_cloud_folder');
    }

    public static function lastBackupAt(): ?string
    {
        return Settings::get('backup_cloud_last_at');
    }

    /**
     * Делает копию прямо сейчас, независимо от того, когда была последняя.
     * @return array{ok: bool, message: string}
     */
    public static function runNow(): array
    {
        $folder = self::folderPath();
        if (!$folder) {
            return ['ok' => false, 'message' => I18n::t('backup.folder_not_set')];
        }
        if (!is_dir($folder)) {
            return ['ok' => false, 'message' => I18n::t('backup.folder_missing', ['folder' => $folder])];
        }
        if (!is_writable($folder)) {
            return ['ok' => false, 'message' => I18n::t('backup.folder_not_writable', ['folder' => $folder])];
        }

        $filename = 'qarz_backup_' . date('Y-m-d_H-i-s') . '.sql';
        $path = rtrim($folder, '/\\') . DIRECTORY_SEPARATOR . $filename;

        try {
            $written = @file_put_contents($path, BackupGenerator::generate());
            if ($written === false) {
                return ['ok' => false, 'message' => I18n::t('backup.write_failed')];
            }
        } catch (\Throwable $e) {
            AppLog::write('CloudBackup write failed: ' . $e->getMessage());
            return ['ok' => false, 'message' => I18n::t('backup.create_error', ['error' => $e->getMessage()])];
        }

        Settings::set('backup_cloud_last_at', date('Y-m-d H:i:s'));
        self::pruneOldBackups($folder);
        Activity::log('backup_cloud', 'system', null, "file={$filename}");

        return ['ok' => true, 'message' => I18n::t('backup.saved', ['filename' => $filename])];
    }

    /**
     * Вызывается опportунистически (см. DashboardController) — сама решает,
     * пора делать копию или ещё рано, и ничего не делает большую часть
     * вызовов. Чисто локальная запись на диск, сети не касается вообще —
     * поэтому, в отличие от Telegram, можно спокойно делать синхронно,
     * без риска "подвиснуть" в ожидании ответа сервера.
     */
    public static function autoRunIfDue(): void
    {
        if (!self::isConfigured()) {
            return;
        }

        $last = self::lastBackupAt();
        if ($last && (time() - strtotime($last)) < self::MIN_HOURS_BETWEEN_AUTO_BACKUPS * 3600) {
            return;
        }

        $result = self::runNow();
        // Автокопия не сохранилась — владельцу в Telegram, но не чаще раза в сутки (иначе — при каждом открытии главной).
        if (!$result['ok'] && time() - (int) Settings::get('backup_fail_notified_at', '0') > 86400) {
            Settings::set('backup_fail_notified_at', (string) time());
            AdminBotService::notifyBackupFailed($result['message']);
        }
    }

    /** Не даём папке расти бесконечно — оставляем только последние N копий. */
    private static function pruneOldBackups(string $folder): void
    {
        $files = glob(rtrim($folder, '/\\') . DIRECTORY_SEPARATOR . 'qarz_backup_*.sql');
        if (!$files || count($files) <= self::KEEP_LAST_N_BACKUPS) {
            return;
        }

        // Имена файлов включают дату/время, поэтому сортировка по имени = сортировка по времени.
        sort($files);
        $toDelete = array_slice($files, 0, count($files) - self::KEEP_LAST_N_BACKUPS);
        foreach ($toDelete as $file) {
            @unlink($file);
        }
    }
}
