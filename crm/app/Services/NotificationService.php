<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AdminBotService;
use App\Core\ClientBotService;
use App\Core\NotificationQueue;
use App\Core\ReminderService;
use App\Core\Settings;
use App\Core\TelegramNotifier;

/**
 * Уведомления, которые раньше запускал DashboardController::telegramCheck (этап 6: перенесено без изменения
 * поведения). Запасной путь, когда фоновый процесс бота (scripts/bot_worker.php) не запущен: при открытой
 * странице раз в 15 минут опросить ботов, привязать клиентов и сотрудников, разослать напоминания.
 */
final class NotificationService
{
    public const CHECK_MIN_MINUTES = 15;

    /**
     * @return array{linked_clients:int, reminders_sent:int, linked_staff:int, overdue_alerts:int}|null
     *         null — проверка пропущена (боты не настроены, работает фоновый процесс или ещё не прошло 15 минут)
     */
    public static function backgroundCheck(int $branchId): ?array
    {
        $clientOn = TelegramNotifier::isConfigured(TelegramNotifier::CLIENT);
        $staffOn  = TelegramNotifier::isConfigured(TelegramNotifier::STAFF);
        // Запущен фоновый процесс бота (scripts/bot_worker.php) — он сам опрашивает ботов и рассылает
        // напоминания; здесь — только запасной путь, когда процесса нет (этап 4.3).
        if ((!$clientOn && !$staffOn) || TelegramNotifier::workerAlive()) {
            return null;
        }

        $last = (int) Settings::get('telegram_last_check', '0');
        if (time() - $last < self::CHECK_MIN_MINUTES * 60) {
            return null;
        }
        Settings::set('telegram_last_check', (string) time());

        $result = ['linked_clients' => 0, 'reminders_sent' => 0, 'linked_staff' => 0, 'overdue_alerts' => 0];

        if ($clientOn) {
            $result['linked_clients'] = ClientBotService::pollAndLink();
            $result['reminders_sent'] = ReminderService::sendDueReminders($branchId) + NotificationQueue::drain();
        }
        if ($staffOn) {
            $result['linked_staff']   = AdminBotService::pollAndHandle();
            $result['overdue_alerts'] = AdminBotService::notifyLongOverdue($branchId);
        }
        return $result;
    }
}
