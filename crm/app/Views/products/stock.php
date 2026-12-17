<?php
use App\Core\Csrf;
use App\Core\FormOnce;
use App\Core\Icon;
use App\Core\Privacy;
use App\Core\Upload;
use App\Core\View;
/**
 * «Товары → Склад» (этап 7.7, макет 14): карточки «на складе / в магазине / в магазине кончается, на складе есть»,
 * таблица с двумя остатками и галочками, справа «Переместить» (направление, количества, наклейки на перемещённое),
 * последние перемещения. Панель и подписи «было → станет» ведёт assets/js/pages/stock.js; без JS форма тоже работает.
 * @var array $rows      id, model, sizes, barcode, photo, min_stock_alert, shop_qty, wh_qty, category_*
 * @var array $kpi       wh_qty, wh_items, wh_cost, shop_qty, shop_items, low_items, all_items
 * @var string $show     wh | low | all
 * @var string $q
 * @var bool $canMove
 * @var bool $canLabel
 * @var bool $canCost
 * @var array $recent
 * @var int $done
 * @var string $dir      shop | warehouse — выбранное направление
 * Закупка склада — только с products.view_cost и только при показанных суммах (режим скрытности 7.3).
 */
$pcs = t('common.pcs_short');
$url = static function (array $over = []) use ($show, $q): string {
    $s = array_filter(array_merge(['show' => $show === 'wh' ? '' : $show, 'q' => $q], $over), static fn ($v) => $v !== '' && $v !== null);
    return '/products/stock' . ($s ? '?' . http_build_query($s) : '');
};
$chip = static function (int $qty, int $min) use ($pcs): string {
    if ($qty <= 0) {
        return '<span class="ui-chip ui-chip--bad ui-chip--sm">' . t('gd.stock_none') . '</span>';
    }
    return '<span class="ui-chip ui-chip--' . ($qty <= $min ? 'warn' : 'ok') . ' ui-chip--sm">' . $qty . ' ' . $pcs . '</span>';
};
$thumb = static function (array $p): string {
    if (!empty($p['photo'])) {
        return '<img class="gd-thumb" src="' . View::e(Upload::thumbUrl($p['photo'])) . '" alt="" loading="lazy">';
    }
    return '<span class="gd-thumb gd-ini" style="background:' . View::avatarGradient($p['model']) . ';" aria-hidden="true">' . View::e(View::initials($p['model'], 2)) . '</span>';
};
$dirText = static fn (string $to): string => $to === 'shop' ? t('st.to_shop') : t('st.to_wh');
?>
<?php require __DIR__ . '/../partials/goods_head.php'; ?>

<div class="ui-kpis st-kpis">
    <div class="ui-kpi"><span><?= t('st.kpi_wh') ?></span><b><?= (int) $kpi['wh_qty'] ?> <em><?= $pcs ?></em></b>
        <small><?= t('st.items', ['n' => (int) $kpi['wh_items']]) ?><?php if ($canCost): ?> · <?= t('st.kpi_wh_cost') ?> <?= Privacy::shown() ? '<span class="money">' . View::money($kpi['wh_cost']) . '</span>' : Privacy::maskHtml() ?><?php endif; ?></small></div>
    <div class="ui-kpi"><span><?= t('st.kpi_shop') ?></span><b><?= (int) $kpi['shop_qty'] ?> <em><?= $pcs ?></em></b>
        <small><?= t('st.items', ['n' => (int) $kpi['shop_items']]) ?></small></div>
    <a class="ui-kpi<?= $kpi['low_items'] > 0 ? ' ui-kpi--warn' : '' ?> st-kpi-link" href="<?= View::e($url(['show' => 'low'])) ?>"><span><?= t('st.kpi_low') ?></span>
        <b><?= (int) $kpi['low_items'] ?> <em><?= t('st.items_word') ?></em></b><small><?= $kpi['low_items'] > 0 ? t('st.kpi_low_sub') : t('st.kpi_low_ok') ?></small></a>
</div>

