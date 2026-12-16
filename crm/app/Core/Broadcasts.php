<?php

namespace App\Core;

/**
 * Рассылки клиентам «новое поступление» и «акция» (этап 4.4, решение владельца 18.11.2026): только текст —
 * без товаров, цен и фото. Получают клиенты филиала, подключившие Telegram и не отписавшиеся («Не присылать
 * новости» в боте или /nonews). Если один чат привязан к нескольким карточкам — сообщение одно.
 * Лимит частоты: одна рассылка в MIN_DAYS дней на филиал — чтобы бот не начали блокировать как спам.
 */
final class Broadcasts
{
    public const MIN_DAYS = 3;
    public const MAX_LENGTH = 700;
    public const KINDS = ['arrival', 'promo'];

    /** @return list<array{client_id:int, language:string}> по одному получателю на чат */
    public static function recipients(int $branchId): array
    {
        $stmt = Database::connection()->prepare(
            'SELECT MIN(c.id) AS client_id, MIN(c.language) AS language FROM clients c
             WHERE c.branch_id = :b AND c.telegram_chat_id IS NOT NULL AND c.news_opt_out = 0
             GROUP BY c.telegram_chat_id'
        );
        $stmt->execute(['b' => $branchId]);
        return array_map(fn($r) => ['client_id' => (int) $r['client_id'], 'language' => I18n::normalize($r['language'])], $stmt->fetchAll(\PDO::FETCH_ASSOC));
    }

    /** Когда можно следующую рассылку (null — уже можно). */
    public static function nextAllowedAt(int $branchId): ?string
    {
        $stmt = Database::connection()->prepare('SELECT MAX(created_at) FROM broadcasts WHERE branch_id = :b');
        $stmt->execute(['b' => $branchId]);
        $last = $stmt->fetchColumn();
        if (!$last) {
            return null;
        }
        $next = strtotime((string) $last . ' +' . self::MIN_DAYS . ' days');
        return $next > time() ? date('Y-m-d H:i:s', $next) : null;
    }

    /** @return list<array<string,mixed>> последние рассылки филиала */
    public static function history(int $branchId, int $limit = 10): array
    {
        $stmt = Database::connection()->prepare(
            "SELECT b.*, u.full_name AS author,
                    (SELECT COUNT(*) FROM notifications_log n WHERE n.broadcast_id = b.id AND n.status = 'sent') AS sent,
                    (SELECT COUNT(*) FROM notifications_log n WHERE n.broadcast_id = b.id AND n.status = 'queued') AS queued
             FROM broadcasts b LEFT JOIN users u ON u.id = b.created_by
             WHERE b.branch_id = :b ORDER BY b.id DESC LIMIT " . max(1, $limit)
        );
        $stmt->execute(['b' => $branchId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /**
     * Поставить рассылку в очередь. Ошибки — ключом перевода (\DomainException): err.broadcast_*.
     * @return array{id:int, recipients:int}
     */
    public static function create(int $branchId, int $userId, string $kind, string $textRu, string $textUz): array
    {
        $textRu = trim($textRu);
        $textUz = trim($textUz);
        if (!in_array($kind, self::KINDS, true)) {
            throw new \DomainException('err.broadcast_kind');
        }
        if ($textRu === '' && $textUz === '') {
            throw new \DomainException('err.broadcast_empty');
        }
        if (mb_strlen($textRu) > self::MAX_LENGTH || mb_strlen($textUz) > self::MAX_LENGTH) {
            throw new \DomainException('err.broadcast_too_long');
        }
        if (self::nextAllowedAt($branchId) !== null) {
            throw new \DomainException('err.broadcast_too_often');
        }
        // Не заполнили один язык — клиенты этого языка получат текст на другом.
        $textRu = $textRu !== '' ? $textRu : $textUz;
        $textUz = $textUz !== '' ? $textUz : $textRu;

        $recipients = self::recipients($branchId);
        if (!$recipients) {
            throw new \DomainException('err.broadcast_no_recipients');
        }
        $db = Database::connection();
        $db->beginTransaction();
        try {
            $db->prepare('INSERT INTO broadcasts (branch_id, kind, text_ru, text_uz, recipients, created_by) VALUES (:b, :k, :ru, :uz, :n, :u)')
                ->execute(['b' => $branchId, 'k' => $kind, 'ru' => $textRu, 'uz' => $textUz, 'n' => count($recipients), 'u' => $userId]);
            $id = (int) $db->lastInsertId();
            $shop = ShopInfo::name();
            foreach ($recipients as $r) {
                $lang = $r['language'];
                $text = ($lang === 'uz' ? $textUz : $textRu) . "\n\n— " . $shop . "\n" . I18n::tIn($lang, 'tg.bot.news_footer');
                NotificationQueue::enqueue($r['client_id'], $text, 'news', $id);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        return ['id' => $id, 'recipients' => count($recipients)];
    }
}
