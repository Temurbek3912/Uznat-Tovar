<?php

namespace App\Core;

/**
 * Права сотрудников (этап 7.8, решение владельца: права выдаёт владелец, у каждого сотрудника свои).
 *
 * Как решается «можно ли»:
 *   1. владелец → всегда да (кроме неизвестного права — опечатка не должна открывать доступ);
 *   2. право из списка «только владелец» → сотруднику всегда нет, даже если в базе записано иначе;
 *   3. у сотрудника есть своё отличие (таблица user_permissions) → оно;
 *   4. иначе — готовый набор его роли (кассир / менеджер).
 * Неизвестное право и неизвестная роль — запрещено.
 *
 * Сервер (Auth::requirePermission), меню и вкладки (App\Core\Nav) и шаблоны спрашивают только через Auth::can().
 */
final class Permissions
{
    /**
     * Права, которые владелец выдаёт сотрудникам: группа => право => роли, у которых оно есть по умолчанию.
     * Порядок — как на экране «Сотрудники» (макет 15).
     */
    public const GRANTABLE = [
        'sales' => [
            'sales.create'         => ['cashier', 'manager'], // продавать, принимать платежи по долгам
            'sales.change_price'   => ['manager'],            // цена не из карточки, скидка (решение владельца: кассир — нет)
            'sales.exceed_limit'   => ['manager'],            // продажа в долг сверх лимита клиента
            'returns.manage'       => ['manager'],            // возвраты и их история
        ],
        'goods' => [
            'products.receive'     => ['manager'],            // приход товара
            'stock.move'           => ['manager'],            // перемещать между магазином и складом
            'products.view_cost'   => ['manager'],            // видеть цену закупки
            'labels.print'         => ['cashier', 'manager'], // печатать наклейки со штрихкодом
            'products.manage'      => ['manager'],            // создавать и менять товары и категории
        ],
        'clients' => [
            'clients.create'       => ['cashier', 'manager'], // добавлять и менять клиентов, фото
            'clients.delete'       => ['manager'],
            'clients.credit_limit' => ['manager'],            // лимит долга клиента
            'debts.mass_remind'    => ['manager'],            // напоминать должникам в Telegram (всем сразу)
            'clients.broadcast'    => ['manager'],            // рассылка «новое поступление» / «акция»
        ],
        'cash' => [
            'cash.shift'           => ['cashier', 'manager'], // открыть и закрыть смену, внести в кассу
            'cash.pay_out'         => ['manager'],            // выдать из кассы (расход, инкассация, переплата)
            'cash.history'         => ['manager'],            // история смен и чужие Z-отчёты
            'reports.view'         => ['manager'],            // отчёты и прибыль
            'hide.show_without_pin' => [],                    // открыть скрытые суммы без пароля владельца (этап 7.3)
        ],
    ];

    /** Только владелец — выдать нельзя никому (даже прямым POST). Название и логотип магазина — под settings.manage. */
    public const OWNER_ONLY = [
        'staff.manage',            // сотрудники и их права, пароли
        'settings.manage',         // Telegram, облачная папка, магазин и логотип
        'backup.download',
        'backup.restore',          // восстановление из файла (с паролем и страховочной копией)
        'activity.view',           // журнал действий
        'clients.telegram_reset',  // перевыпустить ссылку клиента на бот
        'support.report',          // собрать отчёт для поддержки (журналы и версии, без секретов)
    ];

    /** Роли сотрудников с готовыми наборами. */
    public const STAFF_ROLES = ['cashier', 'manager'];

    /**
     * Можно ли. $overrides — отличия этого сотрудника от набора роли: право => true/false.
     * Чистая функция — для тестов и для бота сотрудников.
     *
     * @param array<string, bool> $overrides
     */
    public static function allows(?string $role, string $ability, array $overrides = []): bool
    {
        if ($role === null || !self::isKnown($ability)) {
            return false;
        }
        if ($role === 'owner') {
            return true;
        }
        if (!in_array($role, self::STAFF_ROLES, true) || in_array($ability, self::OWNER_ONLY, true)) {
            return false;
        }
        if (array_key_exists($ability, $overrides)) {
            return (bool) $overrides[$ability];
        }
        return self::inPreset($role, $ability);
    }

    /** Есть ли право в готовом наборе роли (без отличий). */
    public static function inPreset(string $role, string $ability): bool
    {
        foreach (self::GRANTABLE as $group) {
            if (isset($group[$ability])) {
                return in_array($role, $group[$ability], true);
            }
        }
        return false;
    }