<div class="cl-filters gd-filters">
    <form method="get" action="/products/stock" class="cl-search" role="search">
        <?php if ($show !== 'wh'): ?><input type="hidden" name="show" value="<?= View::e($show) ?>"><?php endif; ?>
        <?= Icon::svg('search') ?>
        <input type="search" name="q" value="<?= View::e($q) ?>" placeholder="<?= t('products.search_placeholder') ?>" aria-label="<?= t('products.search_placeholder') ?>" autocomplete="off">
    </form>
    <nav class="ui-seg ui-seg--scroll" aria-label="<?= t('nav.warehouse') ?>">
        <a href="<?= View::e($url(['show' => ''])) ?>"<?= $show === 'wh' ? ' aria-current="page"' : '' ?>><?= t('st.seg_wh') ?> <i><?= (int) $kpi['wh_items'] ?></i></a>
        <a href="<?= View::e($url(['show' => 'low'])) ?>"<?= $show === 'low' ? ' aria-current="page"' : '' ?>><?= t('st.seg_low') ?> <i<?= $kpi['low_items'] > 0 ? ' class="is-bad"' : '' ?>><?= (int) $kpi['low_items'] ?></i></a>
        <a href="<?= View::e($url(['show' => 'all'])) ?>"<?= $show === 'all' ? ' aria-current="page"' : '' ?>><?= t('st.seg_all') ?> <i><?= (int) $kpi['all_items'] ?></i></a>
    </nav>
</div>

