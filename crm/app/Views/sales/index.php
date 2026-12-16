<?php
use App\Core\Auth;
use App\Core\Icon;
use App\Core\View;
/**
 * «Отчёты → Чеки» (этап 7.9): найти чек по номеру, клиенту или товару, напечатать заново, оформить возврат.
 * @var array $sales
 * @var array $period
 * @var string $q
 */
$base = '/reports/sales';
$keep = ['q' => $q];
require __DIR__ . '/../partials/reports_head.php';
if (\App\Core\Privacy::masked()) { require __DIR__ . '/../partials/privacy_veil.php'; return; } // скрыто (этап 7.3)

$typeLabels = ['installment' => t('sales.type_installment'), 'mixed' => t('sales.type_mixed'), 'cash' => t('sales.type_cash')];
$canReturn = Auth::can('returns.manage');
$total = array_sum(array_map(static fn ($s) => (float) $s['total_amount'], $sales));
?>
<div class="cl-filters rp-filters">
    <form method="get" action="/reports/sales" class="cl-search" role="search">
        <input type="hidden" name="from" value="<?= View::e($period['from']) ?>">
        <input type="hidden" name="to" value="<?= View::e($period['to']) ?>">
        <?= Icon::svg('search') ?>
        <input type="search" name="q" value="<?= View::e($q) ?>" placeholder="<?= t('rp.receipts_search') ?>" aria-label="<?= t('rp.receipts_search') ?>" autocomplete="off">
    </form>
    <?php if (Auth::can('sales.create')): ?><a href="/sales/create" class="ui-btn ui-btn--accent c-sell"><?= Icon::svg('cart') ?> <?= t('nav.new_sale') ?></a><?php endif; ?>
</div>
<p class="rp-muted rp-count"><?= $q !== ''
    ? t('rp.receipts_found', ['count' => count($sales), 'q' => View::e($q)]) . ' <a href="' . View::e('/reports/sales?' . http_build_query(['from' => $period['from'], 'to' => $period['to']])) . '">' . t('products.reset_filters') . '</a>'
    : t('rp.receipts_total', ['count' => count($sales), 'amount' => View::money($total)]) ?></p>

<div class="ui-card rp-list">
    <?php if (!$sales): ?>
        <?= $q !== '' ? View::emptyState('search', t('products.nothing_found')) : View::emptyState('receipt', t('rp.receipts_none')) ?>
    <?php else: ?>
        <div class="table-scroll">
        <table class="data stack-sm rp-table">
            <thead><tr><th><?= t('sales.receipt') ?></th><th><?= t('common.date') ?></th><th><?= t('common.client') ?></th><th><?= t('sales.type') ?></th><th class="num"><?= t('common.amount') ?></th><th><?= t('rp.actions') ?></th></tr></thead>
            <tbody>
            <?php foreach ($sales as $s): ?>
                <tr>
                    <td><a href="/sales/<?= (int) $s['id'] ?>/receipt"><b><?= View::e($s['receipt_number']) ?></b></a>
                        <?php if ($s['status'] === 'returned'): ?> <span class="ui-chip ui-chip--sm ui-chip--bad"><?= t('sales.status_returned') ?></span><?php elseif ($s['status'] === 'partially_returned'): ?> <span class="ui-chip ui-chip--sm ui-chip--warn"><?= t('sales.status_partial_return') ?></span><?php endif; ?></td>
                    <td><?= View::e(date('d.m.Y H:i', strtotime((string) $s['created_at']))) ?><span class="sub"><?= View::e($s['user_name'] ?? '') ?></span></td>
                    <td><?= $s['client_id'] ? '<a href="/clients/' . (int) $s['client_id'] . '">' . View::e($s['client_name']) . '</a>' : '<span class="rp-muted">' . t('sales.no_client') . '</span>' ?></td>
                    <td><?= $typeLabels[$s['sale_type']] ?? t('sales.type_cash') ?><?php if ($s['sale_type'] !== 'installment'): ?><span class="sub"><?= $s['cash_payment_method'] === 'card' ? t('common.card') : t('common.cash') ?></span><?php endif; ?></td>
                    <td class="num"><b class="money"><?= View::money($s['total_amount']) ?></b></td>
                    <td class="rp-acts">
                        <a class="ui-btn ui-btn--sm" href="/sales/<?= (int) $s['id'] ?>/receipt"><?= Icon::svg('printer') ?> <?= t('rp.reprint') ?></a>
                        <?php if ($canReturn && $s['status'] !== 'returned'): ?><a class="ui-btn ui-btn--sm ui-btn--ghost" href="/sales/<?= (int) $s['id'] ?>/return"><?= Icon::svg('undo') ?> <?= t('rp.do_return') ?></a><?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
</div>
