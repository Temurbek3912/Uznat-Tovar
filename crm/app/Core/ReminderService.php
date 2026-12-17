<?php

namespace App\Core;

/**
 * Всё, что бот пишет КЛИЕНТАМ (не сотрудникам — для них см. AdminBotService).
 *
 * Три повода написать клиенту:
 *  1. Взял товар в долг — сразу сообщаем сумму и новый общий долг.
 *  2. Внёс платёж — подтверждаем сумму и остаток.
 *  3. Напоминания по графику (этап 4.4): за день до платежа, в день платежа, о просрочке — не чаще раза
 *     в день на клиента и только днём (sendDueReminders); массовые — из «Долгов» через NotificationQueue.
 */
class ReminderService
{
    /** Виды сообщений-напоминаний: между собой — не чаще раза в календарный день на клиента. */
    public const REMINDER_KINDS = ['due_tomorrow', 'due_today', 'overdue', 'manual_reminder', 'message'];

    /** Автонапоминания пишутся только днём (по времени магазина), чтобы не будить клиентов. */
    public const QUIET_BEFORE = 9;
    public const QUIET_FROM = 20;

    /**
     * Автонапоминания по графику (этап 4.4): за день до платежа, в день платежа и о просрочке — не чаще раза в день
     * на клиента, только днём. Вызывает фоновый процесс бота (BotScheduler), а без него — открытие главной.
     */
    public static function sendDueReminders(int $branchId, ?int $hour = null): int
    {
        if (!TelegramNotifier::isConfigured(TelegramNotifier::CLIENT)) {
            return 0;
        }
        $hour ??= (int) date('G');
        if ($hour < self::QUIET_BEFORE || $hour >= self::QUIET_FROM) {
            return 0;
        }
        $sent = 0;
        foreach (self::reminderCandidates($branchId) as $row) {
            if ($row['reminded_today'] || empty($row['telegram_chat_id'])) {
                continue;
            }
            $kind = $row['overdue_amount'] > 0.005 ? 'overdue' : ($row['today_amount'] > 0.005 ? 'due_today' : ($row['tomorrow_amount'] > 0.005 ? 'due_tomorrow' : null));
            if ($kind === null) {
                continue;
            }
            if (self::send((int) $row['id'], (string) $row['telegram_chat_id'], self::reminderText($row, $kind), $kind)) {
                $sent++;
            }
        }
        return $sent;
    }

    /**
     * Клиенты филиала с неоплаченными платежами по графику — просроченными или в ближайшие 7 дней: суммы по группам
     * (просрочено / сегодня / завтра / неделя), ближайшая дата и было ли уже напоминание сегодня. Для автонапоминаний
     * и для массового напоминания из «Долгов» (предпросмотр).
     *
     * @return list<array<string,mixed>>
     */
    public static function reminderCandidates(int $branchId): array
    {
        $kinds = "'" . implode("','", self::REMINDER_KINDS) . "'";
        $stmt = Database::connection()->prepare(
            "SELECT c.id, c.full_name, c.phone1, c.telegram_chat_id, c.language,
                    SUM(CASE WHEN sch.due_date < CURDATE() THEN sch.amount_due - sch.amount_paid ELSE 0 END) AS overdue_amount,
                    MIN(CASE WHEN sch.due_date < CURDATE() THEN sch.due_date END) AS overdue_since,
                    SUM(CASE WHEN sch.due_date = CURDATE() THEN sch.amount_due - sch.amount_paid ELSE 0 END) AS today_amount,
                    SUM(CASE WHEN sch.due_date = CURDATE() + INTERVAL 1 DAY THEN sch.amount_due - sch.amount_paid ELSE 0 END) AS tomorrow_amount,
                    SUM(CASE WHEN sch.due_date >= CURDATE() THEN sch.amount_due - sch.amount_paid ELSE 0 END) AS week_amount,
                    MIN(CASE WHEN sch.due_date >= CURDATE() THEN sch.due_date END) AS next_date,
                    (SELECT COUNT(*) FROM notifications_log n
                      WHERE n.client_id = c.id AND n.audience = 'client' AND n.kind IN ({$kinds})
                        AND n.status IN ('sent','queued') AND n.created_at >= CURDATE()) > 0 AS reminded_today
             FROM clients c
             JOIN installment_plans ip ON ip.client_id = c.id AND ip.status IN ('active','overdue')
             JOIN sales s ON s.id = ip.sale_id AND s.branch_id = :b
             JOIN installment_schedule sch ON sch.plan_id = ip.id
                  AND sch.amount_paid + 0.005 < sch.amount_due AND sch.due_date <= CURDATE() + INTERVAL 6 DAY
             GROUP BY c.id, c.full_name, c.phone1, c.telegram_chat_id, c.language
             ORDER BY c.full_name"
        );
        $stmt->execute(['b' => $branchId]);
        $rows = array_map(static function (array $r): array {
            foreach (['overdue_amount', 'today_amount', 'tomorrow_amount', 'week_amount'] as $k) {
                $r[$k] = (float) $r[$k];
            }
            $r['reminded_today'] = (bool) $r['reminded_today'];
            return $r;
        }, $stmt->fetchAll(\PDO::FETCH_ASSOC));
        // Сначала давние просрочки, потом ближайшие сроки.
        usort($rows, static fn($a, $b) => [$a['overdue_since'] ?? '9999', $a['next_date'] ?? '9999'] <=> [$b['overdue_since'] ?? '9999', $b['next_date'] ?? '9999']);
        return $rows;
    }

