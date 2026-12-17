<?php

namespace App\Core;

class Config
{
    private static ?array $data = null;

    private static function load(): array
    {
        if (self::$data === null) {
            // QARZ_CONFIG — другой файл настроек (Docker-среда разработки, тесты); обычно не задан.
            $path = getenv('QARZ_CONFIG') ?: dirname(__DIR__, 2) . '/config/config.php';
            if (!file_exists($path)) {
                http_response_code(500);
                die(I18n::t('fatal.config_missing'));
            }
            self::$data = require $path;
        }

        return self::$data;
    }

    public static function get(string $key, $default = null)
    {
        $data = self::load();
        return $data[$key] ?? $default;
    }

    /**
     * Режим разработки (APP_DEBUG): служебные страницы вроде образца компонентов /dev/ui. Включается переменной
     * окружения APP_DEBUG=1 или 'app_debug' => true в файле настроек (так в Docker-среде разработки). В установленной
     * у магазина программе ни того ни другого нет — страницы отвечают 404.
     */
    public static function debug(): bool
    {
        $env = getenv('APP_DEBUG');
        if ($env !== false && $env !== '') {
            return in_array(strtolower($env), ['1', 'true', 'yes', 'on'], true);
        }
        return self::get('app_debug', false) === true;
    }
}
