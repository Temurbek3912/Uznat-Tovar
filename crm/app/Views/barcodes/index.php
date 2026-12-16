<?php
/**
 * «Штрихкоды» (этап 7.11, макет 8): плитки товаров с галочкой и числом наклеек, справа наклейка на ленте,
 * размер и что печатать, итог «товаров / наклеек / метров ленты» и одна большая кнопка «Печать».
 * Фильтры, выбор и подсчёт — на месте (assets/js/pages/barcodes.js), выбор переживает перезагрузку (sessionStorage).
 * «Печать» — GET /barcodes/print (p[ID]=N, size, f[]) в этой же вкладке; «Создать код» — POST /barcodes/generate.
 *
 * @var array $products
 * @var array $items       для скрипта: id, name, code, price, qty, cat, catName, sizes, age
 * @var array $categories
 * @var ?array $preset     [id => число или null] — что выбрать сразу (?pick, ?receipt, ?move)
 * @var ?string $source    «Приход №3» / «Перемещение №5»
 * @var string $size
 * @var array $fields
 * @var bool $canGenerate
 * @var callable $thumb
 */
use App\Core\Brand;
use App\Core\Csrf;
use App\Core\Icon;
use App\Core\View;
use App\Services\LabelSettings;

$noCode = array_values(array_filter($products, static fn ($p) => trim((string) $p['barcode']) === ''));
$sizeNames = ['50x30' => t('bc.size_normal'), '58x40' => t('bc.size_big'), '40x25' => t('bc.size_small')];
$fieldNames = ['logo' => t('bc.f_logo'), 'name' => t('bc.f_name'), 'price' => t('bc.f_price'), 'category' => t('bc.f_category'), 'size' => t('bc.f_size')];
$drop = static function (string $key, string $icon, string $label, array $options): string {
    $h = '<details class="ui-drop" data-f="' . $key . '"><summary>' . Icon::svg($icon) . ' <span>' . View::e($label) . '</span> <small data-f-label>'
        . View::e(reset($options)) . '</small> ' . Icon::svg('chevron-down', 'ui-drop__chev') . '</summary><div class="ui-drop__menu">';
    foreach ($options as $val => $text) {
        $h .= '<button type="button" data-v="' . View::e((string) $val) . '"' . ((string) $val === '' ? ' class="is-on"' : '') . '>' . View::e($text) . '</button>';
    }
    return $h . '</div></details>';
};
$catOptions = ['' => t('ui.seg_all')];
foreach ($categories as $c) {
    $catOptions[(string) $c['id']] = $c['name'];
}
$sample = ['name' => t('bp.sample_product'), 'code' => '2000000000039', 'price' => LabelSettings::price(330000), 'category' => t('bc.sample_cat'), 'sizes' => 'S, M, L'];
$first = $products[0] ?? null;
$csrf = Csrf::token();
?>
<div class="ui-ph c-codes bc-ph">
    <div>
        <h1><?= t('bc.title') ?></h1>
        <p><?= t('bc.sub') ?></p>
    </div>
    <?php if ($canGenerate && $noCode): ?>
        <form method="post" action="/barcodes/generate">
            <input type="hidden" name="_csrf" value="<?= View::e($csrf) ?>">
            <button type="submit" class="ui-btn"><?= Icon::svg('barcode') ?> <?= t('bc.make_codes', ['n' => count($noCode)]) ?></button>
        </form>
    <?php endif; ?>
</div>

<ol class="bc-steps" aria-label="<?= t('bc.steps') ?>">
    <li data-bc-step="1"><i aria-hidden="true">1</i><span><b><?= t('bc.step_goods') ?></b><small data-bc-sub="1"></small></span></li>
    <li data-bc-step="2"><i aria-hidden="true">2</i><span><b><?= t('bc.step_label') ?></b><small data-bc-sub="2"></small></span></li>
    <li data-bc-step="3"><i aria-hidden="true">3</i><span><b><?= t('bc.step_print') ?></b><small data-bc-sub="3"></small></span></li>
</ol>