    public const MASS_GROUPS = ['overdue', 'today', 'week'];

    /**
     * Клиенты группы для массового напоминания из «Долгов»: просрочили / платят сегодня / платят в ближайшие 7 дней.
     * @return list<array<string,mixed>>
     */
    public static function massGroup(int $branchId, string $group): array
    {
        $field = ['overdue' => 'overdue_amount', 'today' => 'today_amount', 'week' => 'week_amount'][$group] ?? 'overdue_amount';
        return array_values(array_filter(self::reminderCandidates($branchId), fn($r) => $r[$field] > 0.005));
    }

    /**
     * Массовое напоминание: в очередь (NotificationQueue) — тем, у кого есть Telegram и кому сегодня ещё не
     * напоминали. Возвращает, сколько поставлено, сколько пропущено (уже напоминали) и кого надо обзвонить.
     *
     * @return array{queued:int, skipped:int, no_telegram: list<array<string,mixed>>}
     */
    public static function queueMass(int $branchId, string $group): array
    {
        $kind = ['overdue' => 'overdue', 'today' => 'due_today', 'week' => 'due_soon'][$group] ?? 'overdue';
        $out = ['queued' => 0, 'skipped' => 0, 'no_telegram' => []];
        foreach (self::massGroup($branchId, $group) as $row) {
            if (empty($row['telegram_chat_id'])) {
                $out['no_telegram'][] = $row;
            } elseif ($row['reminded_today']) {
                $out['skipped']++;
            } else {
                NotificationQueue::enqueue((int) $row['id'], self::reminderText($row, $kind), 'manual_reminder');
                $out['queued']++;
            }
        }
        return $out;
    }

    /**
     * Текст напоминания на языке клиента.
     * @param array<string,mixed> $row строка reminderCandidates()
     * @param 'overdue'|'due_today'|'due_tomorrow'|'due_soon' $kind
     */
    public static function reminderText(array $row, string $kind): string
    {
        $lang = I18n::normalize($row['language'] ?? null);
        [$amount, $date] = match ($kind) {
            'overdue'      => [$row['overdue_amount'], $row['overdue_since']],
            'due_today'    => [$row['today_amount'], date('Y-m-d')],
            'due_tomorrow' => [$row['tomorrow_amount'], date('Y-m-d', strtotime('+1 day'))],
            default        => [$row['week_amount'], $row['next_date']],
        };
        return self::tr($lang, 'tg.client.remind_' . $kind, [
            'name' => $row['full_name'], 'shop' => ShopInfo::name(),
            'amount' => self::fmt((float) $amount), 'date' => $date ? date('d.m.Y', strtotime((string) $date)) : '',
        ]) . "\n\n" . self::tr($lang, 'tg.client.remind_footer');
    }

