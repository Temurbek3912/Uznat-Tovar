<?php
use App\Core\Upload;
use App\Core\View;
/**
 * «Отчёты → Возвраты» (этап 7.9): возвраты за период — что, сколько, как вернули деньги, чек, клиент, кто оформил.
 * @var array $returns
 * @var array $period
 */
$base = '/reports/returns';
require __DIR__ . '/../partials/reports_head.php';
if (\App\Core\Privacy::masked()) { require __DIR__ . '/../partials/privacy_veil.php'; return; } // скрыто (этап 7.3)

$totalValue = array_sum(array_map(static fn ($r) => (float) $r['return_value'], $returns));
$totalQty = array_sum(array_map(static fn ($r) => (int) $r['quantity'], $returns));
$refunds = array_sum(array_map(static fn ($r) => (float) $r['refund_amount'], $returns));
$credits = array_sum(array_map(static fn ($r) => (float) $r['debt_credit'], $returns));
$cur = ' <em>' . View::e(t('common.currency')) . '</em>';
?>
<section class="ui-kpis rp-kpis rp-kpis--3" aria-label="<?= t('nav.returns') ?>">
    <div class="ui-kpi<?= $totalValue > 0 ? ' ui-kpi--bad' : '' ?>"><span><?= t('reports.returned_amount') ?></span><b class="money"><?= number_format($totalValue, 0, '.', ' ') . $cur ?></b>
        <small><?= t('rp.returns_n', ['count' => count($returns), 'qty' => $totalQty]) ?></small></div>
    <div class="ui-kpi"><span><?= t('returns.refund_short') ?></span><b class="money"><?= number_format($refunds, 0, '.', ' ') . $cur ?></b><small><?= t('rp.refund_sub') ?></small></div>
    <div class="ui-kpi"><span><?= t('returns.debt_credit_short') ?></span><b class="money"><?= number_format($credits, 0, '.', ' ') . $cur ?></b><small><?= t('rp.credit_sub') ?></small></div>
</section>

<div class="ui-card rp-list">
    <?php if (!$returns): ?>
        <?= View::emptyState('undo', t('rp.returns_none')) ?>
    <?php else: ?>
        <div class="table-scroll">
        <table class="data stack-sm rp-table">
            <thead>
                <tr><th><?= t('common.product') ?></th><th class="num"><?= t('common.amount') ?></th><th><?= t('returns.money') ?></th><th><?= t('sales.receipt') ?></th><th><?= t('returns.reason') ?></th><th><?= t('common.date') ?></th></tr>
            </thead>
            <tbody>
            <?php foreach ($returns as $r): ?>
                <tr>
                    <td>
                        <span class="rp-prod">
                            <?php if (!empty($r['photo'])): ?>
                                <img class="rp-thumb" src="<?= View::e(Upload::thumbUrl($r['photo'])) ?>" alt="" loading="lazy">
                            <?php else: ?>
                                <span class="rp-thumb" style="background:<?= View::avatarGradient($r['model']) ?>;" aria-hidden="true"><?= View::e(View::initials($r['model'], 2)) ?></span>
                            <?php endif; ?>
                            <span class="rp-who"><b><?= View::e($r['model']) ?></b><small><?= (int) $r['quantity'] ?> <?= t('common.pcs_short') ?></small></span>
                        </span>
                    </td>
                    <td class="num"><b class="money"><?= View::money($r['return_value']) ?></b></td>
                    <td>
                        <?php if ((float) $r['debt_credit'] > 0): ?><span class="sub"><?= t('returns.debt_credit_short') ?>: <?= View::money($r['debt_credit']) ?></span><?php endif; ?>
                        <?php if ((float) $r['refund_amount'] > 0): ?><span class="sub"><?= t('returns.refund_short') ?>: <?= View::money($r['refund_amount']) ?> (<?= $r['refund_method'] === 'card' ? t('common.card') : t('common.cash') ?>)</span><?php endif; ?>
                    </td>
                    <td><a href="/sales/<?= (int) $r['sale_id'] ?>/receipt"><?= View::e($r['receipt_number']) ?></a><span class="sub"><?= View::e($r['client_name'] ?? t('sales.no_client')) ?></span></td>
                    <td><?= View::e($r['reason'] ?: '—') ?></td>
                    <td><?= View::e(date('d.m.Y H:i', strtotime((string) $r['created_at']))) ?><span class="sub"><?= View::e($r['user_name'] ?? '—') ?></span></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>
</div>
