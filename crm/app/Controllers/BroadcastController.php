<?php

namespace App\Controllers;

use App\Core\Activity;
use App\Core\Auth;
use App\Core\Broadcasts;
use App\Core\Csrf;
use App\Core\NotificationQueue;
use App\Core\ShopInfo;
use App\Core\TelegramNotifier;
use App\Core\View;

/** Рассылка клиентам «новое поступление» / «акция» — только текстом (этап 4.4). Владелец и менеджер. */
class BroadcastController
{
    public function index(): void
    {
        Auth::requirePermission('clients.broadcast');
        $branchId = (int) Auth::branchId();
        $shop = ShopInfo::name();
        View::render('clients/broadcast', [
            'recipients' => count(Broadcasts::recipients($branchId)),
            'nextAt'     => Broadcasts::nextAllowedAt($branchId),
            'history'    => Broadcasts::history($branchId),
            'botReady'   => TelegramNotifier::isConfigured(TelegramNotifier::CLIENT),
            'old'        => $_SESSION['broadcast_old'] ?? null,
            'templates'  => [
                'arrival' => ['ru' => \App\Core\I18n::tIn('ru', 'broadcast.tpl_arrival', ['shop' => $shop]), 'uz' => \App\Core\I18n::tIn('uz', 'broadcast.tpl_arrival', ['shop' => $shop])],
                'promo'   => ['ru' => \App\Core\I18n::tIn('ru', 'broadcast.tpl_promo', ['shop' => $shop]), 'uz' => \App\Core\I18n::tIn('uz', 'broadcast.tpl_promo', ['shop' => $shop])],
            ],
        ]);
        unset($_SESSION['broadcast_old']);
    }

    public function send(): void
    {
        Auth::requirePermission('clients.broadcast');
        Csrf::requireValid();
        $kind = (string) ($_POST['kind'] ?? '');
        $ru = (string) ($_POST['text_ru'] ?? '');
        $uz = (string) ($_POST['text_uz'] ?? '');
        if (!TelegramNotifier::isConfigured(TelegramNotifier::CLIENT)) {
            $_SESSION['flash_error'] = t('remind.err_no_bot');
            header('Location: /broadcast');
            exit;
        }
        try {
            $r = Broadcasts::create((int) Auth::branchId(), (int) Auth::userId(), $kind, $ru, $uz);
        } catch (\DomainException $e) {
            $_SESSION['flash_error'] = t($e->getMessage(), ['days' => Broadcasts::MIN_DAYS, 'max' => Broadcasts::MAX_LENGTH]);
            $_SESSION['broadcast_old'] = ['kind' => $kind, 'text_ru' => $ru, 'text_uz' => $uz];
            header('Location: /broadcast');
            exit;
        }
        Activity::log('broadcast', 'broadcast', $r['id'], "kind={$kind} recipients={$r['recipients']}");
        if (!TelegramNotifier::workerAlive()) {
            @set_time_limit(120);
            NotificationQueue::drain(60);
        }
        $_SESSION['flash_success'] = t('broadcast.flash_sent', ['n' => $r['recipients']]);
        header('Location: /broadcast');
        exit;
    }
}
