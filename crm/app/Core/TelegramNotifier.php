<?php

namespace App\Core;

/**
 * Работа с Telegram Bot API. Полностью бесплатно (в отличие от SMS) —
 * Telegram не берёт денег за отправку сообщений ботами.
 *
 * Программа локальная, без публичного адреса в интернете, поэтому вебхуки
 * (которым нужен https-адрес, доступный из интернета) не подходят. Вместо
 * этого используется long polling — обычный запрос "есть что-то новое?" —
 * это работает откуда угодно, было бы просто подключение к интернету
 * (тот самый Wi-Fi) в момент проверки.
 *
 * Ботов два, полностью независимых — свой токен, свой username, своя
 * очередь обновлений: 'client' пишет должникам, 'staff' пишет владельцу
 * и сотрудникам. Один человек может быть подписан на оба бота одновременно
 * (например, если владелец сам себе клиент) — это два разных чата в Telegram.
 *
 * Если интернета в этот момент нет — все методы просто ничего не делают
 * и не ломают остальную программу.
 */
class TelegramNotifier
{
    public const CLIENT = 'client';
    public const STAFF  = 'staff';

    public static function isConfigured(string $bot): bool
    {
        return (bool) Settings::get("telegram_{$bot}_bot_token");
    }

    public static function botUsername(string $bot): ?string
    {
        return Settings::get("telegram_{$bot}_bot_username");
    }

    public static function linkUrl(string $bot, $payload): ?string
    {
        $username = self::botUsername($bot);
        if (!$username) {
            return null;
        }
        return 'https://t.me/' . ltrim($username, '@') . '?start=' . $payload;
    }

    /** @param array<string,mixed>|null $replyMarkup клавиатура бота (keyboard / remove_keyboard), см. Bot API */
    public static function sendMessage(string $bot, string $chatId, string $text, ?array $replyMarkup = null): bool
    {
        $token = Settings::get("telegram_{$bot}_bot_token");
        if (!$token) {
            return false;
        }

        $params = [
            'chat_id' => $chatId,
            'text'    => mb_substr($text, 0, 4000), // предел Telegram — 4096 символов
        ];
        if ($replyMarkup !== null) {
            $params['reply_markup'] = json_encode($replyMarkup, JSON_UNESCAPED_UNICODE);
        }
        $response = self::request($token, 'sendMessage', $params);

        return $response !== null && !empty($response['ok']);
    }

    /**
     * Отправить файл (договор клиенту — HTML). Тело multipart собирается вручную: так одинаково работает и через curl,
     * и без него (file_get_contents), временные файлы не нужны.
     */
    public static function sendDocument(string $bot, string $chatId, string $filename, string $content, string $caption = ''): bool
    {
        $token = Settings::get("telegram_{$bot}_bot_token");
        if (!$token) {
            return false;
        }
        $boundary = '----qarz' . bin2hex(random_bytes(8));
        $body = '';
        foreach (['chat_id' => $chatId, 'caption' => mb_substr($caption, 0, 1000)] as $name => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
        }
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $filename);
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"document\"; filename=\"{$safeName}\"\r\n"
            . "Content-Type: text/html; charset=utf-8\r\n\r\n" . $content . "\r\n--{$boundary}--\r\n";
        $response = self::requestRaw($token, 'sendDocument', $body, 'multipart/form-data; boundary=' . $boundary, 20);
        return $response !== null && !empty($response['ok']);
    }

    /**
     * Возвращает новые сообщения боту с момента последней проверки (и сама
     * сдвигает "курсор", чтобы при следующей проверке не вернуть их снова).
     * При любой сетевой проблеме — просто пустой массив, без ошибок.
     */
    public static function getUpdates(string $bot): array
    {
        $token = Settings::get("telegram_{$bot}_bot_token");
        if (!$token) {
            return [];
        }

        // Опрашивают двое — фоновый процесс (scripts/bot_worker.php) и запасной опрос при открытии главной.
        // Без замка оба могли бы получить одни и те же сообщения (offset ещё не сдвинут) и ответить дважды.
        $lock = self::lock($bot);
        if ($lock === null) {
            return [];
        }
        try {
            $offsetKey = "telegram_{$bot}_update_offset";
            $offset = (int) Settings::get($offsetKey, '0');

            $response = self::request($token, 'getUpdates', [
                'offset'  => $offset,
                'timeout' => 0,
            ]);

            if ($response === null || empty($response['ok']) || !is_array($response['result'])) {
                return [];
            }

            $lastUpdateId = $offset;
            foreach ($response['result'] as $update) {
                $lastUpdateId = max($lastUpdateId, (int) $update['update_id'] + 1);
            }
            Settings::set($offsetKey, (string) $lastUpdateId);

            return $response['result'];
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** Фоновый процесс бота жив, если отмечался не позже 2 минут назад (Settings: bot_worker_heartbeat). */
    public static function workerAlive(): bool
    {
        return time() - (int) Settings::get('bot_worker_heartbeat', '0') < 120;
    }

    /** @return resource|null замок опроса бота; null — его держит другой процесс прямо сейчас */
    private static function lock(string $bot)
    {
        $dir = Paths::storage() . '/run';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $fh = @fopen($dir . "/telegram_{$bot}.lock", 'c');
        if ($fh === false) {
            return null;
        }
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return null;
        }
        return $fh;
    }

    /** Низкоуровневый запрос к Telegram API. Возвращает null при любой сетевой проблеме — не бросает исключений. */
    private static function request(string $token, string $method, array $params): ?array
    {
        // POST, а не GET: у GET параметры уходят в URL, а список из нескольких
        // клиентов с именами на кириллице (поиск через бота персонала) может
        // раздуть URL на тысячи символов и упереться в ограничения — с POST
        // такой проблемы нет в принципе, текст идёт в теле запроса.
        return self::requestRaw($token, $method, http_build_query($params), 'application/x-www-form-urlencoded', 8);
    }

    /** POST готового тела запроса (форма или multipart с файлом). null — при любой сетевой проблеме. */
    private static function requestRaw(string $token, string $method, string $body, string $contentType, int $timeout): ?array
    {
        $url = "https://api.telegram.org/bot{$token}/{$method}";

        try {
            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
                curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
                curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: ' . $contentType]);
                curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
                // В PHP для Windows нет встроенного списка корневых сертификатов, и без него
                // HTTPS к Telegram падает ("unable to get local issuer certificate"). Просим
                // curl взять сертификаты из хранилища самой Windows (если версия это умеет —
                // PHP 8.2+); на других системах и версиях константы нет, и ничего не меняется.
                if (defined('CURLSSLOPT_NATIVE_CA')) {
                    curl_setopt($ch, CURLOPT_SSL_OPTIONS, CURLSSLOPT_NATIVE_CA);
                }
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
                $raw = curl_exec($ch);
                curl_close($ch);
            } else {
                $context = stream_context_create(['http' => [
                    'method'      => 'POST',
                    'header'      => "Content-Type: {$contentType}\r\n",
                    'content'     => $body,
                    'timeout'     => $timeout,
                    'ignore_errors' => true,
                ]]);
                $raw = @file_get_contents($url, false, $context);
            }

            if ($raw === false || $raw === null) {
                return null;
            }

            $data = json_decode($raw, true);
            return is_array($data) ? $data : null;
        } catch (\Throwable $e) {
            AppLog::write('Telegram API error: ' . $e->getMessage());
            return null;
        }
    }
}
