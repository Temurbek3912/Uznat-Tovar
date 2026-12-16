<?php

namespace App\Core;

use App\Services\DebtService;

/**
 * Клиентский бот (этап 4.4). Клиент подключается по QR из магазина (/start <ключ>, см. BotLinks) и дальше
 * пользуется кнопками внизу чата:
 *   «Мой долг»   — остаток по каждой покупке, следующий платёж, просрочка, итог;
 *   «График»     — все платежи открытых рассрочек с отметками;
 *   «История»    — последние платежи и покупки;
 *   «Магазин»    — адрес, телефон, часы работы, карта (Настройки → «Магазин»);
 *   язык ru/uz, «Не присылать новости» (рассылки о поступлениях и акциях), «Отключиться».
 * Паспортные данные и прочее из карточки бот не показывает никогда.
 *
 * Один чат может быть привязан к нескольким карточкам (например, мама платит за себя и за дочь) —
 * тогда долг и график показываются по каждой. Пишет бот обычным текстом (без разметки), поэтому имена
 * и примечания из базы не могут «сломать» сообщение.
 */
class ClientBotService
{
    /** @return int Сколько новых клиентов подключилось за эту проверку. */
    public static function pollAndLink(): int
    {
        $linked = 0;
        foreach (TelegramNotifier::getUpdates(TelegramNotifier::CLIENT) as $update) {
            try {
                if (self::handleUpdate($update)) {
                    $linked++;
                }
            } catch (\Throwable $e) {
                AppLog::write('Client bot update failed: ' . $e->getMessage());
            }
        }
        return $linked;
    }

