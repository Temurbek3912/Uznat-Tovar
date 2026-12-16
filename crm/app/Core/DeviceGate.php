<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Кого пускаем по сети (этап 7.14). Стоит ПЕРЕД сеансом и маршрутами (public/index.php) и перед файлами
 * (scripts/router.php): чужое устройство не видит ни входа, ни названия магазина, ни фото товаров.
 *
 *  1. Этот компьютер (LocalAccess) — как раньше, без проверки и без запросов к базе.
 *  2. Адрес соединения не из частной сети — 403. Смотрим только REMOTE_ADDR: Host, X-Forwarded-For и прочие заголовки
 *     присылает клиент, они ничего не открывают. Запрос с 127.0.0.1, но с чужим именем в Host или через посредника
 *     (туннель, DNS rebinding) — тоже 403: это не «этот компьютер» и не частная сеть.
 *  3. «Доступ с телефона» выключен (так по умолчанию) — 403, даже устройству с ключом.
 *  4. Нет ключа — заявка и страница ожидания; ключ проверяется на КАЖДОМ запросе, поэтому «Отключить» действует сразу.
 *
 * Разрешённое устройство — НЕ «этот компьютер»: имена сотрудников и вход по PIN ему не открываются (этап 7.13).
 *
 * `'device_approval' => false` в config.php выключает проверку целиком — только для своего сервера, где доступ уже
 * ограничен иначе (HTTPS и прокси с паролем). Установщик и Docker эту настройку не задают. См. docs/SETUP.md, §5.2.
 */
final class DeviceGate
{
    public const COOKIE = 'device_key';
    /** Браузеры всё равно не хранят cookie дольше 400 дней. */
    private const COOKIE_DAYS = 400;
    /** Единственный файл, который отдаётся незнакомому устройству: скрипт страницы ожидания (CSP не даёт встроить его). */
    private const PUBLIC_FILE = '/assets/js/device-wait.js';

    /** 0 — этот компьютер (или проверка выключена в config), иначе номер разрешённого устройства. */
    private static int $deviceId = 0;

    public static function deviceId(): int
    {
        return self::$deviceId;
    }

    public static function enabled(): bool
    {
        return Config::get('device_approval', true) !== false;
    }

