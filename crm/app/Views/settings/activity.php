<?php
use App\Core\Icon;
use App\Core\View;
use App\Services\ActivityLogService;
/** @var array $filters */
/** @var array{rows: array, total: int, page: int, pages: int} $result */
/** @var string[] $actions */
/** @var array $branches */
/** @var array $staff */

// Ссылка на страницу журнала с теми же фильтрами.
$pageUrl = function (int $page) use ($filters): string {
    $q = array_filter([
        'branch' => $filters['branch_id'], 'user' => $filters['user_id'], 'action' => $filters['action'],
        'from' => $filters['from'], 'to' => $filters['to'], 'page' => $page > 1 ? $page : null,
    ], fn($v) => $v !== null && $v !== '');
    return '/settings/activity' . ($q ? '?' . http_build_query($q) : '');
};
?>
<div class="ui-ph set-ph">
    <h1><?= t('activity.title') ?></h1>
    <a href="/settings?tab=system" class="ui-btn"><?= Icon::svg('chevron-left') ?> <?= t('nav.settings') ?></a>
    <p><?= t('activity.subtitle') ?></p>
</div>

<div class="ui-card act-card">
    <form method="get" action="/settings/activity" class="act-filter">
        <div class="field">
            <label for="f_branch"><?= t('activity.branch') ?></label>
            <select id="f_branch" name="branch">
                <option value=""><?= t('activity.all') ?></option>
                <?php foreach ($branches as $b): ?>
                    <option value="<?= (int) $b['id'] ?>" <?= (int) $filters['branch_id'] === (int) $b['id'] ? 'selected' : '' ?>><?= View::e($b['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="f_user"><?= t('settings.who') ?></label>
            <select id="f_user" name="user">
                <option value=""><?= t('activity.all') ?></option>
                <?php foreach ($staff as $s): ?>
                    <option value="<?= (int) $s['id'] ?>" <?= (int) $filters['user_id'] === (int) $s['id'] ? 'selected' : '' ?>><?= View::e($s['full_name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="f_action"><?= t('settings.action') ?></label>
            <select id="f_action" name="action">
                <option value=""><?= t('activity.all') ?></option>
                <?php foreach ($actions as $a): ?>
                    <option value="<?= View::e($a) ?>" <?= $filters['action'] === $a ? 'selected' : '' ?>><?= View::e(ActivityLogService::actionLabel($a)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="f_from"><?= t('reports.from_date') ?></label>
            <input type="date" id="f_from" name="from" value="<?= View::e($filters['from']) ?>">
        </div>
        <div class="field">
            <label for="f_to"><?= t('reports.to_date') ?></label>
            <input type="date" id="f_to" name="to" value="<?= View::e($filters['to']) ?>">
        </div>
        <button type="submit" class="ui-btn ui-btn--accent"><?= t('reports.show') ?></button>
        <a href="/settings/activity" class="ui-btn"><?= t('activity.reset') ?></a>
    </form>
</div>

<div class="ui-card act-card">
    <p class="rp-muted">
        <?= t('activity.found', ['n' => (int) $result['total']]) ?>
    </p>
    <?php if (!$result['rows']): ?>
        <p class="rp-muted"><?= t('settings.empty_log') ?></p>
    <?php else: ?>
        <div class="table-scroll">
        <table class="data stack-sm rp-table">
            <thead><tr>
                <th><?= t('settings.when') ?></th><th><?= t('settings.who') ?></th><th><?= t('activity.branch') ?></th>
                <th><?= t('settings.action') ?></th><th><?= t('activity.object') ?></th><th><?= t('activity.details') ?></th><th>IP</th>
            </tr></thead>
            <tbody>
            <?php foreach ($result['rows'] as $r): ?>
                <tr>
                    <td class="act-when"><?= View::e($r['created_at']) ?></td>
                    <td><?= View::e($r['full_name'] ?? t('settings.system')) ?></td>
                    <td><?= View::e($r['branch_name'] ?? '—') ?></td>
                    <td><?= View::e(ActivityLogService::actionLabel((string) $r['action'])) ?></td>
                    <td><?= View::e((string) $r['entity_type']) ?><?= $r['entity_id'] !== null ? ' #' . (int) $r['entity_id'] : '' ?></td>
                    <td class="act-details"><?= View::e((string) $r['details']) ?></td>
                    <td class="rp-muted"><?= View::e((string) $r['ip_address']) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>

        <?php if ($result['pages'] > 1): ?>
            <nav aria-label="<?= t('activity.pages') ?>" class="act-pages">
                <?php if ($result['page'] > 1): ?>
                    <a class="ui-btn" href="<?= View::e($pageUrl($result['page'] - 1)) ?>" rel="prev"><?= Icon::svg('chevron-left') ?> <?= t('activity.prev') ?></a>
                <?php endif; ?>
                <span class="rp-muted"><?= t('activity.page_of', ['page' => (int) $result['page'], 'pages' => (int) $result['pages']]) ?></span>
                <?php if ($result['page'] < $result['pages']): ?>
                    <a class="ui-btn" href="<?= View::e($pageUrl($result['page'] + 1)) ?>" rel="next"><?= t('activity.next') ?></a>
                <?php endif; ?>
            </nav>
        <?php endif; ?>
    <?php endif; ?>
</div>
