<?php

namespace App\Services;

use PDO;

/**
 * Резервная копия данных и восстановление из неё.
 *
 * Формат 2 (с этапа 2): обычный SQL-файл с INSERT-строками, но БЕЗ секретов:
 *  - у сотрудников нет хешей паролей и ключей привязки к боту (password_hash, telegram_key не выгружаются);
 *  - нет токенов Telegram-ботов и прочих настроек, привязанных к этому компьютеру (LOCAL_SETTINGS).
 * Поэтому файл можно спокойно держать в облачной папке. В шапке — номер формата и версия схемы
 * (последняя применённая миграция): восстанавливать можно только в программу той же версии.
 *
 * Восстановление НЕ выполняет SQL из файла. Файл разбирается строгим парсером: допускаются только
 * комментарии, SET FOREIGN_KEY_CHECKS и строки INSERT INTO `таблица` (колонки) VALUES ('…', NULL, …);
 * для таблиц и колонок, которые есть в текущей базе. Всё остальное (DROP, UPDATE, лишний текст) — ошибка,
 * и база не трогается. Сама замена данных — в одной транзакции: либо всё, либо ничего.
 *
 * Что происходит с секретами при восстановлении:
 *  - сотрудник, который есть и в файле, и в текущей базе (по логину), сохраняет свой текущий пароль и PIN;
 *  - сотрудник только из файла получает «пустой» пароль, войти не сможет, пока владелец не задаст новый
 *    (их список возвращается в отчёте);
 *  - текущий владелец, если его нет в файле, добавляется — иначе после восстановления никто не смог бы войти;
 *  - токены ботов, папка облачной копии и прочие LOCAL_SETTINGS остаются текущими.
 */
final class BackupService
{
    public const FORMAT = 2;

    /**
     * Таблицы, которые не выгружаются и не заменяются. devices (этап 7.14) — ключи телефонов этого компьютера: старая
     * или чужая копия не должна вернуть доступ отключённому устройству.
     */
    private const SKIP_TABLES = ['schema_migrations', 'devices'];

    /** Колонки-секреты: в файл не попадают. */
    private const SECRET_COLUMNS = ['users' => ['password_hash', 'telegram_key', ...self::PIN_COLUMNS]];

    /** PIN сотрудника (этап 7.13): хеш и счётчики ошибок — как пароль, в файл не попадают и остаются текущими по логину. */
    private const PIN_COLUMNS = ['pin_hash', 'pin_failed', 'pin_locked_until'];

    /** Настройки этого компьютера/секреты: не выгружаются, при восстановлении остаются текущими. */
    public const LOCAL_SETTINGS = [
        'telegram_client_bot_token', 'telegram_staff_bot_token',
        'telegram_client_update_offset', 'telegram_staff_update_offset',
        'backup_cloud_folder', 'backup_cloud_last_at',
        'lan_enabled',   // доступ по сети включают на каждом компьютере отдельно (этап 7.14)
    ];

    /** Хеш, с которым войти нельзя: password_verify() для него всегда false. */
    public const NO_PASSWORD_HASH = '!restored-without-password';

    public function __construct(private PDO $db)
    {
    }

    /** Последняя применённая миграция — «версия схемы». */
    public function schemaVersion(): string
    {
        try {
            $v = $this->db->query('SELECT MAX(version) FROM schema_migrations')->fetchColumn();
            return $v ? (string) $v : 'none';
        } catch (\Throwable) {
            return 'none';
        }
    }

    /** @return string[] таблицы с данными, которые входят в копию */
    public function tables(): array
    {
        $tables = $this->db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        $tables = array_values(array_diff(array_map('strval', $tables), self::SKIP_TABLES));
        sort($tables);
        return $tables;
    }

