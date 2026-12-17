<?php

namespace App\Core;

/**
 * Одноразовый ключ денежной формы: защита от повторной отправки на сервере.
 *
 * В браузере кнопка блокируется после первого нажатия (assets/js/app.js), но этого мало: та же форма может
 * уйти дважды при повторе запроса после обрыва сети, «Назад» + повторная отправка, двойном Enter до загрузки
 * скрипта. Без проверки на сервере платёж, продажа или возврат записывались два раза (найдено аудитом 5.4).
 *
 * Как работает: в форму кладётся случайный ключ `_once`. После успешной операции сервер запоминает в сеансе
 * ключ → (отпечаток полей формы, куда перенаправили). Тот же ключ с теми же полями ещё раз — операция не
 * повторяется, сотрудник попадает туда же, куда после первой. Встроенный обработчик сеансов PHP (файлы)
 * блокирует сеанс на всё время запроса, поэтому два одновременных запроса одного сотрудника идут по очереди,
 * и второй уже видит ключ первого.
 *
 * Тот же ключ, но другие поля (страницу вернули кнопкой «Назад» и провели ДРУГОЙ платёж) — это новая
 * операция, она проводится. Нет ключа (старая открытая вкладка, скрипт) — проверки нет, как раньше.
 */
final class FormOnce
{
    private const SESSION_KEY = 'form_once';
    private const REFUSED_KEY = 'form_refused';
    private const KEEP = 50;

    public static function field(): string
    {
        return '<input type="hidden" name="_once" value="' . bin2hex(random_bytes(16)) . '">';
    }

    /** Если эта форма уже проведена — куда перенаправить (операцию не повторять); иначе null. */
    public static function replayed(): ?string
    {
        $token = self::token();
        if ($token === null) {
            return null;
        }
        $seen = $_SESSION[self::SESSION_KEY][$token] ?? null;
        if (!is_array($seen) || ($seen['sig'] ?? '') !== self::signature()) {
            return null;
        }
        return (string) $seen['to'];
    }

    /** Запомнить успешно проведённую форму и адрес, куда после неё перенаправили. */
    public static function remember(string $location): void
    {
        $token = self::token();
        if ($token === null) {
            return;
        }
        $list = is_array($_SESSION[self::SESSION_KEY] ?? null) ? $_SESSION[self::SESSION_KEY] : [];
        unset($list[$token]);
        $list[$token] = ['sig' => self::signature(), 'to' => $location];
        $_SESSION[self::SESSION_KEY] = array_slice($list, -self::KEEP, null, true);
        // Сначала отказали, а потом та же форма прошла — это уже не отказ.
        $_SESSION[self::REFUSED_KEY] = array_values(array_diff(self::refused(), [$token]));
    }

    /**
     * Повтор уже проведённой формы: сообщение и перенаправление туда же, куда после первой отправки.
     * Ничего не делает, если форма новая.
     */
    public static function redirectIfReplayed(): void
    {
        $to = self::replayed();
        if ($to === null) {
            return;
        }
        $_SESSION['flash_success'] = I18n::t('flash.already_done');
        header('Location: ' . $to);
        exit;
    }

    /**
     * Форма отправлена, но до дела не дошло: сеанс закончился, вошёл другой, нет права, устарел токен (этап 7.13).
     * По этому ключу «Продать» вернёт корзину её хозяину. Проведённая форма (повтор) отказом не считается.
     * Ключи случайные, ничего о человеке не говорят — поэтому переживают смену пользователя (Auth::clearSession).
     */
    public static function refuse(): void
    {
        $token = self::token();
        if ($token === null || isset($_SESSION[self::SESSION_KEY][$token])) {
            return;
        }
        $_SESSION[self::REFUSED_KEY] = array_slice(array_values(array_unique([...self::refused(), $token])), -10);
    }

    /** @return string[] ключи форм, в которых отказано (не больше 10 последних) */
    public static function refused(): array
    {
        return is_array($_SESSION[self::REFUSED_KEY] ?? null) ? $_SESSION[self::REFUSED_KEY] : [];
    }

    private static function token(): ?string
    {
        $t = $_POST['_once'] ?? '';
        return is_string($t) && preg_match('/^[a-f0-9]{32}$/', $t) ? $t : null;
    }

    /** Отпечаток операции: адрес + поля формы (кроме служебных токенов). */
    private static function signature(): string
    {
        $fields = $_POST;
        unset($fields['_csrf'], $fields['_once']);
        ksort($fields);
        $path = (string) (parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?? '');
        return hash('sha256', $path . "\n" . json_encode($fields, JSON_UNESCAPED_UNICODE));
    }
}
