<?php

namespace App\Controllers;

use App\Core\Activity;
use App\Core\Auth;
use App\Core\BotLinks;
use App\Core\Csrf;
use App\Core\Database;
use App\Core\DebtMaintenance;
use App\Core\I18n;
use App\Core\Money;
use App\Core\ReminderService;
use App\Core\TelegramNotifier;
use App\Core\Upload;
use App\Core\View;
use App\Services\ClientDebts;
use App\Services\ClientRisk;
use App\Services\DebtService;

class ClientController
{
    /**
     * «Клиенты и долги» (этап 7.5, макет docs/mockups/stage7 — экран 4): один раздел вместо «Клиентов» и «Долгов».
     * Вкладки Все / Должники / Просрочили / Платят сегодня / На неделе со счётчиками, поиск, выпадающие фильтры
     * (надёжность, сумма долга, сортировка), таблица — одна строка на клиента, справа панель клиента.
     * «Зона» режима скрытности (7.3): скрыто — списка, сумм и должников нет в HTML (их даже не запрашиваем).
     * /clients/debts (было /debts) — тот же экран, по умолчанию на «Должниках»; старое ?status= понимается.
     */
    public function index(string $defaultTab = 'all'): void
    {
        Auth::requireLogin();
        \App\Core\Privacy::zone();   // режим скрытности (этап 7.3)
        $tab = (string) ($_GET['tab'] ?? '');
        if ($tab === '' && isset($_GET['status'])) {
            $tab = ['overdue' => 'overdue', 'week' => 'week', 'active_overdue' => 'debtors', 'paid' => 'all'][(string) $_GET['status']] ?? '';
        }
        if (!in_array($tab, ClientDebts::TABS, true)) {
            $tab = $defaultTab;
        }
        $q = trim((string) ($_GET['q'] ?? ''));
        $grade = strtoupper((string) ($_GET['grade'] ?? ''));
        $grade = in_array($grade, ClientDebts::GRADES, true) ? $grade : '';
        $debt = isset(ClientDebts::DEBT_BUCKETS[$_GET['debt'] ?? '']) ? (string) $_GET['debt'] : '';
        $sort = in_array($_GET['sort'] ?? '', ClientDebts::SORTS, true) ? (string) $_GET['sort'] : '';
        $state = ['tab' => $tab, 'q' => $q, 'grade' => $grade, 'debt' => $debt, 'sort' => $sort];

        if (\App\Core\Privacy::masked()) {
            View::render('clients/index', ['masked' => true, 'state' => $state, 'defaultTab' => $defaultTab]);
            return;
        }

        DebtMaintenance::refreshOverdueStatuses();
        $db = Database::connection();
        $b = (int) Auth::branchId();
        $service = new ClientDebts($db);
        $all = $service->rows($b, $q);
        $ratings = (new ClientRisk($db))->ratings(array_map('intval', array_column($all, 'id')));
        $all = array_values(array_filter($all, static function (array $r) use ($grade, $debt, $ratings): bool {
            return ($grade === '' || ($ratings[(int) $r['id']]['grade'] ?? null) === $grade) && ClientDebts::inDebtBucket($r, $debt);
        }));

        // Счётчики вкладок — с теми же поиском и фильтрами, чтобы числа совпадали со списком.
        $counts = array_fill_keys(ClientDebts::TABS, 0);
        $totals = ['debt' => 0.0, 'overdue' => 0.0];
        foreach ($all as $r) {
            foreach (ClientDebts::TABS as $t) {
                $counts[$t] += ClientDebts::inTab($r, $t) ? 1 : 0;
            }
        }
        $rows = array_values(array_filter($all, static fn (array $r): bool => ClientDebts::inTab($r, $tab)));
        foreach ($rows as $r) {
            $totals['debt'] += $r['debt'];
            $totals['overdue'] += $r['overdue'];
        }
        ClientDebts::sort($rows, $sort !== '' ? $sort : ClientDebts::DEFAULT_SORT[$tab]);
        $limit = 300;
        $more = max(0, count($rows) - $limit);
        $rows = array_slice($rows, 0, $limit);
        $plans = $service->openPlans($b, array_map(static fn ($r) => (int) $r['id'], array_filter($rows, static fn ($r) => $r['debt'] > 0)));

        View::render('clients/index', [
            'masked'     => false,
            'state'      => $state,
            'defaultTab' => $defaultTab,
            'rows'       => $rows,
            'more'       => $more,
            'counts'     => $counts,
            'totals'     => $totals,
            'ratings'    => $ratings,
            'plans'      => $plans,
            'selected'   => (int) ($_GET['c'] ?? 0),
            'telegramReady' => TelegramNotifier::isConfigured(TelegramNotifier::CLIENT),
        ]);
    }

