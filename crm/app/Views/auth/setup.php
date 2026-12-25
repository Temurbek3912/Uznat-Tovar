<?php
use App\Core\Auth;
use App\Core\Brand;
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
    <meta name="theme-color" content="<?= View::e(Brand::themeColor()) ?>">
    <title><?= t('setup.title') ?> — <?= View::e(Brand::name()) ?></title>
    <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body>
<div class="login-screen">
    <div class="login-shell">
        <div class="login-brand">
            <div class="login-brand__top">
                <div class="login-brand__hero">
                    <div class="login-brand__logo-wrap">
                        <img src="<?= View::e(Brand::logoUrl()) ?>" alt="">
                    </div>
                    <div class="login-brand__meta">
                        <div class="brand-name"><?= View::e(Brand::name()) ?></div>
                        <span class="login-brand__pill"><span class="login-brand__pill-dot"></span>Узнать товар × CRM</span>
                    </div>
                </div>
            </div>

            <div class="brand-bento" aria-hidden="true">
                <div class="brand-bento__item">
                    <span class="brand-bento__ico brand-bento__ico--ok"><?= Icon::svg('cash') ?></span>
                    <div class="brand-bento__t">
                        <b>Касса и продажи F2</b>
                        <span>Чеки, возвраты, контроль смены и выручки</span>
                    </div>
                </div>
                <div class="brand-bento__item">
                    <span class="brand-bento__ico brand-bento__ico--sky"><?= Icon::svg('camera') ?></span>
                    <div class="brand-bento__t">
                        <b>Узнать товар по фото</b>
                        <span>Мгновенный поиск по камере и единый каталог</span>
                    </div>
                </div>
                <div class="brand-bento__item">
                    <span class="brand-bento__ico brand-bento__ico--amber"><?= Icon::svg('user') ?></span>
                    <div class="brand-bento__t">
                        <b>Клиенты и рассрочка</b>
                        <span>Графики платежей, долги и напоминания</span>
                    </div>
                </div>
            </div>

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

            <div class="setup-progress" id="setupProgress" hidden aria-live="polite">
                <div class="setup-progress__meta">
                    <span id="setupStepLabel" data-tpl="<?= View::e(t('setup.step_of', ['n' => '{n}', 'total' => '{total}'])) ?>"></span>
                    <span class="setup-badge" id="setupStepBadge"
                          data-req="<?= View::e(t('setup.required_badge')) ?>"
                          data-opt="<?= View::e(t('setup.optional_badge')) ?>"></span>
                </div>
                <div class="setup-progress__track"><div class="setup-progress__bar" id="setupProgressBar"></div></div>
            </div>

            <form method="post" action="/setup" class="setup-form" id="setupForm" enctype="multipart/form-data">
                <?= Csrf::field() ?>

                <!-- Шаг 1 (обязательно): Название магазина -->
                <section class="setup-pane" data-setup-step="1" data-step-kind="req">
                    <h2 class="setup-step"><?= t('setup.step_shop') ?></h2>
                    <div class="field">
                        <label for="shop_name"><?= t('setup.shop_name') ?></label>
                        <input type="text" id="shop_name" name="shop_name" value="<?= View::e($old['shop_name'] ?? '') ?>" required maxlength="100" autofocus autocomplete="organization" aria-describedby="shop-name-hint" data-bp-name>
                        <p id="shop-name-hint" class="field-hint"><?= t('setup.shop_name_hint') ?></p>
                    </div>
                    <p class="bf-lbl"><?= t('bf.preview') ?></p>
                    <?php $bpName = (string) ($old['shop_name'] ?? ''); $bpLogo = null; $bpSub = (string) ($old['shop_address'] ?? ''); ?>
                    <?php require __DIR__ . '/../partials/brand_preview.php'; ?>
                    <div class="setup-nav" data-wizard-only hidden>
                        <button type="button" class="btn btn-primary btn-lg btn-block" data-setup-next><?= t('setup.next') ?></button>
                    </div>
                </section>

                <!-- Шаг 2 (обязательно): Учётная запись владельца -->
                <section class="setup-pane" data-setup-step="2" data-step-kind="req">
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
                    <p class="setup-extra-note" data-wizard-only hidden><?= t('setup.extra_settings_note') ?></p>
                    <div class="setup-nav setup-nav--finish" data-wizard-only hidden>
                        <button type="button" class="btn btn-secondary btn-lg" data-setup-prev><?= t('setup.back') ?></button>
                        <button type="button" class="btn btn-secondary btn-lg" data-setup-skip-finish><?= t('setup.skip_finish') ?></button>
                        <button type="button" class="btn btn-primary btn-lg btn-block" data-setup-next><?= t('setup.fill_extra') ?></button>
                    </div>
                </section>

                <!-- Шаг 3 (необязательно): Валюта, контакты, логотип — можно пропустить и доделать в Настройках -->
                <section class="setup-pane" data-setup-step="3" data-step-kind="opt">
                    <h2 class="setup-step"><?= t('setup.step_optional') ?></h2>
                    <p class="field-hint"><?= t('setup.optional_hint') ?></p>
                    <div class="field">
                        <label for="currency_label"><?= t('settings.currency_label') ?></label>
                        <input type="text" id="currency_label" name="currency_label" maxlength="12" list="setup-currencies"
                               value="<?= View::e($old['currency_label'] ?? '') ?>" placeholder="<?= View::e(I18n::defaultCurrency()) ?>"
                               aria-describedby="currency-hint">
                        <datalist id="setup-currencies">
                            <?php foreach (array_unique([I18n::defaultCurrency(), '₸', '₽', '$', '€', '¥', '₺']) as $cur): ?>
                                <option value="<?= View::e($cur) ?>"></option>
                            <?php endforeach; ?>
                        </datalist>
                        <p id="currency-hint" class="field-hint"><?= t('setup.currency_hint', ['cur' => I18n::defaultCurrency()]) ?></p>
                    </div>
                    <div class="field">
                        <label for="shop_phone"><?= t('bf.phone') ?></label>
                        <input type="text" id="shop_phone" name="shop_phone" maxlength="255" value="<?= View::e($old['shop_phone'] ?? '') ?>" inputmode="tel" autocomplete="tel">
                    </div>
                    <div class="field">
                        <label for="shop_address"><?= t('bf.address') ?></label>
                        <input type="text" id="shop_address" name="shop_address" maxlength="255" value="<?= View::e($old['shop_address'] ?? '') ?>" autocomplete="street-address">
                    </div>
                    <div class="field">
                        <span class="bf-lbl" id="setup-logo-lbl"><?= t('setup.logo') ?></span>
                        <div class="bf-logo" role="group" aria-labelledby="setup-logo-lbl">
                            <span class="bp-mark bp-mark--64" data-bp-mark><span class="bp-ini"><?= View::e(Brand::initials((string) ($old['shop_name'] ?? '') ?: '?')) ?></span></span>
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
                    <div class="setup-nav setup-nav--finish">
                        <button type="button" class="btn btn-secondary btn-lg" data-setup-prev data-wizard-only hidden><?= t('setup.back') ?></button>
                        <button type="button" class="btn btn-secondary btn-lg" id="setupSkipBtn" data-wizard-only hidden><?= t('setup.skip_finish') ?></button>
                        <button type="submit" class="btn btn-primary btn-lg btn-block"><?= t('setup.submit') ?></button>
                    </div>
                </section>
            </form>
            <script src="/assets/js/pages/brand-preview.js"></script>
            <script src="/assets/js/pages/setup-wizard.js"></script>
        </div>
    </div>
</div>
</body>
</html>
