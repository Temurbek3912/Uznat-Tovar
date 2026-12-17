<?php
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Icon;
use App\Core\View;
/**
 * Правка товара (этап 7.9b — новый вид, поля и адрес прежние). Закупка — по products.view_cost, наклейки — по
 * labels.print, ссылка на приход — по products.receive.
 * @var array $product
 * @var array $categories
 * @var array $errors
 * @var array $variants   размеры товара с остатком (этап 7.17); есть размеры — строка «Размеры» только для чтения
 */
?>
<div class="ui-ph fm-ph">
    <h1><?= t('products.edit_title') ?></h1>
    <a href="/products" class="ui-btn ui-btn--ghost"><?= Icon::svg('chevron-left') ?> <?= t('products.back_to_list') ?></a>
    <p><?= View::e($product['model']) ?></p>
</div>

<?php foreach ($errors as $err): ?>
    <p class="ui-chip ui-chip--bad settings-notice" role="alert"><?= Icon::svg('alert') ?> <span><?= View::e($err) ?></span></p>
<?php endforeach; ?>

<div class="fm-cols fm-cols--side">
    <section class="ui-card fm-card">
        <form method="post" action="/products/<?= (int)$product['id'] ?>/update" enctype="multipart/form-data" id="productForm">
            <?= Csrf::field() ?>

            <div class="field">
                <label for="model"><?= t('products.model') ?></label>
                <input type="text" id="model" name="model" required value="<?= View::e($product['model']) ?>">
            </div>

            <div class="field">
                <label for="category_id"><?= t('products.category') ?></label>
                <select id="category_id" name="category_id">
                    <option value=""><?= t('products.no_category') ?></option>
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= (int)$product['category_id'] === (int)$c['id'] ? 'selected' : '' ?>>
                            <?= View::e($c['name']) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="field">
                <label for="sizes"><?= t('gd.sizes_text') ?></label>
                <?php if (!empty($variants)): // остаток ведётся по каждому размеру (этап 7.17) — строку не правят руками ?>
                    <span class="gd-vsizes" id="sizes">
                        <?php foreach ($variants as $v): ?>
                            <span class="gd-vsize<?= (int) $v['qty'] <= 0 ? ' is-zero' : '' ?>"><?= View::e($v['name']) ?> <b><?= (int) $v['qty'] ?></b></span>
                        <?php endforeach; ?>
                    </span>
                    <p class="field-hint"><?= t('gd.sizes_stock_hint') ?></p>
                <?php else: ?>
                    <input type="text" id="sizes" name="sizes" maxlength="120" value="<?= View::e($product['sizes'] ?? '') ?>" placeholder="S, M, L">
                    <p class="field-hint"><?= t('gd.sizes_text_hint') ?></p>
                <?php endif; ?>
            </div>

            <div class="fm-2">
                <?php if (Auth::can('products.view_cost')): // закупку видит только тот, кому выдано (этап 7.8) ?>
                <div class="field">
                    <label for="purchase_price"><?= t('products.purchase_price') ?></label>
                    <input type="text" inputmode="decimal" data-money id="purchase_price" name="purchase_price" value="<?= View::moneyInput($product['purchase_price']) ?>">
                </div>
                <?php endif; ?>
                <div class="field">
                    <label for="sale_price"><?= t('products.sale_price') ?></label>
                    <input type="text" inputmode="decimal" data-money data-money-min="0.01" id="sale_price" name="sale_price" required value="<?= View::moneyInput($product['sale_price']) ?>">
                </div>
            </div>

            <div class="field">
                <label for="min_stock_alert"><?= t('products.min_stock_alert') ?></label>
                <input type="number" id="min_stock_alert" name="min_stock_alert" min="0" value="<?= (int)$product['min_stock_alert'] ?>">
            </div>

            <div class="field">
                <label class="ui-switch"><input type="checkbox" role="switch" name="is_active" <?= (int)$product['is_active'] === 1 ? 'checked' : '' ?>><span class="ui-switch__track"></span> <?= t('products.is_active') ?></label>
            </div>

            <p class="fm-stock">
                <span class="ui-chip ui-chip--sm"><?= Icon::svg('box') ?> <?= t('products.current_stock') ?>: <?= (int)$product['qty_in_stock'] ?> <?= t('common.pcs_short') ?></span>
                <?php if (Auth::can('products.receive')): ?>
                    <span class="rp-muted"><?= t('products.change_via') ?> <a href="/products/receive?add=<?= (int)$product['id'] ?>"><?= t('products.receive_title') ?></a>.</span>
                <?php endif; ?>
            </p>

            <div class="fm-acts">
                <button type="submit" class="ui-btn ui-btn--accent ui-btn--lg c-goods"><?= Icon::svg('check') ?> <?= t('common.save') ?></button>
                <a href="/products" class="ui-btn ui-btn--ghost ui-btn--lg"><?= t('common.cancel') ?></a>
            </div>
        </form>
    </section>

    <div class="fm-side">
        <section class="ui-card fm-card" aria-labelledby="pePhotoH">
            <div class="ui-card__h"><h2 id="pePhotoH"><?= t('products.photo') ?></h2></div>
            <?php if (!empty($product['photo'])): ?>
                <img src="<?= View::e($product['photo']) ?>" alt="" class="fm-photo">
            <?php else: ?>
                <div class="fm-photo fm-photo--empty" style="background:<?= View::avatarGradient($product['model']) ?>;"><?= View::initials($product['model'], 2) ?></div>
            <?php endif; ?>
            <label for="photo" class="sr-only"><?= t('products.photo') ?></label>
            <input type="file" id="photo" name="photo" form="productForm" accept="image/jpeg,image/png,image/webp">
            <button type="button" id="webcamBtn" class="ui-btn ui-btn--block fm-gap"><?= Icon::svg('camera') ?> <?= t('products.take_photo') ?></button>
            <div id="webcamPreview"></div>
        </section>

        <section class="ui-card fm-card" aria-labelledby="peCodeH">
            <div class="ui-card__h"><h2 id="peCodeH"><?= Icon::svg('barcode') ?> <?= t('products.barcode') ?></h2></div>
            <?php if (!empty($product['barcode'])): ?>
                <div class="barcode-box">
                    <svg id="barcodeSvg" data-barcode="<?= View::e($product['barcode'] ?? '') ?>" data-barcode-opts='{"width":2.2,"height":80,"displayValue":false,"margin":8}'></svg>
                    <div class="barcode-number"><?= View::e($product['barcode']) ?></div>
                </div>
                <p class="field-hint fm-center"><?= t('products.barcode_scan_hint') ?></p>
                <?php if (Auth::can('labels.print')): ?>
                <a href="/barcodes?pick=<?= (int)$product['id'] ?>" class="ui-btn ui-btn--block fm-gap"><?= Icon::svg('printer') ?> <?= t('products.print_labels') ?></a>
                <?php endif; ?>
            <?php else: ?>
                <p class="rp-muted"><?= t('products.no_barcode_yet') ?></p>
            <?php endif; ?>
        </section>
    </div>
</div>

<script src="/assets/js/barcode-render.js"></script>
<script src="/assets/js/webcam-capture.js"></script>
<script src="/assets/js/pages/product-form.js"></script>
