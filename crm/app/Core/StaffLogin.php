<?php

namespace App\Core;

/**
 * Вход сотрудника плиткой с именем и коротким PIN (этап 7.13, макет docs/mockups/stage7, экран 9).
 *
 * - Имена показываются только на этом компьютере (LocalAccess). Владельцев в списке нет: владелец всегда вводит логин
 *   и пароль. Логины в страницу не попадают — плитка шлёт номер сотрудника, и принимается он тоже только отсюда.
 * - PIN (4–6 цифр) задаёт владелец в «Сотрудники и права»; хранится bcrypt-хешем (users.pin_hash, миграция 019),
 *   в резервную копию не попадает. Владельцу PIN не разрешается — ни при сохранении, ни при входе (Auth::attemptPin).
 * - 5 ошибок подряд — PIN закрыт на 5 минут (паролем войти можно). 20 ошибок без единого верного входа — PIN закрыт,
 *   пока сотрудник не войдёт паролем или владелец не задаст новый: у PIN из 4 цифр всего 10 000 вариантов, и одних
 *   пауз по 5 минут против упорного подбора мало.
 */
final class StaffLogin
{
    public const PIN_MIN = 4;
    public const PIN_MAX = 6;
    /** Столько ошибок подряд — пауза. */
    public const PIN_TRIES = 5;
    public const PIN_LOCK_MINUTES = 5;
    /** Столько ошибок без верного входа — PIN закрыт до входа паролем. */
    public const PIN_TRIES_TOTAL = 20;

    /**
     * Сотрудники для плиток: активные, не владельцы. По сети — всегда пусто. Если сотрудники есть в разных филиалах,
     * тоже пусто: до входа неизвестно, чей это компьютер, а чужой филиал показывать нельзя — вход по логину.
     * @return array<int, array{id:int, full_name:string, username:string, role:string, has_pin:bool}>
     */
    public static function people(): array
    {
        if (!LocalAccess::isThisComputer()) {
            return [];
        }
        $rows = Database::connection()->query(
            "SELECT id, branch_id, full_name, username, role, pin_hash IS NOT NULL AS has_pin
             FROM users WHERE is_active = 1 AND role <> 'owner' ORDER BY full_name, id"
        )->fetchAll(\PDO::FETCH_ASSOC);
        if (count(array_unique(array_column($rows, 'branch_id'))) > 1) {
            return [];
        }
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'full_name' => (string) $r['full_name'], 'username' => (string) $r['username'],
            'role' => (string) $r['role'], 'has_pin' => (bool) $r['has_pin'],
        ], $rows);
    }

    /** Сотрудник с плитки; null — такого в списке нет (или запрос пришёл по сети). */
    public static function find(int $id): ?array
    {
        foreach (self::people() as $p) {
            if ($p['id'] === $id) {
                return $p;
            }
        }
        return null;
    }

    /** Ключ перевода ошибки или null, если PIN годится: 4–6 цифр, не «1111» и не подряд («1234», «4321»). */
    public static function pinError(string $pin): ?string
    {
        if (preg_match('/^[0-9]{' . self::PIN_MIN . ',' . self::PIN_MAX . '}$/D', $pin) !== 1) {
            return 'err.pin_format';
        }
        $digits = array_map('intval', str_split($pin));
        $steps = [];
        for ($i = 1, $n = count($digits); $i < $n; $i++) {
            $steps[$digits[$i] - $digits[$i - 1]] = true;
        }
        $only = count($steps) === 1 ? array_key_first($steps) : null;
        return in_array($only, [0, 1, -1], true) ? 'err.pin_simple' : null;
    }

    /** Задать PIN (или убрать: null) — только сотруднику, не владельцу. Счётчик ошибок обнуляется. */
    public static function setPin(int $userId, ?string $pin): void
    {
        Database::connection()->prepare(
            "UPDATE users SET pin_hash = :h, pin_failed = 0, pin_locked_until = NULL WHERE id = :id AND role <> 'owner'"
        )->execute(['h' => $pin === null ? null : password_hash($pin, PASSWORD_BCRYPT), 'id' => $userId]);
    }
}
