<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AppLog;
use App\Core\AppVersion;
use App\Core\Bytes;
use App\Core\CloudBackup;
use App\Core\Config;
use App\Core\I18n;
use App\Core\Paths;
use App\Core\Settings;
use App\Core\ShopInfo;
use App\Core\TelegramNotifier;
use App\Core\ZipWriter;
use PDO;

/**
 * «Собрать отчёт для поддержки» (раздел «После аудита», совет 5 из docs/AUDIT_PLAN.md).
 *
 * Зачем. Когда у магазина что-то не работает, по телефону выясняется всё: какая версия, какой PHP, применились
 * ли миграции, что в журнале. Один zip, который владелец присылает одним файлом, заменяет этот разговор.
 *
 * Что в отчёт НЕ попадает — и это главное требование:
 *   * пароли и их хеши, PIN-коды, db.secret, config.php с паролем базы;
 *   * токены Telegram-ботов (про них пишется только «задан / не задан»);
 *   * данные клиентов: имена, телефоны, паспорта, фото, суммы долгов. Из базы берутся только ЧИСЛА записей.
 * Журналы перед укладкой чистятся (self::scrub): в тексте ошибки мог оказаться токен бота или пароль базы.
 *
 * Отдаётся только владельцу (право support.report — «только владелец») и только POST с CSRF-токеном.
 */
final class SupportReport
{
    /** Сколько последних строк журналов класть в отчёт. */
    public const LOG_LINES = 400;

    /** Поля настроек, которые можно показать как есть: ни секретов, ни данных людей. */
    public const SAFE_SETTINGS = [
        'currency_label',
        'timezone',
        'credit_limit_default',
        'label_size',
        'label_fields',
        'privacy_autohide_minutes',
        'privacy_require_pin',
        'lan_enabled',
        'telegram_staff_bot_lang',
        'telegram_client_bot_username',
        'telegram_staff_bot_username',
    ];

    /** Настройки, значения которых в отчёт не идут никогда — только «задано / не задано». */
    public const SECRET_SETTINGS = [
        'telegram_client_bot_token',
        'telegram_staff_bot_token',
        'backup_cloud_folder',
    ];

    public static function filename(?int $time = null): string
    {
        return 'shopbase-support-' . date('Y-m-d_H-i', $time ?? time()) . '.zip';
    }

    /** Готовый zip: сводка + журналы. */
    public static function build(PDO $db, ?int $time = null): string
    {
        $time ??= time();
        $zip = new ZipWriter();
        $zip->add('otchet.txt', self::summary($db, $time));

        $appLog = implode("\n", array_reverse(AppLog::recentLines(self::LOG_LINES)));
        $zip->add('app.log', self::scrub($appLog) . "\n");

        foreach (self::launcherFiles() as $name => $path) {
            $text = self::tailFile($path, self::LOG_LINES);
            if ($text !== null) {
                $zip->add($name, self::scrub($text));
            }
        }

        return $zip->build($time);
    }

    /**
     * Журналы лаунчера Windows, если программа запущена из установщика.
     * @return array<string, string> имя в архиве => путь на диске
     */
    public static function launcherFiles(): array
    {
        $dir = Paths::launcherLogs();
        if ($dir === null) {
            return [];
        }
        return ['launcher.log' => $dir . '/launcher.log', 'check.txt' => $dir . '/check.txt'];
    }

