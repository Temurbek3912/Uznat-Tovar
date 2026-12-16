<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Устройства, которые открывают программу по сети магазина (этап 7.14): заявки, ключи, «Разрешить / Отключить».
 *
 * Путь ключа: новое устройство получает временный ключ ожидания (в базе — только его sha256) и четыре цифры, которые
 * видны и на нём, и у владельца. Владелец сверил цифры и разрешил → устройство один раз меняет временный ключ на
 * постоянный (claim). Временный ключ после этого не действует: даже если его подсмотрели или подсунули заранее,
 * войти с ним нельзя.
 */
final class Devices
{
    /** Заявка живёт столько минут; потом её надо отправить снова. */
    public const PENDING_MINUTES = 30;
    /** После отказа или отключения новую заявку с этого устройства (и нового устройства с того же адреса) не берём. */
    public const COOLDOWN_MINUTES = 10;
    /** Заявок всего и с одного адреса: соседи по Wi-Fi не завалят владельца окнами. */
    public const MAX_PENDING = 10;
    public const MAX_PENDING_PER_IP = 3;
    public const NAME_MAX = 40;

    /** Строка ещё действует: заявка не просрочена, разрешение получено (или его ещё можно получить — сутки). */
    private const ALIVE = "((claimed = 1 AND status <> 'pending')
        OR (status = 'pending' AND requested_at > NOW() - INTERVAL " . self::PENDING_MINUTES . " MINUTE)
        OR (claimed = 0 AND status <> 'pending' AND decided_at > NOW() - INTERVAL 1 DAY))";

    public static function newKey(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** sha256 от ключа; не похоже на наш ключ — null (в базу не идём). */
    public static function hash(mixed $key): ?string
    {
        return is_string($key) && preg_match('/^[a-f0-9]{64}$/D', $key) === 1 ? hash('sha256', $key) : null;
    }

    /** Устройство по ключу из cookie. Просроченная заявка и неполученное за сутки разрешение — как будто их нет. */
    public static function byKey(mixed $key): ?array
    {
        $hash = self::hash($key);
        if ($hash === null) {
            return null;
        }
        $stmt = Database::connection()->prepare(
            'SELECT *, COALESCE(decided_at > NOW() - INTERVAL ' . self::COOLDOWN_MINUTES . ' MINUTE, 0) AS cooling
             FROM devices WHERE key_hash = :h AND ' . self::ALIVE
        );
        $stmt->execute(['h' => $hash]);
        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /** С этого адреса недавно отказали новому устройству — новую заявку не берём (иначе отказ обходится очисткой cookie). */
    public static function ipCooling(string $ip): bool
    {
        $stmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM devices WHERE ip_address = :ip AND status = 'blocked' AND claimed = 0
             AND decided_at > NOW() - INTERVAL " . self::COOLDOWN_MINUTES . ' MINUTE'
        );
        $stmt->execute(['ip' => $ip]);
        return (int) $stmt->fetchColumn() > 0;
    }

    /**
     * Новая заявка.
     * @return array{key:string, device:array}|null null — заявок слишком много
     */
    public static function request(string $ip, string $userAgent): ?array
    {
        $db = Database::connection();
        $db->exec('DELETE FROM devices WHERE NOT ' . self::ALIVE);
        if (!self::roomFor($ip)) {
            return null;
        }
        [$kind, $name] = self::describe($userAgent);
        $key = self::newKey();
        $db->prepare('INSERT INTO devices (name, kind, key_hash, code, ip_address) VALUES (:n, :k, :h, :c, :ip)')
           ->execute(['n' => $name, 'k' => $kind, 'h' => self::hash($key), 'c' => self::newCode(), 'ip' => $ip]);
        return ['key' => $key, 'device' => (array) self::byKey($key)];
    }

    /**
     * Отключённое устройство просит доступ снова: та же строка, но новые цифры и новый временный ключ (старый больше
     * ничего не значит).
     * @return string|null новый ключ; null — рано или заявок слишком много
     */
    public static function requestAgain(array $device, string $ip): ?string
    {
        if ($device['status'] !== 'blocked' || (int) $device['cooling'] === 1 || !self::roomFor($ip)) {
            return null;
        }
        $key = self::newKey();
        $stmt = Database::connection()->prepare(
            "UPDATE devices SET status = 'pending', claimed = 0, key_hash = :h, code = :c, ip_address = :ip,
                    requested_at = NOW(), decided_at = NULL WHERE id = :id AND status = 'blocked' AND key_hash = :old"
        );
        $stmt->execute(['h' => self::hash($key), 'c' => self::newCode(), 'ip' => $ip, 'id' => $device['id'], 'old' => $device['key_hash']]);
        return $stmt->rowCount() === 1 ? $key : null;
    }

    private static function roomFor(string $ip): bool
    {
        $stmt = Database::connection()->prepare(
            "SELECT COUNT(*) AS total, COALESCE(SUM(ip_address = :ip), 0) AS mine FROM devices WHERE status = 'pending' AND " . self::ALIVE
        );
        $stmt->execute(['ip' => $ip]);
        $n = $stmt->fetch(\PDO::FETCH_ASSOC);
        return (int) $n['total'] < self::MAX_PENDING && (int) $n['mine'] < self::MAX_PENDING_PER_IP;
    }

    /** Четыре цифры для сверки; среди ждущих заявок не повторяются. */
    private static function newCode(): string
    {
        $used = Database::connection()->query("SELECT code FROM devices WHERE status = 'pending'")->fetchAll(\PDO::FETCH_COLUMN);
        do {
            $code = (string) random_int(1000, 9999);
        } while (in_array($code, $used, true));
        return $code;
    }

    /**
     * Разрешённое устройство меняет временный ключ на постоянный. Срабатывает один раз: второй запрос с тем же
     * временным ключом (или с подсмотренным) получит null.
     */
    public static function claim(array $device): ?string
    {
        $key = self::newKey();
        $stmt = Database::connection()->prepare(
            "UPDATE devices SET key_hash = :h, claimed = 1, last_seen_at = NOW()
             WHERE id = :id AND key_hash = :old AND status = 'allowed' AND claimed = 0"
        );
        $stmt->execute(['h' => self::hash($key), 'id' => $device['id'], 'old' => $device['key_hash']]);
        return $stmt->rowCount() === 1 ? $key : null;
    }

    /** Отметить, что устройством пользуются (не чаще раза в минуту). */
    public static function touch(int $id, string $ip): void
    {
        Database::connection()->prepare(
            'UPDATE devices SET last_seen_at = NOW(), ip_address = :ip
             WHERE id = :id AND (last_seen_at IS NULL OR last_seen_at < NOW() - INTERVAL 1 MINUTE)'
        )->execute(['ip' => $ip, 'id' => $id]);
    }

    /** «Разрешить»: только пока цифры те же, что видел владелец (заявку могли отправить заново), и она не просрочена. */
    public static function allow(int $id, string $code): bool
    {
        $stmt = Database::connection()->prepare(
            "UPDATE devices SET status = 'allowed', decided_at = NOW()
             WHERE id = :id AND code = :c AND status IN ('pending', 'blocked') AND " . self::ALIVE
        );
        $stmt->execute(['id' => $id, 'c' => $code]);
        return $stmt->rowCount() === 1;
    }

    /** «Отклонить» заявку или «Отключить» работавшее устройство: доступа нет со следующего же запроса. */
    public static function block(int $id): bool
    {
        $stmt = Database::connection()->prepare("UPDATE devices SET status = 'blocked', decided_at = NOW() WHERE id = :id AND status <> 'blocked'");
        $stmt->execute(['id' => $id]);
        return $stmt->rowCount() === 1;
    }

    /** Убрать отключённое из списка. Ключ перестаёт существовать — для программы это снова незнакомое устройство. */
    public static function delete(int $id): bool
    {
        $stmt = Database::connection()->prepare("DELETE FROM devices WHERE id = :id AND status = 'blocked'");
        $stmt->execute(['id' => $id]);
        return $stmt->rowCount() === 1;
    }

    public static function rename(int $id, string $name): bool
    {
        $name = self::cleanName($name);
        if ($name === '' || self::find($id) === null) {
            return false;
        }
        Database::connection()->prepare('UPDATE devices SET name = :n WHERE id = :id')->execute(['n' => $name, 'id' => $id]);
        return true;
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::connection()->prepare('SELECT * FROM devices WHERE id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /** Все устройства для «Настроек»: сначала заявки, потом работающие, потом отключённые. Ключей здесь нет. */
    public static function all(): array
    {
        return Database::connection()->query(
            'SELECT id, name, kind, status, claimed, code, ip_address, requested_at, decided_at, last_seen_at FROM devices
             WHERE ' . self::ALIVE . " ORDER BY FIELD(status, 'pending', 'allowed', 'blocked'), id DESC"
        )->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** @return list<array{id:int,name:string,code:string}> заявки для окна «Новый телефон просит доступ» */
    public static function pending(): array
    {
        $rows = Database::connection()->query(
            "SELECT id, name, code FROM devices WHERE status = 'pending' AND " . self::ALIVE . ' ORDER BY id'
        )->fetchAll(\PDO::FETCH_ASSOC);
        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name'], 'code' => (string) $r['code']], $rows);
    }

    private static function cleanName(string $name): string
    {
        $name = (string) preg_replace('/[\p{C}<>]+/u', ' ', mb_scrub($name, 'UTF-8'));
        return trim(mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, self::NAME_MAX));
    }

    /**
     * Понятное имя по User-Agent: «iPhone», «Android · SM-A515F», «Windows · Edge». Это только подпись: её присылает
     * само устройство, поэтому владелец сверяет не имя, а четыре цифры.
     * @return array{0:string,1:string} phone или computer и имя; имя пустое — «Неизвестное устройство»
     */
    public static function describe(string $ua): array
    {
        if (preg_match('/iPhone|iPad/', $ua, $m)) {
            return ['phone', $m[0]];
        }
        if (stripos($ua, 'Android') !== false) {
            // Новые Chrome вместо модели пишут «K» — тогда просто «Android».
            $model = preg_match('/Android [\d.]+; ([^;)]+)/', $ua, $m) ? trim((string) preg_replace('~ Build/.*$~', '', $m[1])) : '';
            return ['phone', self::cleanName('Android' . (strlen($model) > 1 ? ' · ' . $model : ''))];
        }
        $os = match (true) {
            str_contains($ua, 'Windows')   => 'Windows',
            str_contains($ua, 'Macintosh') => 'Mac',
            str_contains($ua, 'Linux')     => 'Linux',
            default                        => '',
        };
        $browser = match (true) {
            str_contains($ua, 'Edg/')     => 'Edge',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/')  => 'Chrome',
            str_contains($ua, 'Safari/')  => 'Safari',
            default                       => '',
        };
        return ['computer', implode(' · ', array_filter([$os, $browser]))];
    }
}
