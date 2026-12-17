<?php
use App\Core\Csrf;
use App\Core\Icon;
use App\Core\View;
/**
 * «Напомнить всем» (этап 7.9b — новый вид, группы, адрес и право debts.mass_remind прежние).
 * @var string $group
 * @var array $rows
 * @var bool $botReady
 * @var bool $workerOn
 * @var int $pending
 * @var array|null $result
 */

$tabs = ['overdue' => t('remind.group_overdue'), 'today' => t('remind.group_today'), 'week' => t('remind.group_week')];
$amountField = ['overdue' => 'overdue_amount', 'today' => 'today_amount', 'week' => 'week_amount'][$group];
$withTg = array_filter($rows, fn($r) => !empty($r['telegram_chat_id']) && !$r['reminded_today']);
$noTg = array_filter($rows, fn($r) => empty($r['telegram_chat_id']));
$done = array_filter($rows, fn($r) => !empty($r['telegram_chat_id']) && $r['reminded_today']);
?>
<div class="ui-ph fm-ph">
    <h1><?= t('remind.title') ?></h1>
    <a href="/clients/debts" class="ui-btn ui-btn--ghost"><?= Icon::svg('chevron-left') ?> <?= t('nav.debts') ?></a>
    <p><?= t('remind.subtitle') ?></p>
</div>

<?php if ($result): ?>
<p class="ui-chip ui-chip--ok settings-notice" role="status"><?= Icon::svg('check') ?>
    <span><?= t('remind.result', ['queued' => $result['queued'], 'skipped' => $result['skipped'], 'none' => $result['no_telegram']]) ?></span></p>
<?php endif; ?>
<?php if (!$botReady): ?>
<p class="ui-chip ui-chip--warn settings-notice" role="alert"><?= Icon::svg('alert') ?> <span><?= t('remind.no_bot') ?></span></p>
<?php elseif ($pending > 0): ?>
<p class="rp-muted"><?= t($workerOn ? 'remind.pending_worker' : 'remind.pending_page', ['n' => $pending]) ?></p>
<?php endif; ?>

<nav class="ui-seg fm-seg" aria-label="<?= t('remind.title') ?>">
    <?php foreach ($tabs as $key => $label): ?>
        <a href="/debts/mass?group=<?= $key ?>"<?= $key === $group ? ' aria-current="page"' : '' ?>><?= $label ?></a>
    <?php endforeach; ?>
</nav>

<section class="ui-card fm-card">
    <div class="fm-remind-head">
        <div class="fm-remind-counts">
            <span class="ui-chip ui-chip--ok"><?= Icon::svg('bell') ?> <?= t('remind.st_send') ?>: <?= count($withTg) ?></span>
            <span class="ui-chip"><?= Icon::svg('check') ?> <?= t('remind.st_done') ?>: <?= count($done) ?></span>
            <span class="ui-chip ui-chip--warn"><?= Icon::svg('phone') ?> <?= t('remind.st_call') ?>: <?= count($noTg) ?></span>
        </div>
        <?php if ($botReady && $withTg): ?>
        <form method="post" action="/debts/mass" data-confirm="<?= View::e(t('remind.confirm', ['n' => count($withTg)])) ?>">
            <?= Csrf::field() ?>
            <input type="hidden" name="group" value="<?= View::e($group) ?>">
            <button type="submit" class="ui-btn ui-btn--accent ui-btn--lg c-clients"><?= Icon::svg('bell') ?> <?= t('remind.send', ['n' => count($withTg)]) ?></button>
        </form>
        <?php endif; ?>
    </div>
    <?php if (!$rows): ?>
        <?= View::emptyState('check', t('remind.empty')) ?>
    <?php else: ?>
    <div class="table-scroll">
    <table class="data dense stack-sm rp-table">
        <thead><tr>
            <th><?= t('common.client') ?></th><th><?= t('remind.phone') ?></th>
            <th class="num"><?= t('common.amount') ?></th><th><?= t('remind.date') ?></th><th><?= t('remind.status') ?></th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $r): ?>
            <?php $date = $group === 'overdue' ? $r['overdue_since'] : ($group === 'today' ? date('Y-m-d') : $r['next_date']); ?>
            <tr class="<?= empty($r['telegram_chat_id']) ? 'row-warning' : '' ?>">
                <td data-label="<?= t('common.client') ?>"><a href="/clients/<?= (int) $r['id'] ?>"><?= View::e($r['full_name']) ?></a></td>
                <td data-label="<?= t('remind.phone') ?>"><?php $tel = preg_replace('/[^\d+]/', '', (string) $r['phone1']); ?><?= $tel !== '' ? '<a href="tel:' . View::e($tel) . '" class="tel-link">' . View::e($r['phone1']) . '</a>' : '—' ?></td>
                <td class="num" data-label="<?= t('common.amount') ?>"><?= View::money($r[$amountField]) ?></td>
                <td data-label="<?= t('remind.date') ?>"><?= $date ? View::e(date('d.m.Y', strtotime($date))) : '—' ?></td>
                <td data-label="<?= t('remind.status') ?>">
                    <?php if (empty($r['telegram_chat_id'])): ?><span class="ui-chip ui-chip--sm ui-chip--warn"><?= t('remind.st_call') ?></span>
                    <?php elseif ($r['reminded_today']): ?><span class="ui-chip ui-chip--sm"><?= t('remind.st_done') ?></span>
                    <?php else: ?><span class="ui-chip ui-chip--sm ui-chip--ok"><?= t('remind.st_send') ?></span><?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</section>
