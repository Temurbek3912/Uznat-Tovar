<?php

namespace App\Core;

use App\Services\ShiftService;

/**
 * Бот для владельца и сотрудников — отдельный от клиентского (свой токен, свой username). Один бот на всех,
 * а что кому приходит и какие кнопки видны — по роли (этап 4.5; отдельный бот владельцу не нужен: бот и так
 * знает, кто пишет).
 *
 *  1. /start <ключ> — привязывает Telegram сотрудника (случайный ключ из BotLinks — этап 4.3).
 *  2. Кнопки и команды (только привязанным активным сотрудникам):
 *       владелец и менеджер — «Сегодня» (итог дня сейчас), «Касса» (смена и сколько в ящике), «Должники»;
 *       все — «Платят сегодня», «Остатки» (остаток товара по названию или штрихкоду);
 *       любой другой текст — поиск клиента по имени или ID (как раньше), только в своём филиале.
 *  3. Уведомления (через очередь NotificationQueue — ничего не ждёт ответа Telegram):
 *       владельцу — Z-отчёт при закрытии смены (и тревога, если касса не сошлась), итог дня вечером,
 *         события: продажа сверх лимита, крупный возврат, выдача из кассы, изменение цены, сбой резервной копии;
 *       кассиру и менеджеру — утром список «кто платит сегодня»;
 *       всем — продажа в долг и давняя просрочка (как раньше).
 *
 * Язык: каждому сотруднику — на ЕГО языке (users.language), если не выбран — на языке магазина
 * (app_settings.telegram_staff_bot_lang).
 */
class AdminBotService
{
    private const LONG_OVERDUE_DAYS = 14; // совпадает с overdue_critical_days в config.php по смыслу
    private const MAX_SEARCH_RESULTS = 8;
    private const MAX_LIST = 30;
    /** Возврат от этой суммы — «крупный», владельцу приходит уведомление. */
    public const BIG_RETURN = 500000;

    /** @return int Сколько новых сотрудников подключилось за эту проверку. */
    public static function pollAndHandle(): int
    {
        $linked = 0;
        foreach (TelegramNotifier::getUpdates(TelegramNotifier::STAFF) as $update) {
            try {
                if (self::handleUpdate($update)) {
                    $linked++;
                }
            } catch (\Throwable $e) {
                AppLog::write('Staff bot update failed: ' . $e->getMessage());
            }
        }
        return $linked;
    }

    /** true — чат только что привязан к сотруднику. */
    public static function handleUpdate(array $update): bool
    {
        $text = trim((string) ($update['message']['text'] ?? ''));
        $chatId = $update['message']['chat']['id'] ?? null;
        if (!$chatId || $text === '') {
            return false;
        }
        $chatId = (string) $chatId;

        $start = BotLinks::parseStart($text);
        if ($start !== null) {
            return self::linkStaff($start, $chatId);
        }
        // Незнакомым (не привязан или отключён) бот не отвечает вовсе — чтобы нашедший ссылку на бота не мог искать клиентов.
        $staff = self::findStaff($chatId);
        if ($staff === null) {
            return false;
        }
        $reply = self::reply($text, $staff);
        if ($reply !== null) {
            TelegramNotifier::sendMessage(TelegramNotifier::STAFF, $chatId, $reply, self::keyboard($staff['role'], $staff['lang'], $staff['can_reports'] ?? null));
        }
        return false;
    }

