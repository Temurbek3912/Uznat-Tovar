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
use App\Core\View;
use App\Services\FinanceException;
use App\Services\ShiftService;

/**
 * «Касса»: смена (открыть / внести / выдать / закрыть), Z-отчёт, история смен, выдача старых переплат.
 * Открыть и закрыть смену, внести деньги — любой сотрудник; выдать деньги из кассы и смотреть историю
 * смен — владелец и менеджер (Permissions: cash.pay_out, cash.history).
 */
class CashController
{
    public function index(): void
    {
        Auth::requireLogin();
        \App\Core\Privacy::zone();   // режим скрытности (этап 7.3)
        $branchId = (int) Auth::branchId();
        $shifts = new ShiftService(Database::connection());
        $current = $shifts->current($branchId);

        View::render('cash/index', [
            'current'   => $current,
            'totals'    => $current ? $shifts->totals((int) $current['id']) : null,
            'expected'  => $current ? $shifts->expectedCash($branchId) : 0.0,
            'outside'   => $shifts->outsideShift($branchId, date('Y-m-d')),
            'history'   => Auth::can('cash.history') ? $shifts->history($branchId, 30) : [],
            'overpaid'  => Auth::can('cash.pay_out') ? $shifts->overpaidPlans($branchId) : [],
        ]);
    }

    public function open(): void
    {
        Auth::requirePermission('cash.shift');
        Csrf::requireValid();
        $this->run(function (ShiftService $s) {
            $cash = Money::parse($_POST['opening_cash'] ?? '0');
            $id = $s->open((int) Auth::branchId(), (int) Auth::userId(), $cash, trim((string) ($_POST['note'] ?? '')));
            Activity::log('shift.open', 'cash_shift', $id, 'opening=' . $cash);
            $_SESSION['flash_success'] = t('shift.flash_opened');
            return self::back();
        });
    }

    public function move(): void
    {
        Auth::requirePermission('cash.shift'); // внести в кассу — вместе со сменой; выдать — ещё и cash.pay_out
        Csrf::requireValid();
        $direction = ($_POST['direction'] ?? 'in') === 'out' ? 'out' : 'in';
        if ($direction === 'out') {
            Auth::requirePermission('cash.pay_out');
        }
        $this->run(function (ShiftService $s) use ($direction) {
            $amount = Money::parse($_POST['amount'] ?? '0');
            $reason = (string) ($_POST['reason'] ?? '');
            $id = $s->move((int) Auth::branchId(), (int) Auth::userId(), $direction, $amount, $reason, (string) ($_POST['note'] ?? ''));
            Activity::log('shift.cash_' . $direction, 'cash_movement', $id, "amount={$amount} reason={$reason}");
            if ($direction === 'out') {
                AdminBotService::notifyOwner((int) Auth::branchId(), 'cash_out', [
                    'amount' => number_format((float) ($amount), 0, '.', ' '), 'note' => trim((string) ($_POST['note'] ?? '')), 'user' => (string) Auth::fullName(),
                ], ['reason' => 'shift.reason_' . $reason]);
            }
            $_SESSION['flash_success'] = t($direction === 'out' ? 'shift.flash_out' : 'shift.flash_in', ['amount' => View::money($amount)]);
            return '/cash';
        });
    }

    public function close(): void
    {
        Auth::requirePermission('cash.shift');
        Csrf::requireValid();
        $this->run(function (ShiftService $s) {
            $r = $s->close((int) Auth::branchId(), (int) Auth::userId(), Money::parse($_POST['counted_cash'] ?? '0'), trim((string) ($_POST['note'] ?? '')));
            Activity::log('shift.close', 'cash_shift', $r['shift_id'], "expected={$r['expected']} counted={$r['counted']} diff={$r['difference']}");
            AdminBotService::notifyShiftClosed((int) Auth::branchId(), $r['shift_id']);
            $_SESSION['flash_success'] = t('shift.flash_closed');
            return '/cash/shifts/' . $r['shift_id'];
        });
    }

    public function payout(int $planId): void
    {
        Auth::requirePermission('cash.pay_out');
        Csrf::requireValid();
        $this->run(function (ShiftService $s) use ($planId) {
            $amount = $s->payOverpayment($planId, (int) Auth::branchId(), (int) Auth::userId(), (string) ($_POST['method'] ?? 'cash'));
            Activity::log('shift.payout', 'installment_plan', $planId, "amount={$amount}");
            AdminBotService::notifyOwner((int) Auth::branchId(), 'cash_out', [
                'amount' => number_format((float) ($amount), 0, '.', ' '), 'note' => '#' . $planId, 'user' => (string) Auth::fullName(),
            ], ['reason' => 'shift.overpaid']);
            $_SESSION['flash_success'] = t('shift.flash_payout', ['amount' => View::money($amount)]);
            return '/cash';
        });
    }

    /** Z-отчёт (и отчёт по открытой смене — «X-отчёт»). Кассир видит только смены, которые сам открыл или закрыл. */
    public function show(int $id): void
    {
        Auth::requireLogin();
        $report = (new ShiftService(Database::connection()))->report($id, (int) Auth::branchId());
        $me = (int) Auth::userId();
        if ($report && !Auth::can('cash.history')
            && (int) $report['shift']['opened_by'] !== $me && (int) $report['shift']['closed_by'] !== $me) {
            $report = null;
        }
        if (!$report) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }
        // Печатная страница без общего макета, как чек: выбор бумаги 58/80 мм/A4 (этап 5.2).
        View::render('cash/report', ['report' => $report], withLayout: false);
    }

    /** Выполнить действие смены: ошибки бизнес-правил — во флеш, остальное — в лог. */
    private function run(callable $action): void
    {
        // Повтор той же формы (обрыв сети, «Назад» + отправить) не проводит внесение/выдачу второй раз.
        FormOnce::redirectIfReplayed();
        $to = '/cash';
        try {
            $to = $action(new ShiftService(Database::connection()));
            FormOnce::remember($to);
        } catch (FinanceException $e) {
            $_SESSION['flash_error'] = $e->message();
        } catch (\Throwable $e) {
            AppLog::write('Cash shift action failed: ' . $e->getMessage());
            $_SESSION['flash_error'] = t('shift.err_failed');
        }
        header('Location: ' . $to);
        exit;
    }

    /** Открыть смену можно и с главной, и из «Новой продажи» — вернёмся туда же (только свой адрес). */
    private static function back(): string
    {
        $back = (string) ($_POST['redirect'] ?? '/cash');
        return ($back !== '' && $back[0] === '/' && !str_starts_with($back, '//') && !str_contains($back, '\\')) ? $back : '/cash';
    }
}