<div class="bc-layout">
    <section class="bc-main" aria-label="<?= t('bc.step_goods') ?>">
        <div class="bc-filters">
            <div class="cl-search bc-search" role="search">
                <?= Icon::svg('search') ?>
                <input type="search" id="bcSearch" placeholder="<?= t('barcodes.search') ?>" aria-label="<?= t('barcodes.search') ?>" autocomplete="off">
            </div>
            <?= $drop('cat', 'tag', t('products.category') . ':', $catOptions) ?>
            <?= $drop('came', 'truck', t('bc.came') . ':', ['' => t('ui.seg_all'), 'today' => t('bc.came_today'), 'week' => t('bc.came_week')]) ?>
            <?= $drop('stock', 'box', t('products.stock_col') . ':', ['' => t('ui.filter_any'), 'yes' => t('gd.stock_yes'), 'out' => t('products.stock_out')]) ?>
            <button type="button" class="ui-btn ui-btn--sm bc-nocode" data-f-nocode aria-pressed="false"><?= Icon::svg('barcode') ?> <?= t('bc.nocode') ?></button>
        </div>

        <?php if ($source !== null): ?>
            <p class="bc-source"><span class="ui-chip ui-chip--info"><?= Icon::svg('truck') ?> <?= View::e($source) ?></span>
                <a href="/barcodes" class="bc-link"><?= t('bc.source_all') ?></a></p>
        <?php endif; ?>

        <div class="bc-selbar">
            <label class="bc-all"><input type="checkbox" id="bcAll"><span><?= t('bc.select_all') ?></span></label>
            <b class="bc-selbar__sum" id="bcSum" aria-live="polite"></b>
            <button type="button" class="bc-link" id="bcClear"><?= t('bc.clear') ?></button>
            <span class="bc-grow"></span>
            <small><?= t('bc.count') ?>:</small>
            <span class="ui-seg" role="group" aria-label="<?= t('bc.count') ?>">
                <button type="button" data-mode="stock" aria-pressed="true"><?= t('bc.mode_stock') ?></button>
                <button type="button" data-mode="one" aria-pressed="false"><?= t('bc.mode_one') ?></button>
                <button type="button" data-mode="manual" aria-pressed="false"><?= t('bc.mode_manual') ?></button>
            </span>
        </div>

        <?php if (!$products): ?>
            <div class="ui-card"><?= View::emptyState('barcode', t('barcodes.empty'), null, null) ?></div>
        <?php else: ?>
            <ul class="bc-tiles" id="bcTiles" role="list">
                <?php foreach ($products as $p): ?>
                    <?php $id = (int) $p['id']; $code = trim((string) $p['barcode']); $img = $thumb($p['photo'] ?? null); $qty = max(0, (int) $p['qty_in_stock']); ?>
                    <li class="bc-tile<?= $code === '' ? ' is-nocode' : '' ?>" data-id="<?= $id ?>">
                        <div class="bc-tile__top">
                            <label class="bc-check"><input type="checkbox" data-pick value="<?= $id ?>"<?= $code === '' ? ' disabled' : '' ?>
                                aria-label="<?= t('bc.pick', ['name' => View::e($p['model'])]) ?>"><span aria-hidden="true"><?= Icon::svg('check') ?></span></label>
                            <?php if ($code !== ''): ?><span class="bc-tile__code num"><?= View::e($code) ?></span>
                            <?php else: ?><span class="ui-chip ui-chip--warn ui-chip--sm"><?= t('bc.no_code') ?></span><?php endif; ?>
                        </div>
                        <?php if ($img !== null): ?><img class="bc-tile__img" src="<?= View::e($img) ?>" alt="" loading="lazy">
                        <?php else: ?><span class="bc-tile__img bc-tile__ini" style="background:<?= View::avatarGradient($p['model']) ?>;" aria-hidden="true"><?= View::e(View::initials($p['model'], 2)) ?></span><?php endif; ?>
                        <b class="bc-tile__name"><?= View::e($p['model']) ?></b>
                        <div class="bc-tile__meta"><span><?= View::e($p['category_name'] ?? '') ?></span><b class="num"><?= View::e(LabelSettings::price($p['sale_price'])) ?></b></div>
                        <div class="bc-tile__foot">
                            <?php if ($code !== ''): ?>
                                <div class="ui-step ui-step--sm" data-ui-step>
                                    <button type="button" data-step="-1" aria-label="<?= t('bc.less') ?>"><?= Icon::svg('minus') ?></button>
                                    <input type="number" min="0" max="<?= LabelSettings::MAX_LABELS ?>" value="<?= $qty ?>" data-n aria-label="<?= t('bc.n_for', ['name' => View::e($p['model'])]) ?>">
                                    <button type="button" data-step="1" aria-label="<?= t('bc.more') ?>"><?= Icon::svg('plus') ?></button>
                                </div>
                                <small><?= t('bc.labels_word') ?><br><?= t('bc.stock_n', ['n' => $qty]) ?></small>
                            <?php elseif ($canGenerate): ?>
                                <form method="post" action="/barcodes/generate" class="bc-tile__gen">
                                    <input type="hidden" name="_csrf" value="<?= View::e($csrf) ?>">
                                    <input type="hidden" name="ids[]" value="<?= $id ?>">
                                    <button type="submit" class="ui-btn ui-btn--sm ui-btn--block"><?= Icon::svg('barcode') ?> <?= t('bc.make_one') ?></button>
                                </form>
                            <?php else: ?>
                                <small class="bc-tile__hint"><?= t('bc.no_code_hint') ?></small>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
            <div class="ui-card bc-nothing" id="bcNothing" hidden><?= View::emptyState('search', t('barcodes.nothing'), null, null) ?></div>
            <div class="bc-float" id="bcFloat">
                <b id="bcFloatSum"></b>
                <button type="submit" form="bcPrintForm" class="ui-btn ui-btn--dark" id="bcFloatPrint" disabled><?= Icon::svg('printer') ?> <?= t('common.print') ?></button>
            </div>
        <?php endif; ?>
    </section>

    <aside class="bc-panel" aria-label="<?= t('bc.step_label') ?>">
        <div class="bc-stage">
            <div class="bc-strip">
                <div class="lbl-sheet bc-preview" id="bcPreview" data-module="<?= LabelSettings::SIZES[$size]['module'] ?>" data-name-min="<?= LabelSettings::SIZES[$size]['name_min'] ?>"
                     style="<?= LabelSettings::cssVars($size, $fields) ?>">
                    <?php $l = $sample; $shop = Brand::name(); $logo = Brand::customLogo(); $initials = Brand::initials(); require __DIR__ . '/_label.php'; ?>
                </div>
            </div>
            <small><?= Icon::svg('printer') ?> <?= t('bc.preview_hint') ?></small>
        </div>
        <form method="get" action="/barcodes/print" id="bcPrintForm">
            <fieldset class="bc-sect">
                <legend class="bc-lbl"><?= t('bc.size') ?></legend>
                <div class="gd-opt2 bc-sizes">
                    <?php foreach (LabelSettings::SIZES as $key => $s): ?>
                        <label><input type="radio" name="size" value="<?= $key ?>"<?= $key === $size ? ' checked' : '' ?>><span><?= $s['w'] ?> × <?= $s['h'] ?><small><?= View::e($sizeNames[$key]) ?></small></span></label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <fieldset class="bc-sect">
                <legend class="bc-lbl"><?= t('bc.what') ?></legend>
                <div class="bc-chips">
                    <?php foreach (LabelSettings::FIELDS as $f): ?>
                        <label><input type="checkbox" name="f[]" value="<?= $f ?>"<?= in_array($f, $fields, true) ? ' checked' : '' ?>><span><?= Icon::svg('check') ?><?= View::e($fieldNames[$f]) ?></span></label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <div class="bc-sect">
                <div class="bc-lsum">
                    <div><b id="bcSumGoods">0</b><small><?= t('bc.sum_goods_word') ?></small></div>
                    <div><b id="bcSumLabels">0</b><small><?= t('bc.sum_labels_word') ?></small></div>
                    <div><b id="bcSumTape">0</b><small><?= t('bc.sum_tape_word') ?></small></div>
                </div>
                <p class="bc-limit" id="bcLimit" hidden><?= t('bc.limit', ['n' => LabelSettings::MAX_LABELS]) ?></p>
            </div>
            <div class="bc-sect">
                <input type="hidden" name="go" value="1">
                <div id="bcPicked"></div>
                <button type="submit" class="ui-btn ui-btn--dark ui-btn--lg ui-btn--block" id="bcPrint" disabled><?= Icon::svg('printer') ?> <?= t('common.print') ?></button>
                <p class="bc-help"><?= t('bc.print_hint') ?></p>
            </div>
        </form>
    </aside>
</div>

<?= View::data('bc-data', [
    'items' => $items,
    'preset' => $preset,
    'sizes' => LabelSettings::SIZES,
    'max' => LabelSettings::MAX_LABELS,
    'gap' => LabelSettings::GAP_MM,
    'csrf' => $csrf,
    'firstCode' => $first !== null ? (string) ($first['barcode'] ?? '') : '',
    'sample' => $sample,
    'txt' => [
        'goods' => t('bc.step_goods_sub', ['n' => '{n}', 'm' => '{m}']),
        'label' => t('bc.step_label_sub', ['size' => '{size}']),
        'print' => t('bc.sum_labels', ['n' => '{n}']),
        'sum' => t('bc.selbar_sum', ['n' => '{n}', 'm' => '{m}']),
        'm' => t('bc.meters'),
    ],
]) ?>
<script src="/assets/js/barcode-render.js"></script>
<script src="/assets/js/label-kit.js"></script>
<script src="/assets/js/pages/barcodes.js"></script>