    /**
     * Ответ на сообщение привязанного сотрудника (без отправки — для тестов).
     * @param array{id:int, branch_id:int, lang:string, role:string} $staff
     */
    public static function reply(string $text, array $staff): ?string
    {
        $lang = $staff['lang'];
        $branchId = $staff['branch_id'];
        $canReports = $staff['can_reports'] ?? Permissions::allows($staff['role'], 'reports.view');
        $cmd = self::command($text);
        switch ($cmd) {
            case 'today':
                return $canReports ? self::todayText($branchId, $lang, date('Y-m-d')) : self::tr($lang, 'tg.staff.no_access');
            case 'cash':
                return $canReports ? self::cashText($branchId, $lang) : self::tr($lang, 'tg.staff.no_access');
            case 'debtors':
                return $canReports ? self::debtorsText($branchId, $lang) : self::tr($lang, 'tg.staff.no_access');
            case 'due_today':
                return self::dueTodayText($branchId, $lang) ?? self::tr($lang, 'tg.staff.due_today_none');
            case 'stock_help':
                return self::tr($lang, 'tg.staff.stock_help');
            case 'menu':
                return self::tr($lang, $canReports ? 'tg.staff.menu_owner' : 'tg.staff.menu_cashier');
        }
        // «остаток платье» / «qoldiq ko'ylak» / «/stock платье» — слово-команда берётся из переводов.
        $words = ['/stock(?:@\w+)?', preg_quote(I18n::tIn('ru', 'tg.staff.stock_word'), '~'), preg_quote(I18n::tIn('uz', 'tg.staff.stock_word'), '~')];
        if (preg_match('~^(?:' . implode('|', $words) . ')\s+(.+)$~iu', $text, $m)) {
            return self::stockText($branchId, $lang, trim($m[1]));
        }
        return self::searchText($text, $branchId, $lang);
    }

    public static function command(string $text): ?string
    {
        $slash = ['/today' => 'today', '/cash' => 'cash', '/debtors' => 'debtors', '/due' => 'due_today',
                  '/stock' => 'stock_help', '/help' => 'menu', '/menu' => 'menu', '/start' => 'menu'];
        $cmd = strtolower(preg_replace('/@\w+$/', '', trim($text)));
        if (isset($slash[$cmd])) {
            return $slash[$cmd];
        }
        $buttons = ['tg.staff.btn_today' => 'today', 'tg.staff.btn_cash' => 'cash', 'tg.staff.btn_debtors' => 'debtors',
                    'tg.staff.btn_due' => 'due_today', 'tg.staff.btn_stock' => 'stock_help'];
        foreach (['ru', 'uz'] as $lang) {
            foreach ($buttons as $key => $command) {
                if (trim($text) === self::tr($lang, $key)) {
                    return $command;
                }
            }
        }
        return null;
    }

    public static function keyboard(string $role, string $lang, ?bool $canReports = null): array
    {
        $b = fn(string $key) => ['text' => self::tr($lang, $key)];
        $rows = ($canReports ?? Permissions::allows($role, 'reports.view'))
            ? [[$b('tg.staff.btn_today'), $b('tg.staff.btn_cash')], [$b('tg.staff.btn_debtors'), $b('tg.staff.btn_due')], [$b('tg.staff.btn_stock')]]
            : [[$b('tg.staff.btn_due'), $b('tg.staff.btn_stock')]];
        return ['keyboard' => $rows, 'resize_keyboard' => true, 'is_persistent' => true];
    }

    // ------------------------------------------------------------------ ответы на кнопки

    /** Итог дня: продажи, деньги в кассу (нал/карта), выдано, новые долги, платежи, просрочка, смена. */
    public static function todayText(int $branchId, string $lang, string $day): string
    {
        $db = Database::connection();
        $range = ['b' => $branchId, 'from' => $day . ' 00:00:00', 'to' => $day . ' 23:59:59'];
        $st = $db->prepare('SELECT COUNT(*) AS n, COALESCE(SUM(total_amount), 0) AS total FROM sales WHERE branch_id = :b AND created_at BETWEEN :from AND :to');
        $st->execute($range);
        $sales = $st->fetch(\PDO::FETCH_ASSOC);
        $st = $db->prepare(
            "SELECT COALESCE(SUM(CASE WHEN method = 'cash' AND amount > 0 THEN amount END), 0) AS cash_in,
                    COALESCE(SUM(CASE WHEN method = 'card' AND amount > 0 THEN amount END), 0) AS card_in,
                    COALESCE(SUM(CASE WHEN amount < 0 THEN -amount END), 0) AS paid_out,
                    COALESCE(SUM(CASE WHEN kind = 'payment' THEN amount END), 0) AS payments
             FROM cash_movements WHERE branch_id = :b AND occurred_at BETWEEN :from AND :to"
        );
        $st->execute($range);
        $cash = $st->fetch(\PDO::FETCH_ASSOC);
        $st = $db->prepare(
            'SELECT COALESCE(SUM(ip.total_amount - ip.down_payment), 0) FROM installment_plans ip JOIN sales s ON s.id = ip.sale_id
             WHERE s.branch_id = :b AND ip.created_at BETWEEN :from AND :to'
        );
        $st->execute($range);
        $credit = (float) $st->fetchColumn();
        $od = self::overdueTotals($branchId);
        $text = self::tr($lang, 'tg.staff.today', [
            'date' => date('d.m.Y', strtotime($day)), 'count' => (int) $sales['n'], 'sales' => self::fmt((float) $sales['total']),
            'cash' => self::fmt((float) $cash['cash_in']), 'card' => self::fmt((float) $cash['card_in']), 'out' => self::fmt((float) $cash['paid_out']),
            'credit' => self::fmt($credit), 'payments' => self::fmt((float) $cash['payments']),
            'overdue' => self::fmt($od['amount']), 'clients' => $od['clients'],
        ]);
        if ((new ShiftService($db))->current($branchId)) {
            $text .= "\n\n" . self::tr($lang, 'tg.staff.shift_still_open');
        }
        return $text;
    }