    public function create(): void
    {
        Auth::requirePermission('clients.create');
        View::render('clients/create', ['errors' => [], 'old' => []]);
    }

    /** Живая проверка "а нет ли уже такого клиента" — вызывается по мере ввода ФИО/телефона в форме. */
    public function checkDuplicate(): void
    {
        Auth::requireLogin();
        header('Content-Type: application/json; charset=utf-8');

        $name = trim($_GET['name'] ?? '');
        $phone = trim($_GET['phone'] ?? '');
        $excludeId = (int) ($_GET['exclude_id'] ?? 0);

        if (mb_strlen($name) < 3 && $phone === '') {
            echo json_encode([]);
            return;
        }

        $db = Database::connection();
        $conditions = [];
        $params = ['b' => Auth::branchId(), 'exclude' => $excludeId];

        if (mb_strlen($name) >= 3) {
            $conditions[] = 'full_name LIKE :name';
            $params['name'] = '%' . $name . '%';
        }
        if ($phone !== '') {
            $conditions[] = 'phone1 = :phone';
            $params['phone'] = $phone;
        }

        $stmt = $db->prepare(
            'SELECT id, full_name, phone1 FROM clients
             WHERE branch_id = :b AND id != :exclude AND (' . implode(' OR ', $conditions) . ')
             LIMIT 5'
        );
        $stmt->execute($params);
        echo json_encode($stmt->fetchAll(), JSON_UNESCAPED_UNICODE);
    }

    public function store(): void
    {
        Auth::requirePermission('clients.create');
        Csrf::requireValid();

        $fullName = trim($_POST['full_name'] ?? '');
        $phone1   = trim($_POST['phone1'] ?? '');
        $phone2   = trim($_POST['phone2'] ?? '');
        $address  = trim($_POST['address'] ?? '');
        $passportSeries = trim($_POST['passport_series'] ?? '');
        $passportNumber = trim($_POST['passport_number'] ?? '');
        $note     = trim($_POST['note'] ?? '');
        // Язык Telegram-сообщений этому клиенту; по умолчанию — язык интерфейса сотрудника.
        $language = I18n::normalize($_POST['language'] ?? I18n::lang());

        $errors = [];
        if ($fullName === '') {
            $errors[] = t('err.client_name_required');
        }
        if ($phone1 === '') {
            $errors[] = t('err.client_phone_required');
        }

        [$photoOk, $photoPathOrError] = Upload::image($_FILES['photo'] ?? [], 'clients');
        if (!$photoOk) {
            $errors[] = $photoPathOrError;
        }

        if ($errors) {
            View::render('clients/create', ['errors' => $errors, 'old' => $_POST]);
            return;
        }

        $db = Database::connection();
        $stmt = $db->prepare(
            'INSERT INTO clients (branch_id, full_name, phone1, phone2, passport_series, passport_number, address, note, photo, language, created_by, created_at)
             VALUES (:branch_id, :full_name, :phone1, :phone2, :ps, :pn, :address, :note, :photo, :language, :created_by, NOW())'
        );
        $stmt->execute([
            'branch_id'  => Auth::branchId(),
            'full_name'  => $fullName,
            'phone1'     => $phone1,
            'phone2'     => $phone2,
            'ps'         => $passportSeries,
            'pn'         => $passportNumber,
            'address'    => $address,
            'note'       => $note,
            'photo'      => $photoPathOrError ?: null,
            'language'   => $language,
            'created_by' => Auth::userId(),
        ]);

        $clientId = (int) $db->lastInsertId();
        Activity::log('create', 'client', $clientId, "full_name={$fullName}");

        header('Location: /clients/' . $clientId);
        exit;
    }