    /** @return string[] */
    private function columns(string $table): array
    {
        $stmt = $this->db->prepare(
            'SELECT COLUMN_NAME FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t ORDER BY ORDINAL_POSITION'
        );
        $stmt->execute(['t' => $table]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Размер данных в базе (байты) — для «Состояния системы» вместо генерации полного дампа. */
    public function databaseSize(): int
    {
        return (int) $this->db->query(
            'SELECT COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()'
        )->fetchColumn();
    }

    /** Полная копия данных без секретов. $comment — человекочитаемая строка в шапке (на языке интерфейса). */
    public function export(string $comment = ''): string
    {
        $out = [
            '-- ShopBase backup',
            '-- qarz-backup-format: ' . self::FORMAT,
            '-- qarz-schema: ' . $this->schemaVersion(),
            '-- created: ' . date('Y-m-d H:i:s'),
            '-- secrets: excluded (users.password_hash, telegram tokens)',
        ];
        if ($comment !== '') {
            foreach (preg_split('/\R/u', $comment) as $line) {
                $out[] = '-- ' . $line;
            }
        }
        $out[] = 'SET FOREIGN_KEY_CHECKS = 0;';
        $out[] = '';

        foreach ($this->tables() as $table) {
            $columns = array_values(array_diff($this->columns($table), self::SECRET_COLUMNS[$table] ?? []));
            if (!$columns) {
                continue;
            }
            $colSql = implode(', ', array_map(fn($c) => "`{$c}`", $columns));
            $where = $table === 'app_settings'
                ? ' WHERE setting_key NOT IN (' . implode(', ', array_map(fn($k) => $this->db->quote($k), self::LOCAL_SETTINGS)) . ')'
                : '';
            $order = in_array('id', $columns, true) ? ' ORDER BY `id`' : '';
            $stmt = $this->db->query("SELECT {$colSql} FROM `{$table}`{$where}{$order}");

            $first = true;
            while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
                if ($first) {
                    $out[] = "-- table: {$table}";
                    $first = false;
                }
                $values = array_map(fn($v) => $v === null ? 'NULL' : $this->db->quote((string) $v), $row);
                $out[] = "INSERT INTO `{$table}` ({$colSql}) VALUES (" . implode(', ', $values) . ');';
            }
            if (!$first) {
                $out[] = '';
            }
        }
        $out[] = 'SET FOREIGN_KEY_CHECKS = 1;';
        $out[] = '';

        return implode("\n", $out);
    }

    /**
     * Строгий разбор файла копии.
     * @return array{meta: array<string,string>, tables: array<string, array{columns: string[], rows: array<int, array<int, ?string>>}>}
     * @throws FinanceException backup.* — ключ перевода с причиной
     */
    public static function parse(string $content): array
    {
        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            $content = substr($content, 3);
        }
        $meta = [];
        $tables = [];
        $lines = preg_split('/\r\n|\n|\r/', $content);
        foreach ($lines as $i => $line) {
            $n = $i + 1;
            $trim = trim($line);
            if ($trim === '') {
                continue;
            }
            if (str_starts_with($trim, '--')) {
                if (preg_match('/^--\s*(qarz-[a-z-]+):\s*(.+)$/', $trim, $m)) {
                    $meta[$m[1]] = trim($m[2]);
                }
                continue;
            }
            if (preg_match('/^SET FOREIGN_KEY_CHECKS\s*=\s*[01];$/i', $trim)) {
                continue;
            }
            if (!preg_match('/^INSERT INTO `([a-z0-9_]+)` \(([^)]*)\) VALUES \((.*)\);$/s', $trim, $m)) {
                throw new FinanceException('backup.bad_line', ['line' => $n]);
            }
            [$all, $table, $colList, $valueList] = $m;
            $columns = [];
            foreach (explode(',', $colList) as $c) {
                if (!preg_match('/^\s*`([a-z0-9_]+)`\s*$/', $c, $cm)) {
                    throw new FinanceException('backup.bad_line', ['line' => $n]);
                }
                $columns[] = $cm[1];
            }
            $values = self::parseValues($valueList);
            if ($values === null || count($values) !== count($columns)) {
                throw new FinanceException('backup.bad_line', ['line' => $n]);
            }
            if (!isset($tables[$table])) {
                $tables[$table] = ['columns' => $columns, 'rows' => []];
            } elseif ($tables[$table]['columns'] !== $columns) {
                throw new FinanceException('backup.bad_line', ['line' => $n]);
            }
            $tables[$table]['rows'][] = $values;
        }

        return ['meta' => $meta, 'tables' => $tables];
    }