    /** Частные адреса IPv4: 10/8, 172.16/12, 192.168/16, 169.254/16 (и они же в записи ::ffff:). IPv6 — нет. */
    public static function isPrivateAddress(string $ip): bool
    {
        $ip = strtolower($ip);
        if (str_starts_with($ip, '::ffff:')) {
            $ip = substr($ip, 7);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        $n = (int) ip2long($ip);
        foreach ([['10.0.0.0', 8], ['172.16.0.0', 12], ['192.168.0.0', 16], ['169.254.0.0', 16]] as [$net, $bits]) {
            $shift = 32 - $bits;
            if (($n >> $shift) === ((int) ip2long($net) >> $shift)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Что делать с этим запросом (ничего не меняет).
     * @return array{0:string,1:?array} local | open | foreign | off | new | pending | allowed | blocked и устройство
     */
    public static function state(): array
    {
        if (LocalAccess::isThisComputer()) {
            return ['local', null];
        }
        if (!self::enabled()) {
            return ['open', null];
        }
        if (!self::isPrivateAddress((string) ($_SERVER['REMOTE_ADDR'] ?? ''))) {
            return ['foreign', null];
        }
        if (Settings::get('lan_enabled') !== '1') {
            return ['off', null];
        }
        $device = Devices::byKey($_COOKIE[self::COOKIE] ?? null);
        return $device === null ? ['new', null] : [(string) $device['status'], $device];
    }

    /** Файл (css, картинка) для scripts/router.php: только тому, кого пустили бы и на страницы. */
    public static function fileAllowed(string $path): bool
    {
        if ($path === self::PUBLIC_FILE) {
            return true;
        }
        try {
            [$state, $device] = self::state();
        } catch (\Throwable) {
            return false;   // нет таблицы devices или сбой базы — по сети закрыто (этот компьютер до базы не доходит)
        }
        return $state === 'local' || $state === 'open' || ($state === 'allowed' && (int) $device['claimed'] === 1);
    }

    /** Пропустить запрос дальше — или ответить самим и закончить. */
    public static function enforce(): void
    {
        self::$deviceId = 0;
        try {
            [$state, $device] = self::state();
        } catch (\PDOException $e) {
            AppLog::write('DeviceGate: ' . $e->getMessage());
            self::deny('off', 503);
        }
        $path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
        $method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');

        // Страница ожидания спрашивает, решил ли владелец. Только чтение: опрос сам ничего не создаёт.
        if ($path === '/device/status' && $method === 'GET') {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            echo json_encode(['state' => $state]);
            exit;
        }
        if ($state === 'local' || $state === 'open') {
            return;
        }
        if ($state === 'foreign' || $state === 'off') {
            self::deny($state);
        }

        $ip = (string) $_SERVER['REMOTE_ADDR'];
        if ($state === 'allowed' && (int) $device['claimed'] === 1) {
            self::$deviceId = (int) $device['id'];
            Devices::touch(self::$deviceId, $ip);
            return;
        }

        $askAgain = $path === '/device/request' && $method === 'POST';
        // Заявку и обмен ключа запускает только открытие страницы человеком, а не картинка, скрипт или фоновый запрос.
        $isPage = $method === 'GET' && self::wantsHtml()
            && in_array($_SERVER['HTTP_SEC_FETCH_DEST'] ?? 'document', ['document', ''], true);
        if (!$isPage && !$askAgain) {
            self::deny($state, 403, $device);
        }

        if ($state === 'allowed') {
            $key = Devices::claim($device);
            if ($key !== null) {
                self::sendKey($key, self::COOKIE_DAYS);
            }
            self::goHome();
        }
        if ($state === 'pending') {
            self::deny('pending', 403, $device);
        }
        if ($state === 'blocked') {
            $key = $askAgain ? Devices::requestAgain($device, $ip) : null;
            if ($key === null) {
                self::deny('blocked', 403, $device);
            }
            self::sendKey($key, 1);
            self::goHome();
        }
        // Незнакомое устройство: новая заявка.
        if (Devices::ipCooling($ip)) {
            self::deny('blocked', 403, ['cooling' => 1]);
        }
        $made = Devices::request($ip, (string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
        if ($made === null) {
            self::deny('busy', 429);
        }
        self::sendKey($made['key'], 1);
        if ($askAgain) {
            self::goHome();
        }
        self::deny('pending', 403, $made['device']);
    }

    /**
     * Сеанс открыт на одном устройстве — на другом (и на компьютере магазина) он не действует.
     * Сеансы, открытые до 7.14, метки не имеют: это компьютер магазина.
     */
    public static function sessionMatches(array $session): bool
    {
        return (int) ($session['device_id'] ?? 0) === self::$deviceId;
    }

    private static function wantsHtml(): bool
    {
        return str_contains((string) ($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/html');
    }

    private static function sendKey(string $key, int $days): void
    {
        setcookie(self::COOKIE, $key, [
            'expires'  => time() + $days * 86400,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => Auth::isSecureRequest(),
        ]);
    }

    private static function goHome(): never
    {
        header('Cache-Control: no-store');
        header('Location: /', true, 302);
        exit;
    }

    /** Отказ: человеку — страница, остальному (картинка, скрипт, программа) — одна строка. */
    private static function deny(string $state, int $status = 403, ?array $device = null): never
    {
        http_response_code($status);
        header('Cache-Control: no-store');
        $lang = is_string($_GET['lang'] ?? null) ? $_GET['lang'] : '';
        if (!isset(I18n::AVAILABLE[$lang])) {
            $lang = preg_match('/^\s*uz\b/i', (string) ($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '')) ? 'uz' : I18n::DEFAULT;
        }
        if (!self::wantsHtml()) {
            header('Content-Type: text/plain; charset=utf-8');
            echo I18n::tIn($lang, 'gate.forbidden');
            exit;
        }
        require dirname(__DIR__) . '/Views/device/wait.php';
        exit;
    }
}