    public static function cashText(int $branchId, string $lang): string
    {
        $shifts = new ShiftService(Database::connection());
        $cur = $shifts->current($branchId);
        if (!$cur) {
            return self::tr($lang, 'tg.staff.cash_closed');
        }
        $t = $shifts->totals((int) $cur['id']);
        return self::tr($lang, 'tg.staff.cash_open', [
            'n' => (int) $cur['id'], 'time' => date('d.m H:i', strtotime($cur['opened_at'])), 'user' => (string) ($cur['opened_by_name'] ?? ''),
            'expected' => self::fmt($shifts->expectedCash($branchId)), 'card' => self::fmt($t['card']['net']), 'moves' => $t['count'],
        ]);
    }

    public static function debtorsText(int $branchId, string $lang): string
    {
        $rows = array_values(array_filter(ReminderService::reminderCandidates($branchId), fn($r) => $r['overdue_amount'] > 0.005));
        if (!$rows) {
            return self::tr($lang, 'tg.staff.debtors_none');
        }
        $lines = [self::tr($lang, 'tg.staff.debtors_head', ['n' => count($rows)])];
        foreach (array_slice($rows, 0, self::MAX_LIST) as $r) {
            $days = (int) (new \DateTimeImmutable((string) $r['overdue_since']))->diff(new \DateTimeImmutable('today'))->days;
            $lines[] = self::tr($lang, 'tg.staff.debtor_line', ['name' => $r['full_name'], 'phone' => $r['phone1'], 'amount' => self::fmt($r['overdue_amount']), 'days' => $days]);
        }
        return implode("\n", $lines);
    }

    /** Список «кто платит сегодня» (и сколько просрочено); null — сегодня никто. */
    public static function dueTodayText(int $branchId, string $lang): ?string
    {
        $all = ReminderService::reminderCandidates($branchId);
        $today = array_values(array_filter($all, fn($r) => $r['today_amount'] > 0.005));
        $overdue = array_filter($all, fn($r) => $r['overdue_amount'] > 0.005);
        if (!$today && !$overdue) {
            return null;
        }
        $lines = [self::tr($lang, 'tg.staff.due_head', ['n' => count($today), 'sum' => self::fmt(array_sum(array_column($today, 'today_amount')))])];
        foreach (array_slice($today, 0, self::MAX_LIST) as $r) {
            $lines[] = self::tr($lang, 'tg.staff.due_line', ['name' => $r['full_name'], 'phone' => $r['phone1'], 'amount' => self::fmt($r['today_amount'])]);
        }
        if ($overdue) {
            $lines[] = '';
            $lines[] = self::tr($lang, 'tg.staff.due_overdue', ['n' => count($overdue), 'sum' => self::fmt(array_sum(array_column($overdue, 'overdue_amount')))]);
        }
        return implode("\n", $lines);
    }