    /**
     * Значения внутри VALUES (…): только NULL и строки в одинарных кавычках с экранированием MySQL
     * (\0 \n \r \\ \' \" \Z). @return array<int, ?string>|null null — ошибка разбора
     */
    private static function parseValues(string $s): ?array
    {
        $values = [];
        $len = strlen($s);
        $i = 0;
        while (true) {
            if (substr_compare($s, 'NULL', $i, 4) === 0) {
                $values[] = null;
                $i += 4;
            } elseif ($i < $len && $s[$i] === "'") {
                $i++;
                $buf = '';
                $closed = false;
                while ($i < $len) {
                    $ch = $s[$i];
                    if ($ch === '\\') {
                        if ($i + 1 >= $len) {
                            return null;
                        }
                        $next = $s[$i + 1];
                        $buf .= match ($next) {
                            '0' => "\0", 'n' => "\n", 'r' => "\r", 'Z' => "\x1a", 't' => "\t", 'b' => "\x08",
                            default => $next,   // \\ \' \" и прочие — сам символ
                        };
                        $i += 2;
                    } elseif ($ch === "'") {
                        // Удвоенная кавычка внутри строки — это сама кавычка.
                        if ($i + 1 < $len && $s[$i + 1] === "'") {
                            $buf .= "'";
                            $i += 2;
                            continue;
                        }
                        $i++;
                        $closed = true;
                        break;
                    } else {
                        $buf .= $ch;
                        $i++;
                    }
                }
                if (!$closed) {
                    return null;
                }
                $values[] = $buf;
            } else {
                return null;
            }
            if ($i === $len) {
                return $values;
            }
            if (substr_compare($s, ', ', $i, 2) === 0) {
                $i += 2;
            } elseif ($s[$i] === ',') {
                $i++;
            } else {
                return null;
            }
        }
    }

    /**
     * Проверка до любых изменений: формат, версия схемы, таблицы и колонки.
     * @return array{meta: array, tables: array}
     */
    public function validate(string $content): array
    {
        $parsed = self::parse($content);
        $format = $parsed['meta']['qarz-backup-format'] ?? null;
        if ($format === null) {
            throw new FinanceException('backup.old_format');
        }
        if ((int) $format !== self::FORMAT) {
            throw new FinanceException('backup.unknown_format', ['format' => $format]);
        }
        $schema = $parsed['meta']['qarz-schema'] ?? '';
        $current = $this->schemaVersion();
        if ($schema !== $current) {
            throw new FinanceException('backup.schema_mismatch', ['file' => $schema, 'current' => $current]);
        }
        if (!$parsed['tables']) {
            throw new FinanceException('backup.empty');
        }
        $known = $this->tables();
        foreach ($parsed['tables'] as $table => $data) {
            if (!in_array($table, $known, true)) {
                throw new FinanceException('backup.unknown_table', ['table' => $table]);
            }
            $cols = $this->columns($table);
            foreach ($data['columns'] as $c) {
                if (!in_array($c, $cols, true) || in_array($c, self::SECRET_COLUMNS[$table] ?? [], true)) {
                    throw new FinanceException('backup.unknown_column', ['table' => $table, 'column' => $c]);
                }
            }
        }
        if (empty($parsed['tables']['users']['rows']) || empty($parsed['tables']['branches']['rows'])) {
            throw new FinanceException('backup.no_users');
        }
        return $parsed;
    }

