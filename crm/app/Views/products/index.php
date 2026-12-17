<?php
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Icon;
use App\Core\Upload;
use App\Core\View;
/**
 * «Товары» (этап 7.6, макет 5). Фильтры — выпадающие ui-drop ссылками (без JS); «Новый товар» — панель справа
 * (assets/js/pages/products-index.js: размеры, «+ новая категория», штрихкод с бирки, число наклеек).
 * @var array $products
 * @var array $state       q, cat, stock, sort
 * @var string $view
 * @var array $categories  id, name, color, icon
 * @var array|null $drawer open, old, errors (null — нет права products.manage)
 * @var array $variants   product_id => размеры с остатком (этап 7.17)
 */
$canManage = Auth::can('products.manage');
$canReceive = Auth::can('products.receive');
$canLabel = Auth::can('labels.print');
$canCost = Auth::can('products.view_cost');
$url = static function (array $over = []) use ($state): string {
    $s = array_filter(array_merge($state, $over), static fn ($v) => $v !== '' && $v !== null);
    return '/products' . ($s ? '?' . http_build_query($s) : '');
};
$filtered = $state['q'] !== '' || $state['cat'] !== '' || $state['stock'] !== '';
// Размеры товара (этап 7.17): у товара с размерами — остаток у каждого («S · 2»), иначе прежняя справочная строка.
$sizeChips = static function (array $p) use ($variants): string {
    $rows = $variants[(int) $p['id']] ?? [];
    if (!$rows) {
        return !empty($p['sizes']) ? '<span class="gd-sizes">' . View::e($p['sizes']) . '</span>' : '';
    }
    $out = '<span class="gd-vsizes">';
    foreach ($rows as $v) {
        $zero = (int) $v['qty'] <= 0 ? ' is-zero' : '';
        $out .= '<span class="gd-vsize' . $zero . '">' . View::e($v['name']) . ' <b>' . (int) $v['qty'] . '</b></span>';
    }
    return $out . '</span>';
};
$catById = [];
foreach ($categories as $c) {
    $catById[$c['id']] = $c;
}
$catOptions = ['' => t('ui.seg_all')];
foreach ($categories as $c) {
    $catOptions[(string) $c['id']] = $c['name'];
}
$stockOptions = ['' => t('ui.filter_any'), 'yes' => t('gd.stock_yes'), 'low' => t('products.stock_low'), 'out' => t('products.stock_out')];
$sortOptions = ['' => t('gd.sort_new'), 'name' => t('gd.sort_name'), 'price' => t('gd.sort_price'), 'cheap' => t('gd.sort_cheap'), 'stock' => t('gd.sort_stock')];
$drop = static function (string $key, string $icon, string $label, array $options, string $current) use ($url): string {
    $h = '<details class="ui-drop' . ($current !== '' ? ' is-on' : '') . '" data-drop="' . $key . '"><summary>' . Icon::svg($icon) . ' <span class="cl-drop-l">' . View::e($label) . '</span>'
        . ' <small>' . View::e($options[$current] ?? reset($options)) . '</small> ' . Icon::svg('chevron-down', 'ui-drop__chev') . '</summary><div class="ui-drop__menu">';
    foreach ($options as $val => $text) {
        $h .= '<a href="' . View::e($url([$key => (string) $val])) . '"' . ((string) $val === $current ? ' aria-current="true"' : '') . '>' . View::e($text) . '</a>';
    }
    return $h . '</div></details>';
};
// Бейдж — остаток В МАГАЗИНЕ (что можно продать, этап 7.7); если что-то лежит на складе — подпись «склад: N».
$stockChip = static function (array $p): string {
    $qty = (int) $p['shop_qty'];
    $wh = (int) $p['wh_qty'];
    $whNote = $wh > 0 ? '<small class="gd-wh">' . t('gd.wh_note', ['n' => $wh]) . '</small>' : '';
    if ($qty <= 0) {
        return '<span class="ui-chip ui-chip--bad ui-chip--sm">' . t('gd.stock_none') . '</span>' . $whNote;
    }
    $tone = $qty <= (int) $p['min_stock_alert'] ? 'warn' : 'ok';
    return '<span class="ui-chip ui-chip--' . $tone . ' ui-chip--sm">' . $qty . ' ' . t('common.pcs_short') . '</span>' . $whNote;
};
$catChip = static function (array $p): string {
    if (empty($p['category_name'])) {
        return '<span class="gd-tag gd-tag--none">' . t('products.no_category') . '</span>';
    }
    return '<span class="gd-tag c-' . View::e($p['category_color'] ?: 'goods') . '">' . Icon::svg($p['category_icon'] ?: 'tag') . View::e($p['category_name']) . '</span>';
};
$thumb = static function (array $p, string $cls): string {
    if (!empty($p['photo'])) {
        return '<img class="' . $cls . '" src="' . View::e(Upload::thumbUrl($p['photo'])) . '" alt="" loading="lazy">';
    }
    return '<span class="' . $cls . ' gd-ini" style="background:' . View::avatarGradient($p['model']) . ';" aria-hidden="true">' . View::e(View::initials($p['model'], 2)) . '</span>';
};
$actions = static function (array $p) use ($canManage, $canLabel): string {
    $id = (int) $p['id'];
    $name = View::e($p['model']);
    $h = '';
    if ($canManage) {
        $h .= '<a class="ui-btn ui-btn--sm ui-btn--icon" href="/products/' . $id . '/edit" title="' . t('common.edit') . '" aria-label="' . t('common.edit') . ': ' . $name . '">' . Icon::svg('pencil') . '</a>';
    }
    if ($canLabel && !empty($p['barcode'])) {
        $h .= '<a class="ui-btn ui-btn--sm ui-btn--icon" href="/barcodes?pick=' . $id . '" title="' . t('gd.labels') . '" aria-label="' . t('gd.labels') . ': ' . $name . '">' . Icon::svg('barcode') . '</a>';
    }
    return $h;
};
?>
<?php $drawerHere = $drawer !== null; require __DIR__ . '/../partials/goods_head.php'; ?>

