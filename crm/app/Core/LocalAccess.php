<?php

namespace App\Core;

/**
 * «Этот компьютер» (этап 7.13): программу открыли на том же компьютере, где она работает. Только тогда на входе
 * видны имена сотрудников и действует PIN; по сети — обычный ввод логина и пароля.
 *
 * Разрешает только адрес соединения (REMOTE_ADDR — его ставит сервер, подделать нельзя): 127.0.0.0/8, ::1 или точный
 * адрес из config `local_clients`. Заголовки браузера (Host, X-Forwarded-For…) доступ НИКОГДА не открывают, они могут
 * только закрыть:
 *  - Host не localhost/127.x/[::1] — чужой сайт мог направить своё имя на 127.0.0.1 (DNS rebinding), или программу
 *    открыли по адресу в сети;
 *  - есть заголовок посредника (прокси, туннель) или в config включён force_https_cookies (программа за прокси):
 *    тогда адрес соединения — посредника, а не человека.
 *
 * `local_clients` нужен только Docker (docker/config.docker.php): там запрос с хоста приходит от шлюза сети, и адрес
 * добавляется, лишь пока порт проброшен на 127.0.0.1. У установленной программы списка нет — он пуст.
 */
final class LocalAccess
{
    /** Любой из этих заголовков значит «между браузером и программой кто-то есть». */
    private const PROXY_HEADERS = [
        'HTTP_FORWARDED', 'HTTP_VIA', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED_HOST', 'HTTP_X_FORWARDED_PROTO',
        'HTTP_X_REAL_IP', 'HTTP_CLIENT_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP',
    ];

    public static function isThisComputer(): bool
    {
        $trusted = Config::get('local_clients', []);
        if ((bool) Config::get('force_https_cookies', false)) {
            return false;
        }
        return self::check($_SERVER, is_array($trusted) ? $trusted : []);
    }

    /**
     * Чистая функция — для тестов.
     * @param array<string,mixed> $server  как $_SERVER
     * @param string[]            $trusted точные адреса из config `local_clients`
     */
    public static function check(array $server, array $trusted = []): bool
    {
        $ip = strtolower(trim((string) ($server['REMOTE_ADDR'] ?? '')));
        if (str_starts_with($ip, '::ffff:')) {
            $ip = substr($ip, 7);   // IPv4, записанный как IPv6
        }
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (!str_starts_with($ip, '127.') && $ip !== '::1' && !in_array($ip, $trusted, true)) {
            return false;
        }
        foreach (self::PROXY_HEADERS as $h) {
            if (!empty($server[$h])) {
                return false;
            }
        }
        return self::isLocalHost((string) ($server['HTTP_HOST'] ?? ''));
    }

    /** Адрес в строке браузера — этот же компьютер: localhost, *.localhost, 127.x.x.x, [::1] (с портом и без). */
    public static function isLocalHost(string $host): bool
    {
        $host = strtolower($host);
        // Убрать порт: «localhost:8080», «[::1]:8080».
        $name = preg_match('/^\[([^\]]+)\](:\d+)?$/', $host, $m) ? $m[1] : preg_replace('/:\d+$/', '', $host);
        return $name === 'localhost' || str_ends_with((string) $name, '.localhost') || $name === '::1'
            || preg_match('/^127\.\d{1,3}\.\d{1,3}\.\d{1,3}$/D', (string) $name) === 1;
    }
}
