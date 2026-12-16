<?php
/**
 * Значок вкладки/окна и manifest магазина (white-label, этап 6): свой логотип из «Настройки → Магазин» или значок
 * программы. Подключается в <head> всех страниц, включая печатные.
 */
use App\Core\Brand;
use App\Core\View;
?>
    <link rel="icon" type="<?= View::e(Brand::iconType()) ?>" href="<?= View::e(Brand::iconUrl()) ?>">
    <link rel="apple-touch-icon" href="<?= View::e(Brand::iconUrl()) ?>">
    <?php /* с cookie: по сети manifest отдаётся только устройству с ключом (7.14) */ ?>
    <link rel="manifest" href="/manifest.json" crossorigin="use-credentials">
