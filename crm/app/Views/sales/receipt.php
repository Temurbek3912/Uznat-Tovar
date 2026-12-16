<?php
use App\Core\Csrf;
use App\Core\I18n;
use App\Core\Icon;
use App\Core\View;
/** @var array $sale */
/** @var array $items */
/** @var array|null $plan */
/** @var array $schedule */
$shop = \App\Core\ShopInfo::all();
?>
<!doctype html>
<html lang="<?= I18n::lang() ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('sales.receipt') ?> <?= View::e($sale['receipt_number']) ?></title>
    <?php require __DIR__ . '/../partials/head_brand.php'; ?>
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/print.css">
    <style>
        /* Ширина и шрифт чека — от выбранной бумаги (.print-doc в app.css, этап 4.6); здесь только детали чека. */
        .receipt .receipt-logo { display:block; max-width:140px; max-height:90px; margin:0 auto 6px; object-fit:contain; }
        .receipt .receipt-shop { text-align:center; font-weight:700; }
        .receipt .sub { text-align:center; color:#555; font-size:.92em; margin-bottom:1em; }
        .receipt table { margin-bottom:.8em; }
        .receipt td { padding:3px 0; }
        .receipt .total-row td { border-top:1px dashed #999; padding-top:6px; font-weight:700; font-size:1.1em; }
    </style>
</head>
<body class="print-page">
    <?php require __DIR__ . '/../partials/print_flash.php'; ?>
    <div class="print-doc receipt">
        <img src="<?= View::e(\App\Core\Brand::logoUrl()) ?>" alt="" class="receipt-logo">
        <div class="receipt-shop"><?= View::e($shop['shop_name']) ?></div>
        <?php if ($shop['shop_address'] !== '' || $shop['shop_phone'] !== ''): ?>
            <div class="sub"><?= View::e(trim($shop['shop_address'] . ' ' . $shop['shop_phone'])) ?></div>
        <?php endif; ?>
        <h2><?= t('sales.receipt') ?> <?= View::e($sale['receipt_number']) ?></h2>
        <div class="sub"><?= View::e($sale['created_at']) ?></div>

        <?php if ($sale['client_name']): ?>
            <p><?= t('common.client') ?>: <strong><?= View::e($sale['client_name']) ?></strong><br><?= View::e($sale['client_phone']) ?></p>
        <?php endif; ?>

        <table>
            <?php $cashSum = 0; $creditSum = 0; ?>
            <?php foreach ($items as $it): ?>
                <?php
                $isCredit = $it['payment_method'] === 'installment';
                if ($isCredit) { $creditSum += $it['line_total']; } else { $cashSum += $it['line_total']; }
                ?>
                <tr>
                    <td colspan="2">
                        <?= View::e($it['model']) ?><?php if (!empty($it['variant_name'])): ?> · <?= View::e($it['variant_name']) ?><?php endif; ?>
                        <?php if ($sale['sale_type'] === 'mixed'): ?>
                            <span style="font-size:.9em; color:var(--ink-secondary);">(<?= $isCredit ? t('sales.on_credit') : t('sales.cash_word') ?>)</span>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <td style="color:var(--ink-secondary);"><?= (int)$it['quantity'] ?> × <?= number_format($it['unit_price'],0,'.',' ') ?></td>
                    <td style="text-align:right;"><?= number_format($it['line_total'],0,'.',' ') ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="total-row">
                <td><?= t('sales.grand_total') ?></td>
                <td style="text-align:right;"><?= View::money($sale['total_amount']) ?></td>
            </tr>
        </table>

        <?php if ($sale['sale_type'] === 'mixed'): ?>
            <div style="border-top:1px dashed #999; padding-top:8px; margin-bottom:6px;">
                <div style="display:flex; justify-content:space-between;"><span><?= t('sales.paid_now') ?></span><span><?= View::money($cashSum) ?></span></div>
                <div style="display:flex; justify-content:space-between;"><span><?= t('sales.to_installment') ?></span><span><?= View::money($creditSum) ?></span></div>
            </div>
        <?php endif; ?>

        <?php if ($cashSum > 0 || ($plan && (float)$plan['down_payment'] > 0)): ?>
            <p class="sub" style="margin:4px 0 0;">
                <?= t('sales.payment_method_label') ?>: <?= $sale['cash_payment_method'] === 'card' ? t('sales.by_card') : t('sales.by_cash') ?>
            </p>
        <?php endif; ?>

        <?php if ($plan): ?>
            <div style="border-top:1px dashed #999; padding-top:10px; margin-top:6px;">
                <p style="margin:0 0 4px;"><strong><?= t('sales.installment_for', ['months' => (int)$plan['months']]) ?></strong></p>
                <p style="margin:0;"><?= t('sales.down_payment') ?>: <?= View::money($plan['down_payment']) ?></p>
                <?php if (($plan['status'] ?? '') === 'cancelled'): ?>
                    <?php /* Весь товар в долг вернули — график по отменённому плану на чеке только путает (аудит 5.4). */ ?>
                    <p style="margin:0;"><strong><?= t('status.cancelled') ?></strong></p>
                <?php else: ?>
                <p style="margin:0;"><?= t('sales.monthly') ?>: <?= View::money($plan['monthly_amount']) ?></p>
                <?php endif; ?>
                <?php if (!empty($schedule) && ($plan['status'] ?? '') !== 'cancelled'): ?>
                    <p style="margin:8px 0 2px;"><strong><?= t('schedule.title') ?></strong></p>
                    <table style="width:100%;">
                        <?php foreach ($schedule as $row): ?>
                            <tr>
                                <td><?= (int)$row['seq'] ?>.</td>
                                <td><?= View::e(date('d.m.Y', strtotime($row['due_date']))) ?></td>
                                <td style="text-align:right;"><?= number_format((float)$row['amount_due'], 0, '.', ' ') ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </table>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <p class="sub" style="margin-top:14px;"><?= t('sales.thank_you') ?></p>
    </div>

    <?php $printDoc = 'receipt'; require __DIR__ . '/../partials/print_bar.php'; ?>
    <div class="print-actions no-print">
        <?php if ($plan): ?>
            <a href="/sales/<?= (int)$sale['id'] ?>/schedule" class="btn btn-ghost"><?= Icon::svg('calendar') ?> <?= t('print.schedule_title') ?></a>
            <a href="/sales/<?= (int)$sale['id'] ?>/contract" class="btn btn-ghost"><?= Icon::svg('receipt') ?> <?= t('print.contract_short') ?></a>
        <?php endif; ?>
        <?php if (\App\Core\Auth::can('returns.manage')): ?>
            <a href="/sales/<?= (int)$sale['id'] ?>/return" class="btn btn-ghost"><?= Icon::svg('undo') ?> <?= t('sales.make_return') ?></a>
        <?php endif; ?>
        <a href="/reports/sales" class="btn btn-ghost"><?= t('sales.back_to_list') ?></a>
    </div>

<?php if ($plan): ?>
<?php /* Тихо, в фоне — чек уже открыт и его можно печатать; нет интернета — просто ничего не произойдёт. */ ?>
<?php /* Общий макет с app.js здесь не подключается — запрос шлёт beacon.js, токен лежит в самом элементе. */ ?>
<div hidden data-beacon="/sales/<?= (int)$sale['id'] ?>/notify"><?= Csrf::field() ?></div>
<script src="/assets/js/beacon.js"></script>
<?php endif; ?>
</body>
</html>
