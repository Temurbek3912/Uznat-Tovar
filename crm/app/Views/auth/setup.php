<?php
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\I18n;
use App\Core\Icon;
use App\Core\View;
/** @var array $errors */
/** @var array $old */
?>
<!doctype html>
<html lang="<?= I18n::lang() ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php require __DIR__ . '/../partials/head_brand.php'; ?>
    <meta name="theme-color" content="#6d2c5e">
    <title><?= t('setup.title') ?> — <?= \App\Core\View::e(\App\Core\Brand::name()) ?></title>
    <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body>
<div class="login-screen">
    <div class="login-shell">
        <div class="login-brand">
            <img src="<?= \App\Core\View::e(\App\Core\Brand::logoUrl()) ?>" alt="">
            <div class="brand-name"><?= \App\Core\View::e(\App\Core\Brand::name()) ?></div>
            <div class="tagline">
                <h2><?= t('setup.tagline_h') ?></h2>
                <p><?= t('setup.tagline_p') ?></p>
            </div>
        </div>

        <div class="login-panel">
            <?php $langBack = '/setup'; require __DIR__ . '/../partials/login_lang.php'; ?>

            <h1><?= t('setup.title') ?></h1>
            <p class="login-sub"><?= t('setup.subtitle') ?></p>

            <?php if ($errors): ?>
                <div class="alert alert-danger" role="alert"><?= Icon::svg('alert') ?> <?= View::e(implode(' ', $errors)) ?></div>
            <?php endif; ?>

            <?php // Этап 7.10: шаг «Ваш магазин» — тот же блок, что «Настройки → Магазин и логотип», с предпросмотром. ?>
            <form method="post" action="/setup" class="setup-form" enctype="multipart/form-data">
                <?= Csrf::field() ?>

                <h2 class="setup-step"><?= t('setup.step_shop') ?></h2>
                <div class="field">
                    <label for="shop_name"><?= t('setup.shop_name') ?></label>
                    <input type="text" id="shop_name" name="shop_name" value="<?= View::e($old['shop_name'] ?? '') ?>" required maxlength="100" autofocus autocomplete="organization" aria-describedby="shop-name-hint" data-bp-name>
                    <p id="shop-name-hint" class="field-hint"><?= t('setup.shop_name_hint') ?></p>
                </div>
                <div class="field">
                    <span class="bf-lbl" id="setup-logo-lbl"><?= t('setup.logo') ?></span>
                    <div class="bf-logo" role="group" aria-labelledby="setup-logo-lbl">
                        <span class="bp-mark bp-mark--64" data-bp-mark><span class="bp-ini"><?= View::e(\App\Core\Brand::initials((string) ($old['shop_name'] ?? '') ?: '?')) ?></span></span>
                        <div class="bf-logo__t">
                            <b data-bp-file data-empty="<?= View::e(t('bf.logo_none')) ?>"><?= t('bf.logo_none') ?></b>
                            <small><?= t('bf.logo_hint') ?></small>
                            <div class="bf-logo__btns">
                                <label class="ui-btn ui-btn--sm bf-file"><?= Icon::svg('camera') ?> <span><?= t('bf.logo_pick') ?></span>
                                    <input type="file" id="shop_logo" name="shop_logo" accept="image/png,image/jpeg,image/webp,image/gif" data-bp-logo aria-label="<?= View::e(t('setup.logo')) ?>"></label>
                            </div>
                        </div>
                    </div>
                </div>
                <div class="field">
                    <label for="shop_phone"><?= t('bf.phone') ?></label>
                    <input type="text" id="shop_phone" name="shop_phone" maxlength="255" value="<?= View::e($old['shop_phone'] ?? '') ?>" inputmode="tel" autocomplete="tel">
                </div>
                <div class="field">
                    <label for="shop_address"><?= t('bf.address') ?></label>
                    <input type="text" id="shop_address" name="shop_address" maxlength="255" value="<?= View::e($old['shop_address'] ?? '') ?>" autocomplete="street-address">
                </div>
                <?php /* Валюта спрашивается сразу: магазин не в Узбекистане иначе видит «сум» на всех ценах, пока не
                         найдёт «Настройки → Магазин». Поле то же самое (app_settings.currency_label), потом его можно сменить. */ ?>
                <div class="field">
                    <label for="currency_label"><?= t('settings.currency_label') ?></label>
                    <input type="text" id="currency_label" name="currency_label" maxlength="12" list="setup-currencies"
                           value="<?= View::e($old['currency_label'] ?? '') ?>" placeholder="<?= View::e(I18n::defaultCurrency()) ?>"
                           aria-describedby="currency-hint">
                    <datalist id="setup-currencies">
                        <?php // Обозначение языка (сум / so'm) берётся из переводов: кириллицы в коде быть не должно. ?>
                        <?php foreach (array_unique([I18n::defaultCurrency(), '₸', '₽', '$', '€', '¥', '₺']) as $cur): ?>
                            <option value="<?= View::e($cur) ?>"></option>
                        <?php endforeach; ?>
                    </datalist>
                    <p id="currency-hint" class="field-hint"><?= t('setup.currency_hint', ['cur' => I18n::defaultCurrency()]) ?></p>
                </div>
                <p class="bf-lbl"><?= t('bf.preview') ?></p>
                <?php $bpName = (string) ($old['shop_name'] ?? ''); $bpLogo = null; $bpSub = (string) ($old['shop_address'] ?? ''); ?>
                <?php require __DIR__ . '/../partials/brand_preview.php'; ?>

                <h2 class="setup-step"><?= t('setup.step_owner') ?></h2>
                <div class="field">
                    <label for="full_name"><?= t('setup.full_name') ?></label>
                    <input type="text" id="full_name" name="full_name" value="<?= View::e($old['full_name'] ?? '') ?>" required autocomplete="name">
                </div>
                <div class="field">
                    <label for="username"><?= t('login.username') ?></label>
                    <input type="text" id="username" name="username" value="<?= View::e($old['username'] ?? '') ?>" required minlength="3" maxlength="50" pattern="[a-zA-Z0-9_.]{3,50}" autocomplete="username" aria-describedby="username-hint">
                    <p id="username-hint" class="field-hint"><?= t('setup.username_hint') ?></p>
                </div>
                <div class="field">
                    <label for="password"><?= t('login.password') ?></label>
                    <input type="password" id="password" name="password" required minlength="<?= Auth::MIN_PASSWORD_LENGTH ?>" autocomplete="new-password" aria-describedby="password-hint">
                    <p id="password-hint" class="field-hint"><?= t('setup.password_hint', ['n' => Auth::MIN_PASSWORD_LENGTH]) ?></p>
                </div>
                <div class="field">
                    <label for="password_confirm"><?= t('setup.password_confirm') ?></label>
                    <input type="password" id="password_confirm" name="password_confirm" required minlength="<?= Auth::MIN_PASSWORD_LENGTH ?>" autocomplete="new-password">
                </div>
                <button type="submit" class="btn btn-primary btn-lg btn-block"><?= t('setup.submit') ?></button>
            </form>
            <script src="/assets/js/pages/brand-preview.js"></script>
        </div>
    </div>
</div>
</body>
</html>
