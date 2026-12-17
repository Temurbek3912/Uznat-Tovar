<?php
/**
 * Фото в форме клиента (новый клиент и правка, этап 7.5): квадрат с фото или инициалами, «Выбрать файл» и
 * «Сделать фото с камеры» (webcam-capture.js кладёт снимок в то же поле). Сжатие — Upload::image на сервере.
 * @var string|null $photoUrl  текущее фото (правка) или null
 * @var string $photoName      имя для инициалов ('' — значок камеры)
 */
use App\Core\Icon;
use App\Core\View;
?>
<div class="field cl-new-photo">
    <span class="cl-panel__photo" id="webcamPreview" aria-live="polite">
        <?php if (!empty($photoUrl)): ?>
            <img src="<?= View::e($photoUrl) ?>" alt="">
        <?php elseif ($photoName !== ''): ?>
            <span aria-hidden="true"><?= View::e(View::initials($photoName, 2)) ?></span>
        <?php else: ?>
            <?= Icon::svg('camera') ?>
        <?php endif; ?>
    </span>
    <div>
        <span class="cl-new-photo__t"><?= !empty($photoUrl) ? t('cl.photo_change') : t('clients.photo_optional') ?></span>
        <div class="cl-photo-pick">
            <label class="ui-btn ui-btn--sm" for="photo"><?= Icon::svg('receipt') ?> <?= t('cl.photo_file') ?></label>
            <input type="file" id="photo" name="photo" accept="image/jpeg,image/png,image/webp" class="cl-file">
            <button type="button" id="webcamBtn" class="ui-btn ui-btn--sm"><?= Icon::svg('camera') ?> <?= t('common.take_photo') ?></button>
        </div>
    </div>
</div>