    /** Обработать одно сообщение клиента. true — чат только что привязан к карточке. */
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
            return self::link($chatId, $start);
        }

        $clients = self::clientsOfChat($chatId);
        if (!$clients) {
            self::sendBoth($chatId, 'tg.bot.not_linked');
            return false;
        }
        [$reply, $lang] = self::reply(self::command($text), $chatId, $clients);
        if ($reply !== null) {
            TelegramNotifier::sendMessage(TelegramNotifier::CLIENT, $chatId, $reply, self::keyboard($lang, $chatId));
        }
        return false;
    }

    /**
     * Ответ на команду (без отправки — удобно для тестов). Возвращает [текст, язык ответа].
     *
     * @param list<array<string,mixed>> $clients
     * @return array{0:?string, 1:string}
     */
    public static function reply(string $command, string $chatId, array $clients): array
    {
        $lang = I18n::normalize($clients[0]['language'] ?? null);
        $db = Database::connection();
        switch ($command) {
            case 'debt':
                return [self::debtText($clients, $lang), $lang];
            case 'schedule':
                return [self::scheduleText($clients, $lang), $lang];
            case 'history':
                return [self::historyText($clients, $lang), $lang];
            case 'shop':
                return [self::shopText($lang), $lang];
            case 'lang':
                $new = $lang === 'uz' ? 'ru' : 'uz';
                $db->prepare('UPDATE clients SET language = :l WHERE telegram_chat_id = :c')->execute(['l' => $new, 'c' => $chatId]);
                return [self::tr($new, 'tg.bot.lang_set'), $new];
            case 'news_off':
            case 'news_on':
                $db->prepare('UPDATE clients SET news_opt_out = :o WHERE telegram_chat_id = :c')
                    ->execute(['o' => $command === 'news_off' ? 1 : 0, 'c' => $chatId]);
                return [self::tr($lang, $command === 'news_off' ? 'tg.bot.news_off' : 'tg.bot.news_on'), $lang];
            case 'stop':
                // Подтверждение — отдельной кнопкой, чтобы случайное нажатие не отключило напоминания.
                TelegramNotifier::sendMessage(TelegramNotifier::CLIENT, $chatId, self::tr($lang, 'tg.bot.stop_ask'), [
                    'keyboard' => [[['text' => self::tr($lang, 'tg.bot.btn_stop_yes')]], [['text' => self::tr($lang, 'tg.bot.btn_back')]]],
                    'resize_keyboard' => true,
                ]);
                return [null, $lang];
            case 'stop_yes':
                $db->prepare('UPDATE clients SET telegram_chat_id = NULL WHERE telegram_chat_id = :c')->execute(['c' => $chatId]);
                TelegramNotifier::sendMessage(TelegramNotifier::CLIENT, $chatId, self::tr($lang, 'tg.bot.stop_done'), ['remove_keyboard' => true]);
                return [null, $lang];
            case 'menu':
                return [self::tr($lang, 'tg.bot.menu', ['shop' => ShopInfo::name()]), $lang];
            default:
                return [self::tr($lang, 'tg.bot.unknown'), $lang];
        }
    }

    /** Текст кнопки или команда → код команды. Понимает кнопки на обоих языках и /команды. */
    public static function command(string $text): string
    {
        $slash = [
            '/debt' => 'debt', '/schedule' => 'schedule', '/history' => 'history', '/shop' => 'shop',
            '/lang' => 'lang', '/stop' => 'stop', '/news' => 'news_on', '/nonews' => 'news_off',
            '/help' => 'menu', '/menu' => 'menu', '/start' => 'menu',
        ];
        $cmd = strtolower(preg_replace('/@\w+$/', '', trim($text)));
        if (isset($slash[$cmd])) {
            return $slash[$cmd];
        }
        $buttons = [
            'tg.bot.btn_debt' => 'debt', 'tg.bot.btn_schedule' => 'schedule', 'tg.bot.btn_history' => 'history',
            'tg.bot.btn_shop' => 'shop', 'tg.bot.btn_lang' => 'lang', 'tg.bot.btn_news_off' => 'news_off',
            'tg.bot.btn_news_on' => 'news_on', 'tg.bot.btn_stop' => 'stop', 'tg.bot.btn_stop_yes' => 'stop_yes',
            'tg.bot.btn_back' => 'menu',
        ];
        foreach (['ru', 'uz'] as $lang) {
            foreach ($buttons as $key => $command) {
                if (trim($text) === self::tr($lang, $key)) {
                    return $command;
                }
            }
        }
        return 'unknown';
    }

    /** Клавиатура бота на языке клиента; кнопка новостей показывает, что сейчас можно сделать. */
    public static function keyboard(string $lang, string $chatId): array
    {
        $stmt = Database::connection()->prepare('SELECT MIN(news_opt_out) FROM clients WHERE telegram_chat_id = :c');
        $stmt->execute(['c' => $chatId]);
        $optedOut = (int) $stmt->fetchColumn() === 1;
        $b = fn(string $key) => ['text' => self::tr($lang, $key)];
        return [
            'keyboard' => [
                [$b('tg.bot.btn_debt'), $b('tg.bot.btn_schedule')],
                [$b('tg.bot.btn_history'), $b('tg.bot.btn_shop')],
                [$b($optedOut ? 'tg.bot.btn_news_on' : 'tg.bot.btn_news_off'), $b('tg.bot.btn_lang')],
                [$b('tg.bot.btn_stop')],
            ],
            'resize_keyboard' => true,
            'is_persistent' => true,
        ];
    }

    /** @return list<array<string,mixed>> карточки, привязанные к этому чату */
    public static function clientsOfChat(string $chatId): array
    {
        $stmt = Database::connection()->prepare('SELECT id, full_name, language FROM clients WHERE telegram_chat_id = :c ORDER BY id');
        $stmt->execute(['c' => $chatId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @param list<array<string,mixed>> $clients */
    public static function debtText(array $clients, string $lang): string
    {
        $debts = new DebtService(Database::connection());
        $blocks = [];
        $total = 0.0;
        foreach ($clients as $c) {
            $lines = [];
            foreach (self::openPlans((int) $c['id']) as $p) {
                $total += (float) $p['remaining'];
                $line = self::tr($lang, 'tg.bot.debt_plan', [
                    'receipt' => $p['receipt_number'], 'date' => self::date($p['created_at']),
                    'remaining' => self::fmt((float) $p['remaining']), 'total' => self::fmt((float) $p['total_amount']),
                ]);
                $next = self::nextDue((int) $p['id']);
                if ($next) {
                    $line .= "\n" . self::tr($lang, 'tg.bot.debt_next', ['amount' => self::fmt($next['amount']), 'date' => self::date($next['due_date'])]);
                }
                $od = $debts->overdue((int) $p['id']);
                if ($od['count'] > 0) {
                    $line .= "\n" . self::tr($lang, 'tg.bot.debt_overdue', ['count' => $od['count'], 'amount' => self::fmt((float) $od['amount']), 'days' => $od['days']]);
                }
                $lines[] = $line;
            }
            if ($lines) {
                $blocks[] = (count($clients) > 1 ? $c['full_name'] . ":\n" : '') . implode("\n\n", $lines);
            }
        }
        if (!$blocks) {
            return self::tr($lang, 'tg.bot.debt_none');
        }
        return implode("\n\n", $blocks) . "\n\n" . self::tr($lang, 'tg.bot.debt_total', ['total' => self::fmt($total)]);
    }

    /** @param list<array<string,mixed>> $clients */
    public static function scheduleText(array $clients, string $lang): string
    {
        $debts = new DebtService(Database::connection());
        $today = date('Y-m-d');
        $blocks = [];
        foreach ($clients as $c) {
            $plans = self::openPlans((int) $c['id']);
            $schedules = $debts->schedules(array_map(fn($p) => (int) $p['id'], $plans));
            foreach ($plans as $p) {
                $lines = [self::tr($lang, 'tg.bot.sched_head', ['receipt' => $p['receipt_number']])
                    . (count($clients) > 1 ? ' — ' . $c['full_name'] : '')];
                foreach ($schedules[(int) $p['id']] ?? [] as $r) {
                    $due = (float) $r['amount_due'];
                    $paid = (float) $r['amount_paid'];
                    $params = ['date' => self::date($r['due_date']), 'amount' => self::fmt($due), 'paid' => self::fmt($paid)];
                    if ($paid + 0.005 >= $due) {
                        $key = 'tg.bot.sched_paid';
                    } elseif ($r['due_date'] < $today) {
                        $key = 'tg.bot.sched_late';
                    } elseif ($paid > 0.005) {
                        $key = 'tg.bot.sched_part';
                    } else {
                        $key = 'tg.bot.sched_wait';
                    }
                    $lines[] = self::tr($lang, $key, $params);
                }
                $blocks[] = implode("\n", $lines);
            }
        }
        return $blocks ? implode("\n\n", $blocks) : self::tr($lang, 'tg.bot.sched_none');
    }

    /** @param list<array<string,mixed>> $clients */
    public static function historyText(array $clients, string $lang): string
    {
        $ids = array_map(fn($c) => (int) $c['id'], $clients);
        $in = implode(',', $ids); // только целые числа
        $db = Database::connection();
        $pays = $db->query(
            "SELECT p.paid_at, p.amount, p.payment_method FROM installment_payments p
             JOIN installment_plans ip ON ip.id = p.plan_id
             WHERE ip.client_id IN ({$in}) AND p.kind IN ('payment','down_payment')
             ORDER BY p.paid_at DESC, p.id DESC LIMIT 10"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $buys = $db->query(
            "SELECT created_at, receipt_number, total_amount FROM sales WHERE client_id IN ({$in})
             ORDER BY created_at DESC, id DESC LIMIT 5"
        )->fetchAll(\PDO::FETCH_ASSOC);

        $out = [];
        if ($pays) {
            $lines = [self::tr($lang, 'tg.bot.hist_head')];
            foreach ($pays as $p) {
                $lines[] = self::tr($lang, 'tg.bot.hist_pay', [
                    'date' => self::date($p['paid_at']), 'amount' => self::fmt((float) $p['amount']),
                    'method' => I18n::tIn($lang, $p['payment_method'] === 'card' ? 'common.card' : 'common.cash'),
                ]);
            }
            $out[] = implode("\n", $lines);
        }
        if ($buys) {
            $lines = [self::tr($lang, 'tg.bot.hist_buy_head')];
            foreach ($buys as $b) {
                $lines[] = self::tr($lang, 'tg.bot.hist_buy', [
                    'date' => self::date($b['created_at']), 'receipt' => $b['receipt_number'], 'amount' => self::fmt((float) $b['total_amount']),
                ]);
            }
            $out[] = implode("\n", $lines);
        }
        return $out ? implode("\n\n", $out) : self::tr($lang, 'tg.bot.hist_none');
    }

    public static function shopText(string $lang): string
    {
        $s = ShopInfo::all();
        $lines = ['🏪 ' . $s['shop_name']];
        foreach (['shop_address' => '📍', 'shop_phone' => '📞', 'shop_hours' => '🕘', 'shop_map' => '🗺'] as $key => $icon) {
            if ($s[$key] !== '') {
                $lines[] = $icon . ' ' . $s[$key];
            }
        }
        if (count($lines) === 1) {
            $lines[] = self::tr($lang, 'tg.bot.shop_empty');
        }
        $lines[] = '';
        $lines[] = self::tr($lang, 'tg.bot.shop_note');
        return implode("\n", $lines);
    }

    /** @return list<array<string,mixed>> открытые рассрочки клиента с остатком */
    private static function openPlans(int $clientId): array
    {
        $stmt = Database::connection()->prepare(
            "SELECT ip.id, ip.total_amount, ip.created_at, s.receipt_number,
                    ip.total_amount - COALESCE((SELECT SUM(p.amount) FROM installment_payments p WHERE p.plan_id = ip.id), 0) AS remaining
             FROM installment_plans ip JOIN sales s ON s.id = ip.sale_id
             WHERE ip.client_id = :c AND ip.status IN ('active','overdue')
             HAVING remaining > 0.005
             ORDER BY ip.created_at"
        );
        $stmt->execute(['c' => $clientId]);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return array{due_date:string, amount:float}|null ближайший неоплаченный платёж плана */
    private static function nextDue(int $planId): ?array
    {
        $stmt = Database::connection()->prepare(
            'SELECT due_date, amount_due - amount_paid AS amount FROM installment_schedule
             WHERE plan_id = :p AND amount_paid + 0.005 < amount_due ORDER BY seq LIMIT 1'
        );
        $stmt->execute(['p' => $planId]);
        $r = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $r ? ['due_date' => (string) $r['due_date'], 'amount' => (float) $r['amount']] : null;
    }

    /** @param array{key?:string, legacy?:bool} $start */
    private static function link(string $chatId, array $start): bool
    {
        if (!empty($start['legacy'])) {
            self::sendBoth($chatId, 'tg.client.link_outdated');
            return false;
        }
        $db = Database::connection();
        $stmt = $db->prepare('SELECT id FROM clients WHERE telegram_key = :k');
        $stmt->execute(['k' => (string) ($start['key'] ?? '')]);
        $clientId = (int) $stmt->fetchColumn();
        if ($clientId <= 0 || ($start['key'] ?? '') === '') {
            self::sendBoth($chatId, 'tg.client.link_invalid');
            return false;
        }
        $db->prepare('UPDATE clients SET telegram_chat_id = :chat WHERE id = :id')->execute(['chat' => $chatId, 'id' => $clientId]);
        $lang = ReminderService::languageOf($clientId);
        TelegramNotifier::sendMessage(
            TelegramNotifier::CLIENT,
            $chatId,
            I18n::tIn($lang, 'tg.client.linked') . "\n\n" . self::tr($lang, 'tg.bot.menu', ['shop' => ShopInfo::name()]),
            self::keyboard($lang, $chatId)
        );
        return true;
    }

    /** Язык собеседника ещё неизвестен (чат не привязан) — пишем на обоих языках. */
    private static function sendBoth(string $chatId, string $key): void
    {
        TelegramNotifier::sendMessage(TelegramNotifier::CLIENT, $chatId, I18n::tIn('ru', $key) . "\n\n" . I18n::tIn('uz', $key));
    }

    private static function tr(string $lang, string $key, array $params = []): string
    {
        return I18n::tIn($lang, $key, $params + ['cur' => I18n::tIn($lang, 'common.currency')]);
    }

    private static function fmt(float $v): string
    {
        return number_format($v, 0, '.', ' ');
    }

    private static function date(string $value): string
    {
        return date('d.m.Y', strtotime($value));
    }
}