    /** Клиент только что взял товар в долг — сообщаем сумму и общий долг сразу же. */
    public static function notifyNewDebt(int $clientId, float $addedAmount): bool
    {
        if (!TelegramNotifier::isConfigured(TelegramNotifier::CLIENT)) {
            return false;
        }

        $client = self::findClient($clientId);
        if (!$client || empty($client['telegram_chat_id'])) {
            return false;
        }

        $total = self::totalOutstandingDebt($clientId);
        $text = self::tr(I18n::normalize($client['language'] ?? null), 'tg.client.new_debt', [
            'name'  => $client['full_name'],
            'added' => self::fmt($addedAmount),
            'total' => self::fmt($total),
        ]);

        return self::send($clientId, $client['telegram_chat_id'], $text, 'new_debt');
    }

    /** Клиент только что внёс платёж — подтверждаем сумму и остаток. */
    public static function notifyPayment(int $clientId, string $chatId, float $paidAmount, float $remainingOnPlan): bool
    {
        if (!TelegramNotifier::isConfigured(TelegramNotifier::CLIENT)) {
            return false;
        }

        $totalRemaining = self::totalOutstandingDebt($clientId);
        $text = self::tr(self::languageOf($clientId), 'tg.client.payment', [
            'paid'  => self::fmt($paidAmount),
            'plan'  => self::fmt($remainingOnPlan),
            'total' => self::fmt($totalRemaining),
        ]);

        return self::send($clientId, $chatId, $text, 'payment');
    }

    public static function sendManual(int $clientId, string $chatId, string $text): bool
    {
        return self::send($clientId, $chatId, $text, 'manual_reminder');
    }

    /** Сколько клиент должен всего (по всем активным/просроченным планам). */
    public static function totalOutstandingDebt(int $clientId): float
    {
        $stmt = Database::connection()->prepare(
            "SELECT COALESCE(SUM(GREATEST(ip.total_amount - COALESCE(paid.total_paid,0), 0)), 0) AS total
             FROM installment_plans ip
             LEFT JOIN (
                 SELECT plan_id, SUM(amount) AS total_paid FROM installment_payments GROUP BY plan_id
             ) paid ON paid.plan_id = ip.id
             WHERE ip.client_id = :id AND ip.status IN ('active','overdue')"
        );
        $stmt->execute(['id' => $clientId]);
        return (float) $stmt->fetch()['total'];
    }

    private static function findClient(int $clientId): ?array
    {
        $stmt = Database::connection()->prepare('SELECT full_name, telegram_chat_id, language FROM clients WHERE id = :id');
        $stmt->execute(['id' => $clientId]);
        return $stmt->fetch() ?: null;
    }

    /** Язык сообщений клиента (колонка clients.language); нет клиента или значения — язык по умолчанию. */
    public static function languageOf(int $clientId): string
    {
        $stmt = Database::connection()->prepare('SELECT language FROM clients WHERE id = :id');
        $stmt->execute(['id' => $clientId]);
        $row = $stmt->fetch();
        return I18n::normalize($row['language'] ?? null);
    }

    /**
     * Перевод на язык КЛИЕНТА, а не сотрудника, который сейчас за компьютером.
     * {cur} (валюта) подставляется сам — на том же языке, что и весь текст.
     */
    private static function tr(string $lang, string $key, array $params = []): string
    {
        return I18n::tIn($lang, $key, $params + ['cur' => I18n::tIn($lang, 'common.currency')]);
    }

    private static function send(int $clientId, string $chatId, string $text, string $kind = 'message'): bool
    {
        $ok = TelegramNotifier::sendMessage(TelegramNotifier::CLIENT, $chatId, $text);

        Database::connection()->prepare(
            "INSERT INTO notifications_log (client_id, audience, channel, kind, message, status, created_at)
             VALUES (:client_id, 'client', 'telegram', :kind, :message, :status, NOW())"
        )->execute([
            'client_id' => $clientId,
            'kind'      => $kind,
            'message'   => $text,
            'status'    => $ok ? 'sent' : 'failed',
        ]);

        return $ok;
    }

    private static function fmt(float $amount): string
    {
        return number_format($amount, 0, '.', ' ');
    }
}