    /** Текст сводки (otchet.txt) на языке интерфейса. */
    public static function summary(PDO $db, ?int $time = null): string
    {
        $time ??= time();
        $out = [];
        $out[] = t('support.title');
        $out[] = t('support.built_at') . ': ' . date('Y-m-d H:i:s', $time);
        $out[] = t('support.shop') . ': ' . ShopInfo::name();

        $out[] = '';
        $out[] = '== ' . t('support.sec_app') . ' ==';
        $out[] = t('settings.app_version') . ': ' . AppVersion::label();
        $out[] = t('settings.php_version') . ': ' . PHP_VERSION;
        $out[] = t('support.db_version') . ': ' . self::dbVersion($db);
        $out[] = t('support.os') . ': ' . php_uname('s') . ' ' . php_uname('r') . ' ' . php_uname('m');
        $out[] = t('support.php_ext') . ': ' . self::extensions();
        $out[] = t('support.timezone') . ': ' . date_default_timezone_get();
        $out[] = t('support.language') . ': ' . I18n::lang();
        $out[] = t('support.data_dir') . ': ' . Paths::storage();

        $out[] = '';
        $out[] = '== ' . t('support.sec_data') . ' ==';
        $out[] = t('settings.data_size') . ': ' . Bytes::format((new BackupService($db))->databaseSize());
        $out[] = t('support.rows') . ':';
        foreach (self::tableCounts($db) as $table => $count) {
            $out[] = '  ' . $table . ': ' . $count;
        }
        $migrations = self::migrations($db);
        $out[] = t('support.migrations') . ' (' . count($migrations['applied']) . '): ' . (implode(', ', $migrations['applied']) ?: '—');
        $out[] = t('support.migrations_pending') . ': ' . (implode(', ', $migrations['pending']) ?: '—');

        $out[] = '';
        $out[] = '== ' . t('support.sec_settings') . ' ==';
        foreach (self::SAFE_SETTINGS as $key) {
            $value = Settings::get($key);
            $out[] = '  ' . $key . ' = ' . ($value === null || $value === '' ? '—' : $value);
        }
        $out[] = t('support.secrets') . ':';
        foreach (self::SECRET_SETTINGS as $key) {
            $out[] = '  ' . $key . ': ' . t((string) Settings::get($key, '') !== '' ? 'support.secret_set' : 'support.secret_unset');
        }

        $out[] = '';
        $out[] = '== ' . t('support.sec_runtime') . ' ==';
        $out[] = t('settings.bot_worker') . ': ' . t(TelegramNotifier::workerAlive() ? 'settings.bot_worker_on' : 'settings.bot_worker_off');
        $out[] = t('support.lan') . ': ' . t(Settings::get('lan_enabled') === '1' ? 'support.on' : 'support.off');
        $out[] = t('support.cloud_last') . ': ' . (CloudBackup::lastBackupAt() ?? t('support.never'));

        $out[] = '';
        $out[] = '== ' . t('support.sec_files') . ' ==';
        $out[] = '  app.log — ' . t('support.file_app_log');
        foreach (['launcher.log' => 'support.file_launcher_log', 'check.txt' => 'support.file_check'] as $name => $key) {
            $path = self::launcherFiles()[$name] ?? null;
            $has = $path !== null && is_file($path);
            $out[] = '  ' . $name . ' — ' . t($key) . ($has ? '' : ' (' . t('support.file_missing') . ')');
        }

        $out[] = '';
        $out[] = t('support.privacy_note');

        return implode("\r\n", $out) . "\r\n";
    }

    /**
     * Чистка текста перед укладкой в архив: токены ботов, пароль базы из config.php, пути вида
     * «password=…» в сообщениях об ошибках. Лишнее лучше вычистить, чем однажды отдать наружу.
     */
    public static function scrub(string $text): string
    {
        $text = AppLog::redact($text);
        $text = (string) preg_replace('/\b(pass|passwd|password|pwd|secret|token|pin)\s*[:=]\s*\S+/i', '$1=***', $text);
        $dbPassword = (string) (Config::get('db', [])['password'] ?? '');
        if (strlen($dbPassword) >= 4) {
            $text = str_replace($dbPassword, '***', $text);
        }
        return $text;
    }

    /** @return array<string, int> таблица => число записей (только числа, никаких данных) */
    public static function tableCounts(PDO $db): array
    {
        $out = [];
        foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $name = (string) $table;
            if (preg_match('/^[a-z0-9_]+$/', $name) !== 1) {
                continue;
            }
            $out[$name] = (int) $db->query('SELECT COUNT(*) FROM `' . $name . '`')->fetchColumn();
        }
        return $out;
    }

    /** @return array{applied: list<string>, pending: list<string>} */
    public static function migrations(PDO $db): array
    {
        $applied = [];
        try {
            $applied = array_map('strval', $db->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN));
        } catch (\PDOException) {
            // таблицы ещё нет — так и напишем: применённых нет
        }
        $pending = [];
        foreach (glob(Paths::root() . '/database/migrations/*.sql') ?: [] as $file) {
            $name = basename($file, '.sql');
            if (!in_array($name, $applied, true)) {
                $pending[] = $name;
            }
        }
        return ['applied' => $applied, 'pending' => $pending];
    }

    private static function dbVersion(PDO $db): string
    {
        try {
            return (string) $db->query('SELECT VERSION()')->fetchColumn();
        } catch (\PDOException) {
            return '—';
        }
    }

    private static function extensions(): string
    {
        $out = [];
        foreach (['curl', 'fileinfo', 'gd', 'mbstring', 'openssl', 'pdo_mysql', 'zlib', 'zip'] as $ext) {
            $out[] = $ext . (extension_loaded($ext) ? '+' : '-');
        }
        return implode(' ', $out);
    }

    /** Последние $limit строк файла (или null, если файла нет). Читается только хвост — журнал может быть большим. */
    private static function tailFile(string $path, int $limit): ?string
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }
        $size = (int) filesize($path);
        $want = 512 * 1024;
        $from = $size > $want ? $size - $want : 0;
        $raw = @file_get_contents($path, false, null, $from, $want);
        if (!is_string($raw)) {
            return null;
        }
        $raw = mb_scrub($raw, 'UTF-8');
        $lines = preg_split('/\r\n|\n|\r/', $raw) ?: [];
        if ($from > 0) {
            array_shift($lines);   // первая строка обрезана посередине
        }
        return implode("\r\n", array_slice($lines, -$limit)) . "\r\n";
    }
}