    public static function stockText(int $branchId, string $lang, string $query): string
    {
        $stmt = Database::connection()->prepare(
            'SELECT model, qty_in_stock, sale_price FROM products
             WHERE branch_id = :b AND is_active = 1 AND (model LIKE :q OR barcode = :code)
             ORDER BY model LIMIT 10'
        );
        $stmt->execute(['b' => $branchId, 'q' => '%' . $query . '%', 'code' => $query]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if (!$rows) {
            return self::tr($lang, 'tg.staff.not_found', ['query' => $query]);
        }
        return implode("\n", array_map(fn($r) => self::tr($lang, 'tg.staff.stock_line', [
            'model' => $r['model'], 'qty' => (int) $r['qty_in_stock'], 'price' => self::fmt((float) $r['sale_price']),
        ]), $rows));
    }

    private static function searchText(string $query, int $branchId, string $lang): string
    {
        $db = Database::connection();
        $debtCols = "c.id, c.full_name, c.phone1,
                     COALESCE(SUM(GREATEST(ip.total_amount - COALESCE(paid.total_paid,0), 0)), 0) AS debt";
        $joins = "FROM clients c
                  LEFT JOIN installment_plans ip ON ip.client_id = c.id AND ip.status IN ('active','overdue')
                  LEFT JOIN (SELECT plan_id, SUM(amount) AS total_paid FROM installment_payments GROUP BY plan_id) paid ON paid.plan_id = ip.id";
        if (ctype_digit($query)) {
            $stmt = $db->prepare("SELECT {$debtCols} {$joins} WHERE c.id = :q AND c.branch_id = :b GROUP BY c.id, c.full_name, c.phone1");
            $stmt->execute(['q' => (int) $query, 'b' => $branchId]);
        } else {
            $stmt = $db->prepare("SELECT {$debtCols} {$joins} WHERE c.full_name LIKE :q AND c.branch_id = :b GROUP BY c.id, c.full_name, c.phone1 LIMIT :lim");
            $stmt->bindValue('q', '%' . $query . '%');
            $stmt->bindValue('b', $branchId, \PDO::PARAM_INT);
            $stmt->bindValue('lim', self::MAX_SEARCH_RESULTS, \PDO::PARAM_INT);
            $stmt->execute();
        }
        $results = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        if (!$results) {
            return self::tr($lang, 'tg.staff.not_found', ['query' => $query]);
        }
        return implode("\n", array_map(fn($c) => self::tr($lang, 'tg.staff.client_line', [
            'id' => $c['id'], 'name' => $c['full_name'], 'phone' => $c['phone1'], 'debt' => self::fmt((float) $c['debt']),
        ]), $results));
    }

    // ------------------------------------------------------------------ уведомления

    /** Продан товар в долг — всем привязанным сотрудникам филиала. */
    public static function notifyCreditSale(int $branchId, int $clientId, string $clientName, float $amount, string $receiptNumber): void
    {
        self::toStaff($branchId, null, 'credit_sale', fn(string $lang) => self::tr($lang, 'tg.staff.credit_sale', [
            'client' => $clientName, 'amount' => self::fmt($amount), 'receipt' => $receiptNumber,
        ]), $clientId);
    }

    /** Раз в сутки на клиента: клиенты, которые давно (LONG_OVERDUE_DAYS) не платят. */
    public static function notifyLongOverdue(int $branchId): int
    {
        if (!TelegramNotifier::isConfigured(TelegramNotifier::STAFF)) {
            return 0;
        }
        $stmt = Database::connection()->prepare(
            "SELECT c.id AS client_id, c.full_name,
                    GREATEST(ip.total_amount - COALESCE(paid.total_paid,0), 0) AS remaining,
                    DATEDIFF(CURDATE(), od.overdue_since) AS days_overdue
             FROM installment_plans ip
             JOIN clients c ON c.id = ip.client_id
             JOIN sales s ON s.id = ip.sale_id
             LEFT JOIN (
                 SELECT plan_id, SUM(amount) AS total_paid FROM installment_payments GROUP BY plan_id
             ) paid ON paid.plan_id = ip.id
             " . \App\Services\DebtService::SCHEDULE_JOIN . "
             WHERE s.branch_id = :b AND ip.status = 'overdue'
               AND DATEDIFF(CURDATE(), od.overdue_since) >= :days
               AND NOT EXISTS (
                   SELECT 1 FROM notifications_log n
                   WHERE n.audience = 'staff' AND n.channel = 'telegram' AND n.client_id = c.id
                     AND n.status IN ('sent','queued') AND n.created_at > DATE_SUB(NOW(), INTERVAL 24 HOUR)
               )"
        );
        $stmt->execute(['b' => $branchId, 'days' => self::LONG_OVERDUE_DAYS]);
        $rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            self::toStaff($branchId, null, 'long_overdue', fn(string $lang) => self::tr($lang, 'tg.staff.long_overdue', [
                'days' => $row['days_overdue'], 'name' => $row['full_name'], 'remaining' => self::fmt((float) $row['remaining']),
            ]), (int) $row['client_id']);
        }
        return count($rows);
    }