<div class="cl-filters gd-filters">
    <form method="get" action="/products" class="cl-search" role="search">
        <?php foreach (['cat', 'stock', 'sort'] as $k): ?>
            <?php if ($state[$k] !== ''): ?><input type="hidden" name="<?= $k ?>" value="<?= View::e($state[$k]) ?>"><?php endif; ?>
        <?php endforeach; ?>
        <?= Icon::svg('search') ?>
        <input type="search" name="q" value="<?= View::e($state['q']) ?>" placeholder="<?= t('products.search_placeholder') ?>" aria-label="<?= t('products.search_placeholder') ?>" autocomplete="off">
    </form>
    <?= $drop('cat', 'tag', t('products.category') . ':', $catOptions, $state['cat']) ?>
    <?= $drop('stock', 'box', t('products.stock_col') . ':', $stockOptions, $state['stock']) ?>
    <?= $drop('sort', 'filter', t('ui.filter_sort') . ':', $sortOptions, $state['sort']) ?>
    <?php if ($filtered): ?><a class="ui-btn ui-btn--ghost ui-btn--sm" href="<?= View::e($url(['q' => '', 'cat' => '', 'stock' => ''])) ?>"><?= Icon::svg('x') ?> <?= t('products.reset_filters') ?></a><?php endif; ?>
    <nav class="ui-mode gd-mode" aria-label="<?= t('products.view') ?>">
        <a href="<?= View::e($url(['view' => 'table'])) ?>"<?= $view === 'table' ? ' aria-current="true"' : '' ?> title="<?= t('products.view_table') ?>" aria-label="<?= t('products.view_table') ?>"><?= Icon::svg('list') ?></a>
        <a href="<?= View::e($url(['view' => 'grid'])) ?>"<?= $view === 'grid' ? ' aria-current="true"' : '' ?> title="<?= t('products.view_grid') ?>" aria-label="<?= t('products.view_grid') ?>"><?= Icon::svg('grid') ?></a>
    </nav>
