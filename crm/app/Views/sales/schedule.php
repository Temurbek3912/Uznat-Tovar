<?php
use App\Core\I18n;
use App\Core\Icon;
use App\Core\View;
/** @var array $sale */
/** @var array $plan */
/** @var array $client */
/** @var array $schedule */
/** @var float $remaining */
/** @var array $shop */
/** @var string $docLang */

$T = fn(string $key, array $p = []) => I18n::tIn($docLang, $key, $p + ['cur' => I18n::tIn($docLang, 'common.currency')]);
$fmt = fn($v) => number_format((float) $v, 0, '.', ' ');
$today = date('Y-m-d');
$sid = (int) $sale['id'];
?>
<!doctype html>
<html lang="<?= View::e($docLang) ?>" data-paper="auto">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= View::e($T('print.schedule_title')) ?> <?= View::e($sale['receipt_number']) ?></title>
    <?php require __DIR__ . '/../partials/head_brand.php'; ?>
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/print.css">
</head>
<body class="print-page">
    <?php require __DIR__ . '/../partials/print_flash.php'; ?>
    <nav class="print-actions no-print" aria-label="<?= t('print.lang_switch') ?>">
        <a href="/sales/<?= $sid ?>/schedule?lang=ru" class="btn btn-ghost btn-sm<?= $docLang === 'ru' ? ' active' : '' ?>">RU</a>
        <a href="/sales/<?= $sid ?>/schedule?lang=uz" class="btn btn-ghost btn-sm<?= $docLang === 'uz' ? ' active' : '' ?>">UZ</a>
    </nav>
    <main class="print-doc">
        <img src="<?= View::e(\App\Core\Brand::logoUrl()) ?>" alt="" class="doc-logo">
        <h2><?= View::e($shop['shop_name']) ?></h2>
        <?php if ($shop['shop_phone'] !== '' || $shop['shop_address'] !== ''): ?>
            <div class="doc-sub"><?= View::e(trim($shop['shop_address'] . ' ' . $shop['shop_phone'])) ?></div>
        <?php endif; ?>
        <h3 style="text-align:center;"><?= View::e($T('print.schedule_title')) ?></h3>
        <p style="margin:0 0 .6em;">
            <?= View::e($T('print.receipt_from', ['receipt' => $sale['receipt_number'], 'date' => date('d.m.Y', strtotime($sale['created_at']))])) ?><br>
            <strong><?= View::e($client['full_name'] ?? '') ?></strong><?= !empty($client['phone1']) ? ', ' . View::e($client['phone1']) : '' ?>
        </p>
        <table>
            <thead><tr><th>№</th><th><?= View::e($T('print.col_due')) ?></th><th class="num"><?= View::e($T('print.col_amount')) ?></th><th class="num"><?= View::e($T('print.col_paid')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($schedule as $row): ?>
                <?php $due = (float) $row['amount_due']; $paid = (float) $row['amount_paid']; ?>
                <tr>
                    <td><?= (int) $row['seq'] ?></td>
                    <td><?= View::e(date('d.m.Y', strtotime($row['due_date']))) ?><?= ($paid + 0.005 < $due && $row['due_date'] < $today) ? ' !' : '' ?></td>
                    <td class="num"><?= $fmt($due) ?></td>
                    <td class="num"><?= $paid + 0.005 >= $due ? '✓' : ($paid > 0.005 ? $fmt($paid) : '—') ?></td>
                </tr>
            <?php endforeach; ?>
            <tr class="doc-total"><td colspan="2"><?= View::e($T('print.total_schedule')) ?></td><td class="num" colspan="2"><?= $fmt(array_sum(array_column($schedule, 'amount_due'))) ?></td></tr>
            </tbody>
        </table>
        <p style="margin:.6em 0 0;">
            <?= View::e($T('print.down', ['amount' => $fmt($plan['down_payment'])])) ?><br>
            <strong><?= View::e($T('print.remaining', ['amount' => $fmt($remaining), 'date' => date('d.m.Y')])) ?></strong>
        </p>
        <div class="doc-sign">
            <div><?= View::e($T('contract.sign_seller')) ?></div>
            <div><?= View::e($T('contract.sign_buyer')) ?></div>
        </div>
    </main>
    <?php $printDoc = 'schedule'; require __DIR__ . '/../partials/print_bar.php'; ?>
    <div class="print-actions no-print">
        <a href="/sales/<?= $sid ?>/receipt" class="btn btn-ghost"><?= Icon::svg('chevron-left') ?> <?= t('sales.receipt') ?></a>
        <a href="/sales/<?= $sid ?>/contract" class="btn btn-ghost"><?= Icon::svg('receipt') ?> <?= t('print.contract_short') ?></a>
        <a href="/clients/<?= (int) $sale['client_id'] ?>" class="btn btn-ghost"><?= Icon::svg('user') ?> <?= t('common.client') ?></a>
    </div>
</body>
</html>