    /** Z-отчёт владельцу при закрытии смены; если касса не сошлась — с тревогой в первой строке. */
    public static function notifyShiftClosed(int $branchId, int $shiftId): void
    {
        $report = (new ShiftService(Database::connection()))->report($shiftId, $branchId);
        if (!$report || $report['shift']['closed_at'] === null) {
            return;
        }
        $sh = $report['shift'];
        $t = $report['totals'];
        $diff = (float) $sh['difference'];
        self::toStaff($branchId, ['owner'], 'z_report', function (string $lang) use ($sh, $t, $diff) {
            $text = self::tr($lang, 'tg.staff.z_report', [
                'n' => (int) $sh['id'], 'user' => (string) ($sh['closed_by_name'] ?? ''),
                'from' => date('d.m H:i', strtotime($sh['opened_at'])), 'to' => date('d.m H:i', strtotime($sh['closed_at'])),
                'cin' => self::fmt($t['cash']['in']), 'cout' => self::fmt($t['cash']['out']), 'card' => self::fmt($t['card']['net']),
                'opening' => self::fmt((float) $sh['opening_cash']), 'expected' => self::fmt((float) $sh['expected_cash']),
                'counted' => self::fmt((float) $sh['counted_cash']), 'diff' => ($diff > 0.004 ? '+' : '') . self::fmt($diff),
            ]);
            return abs($diff) >= 0.005 ? self::tr($lang, 'tg.staff.z_alarm', ['diff' => ($diff > 0 ? '+' : '') . self::fmt($diff)]) . "\n\n" . $text : $text;
        });
    }

    /**
     * Событие владельцу: over_limit, big_return, cash_out, price_change, backup_failed (ключи tg.staff.event_*).
     * $translated — параметры-ключи перевода (например, причина выдачи), их переводим на язык получателя.
     * @param array<string,scalar> $params
     * @param array<string,string> $translated
     */
    public static function notifyOwner(int $branchId, string $event, array $params, array $translated = []): void
    {
        self::toStaff($branchId, ['owner'], 'event_' . $event, function (string $lang) use ($event, $params, $translated) {
            foreach ($translated as $name => $key) {
                $params[$name] = I18n::tIn($lang, $key);
            }
            return self::tr($lang, 'tg.staff.event_' . $event, $params);
        });
    }

    /** Сбой резервной копии — владельцам всех филиалов (копия общая на всю базу). */
    public static function notifyBackupFailed(string $error): void
    {
        foreach (array_map('intval', Database::connection()->query('SELECT id FROM branches')->fetchAll(\PDO::FETCH_COLUMN)) as $branchId) {
            self::notifyOwner($branchId, 'backup_failed', ['error' => mb_substr($error, 0, 300)]);
        }
    }

    /** Итог дня владельцу (раз в день, вечером — BotScheduler). Возвращает, скольким поставлено. */
    public static function sendDailySummary(int $branchId, string $day): int
    {
        return self::toStaff($branchId, ['owner'], 'daily_summary', fn(string $lang) => self::todayText($branchId, $lang, $day));
    }

    /** Утренний список «кто платит сегодня» кассирам и менеджерам (раз в день — BotScheduler). */
    public static function sendMorningList(int $branchId): int
    {
        if (self::dueTodayText($branchId, 'ru') === null) {
            return 0;
        }
        return self::toStaff($branchId, ['cashier', 'manager'], 'morning_list', fn(string $lang) => (string) self::dueTodayText($branchId, $lang));
    }

    // ------------------------------------------------------------------ служебное

