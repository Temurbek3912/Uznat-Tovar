<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Activity;
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\DeviceGate;
use App\Core\Devices;
use App\Core\LocalAccess;
use App\Core\View;
use App\Services\LanAccess;

/**
 * Настройки → «Доступ с телефона» (этап 7.14). Всё — только владелец (settings.manage).
 *
 * То, что ОТКРЫВАЕТ доступ (включить, «Разрешить»), работает только на компьютере магазина: потерянный телефон, на
 * котором остался вход владельца, не сможет впустить ещё кого-то. Закрыть доступ (выключить, «Отключить», убрать из
 * списка) владелец может и с телефона.
 *
 * Окно «Новый телефон просит доступ» (device-ask.js) шлёт те же адреса с ajax=1 и получает JSON — страница с
 * незаконченной продажей не перезагружается.
 */
class DeviceController
{
    private const BACK = '/settings?tab=phone';

    public function saveLan(): void
    {
        Auth::requirePermission('settings.manage');
        Csrf::requireValid();
        $on = ($_POST['on'] ?? '') === '1';
        if ($on && !$this->canOpen()) {
            $this->finish(false, 'dev.only_here', 403);
        }
        if ($on !== LanAccess::enabled()) {
            LanAccess::set($on);
            Activity::log($on ? 'lan_on' : 'lan_off', 'settings');
        }
        $this->finish(true, $on ? 'dev.flash_on' : 'dev.flash_off');
    }

    /** Заявки для окна на компьютере магазина. Опрос сеанс не продлевает (Auth::PASSIVE_PATHS). */
    public function pending(): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        if (!self::watching()) {
            http_response_code(Auth::check() ? 403 : 401);
            echo json_encode(['ok' => false]);
            return;
        }
        echo json_encode(['ok' => true, 'devices' => Devices::pending(), 'net' => LanAccess::mark()], JSON_UNESCAPED_UNICODE);
    }

    /** Показывать ли здесь окно о новых устройствах: владелец, этот компьютер, доступ включён. */
    public static function watching(): bool
    {
        return Auth::check() && Auth::can('settings.manage') && DeviceGate::enabled()
            && LocalAccess::isThisComputer() && LanAccess::enabled();
    }

    public function allow(int $id): void
    {
        Auth::requirePermission('settings.manage');
        Csrf::requireValid();
        if (!$this->canOpen()) {
            $this->finish(false, 'dev.only_here', 403);
        }
        $code = is_string($_POST['code'] ?? null) ? $_POST['code'] : '';
        if (!Devices::allow($id, $code)) {
            $this->finish(false, 'dev.gone', 409);   // заявка просрочена, отправлена заново или уже решена
        }
        $this->log('device_allow', $id);
        $this->finish(true, 'dev.flash_allowed');
    }

    public function block(int $id): void
    {
        Auth::requirePermission('settings.manage');
        Csrf::requireValid();
        if (!Devices::block($id)) {
            $this->finish(false, 'dev.gone', 409);
        }
        $this->log('device_block', $id);
        $this->finish(true, 'dev.flash_blocked');
    }

    public function rename(int $id): void
    {
        Auth::requirePermission('settings.manage');
        Csrf::requireValid();
        $ok = Devices::rename($id, is_string($_POST['name'] ?? null) ? $_POST['name'] : '');
        $this->finish($ok, $ok ? 'dev.flash_renamed' : 'dev.gone', $ok ? 200 : 409);
    }

    public function delete(int $id): void
    {
        Auth::requirePermission('settings.manage');
        Csrf::requireValid();
        $device = Devices::find($id);
        if (!Devices::delete($id)) {
            $this->finish(false, 'dev.gone', 409);
        }
        Activity::log('device_delete', 'device', $id, (string) ($device['name'] ?? ''));
        $this->finish(true, 'dev.flash_deleted');
    }

    private function canOpen(): bool
    {
        return LocalAccess::isThisComputer();
    }

    private function log(string $action, int $id): void
    {
        Activity::log($action, 'device', $id, (string) (Devices::find($id)['name'] ?? ''));
    }

    private function finish(bool $ok, string $message, int $status = 200): never
    {
        if (!empty($_POST['ajax'])) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => $ok, 'message' => t($message)], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $_SESSION[$ok ? 'flash_success' : 'flash_error'] = t($message);
        header('Location: ' . self::BACK);
        exit;
    }
}