</div>

<?php $whSum = array_sum(array_map(static fn ($p) => max(0, (int) $p['wh_qty']), $products)); ?>
<p class="cl-sum"><span><?= t('gd.sum', ['n' => count($products), 'qty' => array_sum(array_map(static fn ($p) => max(0, (int) $p['shop_qty']), $products))]) ?></span>
    <?php if ($whSum > 0): ?><a href="/products/stock"><?= t('gd.sum_wh', ['n' => $whSum]) ?></a><?php endif; ?></p>

<?php if (!$products): ?>
    <div class="ui-card">
        <?php if ($filtered): ?>
            <?= View::emptyState('search', t('products.nothing_found'), $url(['q' => '', 'cat' => '', 'stock' => '']), t('products.reset_filters')) ?>
        <?php else: ?>
            <?= View::emptyState('box', t('products.empty_shop'), $canManage ? '/products?new=1' : null, $canManage ? t('products.add_first') : null) ?>
        <?php endif; ?>
    </div>
<?php elseif ($view === 'table'): ?>
    <div class="ui-card gd-list">
        <table class="gd-table">
            <thead><tr>
                <th scope="col"><?= t('common.product') ?></th>
                <th scope="col" class="num"><?= t('gd.col_price') ?></th>
                <th scope="col" class="num"><?= t('products.stock_col') ?></th>
                <th scope="col"><span class="sr-only"><?= t('common.actions') ?></span></th>
            </tr></thead>
            <tbody>
            <?php foreach ($products as $p): ?>
                <tr data-product="<?= (int) $p['id'] ?>">
                    <td>
                        <div class="gd-name">
                            <?= $thumb($p, 'gd-thumb') ?>
                            <div>
                                <b><?= View::e($p['model']) ?></b>
                                <small class="gd-meta"><?= $catChip($p) ?> <?= $sizeChips($p) ?></small>
                            </div>
                        </div>
                    </td>
                    <td class="num"><b class="money"><?= View::money($p['sale_price']) ?></b></td>
                    <td class="num"><?= $stockChip($p) ?></td>
                    <td><div class="gd-acts"><?= $actions($p) ?></div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php else: ?>
    <div class="gd-grid">
        <?php foreach ($products as $p): ?>
            <article class="gd-card" data-product="<?= (int) $p['id'] ?>">
                <div class="gd-card__photo"><?= $thumb($p, 'gd-card__img') ?><span class="gd-card__stock"><?= $stockChip($p) ?></span></div>
                <div class="gd-card__body">
                    <b><?= View::e($p['model']) ?></b>
                    <small class="gd-meta"><?= $catChip($p) ?></small>
                    <?php if ($sizeChips($p) !== ''): ?><small class="gd-meta"><?= $sizeChips($p) ?></small><?php endif; ?>
                    <span class="gd-card__price money"><?= View::money($p['sale_price']) ?></span>
                </div>
                <?php if ($canManage || $canLabel || $canMove): ?><div class="gd-acts gd-card__foot"><?= $actions($p) ?></div><?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($drawer !== null): ?>
