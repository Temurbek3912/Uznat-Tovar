<?php

namespace App\Core;

/**
 * Очередь сообщений в Telegram (этапы 4.4–4.5): массовые напоминания и рассылки клиентам, сообщения сотрудникам
 * (Z-отчёт, итог дня, тревоги) не отправляются прямо в запросе страницы — это минуты для сотен сообщений и
 * зависание без интернета, — а ставятся в notifications_log со статусом 'queued'. Их понемногу отправляет фоновый
 * процесс бота (scripts/bot_worker.php); если он не запущен — открытие главной (DashboardController::telegramCheck).
 *
 * Клиенту чат берётся из карточки в момент отправки: клиент успел отключиться — сообщение помечается
 * неотправленным, а не уходит в старый чат. Сотруднику — чат из строки очереди (у него свой бот).
 */
final class NotificationQueue
{
    /** Сколько сообщений за один проход: у Telegram ~20–30 сообщений/с, нам хватает и меньше. */
    public const BATCH = 20;

    public static function enqueue(int $clientId, string $text, string $kind, ?int $broadcastId = null): void
    {
        Database::connection()->prepare(
            "INSERT INTO notifications_log (client_id, audience, channel, kind, broadcast_id, message, status, created_at)
             VALUES (:c, 'client', 'telegram', :kind, :b, :m, 'queued', NOW())"
        )->execute(['c' => $clientId, 'kind' => $kind, 'b' => $broadcastId, 'm' => $text]);
    }

    /** Сообщение сотруднику в бот персонала. $clientId — о каком клиенте (для ограничения «раз в сутки»). */
    public static function enqueueStaff(int $userId, string $chatId, string $text, string $kind, ?int $clientId = null): void
    {
        Database::connection()->prepare(
            "INSERT INTO notifications_log (client_id, chat_id, user_id, audience, channel, kind, message, status, created_at)
             VALUES (:c, :chat, :u, 'staff', 'telegram', :kind, :m, 'queued', NOW())"
        )->execute(['c' => $clientId, 'chat' => $chatId, 'u' => $userId, 'kind' => $kind, 'm' => $text]);
    }

    /** Сколько сообщений ещё ждёт отправки. */
    public static function pending(): int
    {
        return (int) Database::connection()->query("SELECT COUNT(*) FROM notifications_log WHERE status = 'queued'")->fetchColumn();
    }

    /**
     * Отправить до $limit сообщений из очереди (старые первыми). Возвращает, сколько ушло.
     * Строку сначала «забираем» (queued → sent), чтобы два процесса не отправили её дважды.
     */
    public static function drain(int $limit = self::BATCH, float $pauseSeconds = 0.05): int
    {
        $bots = [];
        foreach (['client' => TelegramNotifier::CLIENT, 'staff' => TelegramNotifier::STAFF] as $audience => $bot) {
            if (TelegramNotifier::isConfigured($bot)) {
                $bots[] = "'" . $audience . "'";
            }
        }
        if (!$bots) {
            return 0;
        }
        $db = Database::connection();
        $rows = $db->query(
            "SELECT n.id, n.audience, n.message, n.chat_id, c.telegram_chat_id
             FROM notifications_log n LEFT JOIN clients c ON c.id = n.client_id
             WHERE n.status = 'queued' AND n.audience IN (" . implode(',', $bots) . ")
             ORDER BY n.id LIMIT " . max(1, $limit)
        )->fetchAll(\PDO::FETCH_ASSOC);

        $claim = $db->prepare("UPDATE notifications_log SET status = 'sent', created_at = NOW() WHERE id = :id AND status = 'queued'");
        $fail = $db->prepare("UPDATE notifications_log SET status = 'failed' WHERE id = :id");
        $sent = 0;
        foreach ($rows as $row) {
            $claim->execute(['id' => $row['id']]);
            if ($claim->rowCount() === 0) {
                continue; // уже забрал другой процесс
            }
            $staff = $row['audience'] === 'staff';
            $chat = $staff ? $row['chat_id'] : $row['telegram_chat_id'];
            $ok = !empty($chat) && TelegramNotifier::sendMessage($staff ? TelegramNotifier::STAFF : TelegramNotifier::CLIENT, (string) $chat, (string) $row['message']);
            if ($ok) {
                $sent++;
            } else {
                $fail->execute(['id' => $row['id']]);
            }
            if ($pauseSeconds > 0) {
                usleep((int) ($pauseSeconds * 1_000_000));
            }
        }
        return $sent;
    }
}