    /**
     * POST /clients/quick — новый клиент прямо из окна «Продать» (этап 7.4): только имя и телефон, ответ — JSON
     * в том же виде, что /clients/search (долг, надёжность, лимит), чтобы касса сразу выбрала его для рассрочки.
     * Тот же телефон уже у клиента этого филиала — 409 и этот клиент: кассир выбирает его, второго не создаём.
     */
    public function quickStore(): void
    {
        Auth::requirePermission('clients.create');
        Csrf::requireValid();
        header('Content-Type: application/json; charset=utf-8');

        $fullName = trim((string) ($_POST['full_name'] ?? ''));
        $phone1   = trim((string) ($_POST['phone1'] ?? ''));
        $errors = [];
        if ($fullName === '') {
            $errors[] = t('err.client_name_required');
        }
        if ($phone1 === '') {
            $errors[] = t('err.client_phone_required');
        }
        if ($errors) {
            http_response_code(422);
            echo json_encode(['errors' => $errors], JSON_UNESCAPED_UNICODE);
            return;
        }

        $db = Database::connection();
        $row = static function (int $id) use ($db): ?array {
            $stmt = $db->prepare('SELECT c.id, c.full_name, c.phone1, ' . self::DEBT_COLUMNS . ' FROM clients c WHERE c.id = :id');
            $stmt->execute(['id' => $id]);
            return self::withRisk(array_filter([$stmt->fetch(\PDO::FETCH_ASSOC)]))[0] ?? null;
        };

        $dup = $db->prepare('SELECT id FROM clients WHERE branch_id = :b AND (phone1 = :p OR phone2 = :p2) ORDER BY id LIMIT 1');
        $dup->execute(['b' => Auth::branchId(), 'p' => $phone1, 'p2' => $phone1]);
        $dupId = (int) $dup->fetchColumn();
        if ($dupId > 0) {
            http_response_code(409);
            echo json_encode(['existing' => $row($dupId)], JSON_UNESCAPED_UNICODE);
            return;
        }

        $db->prepare(
            "INSERT INTO clients (branch_id, full_name, phone1, phone2, passport_series, passport_number, address, note, photo, language, created_by, created_at)
             VALUES (:b, :name, :phone, '', '', '', '', '', NULL, :lang, :by, NOW())"
        )->execute([
            'b' => Auth::branchId(), 'name' => $fullName, 'phone' => $phone1, 'lang' => I18n::lang(), 'by' => Auth::userId(),
        ]);
        $clientId = (int) $db->lastInsertId();
        Activity::log('create', 'client', $clientId, "full_name={$fullName}, from=sale");

        echo json_encode(['client' => $row($clientId)], JSON_UNESCAPED_UNICODE);
    }

    /**
     * GET /uploads/clients/{file} — фото клиента (бывают снимки паспорта). Отдаётся только вошедшему сотруднику
     * филиала этого клиента — по тому же правилу, что и карточка (show). Файлы лежат вне public/.
     */
    public function photo(string $file): void
    {
        header('X-Content-Type-Options: nosniff');
        [$code, $path, $mime] = self::resolvePhoto($file);
        if ($path === null) {
            // Без входа — 403; чужой филиал, фото не этого магазина или нет файла — одинаковый 404,
            // чтобы не подтверждать, что такой файл есть.
            http_response_code($code);
            header('Cache-Control: no-store');
            header('Content-Type: text/plain; charset=utf-8');
            echo $code === 403 ? 'Forbidden' : 'Not found';
            return;
        }

        // Кешировать можно только в браузере этого сотрудника и только с проверкой (ETag → 304 без тела):
        // общие кеши и прокси фото не сохранят, а после выхода повторный запрос снова проходит проверку входа.
        $etag = '"' . sha1(basename($path) . '|' . filesize($path) . '|' . filemtime($path)) . '"';
        header('Cache-Control: private, no-cache');
        header('Vary: Cookie');
        header('ETag: ' . $etag);
        if (trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
            http_response_code(304);
            return;
        }
        header('Content-Type: ' . $mime);
        header('Content-Length: ' . filesize($path));
        header('Content-Disposition: inline; filename="' . basename($path) . '"');
        readfile($path);
    }

