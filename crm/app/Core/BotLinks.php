<?php

namespace App\Core;

/**
 * Ссылки-приглашения в Telegram-ботов (этап 4.3).
 *
 * В ссылке t.me/<бот>?start=<ключ> теперь стоит не номер карточки, а случайный ключ (120 бит): угадать
 * или перебрать его нельзя. Ключ клиента начинается с «c», сотрудника — с «s», поэтому бот сразу
 * понимает, чья это ссылка. Ключ создаётся при первом показе QR и хранится в clients/users.telegram_key;
 * перевыпуск (rotate*) делает старый QR недействительным и отвязывает чат.
 */
final class BotLinks
{
    public const CLIENT_PREFIX = 'c';
    public const STAFF_PREFIX  = 's';

    public static function newKey(string $prefix): string
    {
        return $prefix . rtrim(strtr(base64_encode(random_bytes(15)), '+/', '-_'), '=');
    }

    /**
     * Что пришло в /start: ['key' => ключ] — новая ссылка, ['legacy' => true] — старая ссылка с номером
     * (больше не принимается), null — это не /start с параметром.
     *
     * @return array{key?:string, legacy?:bool}|null
     */
    public static function parseStart(string $text): ?array
    {
        if (!preg_match('~^/start(?:@\w+)?\s+(\S+)\s*$~u', trim($text), $m)) {
            return null;
        }
        if (ctype_digit($m[1])) {
            return ['legacy' => true];
        }
        return preg_match('~^[A-Za-z0-9_-]{8,40}$~', $m[1]) ? ['key' => $m[1]] : ['key' => ''];
    }

    public static function clientKey(int $clientId): string
    {
        return self::ensureKey('clients', $clientId, self::CLIENT_PREFIX);
    }

    public static function staffKey(int $userId): string
    {
        return self::ensureKey('users', $userId, self::STAFF_PREFIX);
    }

    public static function clientLink(int $clientId): ?string
    {
        return TelegramNotifier::botUsername(TelegramNotifier::CLIENT)
            ? TelegramNotifier::linkUrl(TelegramNotifier::CLIENT, self::clientKey($clientId))
            : null;
    }

    public static function staffLink(int $userId): ?string
    {
        return TelegramNotifier::botUsername(TelegramNotifier::STAFF)
            ? TelegramNotifier::linkUrl(TelegramNotifier::STAFF, self::staffKey($userId))
            : null;
    }

    /** Новый ключ клиента: старый QR больше не работает, привязанный чат отвязывается. */
    public static function rotateClient(int $clientId): void
    {
        Database::connection()->prepare('UPDATE clients SET telegram_key = :k, telegram_chat_id = NULL WHERE id = :id')
            ->execute(['k' => self::newKey(self::CLIENT_PREFIX), 'id' => $clientId]);
    }

    public static function rotateStaff(int $userId): void
    {
        Database::connection()->prepare('UPDATE users SET telegram_key = :k, telegram_chat_id = NULL WHERE id = :id')
            ->execute(['k' => self::newKey(self::STAFF_PREFIX), 'id' => $userId]);
    }

    /** @param 'clients'|'users' $table */
    private static function ensureKey(string $table, int $id, string $prefix): string
    {
        $db = Database::connection();
        $get = $db->prepare("SELECT telegram_key FROM {$table} WHERE id = :id");
        $get->execute(['id' => $id]);
        $key = $get->fetchColumn();
        if (is_string($key) && $key !== '') {
            return $key;
        }
        // Только если ключа ещё нет: два одновременных открытия карточки не перезапишут друг друга.
        $db->prepare("UPDATE {$table} SET telegram_key = :k WHERE id = :id AND telegram_key IS NULL")
            ->execute(['k' => self::newKey($prefix), 'id' => $id]);
        $get->execute(['id' => $id]);
        return (string) $get->fetchColumn();
    }
}
