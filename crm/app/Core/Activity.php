<?php

namespace App\Core;

/**
 * Журнал действий пользователей. Пишет в activity_log при любом значимом
 * действии (вход, продажа, удаление, изменение цены и т.д.) — раньше
 * такого журнала не было вообще, и было невозможно понять, кто что удалил.
 */
class Activity
{
    public static function log(string $action, string $entityType, ?int $entityId = null, ?string $details = null): void
    {
        self::logAs(Auth::userId(), $action, $entityType, $entityId, $details);
    }

    /** Запись от имени конкретного сотрудника — когда сессии уже нет (выход по тайм-ауту). */
    public static function logAs(?int $userId, string $action, string $entityType, ?int $entityId = null, ?string $details = null): void
    {
        try {
            $db = Database::connection();
            $stmt = $db->prepare(
                'INSERT INTO activity_log (user_id, action, entity_type, entity_id, details, ip_address, created_at)
                 VALUES (:user_id, :action, :entity_type, :entity_id, :details, :ip, NOW())'
            );
            $stmt->execute([
                'user_id'     => $userId,
                'action'      => $action,
                'entity_type' => $entityType,
                'entity_id'   => $entityId,
                'details'     => $details,
                'ip'          => $_SERVER['REMOTE_ADDR'] ?? '',
            ]);
        } catch (\Throwable $e) {
            // Журнал никогда не должен ронять основное действие пользователя.
            AppLog::write('Activity log failed: ' . $e->getMessage());
        }
    }
}
