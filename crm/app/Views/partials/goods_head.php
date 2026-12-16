<?php
/**
 * Заголовок раздела «Товары» (этап 7.6, макеты 5–7): «Товары» и кнопки «Приход товара» / «Новый товар» — каждая по
 * своему праву. На списке товаров «Новый товар» открывает панель справа, на других вкладках ведёт на /products?new=1.
 * @var bool $drawerHere  панель «Новый товар» есть на этой странице
 */
use App\Core\Auth;
use App\Core\Icon;

$drawerHere = $drawerHere ?? false;
?>
<div class="ui-ph gd-ph">
    <h1><?= t('nav.products') ?></h1>
    <?php if (Auth::can('products.receive')): ?>
        <a href="/products/receive" class="ui-btn"><?= Icon::svg('truck') ?> <?= t('gd.receive_btn') ?></a>
    <?php endif; ?>
    <?php if (Auth::can('products.manage')): ?>
        <?php if ($drawerHere): ?>
            <button type="button" class="ui-btn ui-btn--accent c-goods" data-drawer-open="productDrawer" aria-expanded="false"><?= Icon::svg('plus') ?> <?= t('products.new_title') ?></button>
        <?php else: ?>
            <a href="/products?new=1" class="ui-btn ui-btn--accent c-goods"><?= Icon::svg('plus') ?> <?= t('products.new_title') ?></a>
        <?php endif; ?>
    <?php endif; ?>
</div>