    /**
     * Решение по запросу фото без вывода (его проверяет tests/security_test.php).
     * @return array{0:int, 1:?string, 2:?string} [код ответа, путь к файлу или null, MIME-тип]
     */
    public static function resolvePhoto(string $file): array
    {
        if (!Auth::check()) {
            return [403, null, null];
        }
        $name = Upload::safeName($file);
        if ($name === null) {
            return [404, null, null];
        }
        // Маленькая копия «имя_t.расш» (этап 7.6) отдаётся по тем же правилам, что и само фото «имя.расш».
        $owner = (string) preg_replace('/_t\.(jpg|jpeg|png|webp)$/', '.$1', $name);
        $stmt = Database::connection()->prepare('SELECT id FROM clients WHERE photo = :photo AND branch_id = :b LIMIT 1');
        $stmt->execute(['photo' => '/uploads/clients/' . $owner, 'b' => Auth::branchId()]);
        if (!$stmt->fetch()) {
            return [404, null, null];
        }
        $path = Upload::clientPhotoPath($name);
        $info = $path !== null ? @getimagesize($path) : false;
        $mime = match ($info[2] ?? null) {
            IMAGETYPE_JPEG => 'image/jpeg',
            IMAGETYPE_PNG  => 'image/png',
            IMAGETYPE_WEBP => 'image/webp',
            default        => null,
        };
        return $mime === null ? [404, null, null] : [200, $path, $mime];
    }

    public function show(int $id): void
    {
        Auth::requireLogin();
        DebtMaintenance::refreshOverdueStatuses();
        $db = Database::connection();

        $stmt = $db->prepare('SELECT * FROM clients WHERE id = :id AND branch_id = :b');
        $stmt->execute(['id' => $id, 'b' => Auth::branchId()]);
        $client = $stmt->fetch();

        if (!$client) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }

        $sales = $db->prepare(
            'SELECT * FROM sales WHERE client_id = :id ORDER BY created_at DESC'
        );
        $sales->execute(['id' => $id]);

        $plans = $db->prepare(
            "SELECT ip.*,
                    GREATEST(ip.total_amount - COALESCE(paid.total_paid,0), 0) AS remaining
             FROM installment_plans ip
             LEFT JOIN (
                 SELECT plan_id, SUM(amount) AS total_paid FROM installment_payments GROUP BY plan_id
             ) paid ON paid.plan_id = ip.id
             WHERE ip.client_id = :id
             ORDER BY ip.created_at DESC"
        );
        $plans->execute(['id' => $id]);
        $plansData = $plans->fetchAll();

        // История платежей по каждому плану — раньше копилась в базе, но
        // нигде не отображалась. Нужна, если клиент говорит "я уже платил
        // в том месяце" — сразу видно, кто и когда принял оплату.
        $paymentsByPlan = [];
        if ($plansData) {
            $planIds = array_column($plansData, 'id');
            $placeholders = implode(',', array_fill(0, count($planIds), '?'));
            $paymentsStmt = $db->prepare(
                "SELECT ip2.plan_id, ip2.kind, ip2.amount, ip2.payment_method, ip2.paid_at, ip2.note, u.full_name AS received_by_name
                 FROM installment_payments ip2
                 LEFT JOIN users u ON u.id = ip2.received_by
                 WHERE ip2.plan_id IN ({$placeholders})
                 ORDER BY ip2.paid_at DESC"
            );
            $paymentsStmt->execute($planIds);
            foreach ($paymentsStmt->fetchAll() as $payment) {
                $paymentsByPlan[$payment['plan_id']][] = $payment;
            }
        }

        // График платежей и просрочка по каждому плану.
        $debts = new DebtService($db);
        $schedules = $debts->schedules(array_column($plansData, 'id'));
        foreach ($plansData as &$planRow) {
            $planRow['overdue'] = $debts->overdue((int) $planRow['id']);
        }
        unset($planRow);
        $salesData = $sales->fetchAll();