    /** @param array{key?:string, legacy?:bool} $start */
    private static function linkStaff(array $start, string $chatId): bool
    {
        $db = Database::connection();
        $key = (string) ($start['key'] ?? '');
        $userId = 0;
        if ($key !== '') {
            $find = $db->prepare('SELECT id FROM users WHERE telegram_key = :k AND is_active = 1');
            $find->execute(['k' => $key]);
            $userId = (int) $find->fetchColumn();
        }
        if ($userId <= 0) {
            $msgKey = !empty($start['legacy']) ? 'tg.staff.link_outdated' : 'tg.staff.link_invalid';
            TelegramNotifier::sendMessage(TelegramNotifier::STAFF, $chatId, I18n::tIn('ru', $msgKey) . "\n\n" . I18n::tIn('uz', $msgKey));
            return false;
        }
        $db->prepare('UPDATE users SET telegram_chat_id = :chat WHERE id = :id')->execute(['chat' => $chatId, 'id' => $userId]);
        $staff = self::findStaff($chatId);
        if ($staff) {
            TelegramNotifier::sendMessage(
                TelegramNotifier::STAFF,
                $chatId,
                self::tr($staff['lang'], 'tg.staff.linked') . "\n\n" . (string) self::reply('/menu', $staff),
                self::keyboard($staff['role'], $staff['lang'], $staff['can_reports'] ?? null)
            );
        }
        return true;
    }

    /** @return array{id:int, branch_id:int, lang:string, role:string}|null привязанный активный сотрудник этого чата */
    public static function findStaff(string $chatId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT id, branch_id, language, role FROM users WHERE telegram_chat_id = :chat AND is_active = 1 ORDER BY id LIMIT 1'
        );
        $stmt->execute(['chat' => $chatId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row
            ? ['id' => (int) $row['id'], 'branch_id' => (int) $row['branch_id'], 'lang' => self::langFor($row['language']), 'role' => (string) $row['role'],
               // Права из «Сотрудники» (этап 7.8): владелец мог выдать кассиру отчёты или отобрать их у менеджера.
               'can_reports' => Permissions::allowsUser((int) $row['id'], (string) $row['role'], 'reports.view')]
            : null;
    }

    /**
     * Поставить сообщение в очередь привязанным сотрудникам филиала ($roles = null — всем), каждому на его языке.
     * @param callable(string):string $text текст по языку получателя
     * @return int скольким поставлено
     */
    private static function toStaff(int $branchId, ?array $roles, string $kind, callable $text, ?int $clientId = null): int
    {
        if (!TelegramNotifier::isConfigured(TelegramNotifier::STAFF)) {
            return 0;
        }
        $stmt = Database::connection()->prepare(
            'SELECT id, role, telegram_chat_id, language FROM users WHERE branch_id = :b AND telegram_chat_id IS NOT NULL AND is_active = 1'
        );
        $stmt->execute(['b' => $branchId]);
        $default = self::defaultLang();
        $n = 0;
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $u) {
            if ($roles !== null && !in_array($u['role'], $roles, true)) {
                continue;
            }
            NotificationQueue::enqueueStaff((int) $u['id'], (string) $u['telegram_chat_id'], $text(self::langFor($u['language'], $default)), $kind, $clientId);
            $n++;
        }
        return $n;
    }

    /** @return array{amount:float, clients:int} */
    private static function overdueTotals(int $branchId): array
    {
        $rows = array_filter(ReminderService::reminderCandidates($branchId), fn($r) => $r['overdue_amount'] > 0.005);
        return ['amount' => array_sum(array_column($rows, 'overdue_amount')), 'clients' => count($rows)];
    }

    /** Язык по умолчанию для персонала — общая настройка магазина (Настройки → Уведомления, владелец). */
    private static function defaultLang(): string
    {
        return I18n::normalize(Settings::get('telegram_staff_bot_lang'));
    }

    /** Язык сотрудника: свой (users.language), а если не выбран — язык магазина. */
    private static function langFor(?string $userLang, ?string $default = null): string
    {
        return ($userLang === null || $userLang === '')
            ? ($default ?? self::defaultLang())
            : I18n::normalize($userLang);
    }

    /** Перевод на указанный язык; {cur} (валюта) подставляется сам — на том же языке. */
    private static function tr(string $lang, string $key, array $params = []): string
    {
        return I18n::tIn($lang, $key, $params + ['cur' => I18n::tIn($lang, 'common.currency')]);
    }

    private static function fmt(float $v): string
    {
        return number_format($v, 0, '.', ' ');
    }
}
