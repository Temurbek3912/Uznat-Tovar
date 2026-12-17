<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Privacy;

/**
 * Кнопка-глаз в шапке и F8 (этап 7.3): «Показать» / «Скрыть» суммы. Состояние — в сеансе (App\Core\Privacy).
 * Обычные формы (без JS тоже работают): после нажатия — обратно на ту же страницу.
 */
class PrivacyController
{
    public function show(): void
    {
        Auth::requireLogin();
        Csrf::requireValid();

        if (Privacy::needsPin()) {
            $locked = Privacy::pinLockedFor();
            if ($locked > 0) {
                $_SESSION['flash_error'] = t('privacy.pin_locked', ['minutes' => (int) ceil($locked / 60)]);
                $this->back();
            }
            $pin = is_string($_POST['pin'] ?? null) ? (string) $_POST['pin'] : '';
            if (!Privacy::checkOwnerPin($pin)) {
                $_SESSION['flash_error'] = $pin === '' ? t('privacy.pin_needed') : t('privacy.pin_wrong');
                $this->back();
            }
        }
        Privacy::show();
        $this->back();
    }

    public function hide(): void
    {
        Auth::requireLogin();
        Csrf::requireValid();
        Privacy::hide();
        // Автоскрытие со страницы (fetch) — ответ без перехода.
        if (($_POST['ajax'] ?? '') === '1') {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['ok' => true]);
            exit;
        }
        $this->back();
    }

    private function back(): never
    {
        $back = $_POST['redirect'] ?? '/dashboard';
        if (!is_string($back) || $back === '' || $back[0] !== '/' || str_starts_with($back, '//') || str_contains($back, '\\')) {
            $back = '/dashboard';
        }
        header('Location: ' . $back);
        exit;
    }
}
