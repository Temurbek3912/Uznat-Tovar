<?php

namespace App\Core;

use App\Services\DebtService;

/**
 * Планы рассрочки сами "не знают", что срок платежа прошёл — кто-то должен это проверить.
 * Cron на компьютере магазина настраивать не нужно: статусы пересчитываются сами при открытии
 * главной, «Доходов», долгов и карточки клиента.
 *
 * Просрочка теперь считается по графику платежей (installment_schedule): план «просрочен», как только
 * не оплачен хотя бы один платёж, срок которого прошёл, — а не только после окончания всего срока.
 */
class DebtMaintenance
{
    public static function refreshOverdueStatuses(): void
    {
        (new DebtService(Database::connection()))->refreshStatuses();
    }
}
