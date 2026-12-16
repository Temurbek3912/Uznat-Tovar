<?php
use App\Core\Auth;
use App\Core\Icon;
use App\Core\View;
/** @var bool $hidden */
/** @var bool $canMoney */
/** @var array $today */
/** @var array|null $yesterday */
/** @var array $cash */
/** @var array $dueTotals */
/** @var array $due */
/** @var string $dueTab */
/** @var array $recent */
/** @var array $lowStock */

// Главная (этап 7.3, макет docs/mockups/stage7, экраны 1–2). Скрыто ($hidden) — суммы «• • •» (View::money на «зоне»),
// списков должников и последних продаж в HTML нет: вместо них панель «Суммы и долги скрыты». Кнопки — по правам (7.8).
$hour = (int) date('G');
if ($hour < 6) {
    $greeting = t('greeting.night');
} elseif ($hour < 12) {
    $greeting = t('greeting.morning');
} elseif ($hour < 18) {
    $greeting = t('greeting.day');
} else {
    $greeting = t('greeting.evening');
}
$firstName = trim(explode(' ', Auth::fullName() ?? '')[0] ?? '');
$dateLabel = t('weekday.' . (int) date('N')) . ', ' . (int) date('j') . ' ' . t('month.' . (int) date('n'));
$cur = ' <em>' . View::e(t('common.currency')) . '</em>';
// Сумма в KPI-плитке: число крупно, «сум» мелко; скрыто — «• • •» с замком.
$kpi = function ($v) use ($hidden, $cur): string {
    return $hidden ? View::money($v) : number_format((float) $v, 0, '.', ' ') . $cur;
};
$tabs = [
    'today' => ['label' => t('home.tab_today'), 'all' => '/clients/debts'],
    'late'  => ['label' => t('home.tab_late'), 'all' => '/clients/debts?status=overdue'],
    'week'  => ['label' => t('home.tab_week'), 'all' => '/clients/debts?status=week'],
];
$canPay = Auth::can('sales.create');
?>
<div class="home">
<div class="home-hello">
    <?php // Скрыто — без имени (как в макете: покупатель у кассы видит экран). ?>
    <h1><?= $greeting ?><?= !$hidden && $firstName !== '' ? ', ' . View::e($firstName) : '!' ?></h1>
    <p><?= View::e($dateLabel) ?></p>
</div>

<nav class="ui-acts home-acts" aria-label="<?= t('home.quick_title') ?>">
    <?php if ($canPay): ?>
        <a class="ui-act ui-act--big c-sell" href="/sales/create" aria-keyshortcuts="F2"><span class="ui-act__ico"><?= Icon::svg('cart') ?></span><b><?= t('ui.sell') ?></b><kbd>F2</kbd></a>
        <a class="ui-act c-clients" href="/clients/debts" data-open-search="pay"><span class="ui-act__ico"><?= Icon::svg('cash') ?></span><span><b><?= t('ui.take_payment') ?></b><small><?= t('home.take_payment_sub') ?></small></span></a>
    <?php endif; ?>
    <?php if (Auth::can('clients.create')): ?>
        <a class="ui-act c-clients" href="/clients/create"><span class="ui-act__ico"><?= Icon::svg('user-plus') ?></span><span><b><?= t('clients.new') ?></b></span></a>
    <?php endif; ?>
    <?php if (Auth::can('products.receive')): ?>
        <a class="ui-act c-goods" href="/products/receive"><span class="ui-act__ico"><?= Icon::svg('truck') ?></span><span><b><?= t('home.qa_receive') ?></b></span></a>
    <?php endif; ?>
    <?php if (Auth::can('labels.print')): ?>
        <a class="ui-act c-codes" href="/barcodes"><span class="ui-act__ico"><?= Icon::svg('barcode') ?></span><span><b><?= t('home.print_labels') ?></b></span></a>
    <?php endif; ?>
</nav>

