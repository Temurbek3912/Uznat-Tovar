<?php
use App\Core\Icon;
use App\Core\Upload;
use App\Core\View;
/**
 * «Отчёты → Деньги» (этап 7.9, макет 13). Скрыто — после заголовка только панель «Суммы скрыты» (данных нет в HTML).
 * @var array $period       from, to, key
 * @var string $prevFrom
 * @var string $prevTo
 * @var array $summary      ReportService::summary
 * @var array $prevSummary
 * @var array $money        ReportService::cashBreakdown за период
 * @var array $chart        ReportService::salesChart
 * @var array $topProducts
 * @var string $day
 * @var array $dayCash
 * @var array $dayMoves
 * @var bool $telegramReady
 * @var array|null $backupBanner
 */
$base = '/reports/income';
require __DIR__ . '/../partials/reports_head.php';
if (\App\Core\Privacy::masked()) { require __DIR__ . '/../partials/privacy_veil.php'; return; } // скрыто (этап 7.3)

$cur = ' <em>' . View::e(t('common.currency')) . '</em>';
$big = static fn ($v): string => number_format((float) $v, 0, '.', ' ') . $cur;
// «▲ 12% к прошлому периоду» — зелёным вверх, красным вниз; прошлый период пустой — без сравнения.
// $extra — ещё одна подпись через «·» (наценка).
$delta = static function (float $now, float $prev, string $extra = ''): string {
    $cls = '';
    $text = '';
    if (abs($prev) >= 0.005) {
        $pct = (int) round(($now - $prev) / abs($prev) * 100);
        $cls = $pct > 0 ? 'is-up' : ($pct < 0 ? 'is-down' : '');
        $text = $pct === 0 ? t('delta.same') : ($pct > 0 ? '▲ ' : '▼ ') . t('delta.vs_prev', ['pct' => abs($pct)]);
    }
    $parts = array_filter([$text, $extra], static fn ($v) => $v !== '');
    return $parts ? '<small' . ($cls !== '' ? ' class="' . $cls . '"' : '') . '>' . implode(' · ', $parts) . '</small>' : '';
};
$cost = (float) $summary['revenue'] - (float) $summary['profit'];
$markup = $cost > 0.005 ? (int) round((float) $summary['profit'] / $cost * 100) : null;
$moneyIn = (float) $money['cash']['in'] + (float) $money['card']['in'];
$paymentsIn = (float) ($money['by_kind']['payment']['cash'] ?? 0) + (float) ($money['by_kind']['payment']['card'] ?? 0);
$split = [
    ['label' => t('common.cash'), 'value' => (float) $money['cash']['in'], 'color' => 'var(--sell)'],
    ['label' => t('common.card'), 'value' => (float) $money['card']['in'], 'color' => 'var(--clients)'],
    ['label' => t('rp.installment'), 'value' => (float) $summary['debt_issued'], 'color' => 'var(--warn)'],
];
$splitSum = array_sum(array_column($split, 'value'));

// Столбики: высота от самого большого дня; подпись — каждый N-й, чтобы не налезали.
$bars = $chart['bars'];
$max = max(1.0, ...array_map(static fn ($b) => max((float) $b['sold'], 0.0), $bars ?: [['sold' => 0]]));
$every = max(1, (int) ceil(count($bars) / 8));
$barLabel = static function (array $b) use ($chart): string {
    if ($chart['unit'] === 'month') {
        [$y, $m] = explode('-', $b['key']);
        return t('rp.month_short.' . (int) $m) . ($m === '01' ? ' ' . $y : '');
    }
    return (string) (int) substr($b['key'], 8, 2);
};
$kindLabels = [
    'sale'         => t('cashday.kind_sale'),
    'down_payment' => t('cashday.kind_down_payment'),
    'payment'      => t('cashday.kind_payment'),
    'refund'       => t('cashday.kind_refund'),
    'cash_in'      => t('cashday.kind_cash_in'),
    'cash_out'     => t('cashday.kind_cash_out'),
    'adjustment'   => t('cashday.kind_adjustment'),
];
$dayTotal = (float) $dayCash['cash']['net'] + (float) $dayCash['card']['net'];
?>
<?php if ($backupBanner): ?>
    <p class="ui-chip ui-chip--<?= $backupBanner['tone'] === 'danger' ? 'bad' : 'warn' ?> settings-notice" role="note"><?= Icon::svg('alert') ?>
        <span><?= View::e($backupBanner['text']) ?> <a href="/settings?tab=backup"><?= t('overview.configure') ?></a></span></p>
<?php endif; ?>

