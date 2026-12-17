<?php
/**
 * «Проверить принтер» (этап 7.12): тестовая печатная страница, всегда светлая, без меню.
 *  kind=receipt — чековый принтер: бумага как у чека (PrintSettings, выбор внизу), логотип, линейка 0–200 мм
 *                 (видно, сколько миллиметров помещается), квадрат 20 × 20 мм (масштаб 100 %), штрихкод EAN-13
 *                 с модулем 0,33 мм, строки разного размера.
 *  kind=label   — наклейка текущего размера (LabelSettings): @page по наклейке; страница 1 — рамка по краю, линейки,
 *                 размер; страница 2 — образец наклейки (общая разметка barcodes/_label.php).
 * Полосы рисует assets/js/pages/printer-test.js (BarcodeRender, LabelKit).
 *
 * @var string $kind
 * @var string $size
 * @var array $fields
 * @var ?string $logo
 * @var string $shop
 * @var string $initials
 */
use App\Core\Brand;
use App\Core\I18n;
use App\Core\Icon;
use App\Core\View;
use App\Services\LabelSettings;

$code = '4006381333931';   // образец EAN-13 с верной контрольной цифрой
$spec = LabelSettings::SIZES[$size];
$ruler = static function (int $len, string $cls): string {
    $h = '<svg class="' . $cls . '" width="' . $len . 'mm" height="7mm" viewBox="0 0 ' . $len . ' 7" aria-hidden="true">'
        . '<rect x="0" y="0" width="' . $len . '" height="0.25" fill="#000"/>';
    for ($i = 0; $i <= $len; $i++) {
        $th = $i % 10 === 0 ? 4 : ($i % 5 === 0 ? 2.6 : 1.5);
        $x = $i === $len ? $len - 0.2 : $i;
        $h .= '<rect x="' . $x . '" y="0" width="0.2" height="' . $th . '" fill="#000"/>';
        if ($i % 10 === 0 && $i > 0 && $i < $len) {
            $h .= '<text x="' . $i . '" y="6.6" font-size="2.4" text-anchor="middle" fill="#000">' . $i . '</text>';
        }
    }
    return $h . '</svg>';
};
?>
<!doctype html>
<html lang="<?= I18n::lang() ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('pt.title') ?> — <?= View::e($shop) ?></title>
    <?php require __DIR__ . '/../partials/head_brand.php'; ?>
    <link rel="stylesheet" href="/assets/css/app.css">
    <link rel="stylesheet" href="/assets/css/print.css">
    <?php if ($kind === 'label'): ?>
        <style>@page { size: <?= $spec['w'] ?>mm <?= $spec['h'] ?>mm; margin: 0; }</style>
    <?php endif; ?>
</head>
<?php if ($kind === 'receipt'): ?>
<body class="print-page pt-page" data-kind="receipt">
    <div class="print-doc pt-doc">
        <img src="<?= View::e(Brand::logoUrl()) ?>" alt="" class="doc-logo">
        <div class="doc-shop"><?= View::e($shop) ?></div>
        <h2><?= t('pt.title') ?></h2>
        <div class="pt-sub"><?= View::e(date('d.m.Y H:i')) ?> · <span data-pt-paper></span></div>

        <p class="pt-cap"><?= t('pt.ruler') ?></p>
        <div class="pt-ruler"><?= $ruler(200, 'pt-ruler__svg') ?></div>

        <div class="pt-row">
            <div class="pt-square" aria-hidden="true"></div>
            <p class="pt-cap"><?= t('pt.square') ?></p>
        </div>

        <p class="pt-cap"><?= t('pt.barcode') ?></p>
        <div class="pt-code">
            <svg class="pt-bars" data-code="<?= $code ?>" data-module="0.33" data-height="10" aria-hidden="true"></svg>
            <div class="pt-digits"><?= $code ?></div>
        </div>

        <p class="pt-cap"><?= t('pt.text') ?></p>
        <p class="pt-t pt-t--s"><?= t('pt.sample_text') ?></p>
        <p class="pt-t"><?= t('pt.sample_text') ?></p>
        <p class="pt-t pt-t--l"><?= t('pt.sample_text') ?></p>
        <div class="pt-black" aria-hidden="true"></div>
        <p class="pt-cap"><?= t('pt.end') ?></p>
    </div>

    <?php $printDoc = 'receipt'; require __DIR__ . '/../partials/print_bar.php'; ?>
    <div class="print-actions no-print">
        <a href="/settings?tab=printer" class="btn btn-ghost"><?= Icon::svg('chevron-left') ?> <?= t('set.printer') ?></a>
    </div>
    <div class="pt-help no-print">
        <p><?= t('set.printer_tip_ruler') ?></p>
        <p><?= t('set.printer_tip_scale') ?></p>
        <p><?= t('set.printer_tip_bars') ?></p>
    </div>
<?php else: ?>
<?php $l = ['name' => t('pt.sample_name'), 'code' => $code, 'price' => LabelSettings::price(125000), 'category' => t('pt.sample_cat'), 'sizes' => 'M']; ?>
<body class="lbl-page pt-page" data-kind="label">
    <div class="lbl-bar no-print">
        <a class="ui-btn ui-btn--ghost" href="/settings?tab=printer"><?= Icon::svg('chevron-left') ?> <?= t('set.printer') ?></a>
        <span class="lbl-bar__t"><b><?= t('pt.title') ?></b> · <?= View::e(str_replace('x', ' × ', $size)) ?> <?= t('bc.mm') ?></span>
        <button type="button" class="ui-btn ui-btn--dark" data-print><?= Icon::svg('printer') ?> <?= t('common.print') ?></button>
    </div>
    <div class="lbl-notes no-print"><p><?= t('pt.label_hint') ?></p></div>
    <div class="lbl-sheet pt-lsheet<?= implode('', array_map(static fn ($f) => ' f-' . $f, $fields)) ?>" id="lblSheet"
         style="<?= LabelSettings::cssVars($size, $fields) ?>" data-module="<?= $spec['module'] ?>" data-name-min="<?= $spec['name_min'] ?>">
        <div class="pt-frame" data-pt-frame>
            <div class="pt-frame__rx"><?= $ruler((int) $spec['w'] - 4, 'pt-frame__svg') ?></div>
            <b class="pt-frame__size"><?= $spec['w'] ?> × <?= $spec['h'] ?> <?= t('bc.mm') ?></b>
            <span class="pt-frame__t"><?= t('pt.frame') ?></span>
        </div>
        <?php require __DIR__ . '/../barcodes/_label.php'; ?>
    </div>
<?php endif; ?>
<script src="/assets/js/barcode-render.js"></script>
<script src="/assets/js/label-kit.js"></script>
<script src="/assets/js/pages/printer-test.js"></script>
</body>
</html>
