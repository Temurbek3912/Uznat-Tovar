<?php
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Icon;
use App\Core\View;
/**
 * Правка клиента (этап 7.9b — новый вид, поля и адрес прежние; лимит — по праву clients.credit_limit).
 * @var array $client
 * @var array $errors
 */
?>
<div class="ui-ph fm-ph">
    <h1><?= t('clients.edit_title') ?></h1>
    <a href="/clients/<?= (int)$client['id'] ?>" class="ui-btn ui-btn--ghost"><?= Icon::svg('chevron-left') ?> <?= View::e($client['full_name']) ?></a>
</div>

<div class="ui-card cl-form fm-card">
    <?php foreach ($errors as $err): ?>
        <p class="ui-chip ui-chip--bad settings-notice" role="alert"><?= Icon::svg('alert') ?> <span><?= View::e($err) ?></span></p>
    <?php endforeach; ?>

    <form method="post" action="/clients/<?= (int)$client['id'] ?>/update" enctype="multipart/form-data">
        <?= Csrf::field() ?>
        <?php $photoUrl = $client['photo'] ?? null; $photoName = (string) $client['full_name']; require __DIR__ . '/../partials/client_photo_field.php'; ?>

        <div class="field">
            <label for="full_name"><?= t('clients.full_name') ?></label>
            <input type="text" id="full_name" name="full_name" required value="<?= View::e($client['full_name']) ?>">
        </div>

        <div class="fm-2">
            <div class="field">
                <label for="phone1"><?= t('clients.phone1') ?></label>
                <input type="tel" id="phone1" name="phone1" required value="<?= View::e($client['phone1']) ?>">
            </div>
            <div class="field">
                <label for="phone2"><?= t('clients.phone2') ?></label>
                <input type="tel" id="phone2" name="phone2" value="<?= View::e($client['phone2']) ?>">
            </div>
        </div>

        <div class="field">
            <label for="address"><?= t('clients.address') ?></label>
            <input type="text" id="address" name="address" value="<?= View::e($client['address']) ?>">
        </div>

        <div class="fm-2">
            <div class="field">
                <label for="passport_series"><?= t('clients.passport_series') ?></label>
                <input type="text" id="passport_series" name="passport_series" maxlength="5" value="<?= View::e($client['passport_series']) ?>">
            </div>
            <div class="field">
                <label for="passport_number"><?= t('clients.passport_number') ?></label>
                <input type="text" id="passport_number" name="passport_number" value="<?= View::e($client['passport_number']) ?>">
            </div>
        </div>

        <div class="field">
            <label for="language"><?= t('clients.language_label') ?></label>
            <select id="language" name="language">
                <?php $selectedLang = \App\Core\I18n::normalize($client['language'] ?? null); ?>
                <?php foreach (\App\Core\I18n::AVAILABLE as $langCode => $langName): ?>
                    <option value="<?= View::e($langCode) ?>"<?= $selectedLang === $langCode ? ' selected' : '' ?>><?= View::e($langName) ?></option>
                <?php endforeach; ?>
            </select>
            <p class="field-hint"><?= t('clients.language_hint') ?></p>
        </div>

        <div class="field">
            <label for="note"><?= t('clients.note') ?></label>
            <textarea id="note" name="note" rows="2"><?= View::e($client['note']) ?></textarea>
        </div>

        <?php if (Auth::can('clients.credit_limit')): ?>
        <div class="field">
            <label for="creditLimit"><?= t('rating.limit_field') ?></label>
            <input type="text" inputmode="decimal" data-money id="creditLimit" name="credit_limit"
                   value="<?= ($client['credit_limit'] ?? null) === null || $client['credit_limit'] === '' ? '' : View::e(View::moneyInput($client['credit_limit'])) ?>">
            <p class="field-hint"><?= t('rating.limit_field_hint') ?></p>
        </div>
        <?php endif; ?>

        <div class="fm-acts">
            <button type="submit" class="ui-btn ui-btn--accent ui-btn--lg c-clients"><?= Icon::svg('check') ?> <?= t('common.save') ?></button>
            <a href="/clients/<?= (int)$client['id'] ?>" class="ui-btn ui-btn--ghost ui-btn--lg"><?= t('common.cancel') ?></a>
        </div>
    </form>
</div>

<script src="/assets/js/webcam-capture.js"></script>
<script src="/assets/js/pages/client-form.js"></script>