<section class="ui-kpis rp-kpis" aria-label="<?= t('nav.money') ?>">
    <div class="ui-kpi"><span><?= t('rp.sold') ?></span><b class="money"><?= $big($summary['revenue']) ?></b>
        <?= $delta((float) $summary['revenue'], (float) $prevSummary['revenue'], t('rp.receipts_n', ['count' => (int) $summary['sales_count']])) ?></div>
    <div class="ui-kpi"><span><?= t('reports.profit') ?></span><b class="money"><?= $big($summary['profit']) ?></b>
        <?= $delta((float) $summary['profit'], (float) $prevSummary['profit'], $markup !== null ? t('rp.markup', ['pct' => $markup]) : '') ?></div>
    <div class="ui-kpi"><span><?= t('rp.money_in') ?></span><b class="money"><?= $big($moneyIn) ?></b>
        <small><?= t('rp.money_in_sub', ['cash' => View::money($money['cash']['in']), 'card' => View::money($money['card']['in']), 'pay' => View::money($paymentsIn)]) ?></small></div>
    <div class="ui-kpi<?= (float) $summary['debt_issued'] > 0 ? ' ui-kpi--warn' : '' ?>"><span><?= t('rp.to_installment') ?></span><b class="money"><?= $big($summary['debt_issued']) ?></b>
        <small><?= t('rp.collected', ['amount' => View::money($summary['debt_collected'])]) ?></small></div>
</section>
<p class="rp-prev no-print"><?= t('rp.prev_hint', ['from' => date('d.m.Y', strtotime($prevFrom)), 'to' => date('d.m.Y', strtotime($prevTo))]) ?></p>

<div class="rp-cols">
    <section class="ui-card rp-chart" aria-labelledby="rpChartH">
        <div class="ui-card__h"><h2 id="rpChartH"><?= $chart['unit'] === 'month' ? t('rp.chart_months') : t('rp.chart_days') ?></h2>
            <span class="rp-legend"><i class="rp-sq rp-sq--sold"></i><?= t('rp.legend_sold') ?> <i class="rp-sq rp-sq--profit"></i><?= t('rp.legend_profit') ?></span></div>
        <?php if (!array_filter($bars, static fn ($b) => (float) $b['sold'] != 0.0 || (float) $b['profit'] != 0.0)): ?>
            <?= View::emptyState('chart', t('reports.no_data')) ?>
        <?php else: ?>
        <div class="rp-bars" role="img" aria-label="<?= View::e(t('rp.chart_aria')) ?>">
            <?php foreach ($bars as $i => $b): $sold = max(0.0, (float) $b['sold']); $profit = max(0.0, (float) $b['profit']); ?>
                <div class="rp-bar" title="<?= View::e($barLabel($b) . ': ' . t('rp.legend_sold') . ' ' . View::money($b['sold']) . ' · ' . t('rp.legend_profit') . ' ' . View::money($b['profit'])) ?>">
                    <span class="rp-bar__cols"><i class="rp-bar__sold" style="height:<?= round($sold / $max * 100, 1) ?>%"></i><i class="rp-bar__profit" style="height:<?= round($profit / $max * 100, 1) ?>%"></i></span>
                    <small><?= $i % $every === 0 ? View::e($barLabel($b)) : '' ?></small>
                </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </section>

    <div class="rp-side">
        <section class="ui-card" aria-labelledby="rpPaidH">
            <div class="ui-card__h"><h2 id="rpPaidH"><?= t('rp.how_paid') ?></h2></div>
            <?php if ($splitSum > 0): ?>
                <div class="rp-split" aria-hidden="true"><?php foreach ($split as $s): if ($s['value'] <= 0) { continue; } ?><i style="flex:<?= round($s['value'] / $splitSum * 1000) ?>;background:<?= $s['color'] ?>"></i><?php endforeach; ?></div>
            <?php endif; ?>
            <dl class="rp-kv">
                <?php foreach ($split as $s): ?>
                    <div><dt><i class="rp-sq" style="background:<?= $s['color'] ?>"></i><?= $s['label'] ?></dt><dd class="money"><?= View::money($s['value']) ?></dd></div>
                <?php endforeach; ?>
            </dl>
        </section>
        <section class="ui-card" aria-labelledby="rpTopH">
            <div class="ui-card__h"><h2 id="rpTopH"><?= t('rp.top_sold') ?></h2>
                <a class="rp-more" href="/reports?<?= View::e(http_build_query(['from' => $period['from'], 'to' => $period['to']])) ?>"><?= t('rp.all') ?> →</a></div>
            <?php if (!$topProducts): ?>
                <p class="rp-muted"><?= t('reports.no_data') ?></p>
            <?php else: ?>
                <ul class="rp-rows">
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
                </ul>
            <?php endif; ?>
        </section>
    </div>