        // Сводка в шапке карточки: сколько всего должен, сколько просрочено, когда следующий платёж, сколько купил.
        $summary = ['remaining' => 0.0, 'overdue' => 0.0, 'overdue_days' => 0, 'next_date' => null, 'next_amount' => 0.0,
                    'bought' => 0.0, 'purchases' => count($salesData)];
        foreach ($salesData as $s) {
            $summary['bought'] += (float) $s['total_amount'];
        }
        foreach ($plansData as $p) {
            if (!in_array($p['status'], ['active', 'overdue'], true)) {
                continue;
            }
            $summary['remaining'] += (float) $p['remaining'];
            $summary['overdue'] += (float) $p['overdue']['amount'];
            $summary['overdue_days'] = max($summary['overdue_days'], (int) $p['overdue']['days']);
            foreach ($schedules[$p['id']] ?? [] as $row) {
                if ((float) $row['amount_paid'] + 0.005 < (float) $row['amount_due']) {
                    if ($summary['next_date'] === null || $row['due_date'] < $summary['next_date']) {
                        $summary['next_date'] = $row['due_date'];
                        $summary['next_amount'] = (float) $row['amount_due'] - (float) $row['amount_paid'];
                    } elseif ($row['due_date'] === $summary['next_date']) {
                        $summary['next_amount'] += (float) $row['amount_due'] - (float) $row['amount_paid'];
                    }
                    break;
                }
            }
        }

        // Открытые планы — для окна «Принять платёж» (выбор плана, если их несколько): сумма «по графику» —
        // просрочка, а если её нет — ближайший неоплаченный платёж.
        $openPlans = [];
        foreach ($plansData as $p) {
            if (!in_array($p['status'], ['active', 'overdue'], true) || (float) $p['remaining'] <= 0) {
                continue;
            }
            $due = (float) $p['overdue']['amount'];
            if ($due <= 0) {
                foreach ($schedules[$p['id']] ?? [] as $row) {
                    if ((float) $row['amount_paid'] + 0.005 < (float) $row['amount_due']) {
                        $due = (float) $row['amount_due'] - (float) $row['amount_paid'];
                        break;
                    }
                }
            }
            $openPlans[] = [
                'id'        => (int) $p['id'],
                'label'     => t('clients.plan_label', ['date' => date('d.m.Y', strtotime($p['start_date'])), 'amount' => View::money($p['remaining'])]),
                'remaining' => (float) $p['remaining'],
                'due'       => $due,
            ];
        }

        // Лента событий: покупки, платежи (взнос, платёж, зачёт возврата) и возвраты — по времени, новые сверху.
        $events = [];
        foreach ($salesData as $s) {
            $events[] = ['type' => 'sale', 'at' => $s['created_at'], 'amount' => (float) $s['total_amount'], 'sale' => $s];
        }
        foreach ($paymentsByPlan as $planId => $list) {
            foreach ($list as $pay) {
                $events[] = ['type' => $pay['kind'], 'at' => $pay['paid_at'], 'amount' => (float) $pay['amount'], 'payment' => $pay, 'plan_id' => (int) $planId];
            }
        }
        $returns = $db->prepare(
            'SELECT r.created_at, r.quantity, r.amount, r.debt_credit, r.refund_amount, r.refund_method, r.reason,
                    p.model, s.receipt_number, s.id AS sale_id
             FROM returns r
             JOIN sale_items si ON si.id = r.sale_item_id
             JOIN sales s ON s.id = si.sale_id
             JOIN products p ON p.id = si.product_id
             WHERE s.client_id = :id AND s.branch_id = :b'
        );
        $returns->execute(['id' => $id, 'b' => Auth::branchId()]);
        foreach ($returns->fetchAll() as $r) {
            $events[] = ['type' => 'return', 'at' => $r['created_at'], 'amount' => (float) $r['amount'], 'return' => $r];
        }
        usort($events, static fn (array $a, array $b): int => strcmp((string) $b['at'], (string) $a['at']));

