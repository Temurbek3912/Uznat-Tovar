<?php
/**
 * Окно «Фото клиента» (этап 7.5): файл или снимок камерой (assets/js/webcam-capture.js) → POST /clients/{id}/photo
 * (право clients.create, CSRF; сжатие — Upload::image). Открывает assets/js/photo-modal.js по кнопке
 * data-photo-open с data-photo-client (id), data-photo-name и data-photo-redirect.
 */
use App\Core\Csrf;
use App\Core\Icon;
?>
<div class="modal-backdrop" id="photoModal" style="display:none;">
    <div class="modal-box modal-box-form cl-photo-box">
        <button type="button" class="modal-close" aria-label="<?= t('common.close') ?>"><?= Icon::svg('x') ?></button>
        <h3 id="photoModalTitle"><?= t('cl.photo_title') ?></h3>
        <p class="modal-sub" id="photoModalClient"></p>
        <form method="post" action="/clients" enctype="multipart/form-data" id="photoForm">
            <?= Csrf::field() ?>
            <input type="hidden" name="redirect" value="">
            <div class="cl-photo-pick">
                <label class="ui-btn" for="photoFile"><?= Icon::svg('receipt') ?> <?= t('cl.photo_file') ?></label>
                <input type="file" id="photoFile" name="photo" accept="image/jpeg,image/png,image/webp" class="cl-file" required>
                <button type="button" id="photoCam" class="ui-btn"><?= Icon::svg('camera') ?> <?= t('common.take_photo') ?></button>
            </div>
            <div id="photoPreview" class="cl-photo-preview" aria-live="polite"></div>
            <p class="field-hint"><?= t('cl.photo_hint') ?></p>
            <button type="submit" class="ui-btn ui-btn--accent c-clients ui-btn--lg ui-btn--block"><?= Icon::svg('check') ?> <?= t('cl.photo_save') ?></button>
        </form>
    </div>
</div>
<script src="/assets/js/photo-modal.js"></script>
