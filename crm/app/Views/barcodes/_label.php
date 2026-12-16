<?php
/**
 * Одна наклейка (этап 7.11) — общая для печатной страницы и предпросмотра на экране «Штрихкоды».
 * Сетка с фиксированными строками (высоты — CSS-переменные --l-* на родителе .lbl-sheet, см. LabelSettings::cssVars):
 * шапка (логотип + магазин по центру) · название в 2 строки по центру · полосы · цифры · воздух ≥ 2 мм · цена.
 * Что печатать — классы f-logo, f-name, f-price, f-category, f-size на .lbl-sheet (выключенное не показывается).
 * Полосы и цифры рисует assets/js/label-kit.js по data-code (EAN-13 или Code 128), он же уменьшает шрифт длинного
 * названия и переводит логотип в чёрно-белый.
 *
 * @var array $l          name, code, price, category, sizes
 * @var string $shop      название магазина
 * @var ?string $logo     свой логотип или null — тогда квадрат с инициалами
 * @var string $initials
 */
use App\Core\View;
?>
<div class="lbl" data-code="<?= View::e($l['code']) ?>">
    <div class="lbl__head"><?php if ($logo !== null): ?><img class="lbl__logo" src="<?= View::e($logo) ?>" alt=""><?php else: ?><span class="lbl__mono"><?= View::e($initials) ?></span><?php endif; ?><span class="lbl__shop"><?= View::e($shop) ?></span></div>
    <div class="lbl__name"><span><?= View::e($l['name']) ?></span></div>
    <div class="lbl__code"><svg class="lbl__bars" aria-hidden="true"></svg></div>
    <div class="lbl__digits"><?= View::e($l['code']) ?></div>
    <div class="lbl__price"><small><span class="lbl__cat"><?= View::e($l['category']) ?></span><span class="lbl__size"><?= View::e($l['sizes']) ?></span></small><b><?= View::e($l['price']) ?></b></div>
</div>
