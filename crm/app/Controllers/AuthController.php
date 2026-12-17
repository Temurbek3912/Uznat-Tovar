<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Csrf;
use App\Core\LocalAccess;
use App\Core\StaffLogin;
use App\Core\View;

/**
 * Вход в два шага (этап 7.13, макет — экран 9). Адреса:
 *   /login              шаг 1: «Владелец» / «Сотрудник» (только на этом компьютере);
 *   /login?as=owner     логин и пароль;
 *   /login?as=staff     плитки с именами; &u=ID — чей пароль или PIN (&by=password — пароль вместо PIN), &u=other — логин.
 * По сети (LocalAccess) — сразу логин и пароль, без плиток и имён. Выбор на экране прав не даёт: роль и права
 * берутся из базы после проверки пароля. «Сменить пользователя» и тайм-аут ведут сюда же.
 */
class AuthController
{
    public function showLogin(): void
    {
        if (Auth::check()) {
            header('Location: /dashboard');
            exit;
        }
        // Новая база без сотрудников — сначала владелец создаёт себе учётную запись (пароля по умолчанию нет).
        if (SetupController::isNeeded()) {
            header('Location: /setup');
            exit;
        }
        $local = LocalAccess::isThisComputer();
        $as = $local && in_array($_GET['as'] ?? '', ['owner', 'staff'], true) ? (string) $_GET['as'] : '';
        $people = $as === 'staff' ? StaffLogin::people() : [];
        $u = is_string($_GET['u'] ?? null) ? $_GET['u'] : '';
        $person = null;
        foreach ($people as $p) {
            // Один сотрудник — выбран сразу.
            if ((string) $p['id'] === $u || ($u === '' && count($people) === 1)) {
                $person = $p;
            }
        }
        View::render('auth/login', [
            'error'  => $_SESSION['login_error'] ?? null,
            'local'  => $local,
            'as'     => $as,
            'people' => $people,
            'person' => $person,
            'other'  => $as === 'staff' && ($u === 'other' || $people === []),
            'byPin'  => $person !== null && $person['has_pin'] && ($_GET['by'] ?? '') !== 'password',
        ], withLayout: false);
        unset($_SESSION['login_error']);
    }

    public function login(): void
    {
        Csrf::requireValid();

        $field = static fn (string $k): string => is_string($_POST[$k] ?? null) ? $_POST[$k] : '';
        $back = in_array($field('as'), ['owner', 'staff'], true) ? '/login?as=' . $field('as') : '/login';

        if ($field('user_id') !== '') {
            // Плитка с именем — только с этого компьютера: по сети номер сотрудника не принимается, счётчики не трогаем.
            $person = StaffLogin::find((int) $field('user_id'));
            $byPin = isset($_POST['pin']);
            if ($person === null) {
                [$ok, $error] = [false, t('auth.local_only')];
                $back = '/login';
            } else {
                [$ok, $error] = $byPin
                    ? Auth::attemptPin($person['id'], $field('pin'))
                    : Auth::attempt($person['username'], $field('password'));
                $back = '/login?as=staff&u=' . $person['id'] . ($byPin || !$person['has_pin'] ? '' : '&by=password');
            }
        } else {
            [$ok, $error] = Auth::attempt(trim($field('username')), $field('password'));
            $back .= $back === '/login?as=staff' ? '&u=other' : '';
        }

        if (!$ok) {
            $_SESSION['login_error'] = $error;
            header('Location: ' . $back);
            exit;
        }

        header('Location: /dashboard');
        exit;
    }

    public function logout(): void
    {
        // Выход — только POST с токеном: иначе любая чужая страница могла бы незаметно разлогинить
        // сотрудника (картинкой или ссылкой на /logout). Без верного токена выхода нет — просто на главную.
        $token = $_POST['_csrf'] ?? '';
        if (!Csrf::verify(is_string($token) ? $token : '')) {
            header('Location: /');
            exit;
        }

        Auth::logout();
        header('Location: /login');
        exit;
    }
}