    public static function isKnown(string $ability): bool
    {
        return self::isGrantable($ability) || in_array($ability, self::OWNER_ONLY, true);
    }

    public static function isGrantable(string $ability): bool
    {
        return in_array($ability, self::grantable(), true);
    }

    /** @return list<string> все права, которые можно выдать, по порядку экрана */
    public static function grantable(): array
    {
        return array_merge(...array_map('array_keys', array_values(self::GRANTABLE)));
    }

    /** @return list<string> права роли по умолчанию */
    public static function preset(string $role): array
    {
        return array_values(array_filter(self::grantable(), fn (string $ab) => self::inPreset($role, $ab)));
    }

    /**
     * Отличия от набора роли, которые надо записать, чтобы у сотрудника были ровно $wanted.
     * Права «только владелец» и неизвестные отбрасываются.
     *
     * @param list<string> $wanted
     * @return array<string, bool>
     */
    public static function diff(string $role, array $wanted): array
    {
        $out = [];
        foreach (self::grantable() as $ab) {
            $want = in_array($ab, $wanted, true);
            if ($want !== self::inPreset($role, $ab)) {
                $out[$ab] = $want;
            }
        }
        return $out;
    }

    /**
     * Отличия сотрудника из базы (только права, которые можно выдать).
     * @return array<string, bool>
     */
    public static function overridesFor(int $userId): array
    {
        try {
            $stmt = Database::connection()->prepare('SELECT ability, allowed FROM user_permissions WHERE user_id = :id');
            $stmt->execute(['id' => $userId]);
        } catch (\PDOException) {
            return []; // база ещё без миграции 016 — права как у роли
        }
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            if (self::isGrantable((string) $row['ability'])) {
                $out[(string) $row['ability']] = (int) $row['allowed'] === 1;
            }
        }
        return $out;
    }

    /** Права сотрудника по данным из базы — для бота сотрудников, где нет сеанса. */
    public static function allowsUser(?int $userId, ?string $role, string $ability): bool
    {
        return self::allows($role, $ability, $userId ? self::overridesFor($userId) : []);
    }

    /** @return list<string> какие права есть у сотрудника (по порядку экрана) */
    public static function effective(string $role, array $overrides): array
    {
        return array_values(array_filter(self::grantable(), fn (string $ab) => self::allows($role, $ab, $overrides)));
    }

    /**
     * Записать права сотрудника: роль-набор и ровно эти права ($wanted). В базу — только отличия от набора;
     * права «только владелец» и неизвестные отбрасываются. Владельца ограничить нельзя (исключение).
     *
     * @param list<string> $wanted
     * @return list<string> что изменилось — для журнала: «role=cashier→manager», «+returns.manage», «-sales.create»
     */
    public static function saveFor(int $userId, string $role, array $wanted): array
    {
        if (!in_array($role, self::STAFF_ROLES, true)) {
            throw new \InvalidArgumentException('Unknown permission preset: ' . $role);
        }
        $db = Database::connection();
        $stmt = $db->prepare('SELECT role FROM users WHERE id = :id');
        $stmt->execute(['id' => $userId]);
        $oldRole = $stmt->fetchColumn();
        if ($oldRole === false || $oldRole === 'owner') {
            throw new \InvalidArgumentException('Owner permissions cannot be changed');
        }
        $oldRole = (string) $oldRole;
        $old = self::effective($oldRole, self::overridesFor($userId));
        $diff = self::diff($role, array_values(array_filter($wanted, fn ($ab) => is_string($ab) && self::isGrantable($ab))));

        $db->beginTransaction();
        try {
            if ($role !== $oldRole) {
                $db->prepare('UPDATE users SET role = :r WHERE id = :id')->execute(['r' => $role, 'id' => $userId]);
            }
            $db->prepare('DELETE FROM user_permissions WHERE user_id = :id')->execute(['id' => $userId]);
            $ins = $db->prepare('INSERT INTO user_permissions (user_id, ability, allowed) VALUES (:id, :ab, :al)');
            foreach ($diff as $ab => $allowed) {
                $ins->execute(['id' => $userId, 'ab' => $ab, 'al' => $allowed ? 1 : 0]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }

        $new = self::effective($role, $diff);
        $changes = $role !== $oldRole ? ["role={$oldRole}→{$role}"] : [];
        foreach (array_diff($new, $old) as $ab) {
            $changes[] = '+' . $ab;
        }
        foreach (array_diff($old, $new) as $ab) {
            $changes[] = '-' . $ab;
        }
        return $changes;
    }
}
