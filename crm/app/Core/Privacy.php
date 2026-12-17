<?php

namespace App\Core;

/**
 * Режим скрытности (этап 7.3, макет docs/mockups/stage7, экран 2): «подошёл покупатель — суммы и долги не видны».
 *
 * - Состояние — в сеансе на сервере, а не в браузере: перезагрузка и другая вкладка его не раскрывают.
 * - По умолчанию скрыто. Главная **всегда** открывается скрытой (решение владельца, выключателя нет): после входа,
 *   после смены пользователя (новый сеанс), после продажи и после автоскрытия.
 * - Скрытые суммы не попадают в HTML: страницы-«зоны» (главная, касса, отчёты, «Клиенты и долги») вызывают zone(),
 *   и тогда View::money() отдаёт «• • •», а списки должников и чеков заменяются панелью «Суммы и долги скрыты».
 *   Чек, договор, Z-отчёт, карточка клиента и окно платежа — не зоны: там суммы нужны для работы.
 * - Автоскрытие: через 1/2/5 минут без мыши и клавиатуры (по умолчанию 2) или никогда. Страница считает простой сама
 *   (assets/js/app.js) и прячет; сервер — страховка: запросов (и /session/ping) не было дольше срока — скрыто.
 * - «Показывать только по PIN владельца» (по умолчанию выкл.): тогда «Показать» без права hide.show_without_pin
 *   спрашивает пароль владельца (у владельца PIN нет — пароль целиком, см. пункт 7.13). Владелец не спрашивается.
 */
final class Privacy
{
    public const AUTOHIDE_CHOICES = [1, 2, 5, 0];   // минуты; 0 — никогда
    public const AUTOHIDE_DEFAULT = 2;
    /** Страница продлевает сеанс раз в минуту (app.js) — сервер даёт столько же сверху, чтобы не спрятать раньше страницы. */
    private const SERVER_GRACE = 75;
    private const PIN_MAX_TRIES = 5;
    private const PIN_LOCK_SECONDS = 300;

    private static bool $zone = false;

    /** Показаны ли сейчас суммы. Нет записи в сеансе — скрыто. */
    public static function shown(): bool
    {
        return !empty($_SESSION['amounts_shown']);
    }

    public static function hidden(): bool
    {
        return !self::shown();
    }

    public static function show(): void
    {
        $_SESSION['amounts_shown'] = true;
        $_SESSION['amounts_seen_at'] = time();
    }

    public static function hide(): void
    {
        unset($_SESSION['amounts_shown'], $_SESSION['amounts_seen_at']);
    }

    /**
     * Каждый запрос (Auth::start): если суммы показаны и запросов не было дольше срока автоскрытия — спрятать;
     * иначе отметить активность. Фоновый опрос (Auth::PASSIVE_PATHS) — не работа сотрудника, активность не продлевает.
     */
    public static function onRequest(string $path): void
    {
        if (!self::shown()) {
            return;
        }
        $minutes = self::autoHideMinutes();
        $seen = (int) ($_SESSION['amounts_seen_at'] ?? 0);
        if (self::isExpired($seen, time(), $minutes)) {
            self::hide();
            return;
        }
        if (!in_array($path, Auth::PASSIVE_PATHS, true)) {
            $_SESSION['amounts_seen_at'] = time();
        }
    }

    /** Чистая функция для тестов: истёк ли срок автоскрытия. */
    public static function isExpired(int $seenAt, int $now, int $minutes): bool
    {
        return $minutes > 0 && ($now - $seenAt) > $minutes * 60 + self::SERVER_GRACE;
    }

    /** Эта страница — «зона» скрытия (главная, касса, отчёты, «Клиенты и долги»). */
    public static function zone(): void
    {
        self::$zone = true;
    }

    /** Эта страница — «зона» (для каркаса: автоскрытие перезагружает только такие страницы). */
    public static function isZone(): bool
    {
        return self::$zone;
    }

    /** Прятать суммы на этой странице прямо сейчас. */
    public static function masked(): bool
    {
        return self::$zone && self::hidden();
    }

    /** Для тестов: сбросить отметку зоны между «страницами» в одном процессе. */
    public static function resetZone(): void
    {
        self::$zone = false;
    }

    public static function autoHideMinutes(): int
    {
        try {
            $v = Settings::get('privacy_autohide_minutes');
        } catch (\Throwable) {
            $v = null;
        }
        return self::normalizeAutoHide($v);
    }

    public static function normalizeAutoHide(mixed $v): int
    {
        if ($v === null || $v === '' || !is_numeric($v)) {
            return self::AUTOHIDE_DEFAULT;
        }
        $v = (int) $v;
        return in_array($v, self::AUTOHIDE_CHOICES, true) ? $v : self::AUTOHIDE_DEFAULT;
    }

    /** Настройка «показывать только по PIN владельца» (по умолчанию выключена). */
    public static function pinRequired(): bool
    {
        try {
            return Settings::get('privacy_require_pin') === '1';
        } catch (\Throwable) {
            return false;
        }
    }

    /** Нужно ли этому сотруднику подтверждение владельца, чтобы показать суммы. */
    public static function needsPin(): bool
    {
        return self::pinRequired() && !Auth::can('hide.show_without_pin');
    }

    /** Сколько секунд ещё нельзя пробовать пароль владельца (после 5 ошибок подряд — 5 минут). */
    public static function pinLockedFor(): int
    {
        $until = (int) ($_SESSION['privacy_pin_lock'] ?? 0);
        return max(0, $until - time());
    }

    /**
     * Проверка пароля любого активного владельца своего филиала. Ошибки считаются в сеансе: 5 подряд — пауза 5 минут.
     */
    public static function checkOwnerPin(string $pin): bool
    {
        if ($pin === '' || self::pinLockedFor() > 0) {
            return false;
        }
        $stmt = Database::connection()->prepare(
            "SELECT password_hash FROM users WHERE role = 'owner' AND is_active = 1 AND branch_id = :b"
        );
        $stmt->execute(['b' => (int) Auth::branchId()]);
        foreach ($stmt->fetchAll() as $row) {
            if (password_verify($pin, (string) $row['password_hash'])) {
                unset($_SESSION['privacy_pin_fails'], $_SESSION['privacy_pin_lock']);
                return true;
            }
        }
        $fails = (int) ($_SESSION['privacy_pin_fails'] ?? 0) + 1;
        $_SESSION['privacy_pin_fails'] = $fails;
        if ($fails >= self::PIN_MAX_TRIES) {
            $_SESSION['privacy_pin_lock'] = time() + self::PIN_LOCK_SECONDS;
            $_SESSION['privacy_pin_fails'] = 0;
        }
        return false;
    }

    /** Заглушка вместо суммы — «• • •» с замком; сама сумма в HTML не попадает. */
    public static function maskHtml(): string
    {
        return '<span class="ui-mask">' . Icon::svg('lock') . '<span aria-hidden="true">• • • • • •</span><span class="sr-only">' . View::e(I18n::t('privacy.hidden')) . '</span></span>';
    }
}