<?php
$old = $drawer['old'];
$oldSizes = [];
foreach ((array) ($old['size_name'] ?? []) as $i => $n) {
    $oldSizes[(string) $n] = (int) (($old['size_qty'] ?? [])[$i] ?? 0);
}
$presets = ['XS', 'S', 'M', 'L', 'XL', 'XXL'];
foreach (array_keys($oldSizes) as $n) {
    if ($n !== '' && !in_array($n, $presets, true)) {
        $presets[] = $n;
    }
}
$mode = ($old['barcode_mode'] ?? 'auto') === 'tag' ? 'tag' : 'auto';
?>
<div class="modal-backdrop ui-drawer-scrim" id="productDrawer" style="display:none;"<?= $drawer['open'] ? ' data-open-now' : '' ?>>
    <div class="modal-box ui-drawer gd-drawer">
        <h2 id="productDrawerTitle"><?= t('products.new_title') ?></h2>
        <button type="button" class="modal-close" aria-label="<?= t('common.close') ?>"><?= Icon::svg('x') ?></button>
        <?php foreach ($drawer['errors'] as $err): ?>
            <div class="alert alert-danger" role="alert"><?= Icon::svg('alert') ?> <span><?= View::e($err) ?></span></div>
        <?php endforeach; ?>
        <form method="post" action="/products" enctype="multipart/form-data" id="productForm" class="gd-form">
            <?= Csrf::field() ?>
            <div class="gd-drop-zone">
                <span class="gd-photo-prev" id="productPhotoPreview" aria-live="polite"><?= Icon::svg('camera') ?></span>
                <div>
                    <b id="productPhotoTitle"><?= t('products.photo_optional') ?></b>
                    <small><?= t('gd.photo_hint') ?></small>
                    <div class="cl-photo-pick">
                        <label class="ui-btn ui-btn--sm" for="productPhoto"><?= Icon::svg('receipt') ?> <?= t('cl.photo_file') ?></label>
                        <input type="file" id="productPhoto" name="photo" accept="image/jpeg,image/png,image/webp" class="cl-file">
                        <button type="button" id="productCam" class="ui-btn ui-btn--sm"><?= Icon::svg('camera') ?> <?= t('common.take_photo') ?></button>
                    </div>
                </div>
            </div>
            <label class="gd-field">
                <span><?= t('gd.name') ?></span>
                <input type="text" name="model" maxlength="150" required value="<?= View::e($old['model'] ?? '') ?>" placeholder="<?= t('products.model_placeholder') ?>" autocomplete="off">
            </label>
            <div class="gd-field">
                <label for="productCat"><?= t('products.category') ?></label>
                <select id="productCat" name="category_id">
                    <option value=""><?= t('products.no_category') ?></option>
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= $c['id'] ?>"<?= (string) $c['id'] === (string) ($old['category_id'] ?? ($state['cat'] ?? '')) ? ' selected' : '' ?>><?= View::e($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <button type="button" class="gd-link" data-new-cat aria-expanded="false"><?= Icon::svg('plus') ?> <?= t('gd.new_cat') ?></button>
                <div class="gd-newcat" id="newCatBox" hidden>
                    <input type="text" id="newCatName" maxlength="100" placeholder="<?= t('categories.new_placeholder') ?>" aria-label="<?= t('categories.name') ?>" autocomplete="off">
                    <button type="button" class="ui-btn ui-btn--sm ui-btn--accent c-goods" id="newCatAdd"><?= Icon::svg('check') ?> <?= t('gd.new_cat_add') ?></button>
                </div>
                <p class="field-hint" id="newCatMsg" role="status" hidden></p>
            </div>
            <div class="gd-two">
                <label class="gd-field">
                    <span><?= t('products.sale_price') ?></span>
                    <input type="text" inputmode="decimal" data-money data-money-min="0.01" name="sale_price" required value="<?= View::e($old['sale_price'] ?? '') ?>">
                </label>
                <?php if ($canCost): // закупку видит только тот, кому выдано (этап 7.8) ?>
                <label class="gd-field">
                    <span><?= t('gd.cost') ?> <?= Icon::svg('lock', 'gd-lock') ?></span>
                    <input type="text" inputmode="decimal" data-money name="purchase_price" value="<?= View::e($old['purchase_price'] ?? '') ?>">
                </label>
                <?php endif; ?>
            </div>
            <fieldset class="gd-fs">
                <legend><?= t('gd.sizes') ?></legend>
                <div class="gd-sizes-pick" id="sizesPick">
                    <?php foreach ($presets as $s): $n = $oldSizes[$s] ?? 0; ?>
                        <span class="gd-size<?= $n > 0 ? ' is-on' : '' ?>" data-size>
                            <button type="button" aria-pressed="<?= $n > 0 ? 'true' : 'false' ?>"><?= View::e($s) ?></button>
                            <input type="hidden" name="size_name[]" value="<?= View::e($s) ?>">
                            <input type="number" name="size_qty[]" min="0" max="10000" value="<?= $n ?>" aria-label="<?= View::e(t('gd.size_qty', ['size' => $s])) ?>"<?= $n > 0 ? '' : ' hidden' ?>>
                        </span>
                    <?php endforeach; ?>
                    <button type="button" class="gd-size-add" id="sizeAdd" aria-label="<?= t('gd.size_add') ?>" title="<?= t('gd.size_add') ?>"><?= Icon::svg('plus') ?></button>
                </div>
                <p class="field-hint" id="sizesHint"><?= t('gd.sizes_hint') ?></p>
                <label class="gd-field gd-qty" id="qtyField">
                    <span><?= t('products.qty_arrived') ?></span>
                    <input type="number" name="qty_in_stock" min="0" max="100000" value="<?= (int) ($old['qty_in_stock'] ?? 1) ?>">
                </label>
            </fieldset>
            <fieldset class="gd-fs">
                <legend><?= t('products.barcode') ?></legend>
                <div class="gd-opt2">
                    <label><input type="radio" name="barcode_mode" value="auto"<?= $mode === 'auto' ? ' checked' : '' ?>><span><?= t('gd.code_auto') ?></span></label>
                    <label><input type="radio" name="barcode_mode" value="tag"<?= $mode === 'tag' ? ' checked' : '' ?>><span><?= t('gd.code_tag') ?></span></label>
                </div>
                <p class="field-hint" data-code-pane="auto"<?= $mode === 'tag' ? ' hidden' : '' ?>><?= Icon::svg('barcode') ?> <?= t('gd.code_auto_hint') ?></p>
                <label class="gd-field" data-code-pane="tag"<?= $mode === 'auto' ? ' hidden' : '' ?>>
                    <span><?= t('gd.code_tag_hint') ?></span>
                    <input type="text" name="barcode" id="productBarcode" maxlength="50" value="<?= View::e($old['barcode'] ?? '') ?>" autocomplete="off" inputmode="numeric">
                </label>
            </fieldset>
            <?php if ($canLabel): ?>
                <label class="ui-switch ui-switch--row c-goods"><input type="checkbox" role="switch" name="print_labels" value="1"<?= !empty($old['print_labels']) || !$old ? ' checked' : '' ?>><span class="ui-switch__track" aria-hidden="true"></span><span id="printLabel"><?= t('gd.print_n', ['n' => 1]) ?></span></label>
            <?php endif; ?>
            <div class="gd-form__foot">
                <button type="button" class="ui-btn" data-drawer-cancel><?= t('common.cancel') ?></button>
                <button type="submit" class="ui-btn ui-btn--accent c-goods"><?= Icon::svg('check') ?> <?= t('common.save') ?></button>
            </div>
        </form>
    </div>
</div>
<?= View::data('products-data', ['printN' => t('gd.print_n', ['n' => '{n}']), 'sizeTotal' => t('gd.sizes_total', ['n' => '{n}']),
    'sizesHint' => t('gd.sizes_hint'), 'sizePrompt' => t('gd.size_prompt'), 'sizeQty' => t('gd.size_qty', ['size' => '{size}']),
    'catAdded' => t('gd.cat_added', ['name' => '{name}']), 'catExists' => t('gd.cat_exists'), 'catFail' => t('gd.cat_fail'),
    'photoOk' => t('gd.photo_ok')]) ?>
<script src="/assets/js/webcam-capture.js"></script>
<script src="/assets/js/pages/products-index.js"></script>
<?php endif; ?>
