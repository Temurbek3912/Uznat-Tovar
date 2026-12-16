<?php use App\Core\Auth; use App\Core\I18n; use App\Core\Icon; ?>
<?php if (Auth::check()): ?>
    <!doctype html><html lang="<?= I18n::lang() ?>"<?= Auth::theme() === 'dark' ? ' data-theme="dark"' : '' ?>><head><meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= t('errors.not_found') ?> — <?= \App\Core\View::e(\App\Core\Brand::name()) ?></title>
    <?php require __DIR__ . '/../partials/head_brand.php'; ?>
    <link rel="stylesheet" href="/assets/css/app.css"></head>
    <body style="display:flex;align-items:center;justify-content:center;min-height:100vh;background:var(--paper);">
    <div style="text-align:center;">
        <div style="width:56px;height:56px;border-radius:50%;background:var(--paper);border:1px solid var(--border);display:flex;align-items:center;justify-content:center;margin:0 auto 14px;color:var(--ink-muted);"><?= Icon::svg('alert') ?></div>
        <h1><?= t('errors.not_found') ?></h1>
        <p style="color:var(--ink-secondary);"><?= t('errors.no_such_page') ?> <a href="/dashboard"><?= t('errors.back_home') ?></a>.</p>
    </div>
    </body></html>
<?php else: ?>
    <!doctype html><html lang="<?= I18n::lang() ?>"><head><meta charset="utf-8">
    <link rel="stylesheet" href="/assets/css/app.css"></head>
    <body style="display:flex;align-items:center;justify-content:center;min-height:100vh;">
    <div><h1><?= t('errors.not_found') ?></h1><p><a href="/login"><?= t('errors.login_link') ?></a></p></div>
    </body></html>
<?php endif; ?>
