<?php
/**
 * «Так будет выглядеть» (этап 7.10, макет 12): меню программы, окно, рабочий стол со значком у часов, наклейка.
 * Общий для «Настройки → Магазин и логотип» и мастера первого запуска. Меняется на лету при вводе названия и выборе
 * логотипа — assets/js/pages/brand-preview.js (поля формы с data-bp-name / data-bp-logo / data-bp-remove).
 *
 * @var string $bpName    название (как сейчас в форме)
 * @var ?string $bpLogo   адрес своего логотипа или null (тогда квадрат с инициалами)
 * @var string $bpSub     подпись под названием в меню (филиал) — может быть пустой
 */
use App\Core\Brand;
use App\Core\View;

$bpName = $bpName !== '' ? $bpName : Brand::DEFAULT_NAME;
$bpIni = Brand::initials($bpName);
$bpMark = static function (string $cls) use ($bpLogo, $bpIni): string {
    return '<span class="bp-mark ' . $cls . '" data-bp-mark>'
        . ($bpLogo !== null ? '<img src="' . View::e($bpLogo) . '" alt="">' : '<span class="bp-ini">' . View::e($bpIni) . '</span>')
        . '</span>';
};
?>
<div class="bp" data-bp aria-live="polite" data-bp-default="<?= View::e(Brand::DEFAULT_NAME) ?>">
    <figure class="bp-card">
        <figcaption><?= t('bp.menu') ?></figcaption>
        <div class="bp-menu"><?= $bpMark('bp-mark--40') ?><span class="bp-menu__t"><b data-bp-text><?= View::e($bpName) ?></b><?php if ($bpSub !== ''): ?><small><?= View::e($bpSub) ?></small><?php endif; ?></span></div>
    </figure>
    <figure class="bp-card">
        <figcaption><?= t('bp.window') ?></figcaption>
        <div class="bp-win"><div class="bp-win__tab"><?= $bpMark('bp-mark--16') ?><span class="bp-win__t"><?= t('nav.home') ?> — <span data-bp-text><?= View::e($bpName) ?></span></span><span class="bp-win__x" aria-hidden="true">✕</span></div><div class="bp-win__body"></div></div>
    </figure>
    <figure class="bp-card">
        <figcaption><?= t('bp.desktop') ?></figcaption>
        <div class="bp-desk">
            <div class="bp-desk__sc"><?= $bpMark('bp-mark--40') ?><span data-bp-text><?= View::e($bpName) ?></span></div>
            <div class="bp-desk__tip"><?= t('bp.tray_tip', ['name' => '<span data-bp-text>' . View::e($bpName) . '</span>']) ?></div>
            <div class="bp-desk__bar"><span>RU</span><?= $bpMark('bp-mark--16') ?><span>12:40</span></div>
        </div>
    </figure>
    <figure class="bp-card">
        <figcaption><?= t('bp.label') ?></figcaption>
        <div class="bp-label" aria-hidden="true">
            <div class="bp-label__top"><?= $bpMark('bp-mark--12 bp-mark--bw') ?><span class="bp-label__shop" data-bp-text><?= View::e($bpName) ?></span></div>
            <div class="bp-label__name"><?= t('bp.sample_product') ?></div>
            <div class="bp-label__bars"></div>
            <div class="bp-label__code">2000000000039</div>
            <div class="bp-label__price"><?= View::e(View::money(330000)) ?></div>
        </div>
    </figure>
</div>