<section class="ui-kpis home-kpis" aria-label="<?= t('home.title') ?>">
    <div class="ui-kpi"><span><?= t('home.sales_today') ?></span><b class="money"><?= $kpi($today['total']) ?></b>
        <small><?php if ($hidden): ?><?= t('ui.hidden') ?><?php else: ?><?= t('home.receipts_count', ['count' => (int) $today['cnt']]) ?><?php if ($yesterday !== null): ?> · <?= t('home.yesterday', ['amount' => View::money($yesterday['total'])]) ?><?php endif; ?><?php endif; ?></small></div>
    <div class="ui-kpi"><span><?= t('home.payments_today') ?></span><b class="money"><?= $kpi($cash['payments']) ?></b>
        <small><?= $hidden ? t('ui.hidden') : t('home.payments_count', ['count' => (int) $cash['payments_cnt']]) ?></small></div>
    <?php if ($canMoney): ?>
    <div class="ui-kpi"><span><?= t('home.cash_today') ?></span><b class="money"><?= $kpi($cash['net']) ?></b>
        <small><?= $hidden ? t('ui.hidden') : t('home.cash_split', ['cash' => View::money($cash['net_cash']), 'card' => View::money($cash['net_card'])]) ?></small></div>
    <?php endif; ?>
    <div class="ui-kpi<?= !$hidden && (float) $dueTotals['amount'] > 0 ? ' ui-kpi--warn' : '' ?>"><span><?= t('home.due_today') ?></span><b class="money"><?= $kpi($dueTotals['amount']) ?></b>
        <small><?= $hidden ? t('ui.hidden') : t('home.due_clients', ['count' => (int) $dueTotals['clients'], 'late' => (int) $dueTotals['late']]) ?></small></div>
</section>

<?php if ($hidden): ?>
    <section class="ui-veil home-veil" aria-labelledby="veilTitle">
        <span class="ui-veil__ico"><?= Icon::svg('eye-off') ?></span>
        <h2 id="veilTitle"><?= t('privacy.veil_title') ?></h2>
        <p><?= t('privacy.veil_text') ?></p>
        <?php require __DIR__ . '/../partials/privacy_show_button.php'; ?>
    </section>
