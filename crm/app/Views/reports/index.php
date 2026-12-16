<?php
use App\Core\Upload;
use App\Core\View;
/**
 * «Отчёты → Товары и клиенты» (этап 7.9): лучше всего продаётся, кто больше покупает (продажи без клиента —
 * строкой «Без клиента»), сравнение с прошлым периодом и как получены деньги. Цифры — ReportService.
 * @var array $period
 * @var array $summary
 * @var string $prevFrom
 * @var string $prevTo
 * @var array $prevSummary
 * @var array $paymentSplit
 * @var array $topProducts
 * @var array $topClients
 */
$base = '/reports';
require __DIR__ . '/../partials/reports_head.php';
if (\App\Core\Privacy::masked()) { require __DIR__ . '/../partials/privacy_veil.php'; return; } // скрыто (этап 7.3)

$fmt = static fn (string $d): string => date('d.m.Y', strtotime($d));
$rows = [
    [t('reports.revenue'), View::money($summary['revenue']), View::money($prevSummary['revenue'])],
    [t('reports.profit'), View::money($summary['profit']), View::money($prevSummary['profit'])],
    [t('reports.sales_count'), (string) (int) $summary['sales_count'], (string) (int) $prevSummary['sales_count']],
    [t('reports.debt_collected'), View::money($summary['debt_collected']), View::money($prevSummary['debt_collected'])],
    [t('reports.debt_issued'), View::money($summary['debt_issued']), View::money($prevSummary['debt_issued'])],
    [t('reports.returned_amount'), View::money($summary['returned']), View::money($prevSummary['returned'])],
];
?>
<div class="rp-cols rp-cols--even">
    <section class="ui-card" aria-labelledby="rpProdH">
        <div class="ui-card__h"><h2 id="rpProdH"><?= t('rp.top_sold') ?></h2></div>
        <?php if (!$topProducts): ?>
            <p class="rp-muted"><?= t('reports.no_data') ?></p>
        <?php else: ?>
            <ol class="rp-rows rp-rows--num">
                <?php foreach ($topProducts as $p): ?>
                    <li>
                        <?php if (!empty($p['photo'])): ?>
                            <img class="rp-thumb" src="<?= View::e(Upload::thumbUrl($p['photo'])) ?>" alt="" loading="lazy">
                        <?php else: ?>
                            <span class="rp-thumb" style="background:<?= View::avatarGradient($p['model']) ?>;" aria-hidden="true"><?= View::e(View::initials($p['model'], 2)) ?></span>
                        <?php endif; ?>
                        <span class="rp-who"><a href="/products/<?= (int) $p['id'] ?>/edit"><b><?= View::e($p['model']) ?></b></a><small><?= (int) $p['qty'] ?> <?= t('common.pcs_short') ?></small></span>
                        <b class="money"><?= View::money($p['total']) ?></b>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </section>

    <section class="ui-card" aria-labelledby="rpCliH">
        <div class="ui-card__h"><h2 id="rpCliH"><?= t('rp.top_clients') ?></h2></div>
        <?php if (!$topClients): ?>
            <p class="rp-muted"><?= t('reports.no_data') ?></p>
        <?php else: ?>
            <ol class="rp-rows rp-rows--num">
                <?php foreach ($topClients as $c): ?>
                    <li>
                        <span class="rp-thumb rp-thumb--round<?= $c['id'] ? '' : ' is-none' ?>" aria-hidden="true"><?= View::e(View::initials((string) $c['full_name'], 2)) ?></span>
                        <span class="rp-who"><?= $c['id'] ? '<a href="/clients/' . (int) $c['id'] . '"><b>' . View::e($c['full_name']) . '</b></a>' : '<b>' . View::e($c['full_name']) . '</b>' ?></span>
                        <b class="money"><?= View::money($c['total']) ?></b>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </section>
</div>

<div class="rp-cols rp-cols--even">
    <section class="ui-card" aria-labelledby="rpCmpH">
        <div class="ui-card__h"><h2 id="rpCmpH"><?= t('reports.compare_title') ?></h2></div>
        <p class="rp-muted"><?= t('reports.compare_hint') ?></p>
        <div class="table-scroll">
        <table class="data dense stack-sm rp-table">
            <thead><tr><th></th>
                <th class="num"><?= t('reports.current_period') ?><span class="sub"><?= View::e($fmt($period['from']) . ' — ' . $fmt($period['to'])) ?></span></th>
                <th class="num"><?= t('reports.previous_period') ?><span class="sub"><?= View::e($fmt($prevFrom) . ' — ' . $fmt($prevTo)) ?></span></th></tr></thead>
            <tbody>
            <?php foreach ($rows as [$label, $now, $prev]): ?>
                <tr><td><?= $label ?></td><td class="num"><b><?= $now ?></b></td><td class="num"><?= $prev ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    </section>

    <section class="ui-card" aria-labelledby="rpRecvH">
        <div class="ui-card__h"><h2 id="rpRecvH"><?= t('reports.money_received_title') ?></h2></div>
        <p class="rp-muted"><?= t('reports.money_received_hint') ?></p>
        <dl class="rp-kv">
            <?php foreach (['cash', 'card'] as $method): ?>
                <div><dt><?= t('common.' . $method) ?><small><?= t('reports.cash_in') ?> <?= View::money($paymentSplit[$method]['in']) ?><?php if ($paymentSplit[$method]['out'] > 0): ?> · <?= t('reports.cash_out') ?> <?= View::money($paymentSplit[$method]['out']) ?><?php endif; ?></small></dt>
                    <dd class="money"><b><?= View::money($paymentSplit[$method]['net']) ?></b></dd></div>
            <?php endforeach; ?>
            <?php if ($summary['refunds_paid'] > 0): ?>
                <div><dt><?= t('reports.refunds_paid') ?></dt><dd class="money"><?= View::money($summary['refunds_paid']) ?></dd></div>
            <?php endif; ?>
        </dl>
    </section>
</div>
