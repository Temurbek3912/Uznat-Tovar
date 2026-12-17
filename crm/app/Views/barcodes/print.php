<?php
/**
 * Печать наклеек (этап 7.11): каждая наклейка — своя страница @page размером с наклейку (термопринтер режет или
 * отматывает по одной), поля 0, только чёрный. На экране — лента наклеек в натуральную величину и кнопка «Печать».
 * ?go=1 (кнопка «Печать» на экране «Штрихкоды») — окно печати открывается само, когда полосы нарисованы.
 *
 * @var array $labels   name, code, price, category, sizes, copies
 * @var string $size    50x30 | 58x40 | 40x25
 * @var array $fields
 * @var int $skipped    товаров без штрихкода или не из этого филиала
 * @var bool $cut       упёрлись в 500 наклеек
 * @var bool $auto
 * @var ?string $logo
 * @var string $shop
 * @var string $initials
 */
use App\Core\I18n;
use App\Core\Icon;
use App\Core\View;
use App\Services\LabelSettings;

$spec = LabelSettings::SIZES[$size];
$total = array_sum(array_column($labels, 'copies'));
$sheetClass = 'lbl-sheet' . implode('', array_map(static fn ($f) => ' f-' . $f, $fields));
?>
<!doctype html>
<html lang="<?= I18n::lang() ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('bc.print_title') ?> — <?= View::e($shop) ?></title>
    <?php require __DIR__ . '/../partials/head_brand.php'; ?>
    <link rel="stylesheet" href="/assets/css/app.css">
    <style>@page { size: <?= $spec['w'] ?>mm <?= $spec['h'] ?>mm; margin: 0; }</style>
</head>
<body class="lbl-page">
    <div class="lbl-bar no-print">
        <a class="ui-btn ui-btn--ghost" href="/barcodes"><?= Icon::svg('chevron-left') ?> <?= t('bc.back') ?></a>
        <span class="lbl-bar__t"><b><?= t('bc.sum_labels', ['n' => $total]) ?></b> · <?= View::e(str_replace('x', ' × ', $size)) ?> <?= t('bc.mm') ?></span>
        <button type="button" class="ui-btn ui-btn--dark" data-print<?= $total === 0 ? ' disabled' : '' ?>><?= Icon::svg('printer') ?> <?= t('common.print') ?></button>
    </div>
    <?php if ($skipped > 0 || $cut): ?>
        <div class="lbl-notes no-print">
            <?php if ($skipped > 0): ?><p><?= t('bc.print_skipped', ['n' => $skipped]) ?></p><?php endif; ?>
            <?php if ($cut): ?><p><?= t('bc.print_cut', ['n' => LabelSettings::MAX_LABELS]) ?></p><?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($total === 0): ?>
        <p class="lbl-empty no-print"><?= t('bc.print_empty') ?></p>
    <?php endif; ?>

    <div class="<?= $sheetClass ?>" id="lblSheet" style="<?= LabelSettings::cssVars($size, $fields) ?>" data-module="<?= $spec['module'] ?>"
         data-name-min="<?= $spec['name_min'] ?>"<?= $auto ? ' data-auto-print' : '' ?>>
        <?php foreach ($labels as $l): ?>
            <?php for ($i = 0; $i < $l['copies']; $i++): ?>
                <?php require __DIR__ . '/_label.php'; ?>
            <?php endfor; ?>
        <?php endforeach; ?>
    </div>

<script src="/assets/js/barcode-render.js"></script>
<script src="/assets/js/label-kit.js"></script>
<script src="/assets/js/pages/label-print.js"></script>
</body>
</html>
