<?php

namespace App\Controllers;

use App\Core\Activity;
use App\Core\AdminBotService;
use App\Core\AppLog;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\FormOnce;
use App\Core\Database;
use App\Core\Money;
use App\Core\ReminderService;
use App\Core\TelegramNotifier;
use App\Core\View;
use App\Services\DebtService;
use App\Services\FinanceException;
use App\Services\SaleService;
use App\Services\Stock;

class SaleController
{
    /**
     * «Отчёты → Чеки» (этап 7.9): чеки за период; поиск по номеру чека, клиенту или товару (?q=) — по всем чекам,
     * без учёта периода, чтобы найти и старый чек. Напечатать заново и оформить возврат — со строки.
     */
    public function index(): void
    {
        Auth::requireLogin();
        \App\Core\Privacy::zone();   // режим скрытности (этап 7.3)
        $db = Database::connection();
        $period = \App\Services\ReportPeriod::resolve($_GET);
        $q = trim((string) ($_GET['q'] ?? ''));
        if (mb_strlen($q) > 100) {
            $q = mb_substr($q, 0, 100);
        }

        $where = 's.branch_id = :b';
        $params = ['b' => Auth::branchId()];
        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            $where .= ' AND (s.receipt_number LIKE :q1 OR c.full_name LIKE :q2 OR c.phone1 LIKE :q3
                        OR EXISTS (SELECT 1 FROM sale_items si JOIN products p ON p.id = si.product_id
                                   WHERE si.sale_id = s.id AND (p.model LIKE :q4 OR p.barcode LIKE :q5)))';
            $params += ['q1' => $like, 'q2' => $like, 'q3' => $like, 'q4' => $like, 'q5' => $like];
        } else {
            $where .= ' AND s.created_at BETWEEN :from AND :to';
            $params += ['from' => $period['from'] . ' 00:00:00', 'to' => $period['to'] . ' 23:59:59'];
        }
        $stmt = $db->prepare(
            "SELECT s.id, s.receipt_number, s.created_at, s.sale_type, s.cash_payment_method, s.total_amount, s.status,
                    c.id AS client_id, c.full_name AS client_name, u.full_name AS user_name
             FROM sales s
             LEFT JOIN clients c ON c.id = s.client_id
             LEFT JOIN users u ON u.id = s.user_id
             WHERE $where
             ORDER BY s.created_at DESC, s.id DESC
             LIMIT 200"
        );
        $stmt->execute($params);

        View::render('sales/index', ['sales' => $stmt->fetchAll(), 'period' => $period, 'q' => $q]);
    }

    public function create(): void
    {
        Auth::requirePermission('sales.create');
        // «Новая продажа» из карточки клиента: /sales/create?client=ID — клиент сразу выбран.
        $initialClient = null;
        $cid = (int) ($_GET['client'] ?? 0);
        if ($cid > 0) {
            $stmt = Database::connection()->prepare(
                'SELECT c.id, c.full_name, c.phone1, ' . ClientController::DEBT_COLUMNS . ' FROM clients c WHERE c.id = :id AND c.branch_id = :b'
            );
            $stmt->execute(['id' => $cid, 'b' => Auth::branchId()]);
            $initialClient = ClientController::withRisk(array_filter([$stmt->fetch(\PDO::FETCH_ASSOC)]))[0] ?? null;
        }
        self::renderForm([], $initialClient);
    }

    /**
     * Экран «Продать» (этап 7.4). Быстрые категории — с галочкой «быстрая кнопка в Продать» (этап 7.6), где сейчас
     * есть товар в магазине (больше товаров — левее), не больше 8: иначе плитки займут весь экран кассы.
     */
    private static function renderForm(array $errors, ?array $initialClient = null): void
    {
        $stmt = Database::connection()->prepare(
            "SELECT c.id, c.name, c.color, c.icon, COUNT(*) AS n FROM categories c
             JOIN products p ON p.category_id = c.id AND p.branch_id = :b AND p.is_active = 1 AND " . Stock::shopSql('p') . " > 0
             WHERE c.quick = 1
             GROUP BY c.id, c.name, c.color, c.icon ORDER BY n DESC, c.name LIMIT 8"
        );
        $stmt->execute(['b' => Auth::branchId()]);
        View::render('sales/create', ['errors' => $errors, 'initialClient' => $initialClient, 'categories' => $stmt->fetchAll(\PDO::FETCH_ASSOC)]);
    }

    public function store(): void
    {
        // Отказ ещё до продажи (тайм-аут, вошёл другой, забрали право): корзина вернётся её хозяину (этап 7.13).
        if (!Auth::check() || !Auth::can('sales.create') || !Csrf::verify(is_string($_POST['_csrf'] ?? null) ? $_POST['_csrf'] : null)) {
            FormOnce::refuse();
        }
        Auth::requirePermission('sales.create');
        Csrf::requireValid();
        // Та же форма второй раз (обрыв сети, двойной Enter до загрузки скрипта) — второй чек не создаём.
        FormOnce::redirectIfReplayed();

        $cart = json_decode($_POST['cart_json'] ?? '[]', true);
        if (is_array($cart)) {
            // Суммы из формы разбираем так же, как везде (неразрывные пробелы, запятая).
            foreach ($cart as &$line) {
                if (is_array($line) && isset($line['unit_price'])) {
                    $line['unit_price'] = Money::parse($line['unit_price']);
                }
            }
            unset($line);
        }

        try {
            $result = (new SaleService(Database::connection()))->create([
                'branch_id'        => (int) Auth::branchId(),
                'user_id'          => (int) Auth::userId(),
                'client_id'        => (int) ($_POST['client_id'] ?? 0) ?: null,
                'cart'             => is_array($cart) ? $cart : [],
                'months'           => (int) ($_POST['months'] ?? 1),
                'down_payment'     => Money::parse($_POST['down_payment'] ?? '0'),
                'cash_method'      => ($_POST['cash_payment_method'] ?? 'cash') === 'card' ? 'card' : 'cash',
                // Кассир продаёт только по цене из карточки товара (решение владельца, 17.11.2026).
                'can_change_price' => Auth::can('sales.change_price'),
                // Лимит долга (этап 4.2): кассиру сверх лимита нельзя, менеджеру и владельцу — можно, с записью в журнал.
                'can_exceed_limit'     => Auth::can('sales.exceed_limit'),
                'default_credit_limit' => self::defaultCreditLimit(),
            ]);
        } catch (FinanceException $e) {
            self::renderForm([$e->message()]);
            return;
        } catch (\Throwable $e) {
            AppLog::write('Sale create failed: ' . $e->getMessage());
            self::renderForm([t('err.sale_failed')]);
            return;
        }

        $saleId = $result['sale_id'];
        // Главная после продажи снова скрыта (этап 7.3): у кассы стоит покупатель.
        \App\Core\Privacy::hide();
        FormOnce::remember('/sales/' . $saleId . '/receipt');
        Activity::log('create', 'sale', $saleId, "total={$result['total']}, type={$result['type']}, credit={$result['credit']}");
        $branchId = (int) Auth::branchId();
        $who = (string) Auth::fullName();
        foreach ($result['price_changes'] as $change) {
            Activity::log('price_change', 'sale', $saleId, "product={$change['product_id']} ({$change['model']}): {$change['from']} → {$change['to']}");
            AdminBotService::notifyOwner($branchId, 'price_change', [
                'model' => $change['model'], 'from' => number_format((float) ($change['from']), 0, '.', ' '), 'to' => number_format((float) ($change['to']), 0, '.', ' '),
                'receipt' => $result['receipt'], 'user' => $who,
            ]);
        }
        if ($result['over_limit']) {
            Activity::log('sale.over_limit', 'sale', $saleId, "limit={$result['over_limit']['limit']} debt_after={$result['over_limit']['debt_after']}");
            $clientName = (string) Database::connection()->query('SELECT full_name FROM clients WHERE id = ' . (int) ($_POST['client_id'] ?? 0))->fetchColumn();
            AdminBotService::notifyOwner($branchId, 'over_limit', [
                'client' => $clientName, 'debt' => number_format((float) ($result['over_limit']['debt_after']), 0, '.', ' '),
                'limit' => number_format((float) ($result['over_limit']['limit']), 0, '.', ' '), 'receipt' => $result['receipt'], 'user' => $who,
            ]);
        }

        header('Location: /sales/' . $saleId . '/receipt');
        exit;
    }

    /** График платежей рассрочки для печати (этап 4.6): сроки, суммы, что уже оплачено, подписи. */
    public function schedule(int $id): void
    {
        Auth::requireLogin();
        $doc = $this->planDocument($id);
        if (!$doc) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }
        View::render('sales/schedule', $doc + ['docLang' => self::docLang($doc['client'])], withLayout: false);
    }

    /** Договор рассрочки для печати — на языке клиента (?lang=ru|uz — другой язык). */
    public function contract(int $id): void
    {
        Auth::requireLogin();
        $doc = $this->planDocument($id);
        if (!$doc) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }
        View::render('sales/contract', $doc + ['docLang' => self::docLang($doc['client']), 'standalone' => false], withLayout: false);
    }

    /**
     * Отправить договор клиенту в Telegram — HTML-файлом (sendDocument). Почему не PDF: без внешних библиотек PDF
     * с кириллицей и таблицей не собрать, а HTML-файл открывается на любом телефоне, выглядит как документ, его можно
     * распечатать или переслать. Юридическую силу договору даёт подпись на бумажном экземпляре, файл — копия для клиента.
     */
    public function sendContract(int $id): void
    {
        Auth::requireLogin();
        Csrf::requireValid();
        $doc = $this->planDocument($id);
        if (!$doc) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }
        $back = '/sales/' . $id . '/contract';
        $chat = (string) ($doc['client']['telegram_chat_id'] ?? '');
        if ($chat === '' || !TelegramNotifier::isConfigured(TelegramNotifier::CLIENT)) {
            $_SESSION['flash_error'] = t('print.contract_no_telegram');
            header('Location: ' . $back);
            exit;
        }
        $lang = self::docLang($doc['client']);
        $html = self::contractHtml($doc + ['docLang' => $lang, 'standalone' => true]);
        $file = 'dogovor_' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $doc['sale']['receipt_number']) . '.html';
        $ok = TelegramNotifier::sendDocument(TelegramNotifier::CLIENT, $chat, $file, $html,
            \App\Core\I18n::tIn($lang, 'print.contract_caption', ['receipt' => $doc['sale']['receipt_number']]));
        Activity::log('contract.telegram', 'sale', $id, $ok ? 'sent' : 'failed');
        $_SESSION[$ok ? 'flash_success' : 'flash_error'] = t($ok ? 'print.contract_sent' : 'print.contract_send_failed');
        header('Location: ' . $back);
        exit;
    }

    /** Договор одним HTML-файлом со встроенными стилями — для отправки клиенту. */
    public static function contractHtml(array $data): string
    {
        $data['inlineCss'] = (string) @file_get_contents(dirname(__DIR__, 2) . '/public/assets/css/print.css');
        extract($data, EXTR_SKIP);
        ob_start();
        require dirname(__DIR__) . '/Views/sales/contract.php';
        return (string) ob_get_clean();
    }

    /**
     * Всё для графика и договора: чек, клиент (с паспортом — только для печати в магазине), товары в рассрочку,
     * план, график с оплаченным, магазин. Только свой филиал и только продажи с рассрочкой.
     */
    private function planDocument(int $saleId): ?array
    {
        $db = Database::connection();
        $stmt = $db->prepare('SELECT * FROM sales WHERE id = :id AND branch_id = :b');
        $stmt->execute(['id' => $saleId, 'b' => Auth::branchId()]);
        $sale = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$sale || !$sale['client_id']) {
            return null;
        }
        $stmt = $db->prepare('SELECT * FROM installment_plans WHERE sale_id = :id');
        $stmt->execute(['id' => $saleId]);
        $plan = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$plan) {
            return null;
        }
        $stmt = $db->prepare('SELECT * FROM clients WHERE id = :id');
        $stmt->execute(['id' => $sale['client_id']]);
        $client = $stmt->fetch(\PDO::FETCH_ASSOC) ?: [];
        $stmt = $db->prepare(
            "SELECT si.quantity, si.unit_price, si.line_total, p.model, v.name AS variant_name
             FROM sale_items si JOIN products p ON p.id = si.product_id LEFT JOIN product_variants v ON v.id = si.variant_id
             WHERE si.sale_id = :id AND si.payment_method = 'installment' ORDER BY si.id"
        );
        $stmt->execute(['id' => $saleId]);
        $debts = new DebtService($db);
        return [
            'sale'      => $sale,
            'plan'      => $plan,
            'client'    => $client,
            'items'     => $stmt->fetchAll(\PDO::FETCH_ASSOC),
            'schedule'  => $debts->schedules([(int) $plan['id']])[(int) $plan['id']] ?? [],
            'remaining' => $debts->remaining((int) $plan['id']),
            'shop'      => \App\Core\ShopInfo::all(),
        ];
    }

    /** Язык документа: ?lang=ru|uz, иначе язык клиента. */
    private static function docLang(array $client): string
    {
        $q = $_GET['lang'] ?? null;
        return \App\Core\I18n::normalize(is_string($q) && $q !== '' ? $q : ($client['language'] ?? null));
    }

    /** Общий лимит долга из настроек (Настройки → Клиенты); пусто или 0 — без лимита. */
    public static function defaultCreditLimit(): ?float
    {
        $v = (float) (\App\Core\Settings::get('credit_limit_default') ?? 0);
        return $v > 0 ? $v : null;
    }

    /**
     * Уведомления клиенту и персоналу о продаже в долг — вызывается тихим
     * фоновым запросом уже СО страницы чека (см. sales/receipt.php), а не
     * отсюда напрямую. Причина та же, что и с дашбордом: если сейчас нет
     * интернета, каждый звонок к Telegram может ждать несколько секунд —
     * кассир не должен на это смотреть в момент оформления продажи.
     */
    public function notify(int $id): void
    {
        Auth::requireLogin();
        Csrf::requireValid();
        header('Content-Type: application/json; charset=utf-8');

        // Не отправлять дважды, если страницу чека случайно обновили.
        if (!empty($_SESSION['notified_sale_' . $id])) {
            echo json_encode(['skipped' => true]);
            return;
        }
        $_SESSION['notified_sale_' . $id] = true;

        $db = Database::connection();
        $sale = $db->prepare(
            "SELECT s.*, c.full_name AS client_name
             FROM sales s LEFT JOIN clients c ON c.id = s.client_id
             WHERE s.id = :id AND s.branch_id = :b AND s.sale_type IN ('installment','mixed')"
        );
        $sale->execute(['id' => $id, 'b' => Auth::branchId()]);
        $sale = $sale->fetch();

        if (!$sale || !$sale['client_id']) {
            echo json_encode(['skipped' => true]);
            return;
        }

        $plan = $db->prepare('SELECT total_amount, down_payment FROM installment_plans WHERE sale_id = :id');
        $plan->execute(['id' => $id]);
        $plan = $plan->fetch();
        if (!$plan) {
            echo json_encode(['skipped' => true]);
            return;
        }

        // total_amount плана — это уже сумма только "в долг" части чека (не всего чека),
        // см. SaleController::store(). Добавленный долг = сумма плана минус первый взнос.
        $addedDebt = (float) $plan['total_amount'] - (float) $plan['down_payment'];

        ReminderService::notifyNewDebt((int) $sale['client_id'], $addedDebt);
        AdminBotService::notifyCreditSale((int) $sale['branch_id'], (int) $sale['client_id'], $sale['client_name'], (float) $plan['total_amount'], $sale['receipt_number']);

        echo json_encode(['ok' => true]);
    }

    public function receipt(int $id): void
    {
        Auth::requireLogin();
        $db = Database::connection();

        $sale = $db->prepare(
            'SELECT s.*, c.full_name AS client_name, c.phone1 AS client_phone
             FROM sales s LEFT JOIN clients c ON c.id = s.client_id
             WHERE s.id = :id AND s.branch_id = :b'
        );
        $sale->execute(['id' => $id, 'b' => Auth::branchId()]);
        $sale = $sale->fetch();

        if (!$sale) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }

        $items = $db->prepare(
            'SELECT si.*, p.model, v.name AS variant_name FROM sale_items si JOIN products p ON p.id = si.product_id'
            . ' LEFT JOIN product_variants v ON v.id = si.variant_id WHERE si.sale_id = :id'
        );
        $items->execute(['id' => $id]);

        $plan = null;
        if (in_array($sale['sale_type'], ['installment', 'mixed'], true)) {
            $planStmt = $db->prepare('SELECT * FROM installment_plans WHERE sale_id = :id');
            $planStmt->execute(['id' => $id]);
            $plan = $planStmt->fetch() ?: null;
        }
        $schedule = $plan ? ((new DebtService($db))->schedules([(int) $plan['id']])[(int) $plan['id']] ?? []) : [];

        View::render('sales/receipt', [
            'sale'     => $sale,
            'items'    => $items->fetchAll(),
            'plan'     => $plan,
            'schedule' => $schedule,
        ], withLayout: false);
    }
}
