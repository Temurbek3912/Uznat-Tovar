<?php
use App\Controllers\CategoryController;
use App\Core\Csrf;
use App\Core\Icon;
use App\Core\Upload;
use App\Core\View;
/**
 * «Товары → Категории» (этап 7.6, макет 6): плитки с цветом и фото или значком; окно «Новая категория» / правка —
 * assets/js/pages/categories.js (данные #cat-data). Удалить — только пустую (кнопка есть только у пустой).
 * @var array $categories
 */
$colors = CategoryController::COLORS;
$icons = CategoryController::ICONS;
$data = [];
foreach ($categories as $c) {
    $data[] = ['id' => (int) $c['id'], 'name' => (string) $c['name'], 'color' => (string) $c['color'], 'icon' => (string) ($c['icon'] ?: 'tag'),
        'photo' => (string) ($c['photo'] ?? ''), 'thumb' => Upload::thumbUrl($c['photo'] ?? ''), 'quick' => (int) $c['quick'] === 1,
        'empty' => (int) $c['product_count'] === 0];
}
$open = (string) ($_GET['open'] ?? '');
?>
<?php require __DIR__ . '/../partials/goods_head.php'; ?>

<div class="gd-cats">
    <?php foreach ($categories as $c): ?>
        <?php $n = (int) $c['product_count']; ?>
        <article class="gd-cat c-<?= View::e($c['color']) ?>" data-cat-id="<?= (int) $c['id'] ?>">
            <?php if (!empty($c['photo'])): ?>
                <img class="gd-cat__photo" src="<?= View::e(Upload::thumbUrl($c['photo'])) ?>" alt="" loading="lazy">
            <?php else: ?>
                <span class="gd-cat__ico" aria-hidden="true"><?= Icon::svg($c['icon'] ?: 'tag') ?></span>
            <?php endif; ?>
            <div>
                <h2 class="gd-cat__name"><?= View::e($c['name']) ?></h2>
                <small><?= $n > 0 ? t('cat.count', ['n' => $n, 'qty' => (int) $c['qty']]) : t('cat.empty') ?></small>
                <?php if ((int) $c['quick'] === 1): ?><small class="gd-cat__quick"><?= Icon::svg('cart') ?> <?= t('cat.quick_short') ?></small><?php endif; ?>
            </div>
            <div class="gd-cat__foot">
                <a href="/products?cat=<?= (int) $c['id'] ?>"><?= t('cat.open') ?> →</a>
                <button type="button" class="ui-btn ui-btn--sm ui-btn--icon" data-cat-edit="<?= (int) $c['id'] ?>" aria-label="<?= View::e(t('common.edit') . ': ' . $c['name']) ?>" title="<?= t('common.edit') ?>"><?= Icon::svg('pencil') ?></button>
            </div>
        </article>
    <?php endforeach; ?>
    <button type="button" class="gd-cat gd-cat--add" data-cat-new>
        <span class="gd-cat__ico" aria-hidden="true"><?= Icon::svg('plus') ?></span>
        <b><?= t('categories.new') ?></b>
    </button>
</div>
<?php if (!$categories): ?><p class="muted gd-note"><?= t('categories.empty') ?></p><?php endif; ?>

<div class="modal-backdrop" id="catModal" style="display:none;">
    <div class="modal-box modal-box-form gd-cat-box">
        <button type="button" class="modal-close" aria-label="<?= t('common.close') ?>"><?= Icon::svg('x') ?></button>
        <h3 id="catModalTitle"><?= t('categories.new') ?></h3>
        <form method="post" action="/categories" enctype="multipart/form-data" id="catForm" class="gd-form">
            <?= Csrf::field() ?>
            <label class="field">
                <span><?= t('categories.name') ?></span>
                <input type="text" name="name" id="catName" maxlength="100" required placeholder="<?= t('categories.new_placeholder') ?>" autocomplete="off">
            </label>
            <fieldset class="gd-fs">
                <legend><?= t('cat.color') ?></legend>
                <div class="gd-swatches">
                    <?php foreach ($colors as $col): ?>
                        <label class="gd-swatch c-<?= $col ?>" title="<?= t('cat.color_' . $col) ?>"><input type="radio" name="color" value="<?= $col ?>"><span><?= Icon::svg('check') ?></span><span class="sr-only"><?= t('cat.color_' . $col) ?></span></label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <fieldset class="gd-fs">
                <legend><?= t('cat.look') ?></legend>
                <div class="gd-opt2">
                    <label><input type="radio" name="look" value="photo"><span><?= Icon::svg('camera') ?> <?= t('cat.look_photo') ?></span></label>
                    <label><input type="radio" name="look" value="icon"><span><?= Icon::svg('tag') ?> <?= t('cat.look_icon') ?></span></label>
                </div>
                <div class="gd-iconpick" data-look-pane="icon">
                    <?php foreach ($icons as $ic): ?>
                        <label title="<?= t('cat.icon_' . $ic) ?>"><input type="radio" name="icon" value="<?= $ic ?>"><span><?= Icon::svg($ic) ?></span><span class="sr-only"><?= t('cat.icon_' . $ic) ?></span></label>
                    <?php endforeach; ?>
                </div>
                <div class="gd-photo-pane" data-look-pane="photo" hidden>
                    <span class="gd-photo-prev" id="catPhotoPreview" aria-live="polite"><?= Icon::svg('camera') ?></span>
                    <div class="cl-photo-pick">
                        <label class="ui-btn ui-btn--sm" for="catPhoto"><?= Icon::svg('receipt') ?> <?= t('cl.photo_file') ?></label>
                        <input type="file" id="catPhoto" name="photo" accept="image/jpeg,image/png,image/webp" class="cl-file">
                        <button type="button" id="catCam" class="ui-btn ui-btn--sm"><?= Icon::svg('camera') ?> <?= t('common.take_photo') ?></button>
                    </div>
                </div>
            </fieldset>
            <label class="ui-switch ui-switch--row c-sell"><input type="checkbox" role="switch" name="quick" value="1" checked><span class="ui-switch__track" aria-hidden="true"></span><?= t('cat.quick') ?></label>
            <div class="gd-form__foot">
                <button type="button" class="ui-btn" data-modal-cancel><?= t('common.cancel') ?></button>
                <button type="submit" class="ui-btn ui-btn--accent c-goods" id="catSubmit"><?= Icon::svg('check') ?> <span><?= t('cat.create') ?></span></button>
            </div>
        </form>
        <form method="post" action="" id="catDelete" class="gd-cat-del" hidden data-confirm="<?= t('categories.confirm_delete') ?>">
            <?= Csrf::field() ?>
            <button type="submit" class="ui-btn ui-btn--ghost ui-btn--sm"><?= Icon::svg('trash') ?> <?= t('cat.delete_empty') ?></button>
        </form>
        <p class="field-hint" id="catNoDelete" hidden><?= t('cat.no_delete') ?></p>
    </div>
</div>

<?= View::data('cat-data', ['cats' => $data, 'open' => $open, 'titleNew' => t('categories.new'), 'titleEdit' => t('cat.edit_title'),
    'create' => t('cat.create'), 'save' => t('common.save')]) ?>
<script src="/assets/js/webcam-capture.js"></script>
<script src="/assets/js/pages/categories.js"></script>
