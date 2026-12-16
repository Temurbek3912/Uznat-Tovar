<?php

namespace App\Core;

/**
 * Защита от CSRF (подделки межсайтовых запросов).
 * Раньше удаление/изменение данных выполнялось по обычной ссылке (GET)
 * без токена — значит, чужая страница могла незаметно вызвать удаление.
 * Теперь: все изменяющие действия — только POST + проверка токена.
 */
class Csrf
{
    public static function token(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    public static function field(): string
    {
        $token = htmlspecialchars(self::token(), ENT_QUOTES, 'UTF-8');
        return "<input type=\"hidden\" name=\"_csrf\" value=\"{$token}\">";
    }

    public static function verify(?string $token): bool
    {
        return !empty($token) && !empty($_SESSION['csrf_token'])
            && hash_equals($_SESSION['csrf_token'], $token);
    }

    public static function requireValid(): void
    {
        $token = $_POST['_csrf'] ?? '';
        if (!self::verify($token)) {
            http_response_code(419);
            die(I18n::t('csrf.expired'));
        }
    }
}
