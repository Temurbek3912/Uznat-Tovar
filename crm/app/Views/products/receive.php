<?php
use App\Core\Csrf;
use App\Core\FormOnce;
use App\Core\Icon;
use App\Core\View;
/**
 * «Товары → Приход» (этап 7.6, макет 7). Строки собирает assets/js/pages/receive.js: сканер/поиск
 * (GET /products/receive/search) → «было / пришло / станет», закупка за штуку (только с products.view_cost), сумма.
 * Отправка — POST /products/receive (items[i][id|qty|cost], supplier, print_labels).
 * @var bool $canCost
 * @var bool $canLabel
 * @var array $preload
 * @var array $suppliers
 * @var array $recent
 * @var int $done
 */
?>
<?php require __DIR__ . '/../partials/goods_head.php'; ?>

<form method="post" action="/products/receive" id="receiveForm" class="rcv"<?= $canCost ? ' data-cost-col' : '' ?>>
    <?= Csrf::field() ?><?= FormOnce::field() ?>
    <div class="rcv-scan">
        <?= Icon::svg('scan') ?>
        <input type="search" id="rcvSearch" placeholder="<?= t('rcv.scan') ?>" aria-label="<?= t('rcv.scan') ?>" autocomplete="off" autofocus>
        <kbd>F2</kbd>
        <div id="rcvResults" class="search-dropdown" role="listbox" aria-label="<?= t('rcv.results') ?>"></div>
    </div>

    <div class="ui-card rcv-card">
        <table class="rcv-table">
            <thead><tr>
                <th scope="col"><?= t('common.product') ?></th>
                <th scope="col" class="num"><?= t('rcv.was') ?></th>
                <th scope="col"><?= t('rcv.came') ?></th>
                <th scope="col" class="num"><?= t('rcv.will') ?></th>
                <?php if ($canCost): ?>
                    <th scope="col" class="num"><?= t('rcv.cost') ?></th>
                    <th scope="col" class="num"><?= t('common.amount') ?></th>
                <?php endif; ?>
                <th scope="col"><span class="sr-only"><?= t('common.actions') ?></span></th>
            </tr></thead>
            <tbody id="rcvBody">
                <tr id="rcvEmpty" class="rcv-empty"><td colspan="<?= $canCost ? 7 : 5 ?>"><?= Icon::svg('truck') ?> <?= t('rcv.empty') ?></td></tr>
            </tbody>
        </table>
    </div>

    <div class="rcv-bar">
        <div class="rcv-to" role="radiogroup" aria-labelledby="rcvToL">
            <span id="rcvToL"><?= t('rcv.to') ?></span>
            <div class="gd-opt2">
                <label><input type="radio" name="location" value="shop" checked><span><?= Icon::svg('store') ?> <?= t('rcv.to_shop') ?></span></label>
                <label><input type="radio" name="location" value="warehouse"><span><?= Icon::svg('box') ?> <?= t('rcv.to_wh') ?></span></label>
            </div>
        </div>
        <label class="rcv-supplier">
            <span><?= t('rcv.supplier') ?></span>
            <input type="text" name="supplier" maxlength="120" list="rcvSuppliers" placeholder="<?= t('rcv.supplier_ph') ?>" autocomplete="off">
            <datalist id="rcvSuppliers">
                <?php foreach ($suppliers as $s): ?><option value="<?= View::e($s) ?>"></option><?php endforeach; ?>
            </datalist>
        </label>
        <div class="rcv-sum" aria-live="polite">
            <small id="rcvSumLabel"><?= t('rcv.sum_qty', ['n' => 0]) ?></small>
            <?php if ($canCost): ?><b id="rcvSumMoney" class="money">0</b><?php endif; ?>
        </div>
        <?php if ($canLabel): ?>
            <label class="ui-switch c-goods"><input type="checkbox" role="switch" name="print_labels" value="1" checked><span class="ui-switch__track" aria-hidden="true"></span><span id="rcvPrint"><?= t('gd.print_n', ['n' => 0]) ?></span></label>
        <?php endif; ?>
        <button type="submit" class="ui-btn ui-btn--accent c-goods ui-btn--lg" id="rcvSubmit" disabled><?= Icon::svg('check') ?> <?= t('rcv.submit') ?></button>
    </div>
</form>

<?php if ($recent): ?>
<section class="ui-card rcv-recent" aria-labelledby="rcvRecentH">
    <h2 id="rcvRecentH"><?= t('rcv.recent') ?></h2>
    <ul>
        <?php foreach ($recent as $r): ?>
            <li<?= (int) $r['id'] === $done ? ' class="is-new"' : '' ?>>
                <span class="rcv-recent__when"><?= View::e(date('d.m.Y H:i', strtotime((string) $r['created_at']))) ?></span>
                <span><?= t('rcv.recent_line', ['n' => (int) $r['total_qty'], 'lines' => (int) $r['line_count']]) ?><?php if (($r['location'] ?? 'shop') === 'warehouse'): ?> · <?= t('rcv.recent_wh') ?><?php endif; ?><?php if (!empty($r['supplier'])): ?> · <?= View::e($r['supplier']) ?><?php endif; ?></span>
                <?php if ($canCost): ?><b class="money"><?= View::money($r['total_cost']) ?></b><?php endif; ?>
                <small><?= View::e((string) ($r['user_name'] ?? '')) ?></small>
                <?php if ($canLabel): ?><a class="ui-btn ui-btn--sm" href="/barcodes?receipt=<?= (int) $r['id'] ?>"><?= Icon::svg('barcode') ?> <?= t('gd.labels') ?></a><?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ul>
</section>
<?php endif; ?>

<?= View::data('receive-data', ['preload' => $preload, 'canCost' => $canCost, 'sumQty' => t('rcv.sum_qty', ['n' => '{n}']),
    'printN' => t('gd.print_n', ['n' => '{n}']), 'nothing' => t('rcv.nothing'), 'wh' => t('gd.wh_note', ['n' => '{n}']), 'remove' => t('rcv.remove'),
    'qtyLabel' => t('rcv.came'), 'costLabel' => t('rcv.cost'), 'minus' => t('ui.less'), 'plus' => t('ui.more')]) ?>
<script src="/assets/js/pages/receive.js"></script>