        View::render('clients/show', [
            'client'         => $client,
            'schedules'      => $schedules,
            'sales'          => $salesData,
            'plans'          => $plansData,
            'paymentsByPlan' => $paymentsByPlan,
            'summary'        => $summary,
            // Надёжность и лимит долга (этап 4.2): считаются на лету.
            'rating'         => (new ClientRisk($db))->rating($id),
            'creditLimit'    => ClientRisk::effectiveLimit($client['credit_limit'] ?? null, SaleController::defaultCreditLimit()),
            'ownLimit'       => $client['credit_limit'] ?? null,
            'events'         => $events,
            'openPlans'      => $openPlans,
            'telegramReady'  => TelegramNotifier::isConfigured(TelegramNotifier::CLIENT),
            'telegramLink'   => BotLinks::clientLink($id),
        ]);
    }

    /** Перевыпустить ссылку на бот (старый QR перестаёт работать) и отвязать чат — только владелец. */
    public function resetTelegram(int $id): void
    {
        Auth::requirePermission('clients.telegram_reset');
        Csrf::requireValid();
        $stmt = Database::connection()->prepare('SELECT id FROM clients WHERE id = :id AND branch_id = :b');
        $stmt->execute(['id' => $id, 'b' => Auth::branchId()]);
        if (!$stmt->fetchColumn()) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }
        BotLinks::rotateClient($id);
        Activity::log('client.telegram_reset', 'client', $id);
        $_SESSION['flash_success'] = t('flash.telegram_reset');
        header('Location: /clients/' . $id);
        exit;
    }

    /** Отправить напоминание о долге в Telegram прямо сейчас, не дожидаясь автоматической проверки. */
    public function sendReminder(int $id): void
    {
        Auth::requireLogin();
        Csrf::requireValid();

        $db = Database::connection();
        $stmt = $db->prepare('SELECT * FROM clients WHERE id = :id AND branch_id = :b');
        $stmt->execute(['id' => $id, 'b' => Auth::branchId()]);
        $client = $stmt->fetch();

        // Кнопка есть и в списке долгов — вернёмся туда, откуда нажали (только адрес внутри сайта).
        $back = DebtController::safeRedirect($_POST['redirect'] ?? '', '/clients/' . $id);

        if (!$client || empty($client['telegram_chat_id'])) {
            $_SESSION['flash_error'] = t('flash.client_no_telegram');
            header('Location: ' . $back);
            exit;
        }

        // Текст по умолчанию — на языке КЛИЕНТА (не сотрудника, который жмёт кнопку).
        $text = trim($_POST['message'] ?? '')
            ?: I18n::tIn($client['language'] ?? I18n::DEFAULT, 'tg.client.reminder_default', ['name' => $client['full_name']]);
        $ok = ReminderService::sendManual($id, $client['telegram_chat_id'], $text);

        $_SESSION[$ok ? 'flash_success' : 'flash_error'] = $ok
            ? t('flash.msg_sent')
            : t('flash.msg_failed');

        header('Location: ' . $back);
        exit;
    }

    /**
     * POST /clients/{id}/photo — «Сменить фото» (этап 7.5): файл или снимок камерой из панели клиента и карточки.
     * Право clients.create (как правка клиента), CSRF, клиент своего филиала; сжатие и проверка типа — Upload::image.
     * Старый файл фото удаляется, если он лежал в storage/uploads/clients и больше ни у кого не стоит.
     */
    public function updatePhoto(int $id): void
    {
        Auth::requirePermission('clients.create');
        Csrf::requireValid();
        $db = Database::connection();
        $stmt = $db->prepare('SELECT id, photo FROM clients WHERE id = :id AND branch_id = :b');
        $stmt->execute(['id' => $id, 'b' => Auth::branchId()]);
        $client = $stmt->fetch();
        if (!$client) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }
        $back = DebtController::safeRedirect($_POST['redirect'] ?? '', '/clients/' . $id);
        [$ok, $pathOrError] = Upload::image($_FILES['photo'] ?? [], 'clients');
        if (!$ok || $pathOrError === '') {
            $_SESSION['flash_error'] = $ok ? t('cl.photo_none') : $pathOrError;
            header('Location: ' . $back);
            exit;
        }
        $db->prepare('UPDATE clients SET photo = :p WHERE id = :id')->execute(['p' => $pathOrError, 'id' => $id]);
        $old = (string) ($client['photo'] ?? '');
        if ($old !== '' && $old !== $pathOrError && str_starts_with($old, '/uploads/clients/')) {
            $still = $db->prepare('SELECT COUNT(*) FROM clients WHERE photo = :p');
            $still->execute(['p' => $old]);
            if ((int) $still->fetchColumn() === 0) {
                Upload::deleteByUrl($old); // вместе с маленькой копией (этап 7.6)
            }
        }
        Activity::log('client.photo', 'client', $id);
        $_SESSION['flash_success'] = t('cl.photo_saved');
        header('Location: ' . $back);
        exit;
    }

    public function edit(int $id): void
    {
        Auth::requirePermission('clients.create');
        $db = Database::connection();
        $stmt = $db->prepare('SELECT * FROM clients WHERE id = :id AND branch_id = :b');
        $stmt->execute(['id' => $id, 'b' => Auth::branchId()]);
        $client = $stmt->fetch();

        if (!$client) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }

        View::render('clients/edit', ['client' => $client, 'errors' => []]);
    }

    public function update(int $id): void
    {
        Auth::requirePermission('clients.create');
        Csrf::requireValid();

        $db = Database::connection();
        $stmt = $db->prepare('SELECT * FROM clients WHERE id = :id AND branch_id = :b');
        $stmt->execute(['id' => $id, 'b' => Auth::branchId()]);
        $client = $stmt->fetch();

        if (!$client) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }

        $fullName = trim($_POST['full_name'] ?? '');
        $phone1   = trim($_POST['phone1'] ?? '');

        $errors = [];
        if ($fullName === '') {
            $errors[] = t('err.client_name_required');
        }
        if ($phone1 === '') {
            $errors[] = t('err.client_phone_required');
        }

        [$photoOk, $photoPathOrError] = Upload::image($_FILES['photo'] ?? [], 'clients');
        if (!$photoOk) {
            $errors[] = $photoPathOrError;
        }

        if ($errors) {
            View::render('clients/edit', ['client' => array_merge($client, $_POST), 'errors' => $errors]);
            return;
        }

        $photo = $photoPathOrError ?: $client['photo'];

        $update = $db->prepare(
            'UPDATE clients SET full_name=:full_name, phone1=:phone1, phone2=:phone2,
                passport_series=:ps, passport_number=:pn, address=:address, note=:note, photo=:photo,
                language=:language
             WHERE id=:id'
        );
        $update->execute([
            'full_name' => $fullName,
            'phone1'    => $phone1,
            'phone2'    => trim($_POST['phone2'] ?? ''),
            'ps'        => trim($_POST['passport_series'] ?? ''),
            'pn'        => trim($_POST['passport_number'] ?? ''),
            'address'   => trim($_POST['address'] ?? ''),
            'note'      => trim($_POST['note'] ?? ''),
            'photo'     => $photo,
            'language'  => I18n::normalize($_POST['language'] ?? ($client['language'] ?? null)),
            'id'        => $id,
        ]);

        Activity::log('update', 'client', $id);

        // Лимит долга (этап 4.2) — только владелец и менеджер; пусто — общий лимит, 0 — без лимита.
        if (Auth::can('clients.credit_limit') && array_key_exists('credit_limit', $_POST)) {
            $raw = trim((string) $_POST['credit_limit']);
            $limit = $raw === '' ? null : max(0.0, Money::parse($raw));
            $old = $client['credit_limit'] ?? null;
            if (($old === null) !== ($limit === null) || ($limit !== null && abs((float) $old - $limit) >= 0.005)) {
                $db->prepare('UPDATE clients SET credit_limit = :l WHERE id = :id')->execute(['l' => $limit, 'id' => $id]);
                Activity::log('client.credit_limit', 'client', $id, 'limit=' . ($limit === null ? 'default' : $limit));
            }
        }

        header('Location: /clients/' . $id);
        exit;
    }

    /**
     * Удаление клиента — доступно владельцу и менеджеру. Если у клиента
     * есть долги или рассрочка (даже уже погашенная), база сама не даст
     * удалить — внешний ключ installment_plans → clients сделан нарочно
     * как ON DELETE RESTRICT — вместо сырой ошибки SQL показываем понятное
     * сообщение. Обычные продажи клиента при удалении не теряются: у них
     * просто обнулится client_id (ON DELETE SET NULL) — сам чек останется
     * в истории, просто без привязки к имени.
     */
    public function delete(int $id): void
    {
        Auth::requirePermission('clients.delete');
        Csrf::requireValid();

        $db = Database::connection();
        $stmt = $db->prepare('SELECT id, full_name FROM clients WHERE id = :id AND branch_id = :b');
        $stmt->execute(['id' => $id, 'b' => Auth::branchId()]);
        $client = $stmt->fetch();

        if (!$client) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }

        try {
            $db->prepare('DELETE FROM clients WHERE id = :id')->execute(['id' => $id]);
            Activity::log('delete', 'client', $id, "full_name={$client['full_name']}");
            $_SESSION['flash_success'] = t('flash.client_deleted', ['name' => $client['full_name']]);
            header('Location: /clients');
            exit;
        } catch (\PDOException $e) {
            $_SESSION['flash_error'] = t('flash.client_delete_blocked', ['name' => $client['full_name']]);
            header('Location: /clients/' . $id);
            exit;
        }
    }

    /** JSON-поиск клиента "на лету" — используется в форме оформления продажи. */
    /** Долг клиента и просроченная часть — для поиска на кассе (чип клиента в «Новой продаже»). Алиас таблицы клиентов — c. */
    public const DEBT_COLUMNS = "
        COALESCE((SELECT SUM(GREATEST(ip.total_amount - COALESCE((SELECT SUM(p.amount) FROM installment_payments p WHERE p.plan_id = ip.id), 0), 0))
                  FROM installment_plans ip WHERE ip.client_id = c.id AND ip.status IN ('active','overdue')), 0) AS debt,
        COALESCE((SELECT SUM(sch.amount_due - sch.amount_paid) FROM installment_schedule sch
                  JOIN installment_plans ip2 ON ip2.id = sch.plan_id
                  WHERE ip2.client_id = c.id AND ip2.status IN ('active','overdue')
                    AND sch.due_date < CURDATE() AND sch.amount_paid + 0.005 < sch.amount_due), 0) AS overdue,
        c.credit_limit";

    /**
     * Добавить к строкам клиентов (с DEBT_COLUMNS) надёжность и действующий лимит долга — для кассы (этап 4.2).
     * Своё поле credit_limit заменяется действующим лимитом (свой или общий; null — без лимита).
     *
     * @param list<array<string,mixed>> $rows
     * @return list<array<string,mixed>>
     */
    public static function withRisk(array $rows): array
    {
        if (!$rows) {
            return $rows;
        }
        $ratings = (new ClientRisk(Database::connection()))->ratings(array_column($rows, 'id'));
        $default = SaleController::defaultCreditLimit();
        foreach ($rows as &$r) {
            $r['grade'] = $ratings[(int) $r['id']]['grade'] ?? null;
            $r['credit_limit'] = ClientRisk::effectiveLimit($r['credit_limit'] ?? null, $default);
        }
        unset($r);
        return $rows;
    }

    public function search(): void
    {
        Auth::requireLogin();
        $q = trim($_GET['q'] ?? '');
        header('Content-Type: application/json; charset=utf-8');

        $db = Database::connection();

        if (isset($_GET['id'])) {
            // Покупатель незаконченной корзины (этап 7.13) — по номеру, только своего филиала.
            $stmt = $db->prepare('SELECT c.id, c.full_name, c.phone1, ' . self::DEBT_COLUMNS . ' FROM clients c WHERE c.branch_id = :b AND c.id = :id');
            $stmt->execute(['b' => Auth::branchId(), 'id' => is_string($_GET['id']) ? (int) $_GET['id'] : 0]);
            echo json_encode(self::withRisk($stmt->fetchAll()), JSON_UNESCAPED_UNICODE);
            return;
        }

        if ($q === '') {
            // Пустой запрос — просто список по алфавиту, чтобы можно было
            // открыть выпадающий список и выбрать клиента, даже ничего не
            // печатая (а не только искать по буквам).
            $stmt = $db->prepare(
                'SELECT c.id, c.full_name, c.phone1, ' . self::DEBT_COLUMNS . ' FROM clients c
                 WHERE c.branch_id = :b
                 ORDER BY c.full_name LIMIT 8'
            );
            $stmt->execute(['b' => Auth::branchId()]);
            echo json_encode(self::withRisk($stmt->fetchAll()), JSON_UNESCAPED_UNICODE);
            return;
        }

        $stmt = $db->prepare(
            'SELECT c.id, c.full_name, c.phone1, ' . self::DEBT_COLUMNS . ' FROM clients c
             WHERE c.branch_id = :b AND (c.full_name LIKE :q OR c.phone1 LIKE :q2)
             ORDER BY c.full_name LIMIT 8'
        );
        $stmt->execute(['b' => Auth::branchId(), 'q' => '%' . $q . '%', 'q2' => '%' . $q . '%']);
        echo json_encode(self::withRisk($stmt->fetchAll()), JSON_UNESCAPED_UNICODE);
    }
}
