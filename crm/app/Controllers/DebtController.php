<?php

namespace App\Controllers;

use App\Core\Activity;
use App\Core\AppLog;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\FormOnce;
use App\Core\Database;
use App\Core\Money;
use App\Core\NotificationQueue;
use App\Core\TelegramNotifier;
use App\Core\DebtMaintenance;
use App\Core\ReminderService;
use App\Core\View;
use App\Services\DebtService;
use App\Services\FinanceException;
use App\Services\PaymentService;

class DebtController
{
    /**
     * /clients/debts (было /debts) — с этапа 7.5 это тот же экран «Клиенты и долги», открытый на «Должниках»
     * (одна строка на клиента, суммы — по тем же формулам; сверка — tests/security_test.php, блок 7.5).
     */
    public function index(): void
    {
        (new ClientController())->index('debtors');
    }

    /**
     * Массовое напоминание (этап 4.4): GET — предпросмотр группы (кому уйдёт, у кого нет Telegram, кому сегодня
     * уже напоминали), POST — поставить в очередь. Владелец и менеджер (debts.mass_remind).
     */
    public function remindForm(): void
    {
        Auth::requirePermission('debts.mass_remind');
        $group = in_array($_GET['group'] ?? '', ReminderService::MASS_GROUPS, true) ? $_GET['group'] : 'overdue';
        $result = $_SESSION['mass_remind_result'] ?? null;
        unset($_SESSION['mass_remind_result']);
        View::render('debts/remind', [
            'group'      => $group,
            'rows'       => ReminderService::massGroup((int) Auth::branchId(), $group),
            'botReady'   => TelegramNotifier::isConfigured(TelegramNotifier::CLIENT),
            'workerOn'   => TelegramNotifier::workerAlive(),
            'pending'    => NotificationQueue::pending(),
            'result'     => $result,
        ]);
    }

    public function remindSend(): void
    {
        Auth::requirePermission('debts.mass_remind');
        Csrf::requireValid();
        $group = in_array($_POST['group'] ?? '', ReminderService::MASS_GROUPS, true) ? $_POST['group'] : 'overdue';
        if (!TelegramNotifier::isConfigured(TelegramNotifier::CLIENT)) {
            $_SESSION['flash_error'] = t('remind.err_no_bot');
            header('Location: /debts/mass?group=' . $group);
            exit;
        }
        $r = ReminderService::queueMass((int) Auth::branchId(), $group);
        Activity::log('debts.mass_remind', 'client', null, "group={$group} queued={$r['queued']} skipped={$r['skipped']} no_telegram=" . count($r['no_telegram']));
        // Фонового бота нет — отправляем сами, сколько успеем; остальное уйдёт при следующем открытии главной.
        if (!TelegramNotifier::workerAlive()) {
            @set_time_limit(120);
            NotificationQueue::drain(60);
        }
        $_SESSION['mass_remind_result'] = ['queued' => $r['queued'], 'skipped' => $r['skipped'], 'no_telegram' => count($r['no_telegram'])];
        header('Location: /debts/mass?group=' . $group);
        exit;
    }

    /** Приём оплаты по конкретному плану рассрочки. */
    /**
     * Адрес возврата после платежа берём из формы — пропускаем только путь внутри этого же сайта
     * (начинается с одиночного «/»), иначе подставленный адрес превратил бы страницу в «открытый редирект».
     */
    public static function safeRedirect(mixed $raw, string $fallback = '/clients/debts'): string
    {
        $url = is_string($raw) ? $raw : '';
        if ($url === '' || $url[0] !== '/' || str_starts_with($url, '//') || strpbrk($url, "\\\r\n") !== false) {
            return $fallback;
        }
        return $url;
    }