    /**
     * Заменяет все данные содержимым файла. $keepUsername — кто восстанавливает (владелец): он должен остаться
     * с прежним паролем и правами, даже если в файле его нет.
     * @return array{tables: array<string,int>, no_password: string[], user: array}
     */
    public function restore(string $content, string $keepUsername): array
    {
        $parsed = $this->validate($content);

        // Что сохраняем из текущей базы: пароли по логину, текущего владельца, локальные настройки.
        $hashes = [];
        $pins = [];
        foreach ($this->db->query('SELECT username, password_hash, ' . implode(', ', self::PIN_COLUMNS) . ' FROM users')->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $hashes[$u['username']] = $u['password_hash'];
            if ($u['pin_hash'] !== null) {
                $pins[$u['username']] = array_map(static fn (string $c) => $u[$c], self::PIN_COLUMNS);
            }
        }
        $keepStmt = $this->db->prepare('SELECT * FROM users WHERE username = :u');
        $keepStmt->execute(['u' => $keepUsername]);
        $keepUser = $keepStmt->fetch(PDO::FETCH_ASSOC);
        if (!$keepUser) {
            throw new FinanceException('backup.no_users');
        }
        $local = [];
        $in = implode(', ', array_map(fn($k) => $this->db->quote($k), self::LOCAL_SETTINGS));
        foreach ($this->db->query("SELECT setting_key, setting_value FROM app_settings WHERE setting_key IN ({$in})")->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $local[$r['setting_key']] = $r['setting_value'];
        }

        $counts = [];
        $noPassword = [];
        $this->db->beginTransaction();
        try {
            $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($this->tables() as $table) {
                $this->db->exec("DELETE FROM `{$table}`");
            }

            foreach ($parsed['tables'] as $table => $data) {
                $columns = $data['columns'];
                $rows = $data['rows'];
                if ($table === 'users') {
                    $uIdx = array_search('username', $columns, true);
                    $columns = array_merge($columns, self::PIN_COLUMNS, ['password_hash']);
                    foreach ($rows as &$row) {
                        $login = $uIdx === false ? null : $row[$uIdx];
                        array_push($row, ...($pins[$login ?? ''] ?? [null, 0, null]));
                        if ($login !== null && isset($hashes[$login])) {
                            $row[] = $hashes[$login];
                        } else {
                            $row[] = self::NO_PASSWORD_HASH;
                            $noPassword[] = (string) $login;
                        }
                    }
                    unset($row);
                }
                if ($table === 'app_settings') {
                    $kIdx = array_search('setting_key', $columns, true);
                    $rows = array_values(array_filter($rows, fn($r) => $kIdx === false || !in_array($r[$kIdx], self::LOCAL_SETTINGS, true)));
                }
                $this->insertRows($table, $columns, $rows);
                $counts[$table] = count($rows);
            }

            foreach ($local as $k => $v) {
                $this->db->prepare('REPLACE INTO app_settings (setting_key, setting_value) VALUES (:k, :v)')->execute(['k' => $k, 'v' => $v]);
            }

            // Текущий владелец: если в файле его нет — добавляем (в первый филиал из файла, если его филиала там нет).
            $stmt = $this->db->prepare('SELECT * FROM users WHERE username = :u');
            $stmt->execute(['u' => $keepUsername]);
            $restored = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$restored) {
                $branch = $this->db->prepare('SELECT id FROM branches WHERE id = :id');
                $branch->execute(['id' => $keepUser['branch_id']]);
                $branchId = $branch->fetchColumn() ?: $this->db->query('SELECT MIN(id) FROM branches')->fetchColumn();
                $this->db->prepare(
                    'INSERT INTO users (branch_id, full_name, username, phone, password_hash, role, is_active, created_at)
                     VALUES (:b, :n, :u, :p, :h, :r, 1, NOW())'
                )->execute([
                    'b' => $branchId, 'n' => $keepUser['full_name'], 'u' => $keepUser['username'],
                    'p' => $keepUser['phone'], 'h' => $keepUser['password_hash'], 'r' => 'owner',
                ]);
                $stmt->execute(['u' => $keepUsername]);
                $restored = $stmt->fetch(PDO::FETCH_ASSOC);
            } elseif ($restored['role'] !== 'owner' || (int) $restored['is_active'] !== 1) {
                // В файле этот логин — не владелец или отключён: восстанавливающий не должен потерять доступ.
                $this->db->prepare("UPDATE users SET role = 'owner', is_active = 1 WHERE id = :id")->execute(['id' => $restored['id']]);
                $restored['role'] = 'owner';
            }
            $this->db->exec("UPDATE users SET pin_hash = NULL WHERE role = 'owner'");   // владельцу PIN не разрешается
            $noPassword = array_values(array_diff($noPassword, [$keepUsername]));

            $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');
            throw $e;
        }

        return ['tables' => $counts, 'no_password' => $noPassword, 'user' => $restored];
    }

    /** Вставка пачками по 200 строк — без этого большая база восстанавливалась бы минутами. */
    private function insertRows(string $table, array $columns, array $rows): void
    {
        if (!$rows) {
            return;
        }
        $colSql = implode(', ', array_map(fn($c) => "`{$c}`", $columns));
        $placeholder = '(' . implode(', ', array_fill(0, count($columns), '?')) . ')';
        foreach (array_chunk($rows, 200) as $chunk) {
            $sql = "INSERT INTO `{$table}` ({$colSql}) VALUES " . implode(', ', array_fill(0, count($chunk), $placeholder));
            $params = [];
            foreach ($chunk as $r) {
                foreach ($r as $v) {
                    $params[] = $v;
                }
            }
            $this->db->prepare($sql)->execute($params);
        }
    }
}