<form method="post" action="/products/stock/move" id="stockForm" class="st<?= $canMove ? '' : ' st--view' ?>">
    <?php if ($canMove): ?><?= Csrf::field() ?><?= FormOnce::field() ?><input type="hidden" name="redirect" value="<?= View::e($url()) ?>"><?php endif; ?>
    <div class="ui-card gd-list st-list">
        <?php if (!$rows): ?>
            <?php if ($q !== ''): ?>
                <?= View::emptyState('search', t('products.nothing_found'), $url(['q' => '']), t('products.reset_filters')) ?>
            <?php elseif ($show === 'low'): ?>
                <?= View::emptyState('check', t('st.empty_low'), null, null) ?>
            <?php else: ?>
                <?= View::emptyState('store', t('st.empty_wh'), $canMove ? $url(['show' => 'all']) . '&dir=warehouse' : null, $canMove ? t('st.empty_wh_link') : null) ?>
            <?php endif; ?>
        <?php else: ?>
        <table class="gd-table st-table">
            <thead><tr>
                <?php if ($canMove): ?><th scope="col"><span class="sr-only"><?= t('st.col_pick') ?></span></th><?php endif; ?>
                <th scope="col"><?= t('common.product') ?></th>
                <th scope="col" class="num"><?= t('st.col_shop') ?></th>
                <th scope="col" class="num"><?= t('st.col_wh') ?></th>
                <?php if ($canMove): ?><th scope="col"><?= t('st.col_move') ?></th><?php endif; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($rows as $p): $id = (int) $p['id']; $shop = (int) $p['shop_qty']; $wh = (int) $p['wh_qty']; ?>
                <tr data-stock-row data-id="<?= $id ?>" data-shop="<?= $shop ?>" data-wh="<?= $wh ?>" data-name="<?= View::e($p['model']) ?>">
                    <?php if ($canMove): ?>
                        <td class="st-pick"><label class="st-box"><input type="checkbox" name="items[<?= $id ?>][on]" value="1" aria-label="<?= View::e(t('st.pick', ['name' => $p['model']])) ?>"><span aria-hidden="true"><?= Icon::svg('check') ?></span></label></td>
                    <?php endif; ?>
                    <td>
                        <div class="gd-name">
                            <?= $thumb($p) ?>
                            <div>
                                <b><?= View::e($p['model']) ?></b>
                                <small class="gd-meta">
                                    <?php if (!empty($p['category_name'])): ?><span class="gd-tag c-<?= View::e($p['category_color'] ?: 'goods') ?>"><?= Icon::svg($p['category_icon'] ?: 'tag') ?><?= View::e($p['category_name']) ?></span><?php endif; ?>
                                    <?php if (!empty($p['sizes'])): ?><span class="gd-sizes"><?= View::e($p['sizes']) ?></span><?php endif; ?>
                                </small>
                            </div>
                        </div>
                    </td>
                    <td class="num" data-label="<?= t('st.col_shop') ?>"><?= $chip($shop, (int) $p['min_stock_alert']) ?></td>
                    <td class="num" data-label="<?= t('st.col_wh') ?>"><b class="st-wh"><?= $wh > 0 ? $wh . ' ' . $pcs : '—' ?></b></td>
                    <?php if ($canMove): ?>
                        <td class="st-qty">
                            <div class="ui-step ui-step--sm" data-ui-step>
                                <button type="button" data-step="-1" aria-label="<?= t('ui.less') ?>"><?= Icon::svg('minus') ?></button>
                                <input type="number" name="items[<?= $id ?>][qty]" value="1" min="1" max="<?= max(1, $dir === 'shop' ? $wh : $shop) ?>" step="1" aria-label="<?= View::e(t('st.qty_for', ['name' => $p['model']])) ?>">
                                <button type="button" data-step="1" aria-label="<?= t('ui.more') ?>"><?= Icon::svg('plus') ?></button>
                            </div>
                        </td>
                    <?php endif; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>

    <aside class="ui-panel st-panel" aria-labelledby="stPanelH">
        <?php if ($canMove): ?>
            <h2 id="stPanelH" class="st-h"><?= Icon::svg('swap') ?> <?= t('st.panel') ?></h2>
            <div class="gd-opt2" role="radiogroup" aria-label="<?= t('st.panel') ?>">
                <label><input type="radio" name="to" value="warehouse"<?= $dir === 'warehouse' ? ' checked' : '' ?>><span><?= t('st.to_wh') ?></span></label>
                <label><input type="radio" name="to" value="shop"<?= $dir === 'shop' ? ' checked' : '' ?>><span><?= t('st.to_shop') ?></span></label>
            </div>
            <div id="stPicked" class="st-picked" aria-live="polite"><p class="st-hint"><?= t('st.pick_hint') ?></p></div>
            <?php if ($canLabel): ?>
                <label class="ui-switch c-goods"><input type="checkbox" role="switch" name="print_labels" value="1"><span class="ui-switch__track" aria-hidden="true"></span><?= t('st.print') ?></label>
            <?php endif; ?>
            <button type="submit" id="stSubmit" class="ui-btn ui-btn--accent c-goods ui-btn--lg st-submit"><?= Icon::svg('check') ?> <span><?= t('st.submit') ?></span></button>
        <?php else: ?>
            <h2 id="stPanelH" class="st-h"><?= Icon::svg('clock') ?> <?= t('st.recent') ?></h2>
            <p class="st-hint"><?= t('st.no_right') ?></p>
        <?php endif; ?>
        <div class="st-recent">
            <?php if ($canMove): ?><span class="st-lbl"><?= t('st.recent') ?></span><?php endif; ?>
            <?php if (!$recent): ?>
                <p class="st-hint"><?= t('st.recent_none') ?></p>
            <?php else: ?>
                <ul>
                    <?php foreach ($recent as $r): ?>
                        <li<?= (int) $r['batch_id'] === $done ? ' class="is-new"' : '' ?>>
                            <b><?= View::e($dirText((string) $r['to_loc'])) ?> · <?= (int) $r['qty'] ?> <?= $pcs ?></b>
                            <small><?= View::e(date('d.m H:i', strtotime((string) $r['created_at']))) ?> · <?= View::e((string) ($r['user_name'] ?? '')) ?> · <?= t('st.items', ['n' => (int) $r['line_count']]) ?></small>
                            <?php if ($canLabel): ?><a class="ui-btn ui-btn--sm ui-btn--ghost" href="/barcodes?move=<?= (int) $r['batch_id'] ?>" title="<?= t('gd.labels') ?>" aria-label="<?= t('gd.labels') ?>"><?= Icon::svg('barcode') ?></a><?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </aside>
</form>

<?php if ($canMove): ?>
<?= View::data('stock-data', ['line' => t('st.line', ['wh1' => '{wh1}', 'wh2' => '{wh2}', 's1' => '{s1}', 's2' => '{s2}']),
    'submitShop' => t('st.submit_shop', ['n' => '{n}']), 'submitWh' => t('st.submit_wh', ['n' => '{n}']), 'submit' => t('st.submit'),
    'hint' => t('st.pick_hint'), 'noneShop' => t('st.none_shop'), 'noneWh' => t('st.none_wh'), 'pcs' => $pcs]) ?>
<script src="/assets/js/pages/stock.js"></script>
<?php endif; ?>