    public function pay(int $planId): void
    {
        Auth::requirePermission('sales.create');
        Csrf::requireValid();

        $redirectBack = self::safeRedirect($_POST['redirect'] ?? '/clients/debts');
        // Повтор той же формы платежа не записывает платёж второй раз (найдено аудитом 5.4).
        FormOnce::redirectIfReplayed();

        try {
            $result = (new PaymentService(Database::connection()))->accept(
                $planId,
                (int) Auth::branchId(),
                Money::parse($_POST['amount'] ?? '0'),
                ($_POST['payment_method'] ?? 'cash') === 'card' ? 'card' : 'cash',
                (int) Auth::userId(),
                trim((string) ($_POST['note'] ?? ''))
            );
        } catch (FinanceException $e) {
            if ($e->key === 'err.plan_not_found') {
                http_response_code(404);
                View::render('errors/404', [], withLayout: false);
                return;
            }
            $_SESSION['flash_error'] = $e->message();
            header('Location: ' . $redirectBack);
            exit;
        } catch (\Throwable $e) {
            AppLog::write('Payment failed: ' . $e->getMessage());
            $_SESSION['flash_error'] = t('err.payment_save_failed');
            header('Location: ' . $redirectBack);
            exit;
        }
        $amount = $result['amount'];
        FormOnce::remember($redirectBack);
        Activity::log('payment', 'installment_plan', $planId, "amount={$amount}");
        $_SESSION['flash_success'] = t('flash.payment_accepted', ['amount' => number_format($amount, 0, '.', ' ') . ' ' . t('common.currency')]);

        // Уведомление клиенту не отправляем прямо здесь (сетевой вызов может
        // подождать несколько секунд без интернета) — вместо этого сигналим
        // через параметр в адресе, а сама отправка идёт фоново уже на
        // следующей странице (см. clients/show.php и debts/index.php).
        $separator = str_contains($redirectBack, '?') ? '&' : '?';
        header('Location: ' . $redirectBack . $separator . 'paid_plan=' . $planId);
        exit;
    }

    /** Фоновая отправка подтверждения платежа клиенту — вызывается со страницы после редиректа, не блокирует его. */
    public function notifyPayment(int $planId): void
    {
        Auth::requireLogin();
        Csrf::requireValid();
        header('Content-Type: application/json; charset=utf-8');

        $db = Database::connection();
        $stmt = $db->prepare(
            "SELECT ip.client_id, c.telegram_chat_id,
                    GREATEST(ip.total_amount - COALESCE(paid.total_paid,0), 0) AS remaining,
                    last_payment.amount AS last_amount, last_payment.id AS last_payment_id
             FROM installment_plans ip
             JOIN clients c ON c.id = ip.client_id
             JOIN sales s ON s.id = ip.sale_id
             LEFT JOIN (
                 SELECT plan_id, SUM(amount) AS total_paid FROM installment_payments GROUP BY plan_id
             ) paid ON paid.plan_id = ip.id
             LEFT JOIN (
                 SELECT plan_id, amount, id FROM installment_payments
                 WHERE id IN (SELECT MAX(id) FROM installment_payments WHERE kind = 'payment' GROUP BY plan_id)
             ) last_payment ON last_payment.plan_id = ip.id
             WHERE ip.id = :id AND s.branch_id = :b"
        );
        $stmt->execute(['id' => $planId, 'b' => Auth::branchId()]);
        $row = $stmt->fetch();

        if (!$row || empty($row['telegram_chat_id']) || !$row['last_payment_id']) {
            echo json_encode(['skipped' => true]);
            return;
        }

        // Защита от повторной отправки при обновлении страницы: помечаем
        // конкретный id платежа, а не план целиком — так следующий платёж
        // по тому же плану всё равно уведомит.
        $sessionKey = 'notified_payment_id_' . $row['last_payment_id'];
        if (!empty($_SESSION[$sessionKey])) {
            echo json_encode(['skipped' => true]);
            return;
        }
        $_SESSION[$sessionKey] = true;

        ReminderService::notifyPayment(
            (int) $row['client_id'],
            $row['telegram_chat_id'],
            (float) $row['last_amount'],
            (float) $row['remaining']
        );

        echo json_encode(['ok' => true]);
    }
}