<?php else: ?>
<div class="home-cols">
    <section class="ui-panel home-due" aria-labelledby="dueTitle">
        <div class="home-card-h">
            <h2 id="dueTitle"><?= t('home.due_title') ?></h2>
            <div class="ui-seg" role="tablist" aria-label="<?= t('home.due_title') ?>" data-seg-tabs>
                <?php foreach ($tabs as $key => $tb): $n = (int) $dueTotals[$key]; ?>
                    <button type="button" role="tab" id="dueTab-<?= $key ?>" aria-controls="duePanel-<?= $key ?>" aria-selected="<?= $key === $dueTab ? 'true' : 'false' ?>"<?= $key === $dueTab ? ' class="is-on"' : ' tabindex="-1"' ?>>
                        <?= View::e($tb['label']) ?> <i<?= $key === 'late' && $n > 0 ? ' class="is-bad"' : '' ?>><?= $n ?></i></button>
                <?php endforeach; ?>
            </div>
        </div>
        <?php foreach ($tabs as $key => $tb): $rows = $due[$key]; $n = (int) $dueTotals[$key]; ?>
        <div role="tabpanel" id="duePanel-<?= $key ?>" aria-labelledby="dueTab-<?= $key ?>"<?= $key === $dueTab ? '' : ' hidden' ?>>
            <?php if (!$rows): ?>
                <?= View::emptyState('check', t('home.due_empty_' . $key)) ?>
            <?php else: ?>
            <ul class="home-rows">
                <?php foreach ($rows as $d): ?>
                    <?php
                    $days = (int) $d['days'];
                    $tel = preg_replace('/[^\d+]/', '', (string) $d['phone1']);
                    if ($key === 'late') {
                        $chip = '<span class="ui-chip ui-chip--sm ui-chip--bad">' . t('debts.days', ['days' => $days]) . '</span>';
                    } elseif ($key === 'today') {
                        $chip = '<span class="ui-chip ui-chip--sm ui-chip--warn">' . t('home.today_word') . '</span>';
                    } else {
                        $chip = '<span class="ui-chip ui-chip--sm ui-chip--info">' . View::e(date('d.m', strtotime((string) $d['first_due']))) . '</span>';
                    }
                    ?>
                    <li class="home-row">
                        <span class="home-ava<?= $key === 'late' ? ' is-bad' : ($key === 'today' ? ' is-warn' : '') ?>" aria-hidden="true"><?= View::e(View::initials((string) $d['full_name'], 2)) ?></span>
                        <span class="home-who">
                            <a href="/clients/<?= (int) $d['client_id'] ?>"><b><?= View::e($d['full_name']) ?></b></a>
                            <small><?php if ($tel !== ''): ?><a class="tel-link" href="tel:<?= View::e($tel) ?>"><?= View::e($d['phone1']) ?></a><?php endif; ?><?php if ((int) $d['plans'] > 1): ?> · <?= t('home.plans_n', ['count' => (int) $d['plans']]) ?><?php endif; ?></small>
                        </span>
                        <?= $chip ?>
                        <span class="home-amt"><?= View::e(number_format((float) $d['due_amount'], 0, '.', ' ')) ?><small><?= t('home.to_pay_low') ?></small></span>
                        <?php if ($canPay): ?>
                            <?php if ((int) $d['plans'] === 1): ?>
                            <a class="ui-btn ui-btn--sm ui-btn--primary" href="/clients/<?= (int) $d['client_id'] ?>"
                               data-pay-plan="<?= (int) $d['plan_id'] ?>"
                               data-pay-client="<?= View::e($d['full_name']) ?>"
                               data-pay-remaining="<?= (float) $d['remaining_one'] ?>"
                               data-pay-due="<?= (float) $d['due_amount'] ?>"
                               data-pay-redirect="/dashboard"><?= t('home.accept') ?></a>
                            <?php else: ?>
                            <a class="ui-btn ui-btn--sm ui-btn--primary" href="/clients/<?= (int) $d['client_id'] ?>"><?= t('home.accept') ?></a>
                            <?php endif; ?>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
            <?php if ($n > 0): ?><p class="home-more"><a href="<?= View::e($tb['all']) ?>"><?= t('home.all_n', ['count' => $n]) ?> →</a></p><?php endif; ?>
        </div>
        <?php endforeach; ?>
    </section>

    <div class="home-side">
        <section class="ui-panel" aria-labelledby="recentTitle">
            <div class="home-card-h"><h2 id="recentTitle"><?= t('home.recent_sales') ?></h2><a href="/reports/sales"><?= t('home.all_receipts') ?> →</a></div>
            <?php if (!$recent): ?>
                <p class="muted"><?= t('home.no_sales') ?></p>
            <?php else: ?>
                <ul class="home-rows">
                    <?php foreach ($recent as $s): ?>
                        <?php
                        $ts = strtotime((string) $s['created_at']);
                        $when = (date('Y-m-d', $ts) === date('Y-m-d') ? t('home.today_word') : date('d.m', $ts)) . ' ' . date('H:i', $ts);
                        $how = $s['sale_type'] === 'installment' ? t('sales.type_installment')
                            : ($s['sale_type'] === 'mixed' ? t('home.pay_mixed') : ($s['cash_payment_method'] === 'card' ? t('common.card') : t('common.cash')));
                        ?>
                        <li class="home-row">
                            <span class="home-who">
                                <a href="/sales/<?= (int) $s['id'] ?>/receipt"><b><?= View::e($s['receipt_number']) ?> · <?= View::e($s['full_name'] ?? t('common.no_client')) ?></b></a>
                                <small><?= View::e($when) ?> · <?= View::e(mb_strtolower($how)) ?></small>
                            </span>
                            <span class="home-amt"><?= View::e(number_format((float) $s['total_amount'], 0, '.', ' ')) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>

        <section class="ui-panel" aria-labelledby="lowTitle">
            <div class="home-card-h"><h2 id="lowTitle"><?= t('home.low_stock') ?></h2><a href="/products?stock=low"><?= t('nav.products') ?> →</a></div>
            <?php if (!$lowStock): ?>
                <p class="muted"><?= t('home.low_stock_empty') ?></p>
            <?php else: ?>
                <ul class="home-rows">
                    <?php foreach ($lowStock as $p): $q = (int) $p['qty_in_stock']; ?>
                        <li class="home-row">
                            <span class="home-who"><b><?= View::e($p['model']) ?></b><?php if ((int) ($p['wh_qty'] ?? 0) > 0): ?> <a class="gd-wh" href="/products/stock?show=low"><?= t('gd.wh_note', ['n' => (int) $p['wh_qty']]) ?> →</a><?php endif; ?></span>
                            <span class="ui-chip ui-chip--sm <?= $q <= 0 ? 'ui-chip--bad' : 'ui-chip--warn' ?>"><?= $q <= 0 ? t('home.stock_none') : $q . ' ' . t('common.pcs_short') ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </section>
    </div>
</div>
<?php endif; ?>
</div>

<?php if (!$hidden): ?>
<?php require __DIR__ . '/../partials/pay_modal.php'; ?>
<script src="/assets/js/pay-modal.js"></script>
<?php endif; ?>
<?php if (!empty($_GET['paid_plan']) && ctype_digit((string) $_GET['paid_plan'])): ?>
<div hidden data-beacon="/debts/<?= (int) $_GET['paid_plan'] ?>/notify-payment"></div>
<?php endif; ?>
