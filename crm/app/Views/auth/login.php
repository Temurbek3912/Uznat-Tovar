<?php
/**
 * Вход в два шага (этап 7.13, макет docs/mockups/stage7 — экран 9). Работает без JS: плитки — обычные ссылки.
 * Шаги и адреса — в AuthController. Имена сотрудников приходят сюда только на этом компьютере (StaffLogin::people),
 * логинов на странице нет — плитка шлёт номер сотрудника.
 */
use App\Core\Brand;
use App\Core\Csrf;
use App\Core\I18n;
use App\Core\Icon;
use App\Core\StaffLogin;
use App\Core\View;
/** @var string|null $error */
/** @var bool $local этот компьютер */
/** @var string $as '' | 'owner' | 'staff' */
/** @var array $people сотрудники для плиток */
/** @var array|null $person выбранный сотрудник */
/** @var bool $other «Другой» — ввести логин */
/** @var bool $byPin выбранный сотрудник входит по PIN */

$choose = $local && $as === '';                        // шаг 1: кто входит
$byLogin = !$local || $as === 'owner' || $other;       // обычный ввод логина и пароля
$title = $choose ? t('login.who') : ($as === 'owner' ? t('login.owner') : ($as === 'staff' ? t('login.who_are_you') : t('login.title')));
$here = '/login';
if ($as !== '') {
    $here .= '?as=' . $as . ($person ? '&u=' . $person['id'] . ($person['has_pin'] && !$byPin ? '&by=password' : '') : ($as === 'staff' && $other ? '&u=other' : ''));
}
$today = t('weekday.' . (int) date('N')) . ', ' . (int) date('j') . ' ' . t('month.' . (int) date('n'));
?>
<!doctype html>
<html lang="<?= I18n::lang() ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php require __DIR__ . '/../partials/head_brand.php'; ?>
    <meta name="theme-color" content="<?= View::e(Brand::themeColor()) ?>">
    <title><?= t('login.title') ?> — <?= View::e(Brand::name()) ?></title>
    <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body>
<div class="login-screen">
    <div class="login-shell login-shell--steps">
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

            <div class="login-date"><?= $today ?></div>
        </div>

        <main class="login-panel">
            <div class="login-head">
                <?php if ($local && $as !== ''): ?>
                    <a class="ui-btn ui-btn--icon" href="/login" aria-label="<?= t('login.back') ?>" title="<?= t('login.back') ?>"><?= Icon::svg('chevron-left') ?></a>
                <?php endif; ?>
                <h1><?= $title ?></h1>
                <?php $langBack = $here; require __DIR__ . '/../partials/login_lang.php'; ?>
            </div>

            <?php if (\App\Core\Auth::insecureNetworkAccess()): ?>
                <div class="alert alert-warning" role="note"><?= Icon::svg('alert') ?> <span><?= t('security.http_lan_login') ?></span></div>
            <?php endif; ?>
            <?php if ($error): ?>
                <div class="alert alert-danger" role="alert"><?= Icon::svg('alert') ?> <?= View::e($error) ?></div>
            <?php endif; ?>

            <?php if ($choose): ?>
                <nav class="login-roles" aria-label="<?= t('login.who') ?>">
                    <a class="login-role c-goods" href="/login?as=owner">
                        <span class="login-role__ico" aria-hidden="true"><?= Icon::svg('crown') ?></span>
                        <b><?= t('login.owner') ?></b><small><?= t('login.owner_sub') ?></small>
                    </a>
                    <a class="login-role c-clients" href="/login?as=staff">
                        <span class="login-role__ico" aria-hidden="true"><?= Icon::svg('badge') ?></span>
                        <b><?= t('login.staff') ?></b><small><?= t('login.staff_sub') ?></small>
                    </a>
                </nav>
            <?php endif; ?>

            <?php if ($people): ?>
                <nav class="login-people" aria-label="<?= t('login.who_are_you') ?>">
                    <?php foreach ($people as $p): ?>
                        <?php $on = $person && $person['id'] === $p['id']; ?>
                        <a class="login-person<?= $on ? ' is-on' : '' ?>" href="/login?as=staff&amp;u=<?= $p['id'] ?>"<?= $on ? ' aria-current="true"' : '' ?>>
                            <span class="staff-ava" aria-hidden="true" style="background:<?= View::avatarGradient($p['full_name']) ?>"><?= View::initials($p['full_name'], 1) ?></span>
                            <b><?= View::e($p['full_name']) ?></b><small><?= t('role.' . $p['role']) ?></small>
                        </a>
                    <?php endforeach; ?>
                    <a class="login-person<?= $other ? ' is-on' : '' ?>" href="/login?as=staff&amp;u=other"<?= $other ? ' aria-current="true"' : '' ?>>
                        <span class="staff-ava login-person__plus" aria-hidden="true"><?= Icon::svg('plus') ?></span>
                        <b><?= t('login.other') ?></b><small><?= t('login.other_sub') ?></small>
                    </a>
                </nav>
            <?php endif; ?>

            <?php if ($person): ?>
                <form method="post" action="/login" class="login-form c-clients">
                    <?= Csrf::field() ?>
                    <input type="hidden" name="as" value="staff">
                    <input type="hidden" name="user_id" value="<?= $person['id'] ?>">
                    <?php if ($byPin): ?>
                        <div class="field">
                            <label for="pin"><?= t('login.pin_of', ['name' => View::e($person['full_name'])]) ?></label>
                            <input type="password" id="pin" name="pin" class="login-pin" required autofocus inputmode="numeric" autocomplete="off" maxlength="<?= StaffLogin::PIN_MAX ?>">
                        </div>
                    <?php else: ?>
                        <div class="field">
                            <label for="password"><?= t('login.password_of', ['name' => View::e($person['full_name'])]) ?></label>
                            <input type="password" id="password" name="password" required autofocus autocomplete="off">
                        </div>
                    <?php endif; ?>
                    <button type="submit" class="ui-btn ui-btn--accent ui-btn--lg ui-btn--block"><?= t('login.submit') ?></button>
                    <?php if ($person['has_pin']): ?>
                        <a class="login-alt" href="/login?as=staff&amp;u=<?= $person['id'] . ($byPin ? '&amp;by=password' : '') ?>"><?= t($byPin ? 'login.use_password' : 'login.use_pin') ?></a>
                    <?php endif; ?>
                </form>
            <?php elseif ($byLogin): ?>
                <?php if ($as === ''): ?><p class="login-sub"><?= t('login.subtitle') ?></p><?php endif; ?>
                <form method="post" action="/login" class="login-form <?= $as === 'owner' ? 'c-goods' : 'c-clients' ?>">
                    <?= Csrf::field() ?>
                    <?php if ($as !== ''): ?><input type="hidden" name="as" value="<?= $as ?>"><?php endif; ?>
                    <div class="field">
                        <label for="username"><?= t('login.username') ?></label>
                        <input type="text" id="username" name="username" placeholder="<?= t('login.username_placeholder') ?>" required autofocus autocomplete="username" autocapitalize="none" spellcheck="false">
                    </div>
                    <div class="field">
                        <label for="password"><?= t('login.password') ?></label>
                        <input type="password" id="password" name="password" required autocomplete="current-password">
                    </div>
                    <button type="submit" class="ui-btn ui-btn--accent ui-btn--lg ui-btn--block"><?= t('login.submit') ?></button>
                </form>
            <?php endif; ?>
        </main>
    </div>
</div>
</body>
</html>
