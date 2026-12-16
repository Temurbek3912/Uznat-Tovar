<?php

namespace App\Services;

use PDO;

/**
 * Журнал действий для владельца: фильтр по филиалу, сотруднику, действию и датам, постраничный вывод.
 * В activity_log нет своей колонки филиала — филиал записи = филиал сотрудника, который её сделал
 * (системные записи без сотрудника видны только при фильтре «все филиалы»).
 */
final class ActivityLogService
{
    public const PER_PAGE = 50;

    public function __construct(private PDO $db)
    {
    }

    /**
     * @param array{branch_id?:?int, user_id?:?int, action?:?string, from?:?string, to?:?string} $f
     * @return array{rows: array, total: int, page: int, pages: int}
     */
    public function search(array $f, int $page = 1, int $perPage = self::PER_PAGE): array
    {
        $where = [];
        $params = [];
        if (!empty($f['branch_id'])) {
            $where[] = 'u.branch_id = :branch';
            $params['branch'] = (int) $f['branch_id'];
        }
        if (!empty($f['user_id'])) {
            $where[] = 'a.user_id = :user';
            $params['user'] = (int) $f['user_id'];
        }
        if (!empty($f['action'])) {
            $where[] = 'a.action = :action';
            $params['action'] = (string) $f['action'];
        }
        if (!empty($f['from']) && self::isDate($f['from'])) {
            $where[] = 'a.created_at >= :from';
            $params['from'] = $f['from'] . ' 00:00:00';
        }
        if (!empty($f['to']) && self::isDate($f['to'])) {
            $where[] = 'a.created_at < DATE_ADD(:to, INTERVAL 1 DAY)';
            $params['to'] = $f['to'];
        }
        $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';

        $count = $this->db->prepare("SELECT COUNT(*) FROM activity_log a LEFT JOIN users u ON u.id = a.user_id {$whereSql}");
        $count->execute($params);
        $total = (int) $count->fetchColumn();

        $perPage = max(1, $perPage);
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        $offset = ($page - 1) * $perPage;

        $stmt = $this->db->prepare(
            "SELECT a.id, a.action, a.entity_type, a.entity_id, a.details, a.ip_address, a.created_at,
                    u.full_name, u.username, b.name AS branch_name
             FROM activity_log a
             LEFT JOIN users u ON u.id = a.user_id
             LEFT JOIN branches b ON b.id = u.branch_id
             {$whereSql}
             ORDER BY a.created_at DESC, a.id DESC
             LIMIT {$perPage} OFFSET {$offset}"
        );
        $stmt->execute($params);

        return ['rows' => $stmt->fetchAll(PDO::FETCH_ASSOC), 'total' => $total, 'page' => $page, 'pages' => $pages];
    }

    /** @return string[] действия, которые встречаются в журнале (для выпадающего списка) */
    public function actions(): array
    {
        return array_map('strval', $this->db->query('SELECT DISTINCT action FROM activity_log ORDER BY action')->fetchAll(PDO::FETCH_COLUMN));
    }

    /** Подпись действия на языке интерфейса (log.<действие>); неизвестное — как есть. */
    public static function actionLabel(string $action): string
    {
        $key = 'log.' . $action;
        $label = \App\Core\I18n::t($key);
        return $label === $key ? $action : $label;
    }

    private static function isDate(string $s): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $s);
    }
}
