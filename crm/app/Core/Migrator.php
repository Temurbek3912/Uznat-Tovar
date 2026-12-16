<?php

declare(strict_types=1);

namespace App\Core;

use PDO;

/**
 * Автоматическое обновление структуры базы.
 *
 * Раньше миграции из database/migrations нужно было применять руками (или их догонял scripts/setup.php
 * отдельной проверкой на каждую колонку). Теперь применённые миграции записываются в таблицу
 * `schema_migrations`, и при каждом запуске накатываются только новые — по порядку имён файлов.
 *
 * Три случая:
 *  1. Пустая база        → schema.sql (базовая структура = всё до 008 включительно), 001–008
 *                          помечаются применёнными, затем (по желанию) загружаются демо-данные
 *                          и выполняются миграции 009+ — так же, как на старой базе. Поэтому
 *                          новые изменения структуры пишутся ТОЛЬКО миграциями, schema.sql не трогаем.
 *  2. Старая база без     → миграции 001–008 не идемпотентны («Duplicate column»), поэтому для каждой
 *     schema_migrations     проверяется её признак (колонка/индекс). Если признак есть — помечается
 *                          применённой без запуска, иначе выполняется.
 *  3. Обычный случай      → выполняются только файлы, которых нет в schema_migrations.
 *
 * Работает через PDO (без mysql.exe), поэтому одинаково в Windows-установщике, в Docker и в тестах.
 */
final class Migrator
{
    /** Признаки старых миграций: [таблица, колонка] — если колонка есть, миграция уже была применена. */
    private const LEGACY_MARKERS = [
        '001_telegram'               => ['clients', 'telegram_chat_id'],
        '002_product_location'       => ['products', 'location'],
        '003_admin_bot'              => ['users', 'telegram_chat_id'],
        '004_photos_mixed_payment'   => ['sale_items', 'payment_method'],
        '005_card_payments'          => ['installment_payments', 'payment_method'],
        '006_username_login'         => ['users', 'username'],
        '007_client_language'        => ['clients', 'language'],
        '008_user_language'          => ['users', 'language'],
    ];

    /** @var callable(string):void */
    private $log;

    public function __construct(private PDO $db, private string $databaseDir, ?callable $log = null)
    {
        $this->db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->log = $log ?? static function (string $line): void {
        };
    }

    /**
     * @param callable|null $afterSchema только для пустой базы: вызывается после schema.sql и до миграций 009+
     *                                   (scripts/migrate.php подставляет сюда загрузку демо-данных)
     * @return string[] имена применённых в этот раз миграций ('schema' — если база была пустой)
     */
    public function run(?callable $afterSchema = null): array
    {
        $applied = [];
        $isLegacy = false;

        if (!$this->tableExists('users')) {
            ($this->log)('Пустая база — создаю структуру из schema.sql');
            $this->execFile($this->databaseDir . '/schema.sql');
            $this->ensureMigrationsTable();
            foreach (array_keys(self::LEGACY_MARKERS) as $name) {
                $this->markApplied($name);
            }
            $applied[] = 'schema';
            if ($afterSchema !== null) {
                $afterSchema($this);
            }
        } else {
            $isLegacy = !$this->tableExists('schema_migrations');
        }
        $this->ensureMigrationsTable();
        $done = array_flip($this->db->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN));

        foreach ($this->migrationFiles() as $name => $path) {
            if (isset($done[$name])) {
                continue;
            }
            if ($isLegacy && isset(self::LEGACY_MARKERS[$name])) {
                [$table, $column] = self::LEGACY_MARKERS[$name];
                if ($this->columnExists($table, $column)) {
                    $this->markApplied($name);
                    continue;
                }
            }
            ($this->log)("Применяю миграцию {$name}");
            $this->execFile($path);
            $this->markApplied($name);
            $applied[] = $name;
        }

        return $applied;
    }

    /** Выполняет произвольный .sql-файл (схема, демо-данные). */
    public function execFile(string $path): void
    {
        $sql = file_get_contents($path);
        if ($sql === false) {
            throw new \RuntimeException("Не удалось прочитать {$path}");
        }
        foreach (self::splitStatements($sql) as $statement) {
            $this->db->exec($statement);
        }
    }

    /**
     * Делит SQL-скрипт на отдельные команды по «;» вне строк и комментариев.
     * DELIMITER/процедуры в проекте не используются, поэтому этого достаточно.
     *
     * @return string[]
     */
    public static function splitStatements(string $sql): array
    {
        $statements = [];
        $current = '';
        $len = strlen($sql);
        $quote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            $next = $i + 1 < $len ? $sql[$i + 1] : '';

            if ($quote !== null) {
                $current .= $ch;
                if ($ch === '\\' && $quote !== '`') {
                    $current .= $next;
                    $i++;
                } elseif ($ch === $quote) {
                    if ($next === $quote) { // удвоенная кавычка внутри строки
                        $current .= $next;
                        $i++;
                    } else {
                        $quote = null;
                    }
                }
                continue;
            }

            if ($ch === '-' && $next === '-' && ($i + 2 >= $len || ctype_space($sql[$i + 2]))) {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $len : $end;
                $current .= "\n";
                continue;
            }
            if ($ch === '#') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $len : $end;
                $current .= "\n";
                continue;
            }
            if ($ch === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $i = $end === false ? $len : $end + 1;
                $current .= ' ';
                continue;
            }
            if ($ch === "'" || $ch === '"' || $ch === '`') {
                $quote = $ch;
                $current .= $ch;
                continue;
            }
            if ($ch === ';') {
                if (trim($current) !== '') {
                    $statements[] = trim($current);
                }
                $current = '';
                continue;
            }
            $current .= $ch;
        }

        if (trim($current) !== '') {
            $statements[] = trim($current);
        }
        return $statements;
    }

    /** @return array<string,string> имя миграции (без .sql) => путь, по порядку */
    private function migrationFiles(): array
    {
        $files = glob($this->databaseDir . '/migrations/*.sql') ?: [];
        sort($files, SORT_STRING);
        $out = [];
        foreach ($files as $f) {
            $out[basename($f, '.sql')] = $f;
        }
        return $out;
    }

    private function ensureMigrationsTable(): void
    {
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version    VARCHAR(100) PRIMARY KEY,
                applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    }

    private function markApplied(string $name): void
    {
        $this->db->prepare('INSERT IGNORE INTO schema_migrations (version) VALUES (:v)')->execute(['v' => $name]);
    }

    private function tableExists(string $table): bool
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t'
        );
        $stmt->execute(['t' => $table]);
        return (int) $stmt->fetchColumn() > 0;
    }

    private function columnExists(string $table, string $column): bool
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM information_schema.columns
             WHERE table_schema = DATABASE() AND table_name = :t AND column_name = :c'
        );
        $stmt->execute(['t' => $table, 'c' => $column]);
        return (int) $stmt->fetchColumn() > 0;
    }
}
