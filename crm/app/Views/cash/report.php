<?php
/**
 * Z-отчёт закрытой смены и X-отчёт открытой (этап 4; печать на ленте 58/80 мм — этап 5.2).
 * Отдельная печатная страница, как чек: выбор бумаги — partials/print_bar.php (Авто / 58 / 80 мм / A4).
 * Вёрстка в две колонки «что — сумма», чтобы всё помещалось на ленту 58 мм; наличные и карта — отдельными блоками.
 */
use App\Core\I18n;
use App\Core\Icon;
use App\Core\View;
/** @var array $report */

$sh = $report['shift'];
$t = $report['totals'];
$closed = $sh['closed_at'] !== null;
$kindLabels = [
    'sale'         => t('cashday.kind_sale'),
    'down_payment' => t('cashday.kind_down_payment'),
    'payment'      => t('cashday.kind_payment'),
    'refund'       => t('cashday.kind_refund'),
    'cash_in'      => t('cashday.kind_cash_in'),
    'cash_out'     => t('cashday.kind_cash_out'),
    'adjustment'   => t('cashday.kind_adjustment'),
];
$reasonLabels = [
    'change' => t('shift.reason_change'), 'other_in' => t('shift.reason_other_in'),
    'expense' => t('shift.reason_expense'), 'collection' => t('shift.reason_collection'), 'other_out' => t('shift.reason_other_out'),
];
$diff = $closed ? (float) $sh['difference'] : null;
$title = $closed ? t('shift.z_title', ['n' => (int) $sh['id']]) : t('shift.x_title', ['n' => (int) $sh['id']]);
$num = fn($v) => number_format((float) $v, 0, '.', ' ');
$cur = t('common.currency');
?>
<!doctype html>
<html lang="<?= I18n::lang() ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= View::e($title) ?></title>
    <?php require __DIR__ . '/../partials/head_brand.php'; ?>
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/print.css">
</head>
<body class="print-page">
<?php require __DIR__ . '/../partials/print_flash.php'; ?>
<main class="print-doc z-doc">
    <img src="<?= View::e(\App\Core\Brand::logoUrl()) ?>" alt="" class="doc-logo">
    <div class="doc-shop"><?= View::e(\App\Core\Brand::name()) ?></div>
    <h2><?= View::e($title) ?></h2>
    <div class="doc-sub"><?= $closed ? t('shift.z_sub') : t('shift.x_sub') ?></div>

    <table class="z-lines">
        <tr><td><?= t('shift.opened_at') ?></td><td class="num"><?= View::e(date('d.m.Y H:i', strtotime($sh['opened_at']))) ?></td></tr>
        <tr class="z-who"><td colspan="2"><?= View::e($sh['opened_by_name'] ?? '—') ?></td></tr>
        <?php if ($closed): ?>
        <tr><td><?= t('shift.closed_at') ?></td><td class="num"><?= View::e(date('d.m.Y H:i', strtotime($sh['closed_at']))) ?></td></tr>
        <tr class="z-who"><td colspan="2"><?= View::e($sh['closed_by_name'] ?? '—') ?></td></tr>
        <?php endif; ?>
        <?php if (trim((string) $sh['note']) !== ''): ?>
        <tr class="z-who"><td colspan="2"><?= t('shift.note') ?>: <?= View::e($sh['note']) ?></td></tr>
        <?php endif; ?>
    </table>

    <?php foreach (['cash' => t('common.cash'), 'card' => t('common.card')] as $method => $methodLabel): ?>
    <h3><?= $methodLabel ?>, <?= $cur ?></h3>
    <table class="z-lines">
        <?php foreach ($kindLabels as $kind => $label): ?>
            <?php
            $v = (float) ($t['by_kind'][$kind][$method] ?? 0);
            // Наличные — все строки (нули тоже: видно, что операций не было), карта — только то, что было.
            if (abs($v) < 0.005 && ($method === 'card' || $kind === 'adjustment')) { continue; }
            ?>
            <tr class="<?= abs($v) < 0.005 ? 'z-zero' : '' ?>"><td><?= $label ?></td><td class="num"><?= $num($v) ?></td></tr>
        <?php endforeach; ?>
        <tr class="doc-total"><td><?= t('shift.net_shift') ?></td><td class="num"><?= $num($t[$method]['net']) ?></td></tr>
    </table>
    <?php endforeach; ?>

    <h3><?= t('shift.expected') ?></h3>
    <table class="z-lines">
        <tr><td><?= t('shift.opening_cash') ?></td><td class="num"><?= $num($sh['opening_cash']) ?></td></tr>
        <tr class="doc-total"><td><?= t('shift.expected') ?></td><td class="num"><?= $num($report['expected']) ?></td></tr>
        <?php if ($closed): ?>
        <tr><td><?= t('shift.counted') ?></td><td class="num"><strong><?= $num($sh['counted_cash']) ?></strong></td></tr>
        <tr class="doc-total<?= abs($diff) >= 0.005 ? ' z-alert' : '' ?>">
            <td><?= $diff < -0.004 ? t('shift.shortage') : ($diff > 0.004 ? t('shift.surplus') : t('shift.difference')) ?></td>
            <td class="num"><?= ($diff > 0.004 ? '+' : '') . $num($diff) ?></td>
        </tr>
        <?php endif; ?>
        <tr><td><?= t('shift.card_total') ?></td><td class="num"><?= $num($t['card']['net']) ?></td></tr>
    </table>

    <h3><?= t('cashday.moves') ?> (<?= count($report['moves']) ?>)</h3>
    <?php if (!$report['moves']): ?>
        <p class="doc-sub"><?= t('cashday.no_moves') ?></p>
    <?php else: ?>
    <table class="z-lines z-moves">
        <?php foreach ($report['moves'] as $m): ?>
            <tr>
                <td>
                    <?= View::e(date('H:i', strtotime($m['occurred_at']))) ?>
                    <?= $kindLabels[$m['kind']] ?? View::e($m['kind']) ?><?= $m['reason'] ? ' · ' . ($reasonLabels[$m['reason']] ?? View::e($m['reason'])) : '' ?>
                    · <?= $m['method'] === 'card' ? t('common.card') : t('common.cash') ?>
                    <?php
                    $extra = array_filter([
                        (string) ($m['receipt_number'] ?? ''), (string) ($m['client_name'] ?? ''),
                        ($m['note'] !== '' && $m['note'] !== 'overpayment') ? (string) $m['note'] : '', (string) ($m['user_name'] ?? ''),
                    ], fn($s) => $s !== '');
                    ?>
                    <?php if ($extra): ?><div class="z-who"><?= View::e(implode(' · ', $extra)) ?></div><?php endif; ?>
                </td>
                <td class="num"><?= $num($m['amount']) ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
    <?php endif; ?>

    <?php if ($closed): ?>
    <div class="doc-sign"><div><?= t('shift.sign_cashier') ?></div><div><?= t('shift.sign_owner') ?></div></div>
    <?php endif; ?>
</main>

<?php $printDoc = 'zreport'; require __DIR__ . '/../partials/print_bar.php'; ?>
<div class="print-actions no-print">
    <a href="/cash" class="btn btn-ghost"><?= Icon::svg('chevron-left') ?> <?= t('shift.title') ?></a>
</div>
</body>
</html>