</div>

<section class="ui-card rp-day" id="cash-day" aria-labelledby="cashDayH">
    <div class="ui-card__h">
        <h2 id="cashDayH"><?= t('cashday.title') ?></h2>
        <form method="get" action="/reports/income#cash-day" class="rp-day__form no-print">
            <input type="hidden" name="from" value="<?= View::e($period['from']) ?>">
            <input type="hidden" name="to" value="<?= View::e($period['to']) ?>">
            <label for="cashDay" class="sr-only"><?= t('cashday.date') ?></label>
            <input type="date" id="cashDay" name="day" value="<?= View::e($day) ?>" max="<?= date('Y-m-d') ?>" data-autosubmit>
        </form>
    </div>
    <dl class="rp-kv rp-kv--3">
        <div><dt><?= t('common.cash') ?></dt><dd class="money"><?= View::money($dayCash['cash']['net']) ?></dd></div>
        <div><dt><?= t('common.card') ?></dt><dd class="money"><?= View::money($dayCash['card']['net']) ?></dd></div>
        <div><dt><?= t('cashday.in_till') ?></dt><dd class="money"><b><?= View::money($dayTotal) ?></b></dd></div>
    </dl>
    <div class="table-scroll">
    <table class="data dense stack-sm rp-table">
        <thead><tr><th><?= t('cashday.operation') ?></th><th class="num"><?= t('common.cash') ?></th><th class="num"><?= t('common.card') ?></th><th class="num"><?= t('cashday.total') ?></th></tr></thead>
        <tbody>
        <?php foreach ($kindLabels as $kind => $label): ?>
            <?php $row = $dayCash['by_kind'][$kind] ?? ['cash' => 0, 'card' => 0]; ?>
            <tr class="<?= ((float) $row['cash'] == 0.0 && (float) $row['card'] == 0.0) ? 'row-muted' : '' ?>">
                <td><?= $label ?></td>
                <td class="num"><?= View::money($row['cash']) ?></td>
                <td class="num"><?= View::money($row['card']) ?></td>
                <td class="num"><strong><?= View::money((float) $row['cash'] + (float) $row['card']) ?></strong></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <details class="cash-moves"<?= $dayMoves && count($dayMoves) <= 15 ? ' open' : '' ?>>
        <summary><?= t('cashday.moves') ?> (<?= count($dayMoves) ?>)</summary>
        <?php if (!$dayMoves): ?>
            <p class="rp-muted"><?= t('cashday.no_moves') ?></p>
        <?php else: ?>
            <div class="table-scroll">
            <table class="data dense stack-sm rp-table">
                <thead><tr><th><?= t('cashday.time') ?></th><th><?= t('cashday.operation') ?></th><th><?= t('cashday.method') ?></th><th class="num"><?= t('common.amount') ?></th><th><?= t('cashday.receipt_client') ?></th><th><?= t('cashday.staff') ?></th></tr></thead>
                <tbody>
                <?php foreach ($dayMoves as $m): ?>
                    <tr>
                        <td><?= View::e(date('H:i', strtotime($m['occurred_at']))) ?></td>
                        <td><?= $kindLabels[$m['kind']] ?? View::e($m['kind']) ?></td>
                        <td><?= $m['method'] === 'card' ? t('common.card') : t('common.cash') ?></td>
                        <td class="num"><strong class="<?= (float) $m['amount'] < 0 ? 'text-danger' : '' ?>"><?= View::money($m['amount']) ?></strong></td>
                        <td>
                            <?php if (!empty($m['receipt_number'])): ?><a href="/sales/<?= (int) $m['sale_id'] ?>/receipt"><?= View::e($m['receipt_number']) ?></a><?php endif; ?>
                            <?php if (!empty($m['client_name'])): ?><span class="sub"><a href="/clients/<?= (int) $m['client_id'] ?>"><?= View::e($m['client_name']) ?></a></span><?php endif; ?>
                            <?php if (empty($m['receipt_number']) && empty($m['client_name'])): ?><span class="muted">—</span><?php endif; ?>
                        </td>
                        <td><?= View::e($m['user_name'] ?? '—') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
        <?php endif; ?>
    </details>
</section>
<?php if ($telegramReady): ?>
<?php /* Тихая фоновая проверка: новые подключения клиентов + напоминания о просрочке — после отрисовки страницы. */ ?>
<div hidden data-beacon="/dashboard/telegram-check"></div>
<?php endif; ?>
