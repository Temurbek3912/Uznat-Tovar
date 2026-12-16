<?php
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Icon;
use App\Core\View;
/** @var bool $isOwner */
/** @var array $users */
/** @var ?string $safetyCopyAt */
/** @var ?array $restoreReport */
/** @var string $clientBotToken */
/** @var string $clientBotUser */
/** @var string $staffBotToken */
/** @var string $staffBotUser */
/** @var int $linkedClients */
/** @var bool $myTelegramLinked */
/** @var string|null $myTelegramLinkUrl */
/** @var string $cloudBackupFolder */
/** @var string|null $cloudBackupLastAt */
/** @var array $healthLog */
/** @var string|null $healthDataSize */
/** @var string $healthPhpVersion */
/** @var bool $healthCurl */
/** @var string $staffBotLang */
/** @var float $creditLimitDefault */
/** @var bool $botWorkerAlive */
/** @var array $shopInfo */

$roleLabels = ['owner' => t('role.owner'), 'manager' => t('role.manager'), 'cashier' => t('role.cashier')];

// Этап 7.9 (макеты 11, 12, 15): список разделов слева, на странице — один раздел (?tab=…, ссылки, без JS).
// Раздел виден по праву (Auth::can): «только владелец» — магазин, сотрудники, телефон, копии, скрытие, о программе.
$sections = array_filter([
    'shop'     => Auth::can('settings.manage') ? ['set.shop', 'tag'] : null,
    'staff'    => Auth::can('staff.manage') ? ['settings.tab_staff', 'users'] : null,
    'printer'  => ['set.printer', 'printer'],
    'phone'    => Auth::can('settings.manage') ? ['set.phone', 'wifi'] : null,
    'telegram' => ['set.telegram', 'bell'],
    'backup'   => Auth::can('backup.download') ? ['set.backup', 'shield'] : null,
    'privacy'  => Auth::can('settings.manage') ? ['set.privacy', 'eye-off'] : null,
    'password' => ['set.password', 'user'],
    'system'   => Auth::can('settings.manage') ? ['set.system', 'gear'] : null,
]);
// Старые имена вкладок (до 7.9) по-прежнему открывают свой раздел.
$tab = is_string($_GET['tab'] ?? null) ? $_GET['tab'] : '';
$tab = ['profile' => 'password', 'notify' => 'telegram'][$tab] ?? $tab;
if (!isset($sections[$tab])) {
    // Пароль по умолчанию — сразу туда, где его меняют; иначе первый раздел.
    $tab = !empty($_SESSION['weak_password']) ? 'password' : (string) array_key_first($sections);
}
?>
<div class="ui-ph set-ph"><h1><?= t('nav.settings') ?></h1></div>

<?php // Этап 7.2: вместо жёлтых баннеров над каждой страницей — одна строка здесь (и точка на значке пользователя в шапке). ?>
<?php if (!empty($_SESSION['weak_password'])): ?>
    <p class="ui-chip ui-chip--warn settings-notice" role="note"><?= Icon::svg('alert') ?> <span><?= t('security.weak_password') ?></span></p>
<?php endif; ?>
<?php if (Auth::role() === 'owner' && Auth::insecureNetworkAccess()): ?>
    <p class="ui-chip ui-chip--warn settings-notice" role="note"><?= Icon::svg('alert') ?> <span><?= t('security.http_lan_owner') ?></span></p>
<?php endif; ?>

<div class="set">
<nav class="set-nav" aria-label="<?= t('nav.settings') ?>">
    <?php foreach ($sections as $key => [$label, $icon]): ?>
        <a href="/settings?tab=<?= $key ?>" data-tab="<?= $key ?>"<?= $key === $tab ? ' aria-current="page"' : '' ?>><?= Icon::svg($icon) ?><span><?= t($label) ?></span></a>
    <?php endforeach; ?>
</nav>
<div class="set-body">
<?php if ($tab === 'password'): ?>
<div class="set-pane">
    <div class="ui-card set-card set-card--narrow">
        <h2 class="set-h"><?= t('settings.change_password') ?></h2>
        <form method="post" action="/settings/password">
            <?= Csrf::field() ?>
            <div class="field">
                <label for="current_password"><?= t('settings.current_password') ?></label>
                <input type="password" id="current_password" name="current_password" required>
            </div>
            <div class="field">
                <label for="new_password"><?= t('settings.new_password') ?></label>
                <input type="password" id="new_password" name="new_password" required minlength="<?= Auth::MIN_PASSWORD_LENGTH ?>">
            </div>
            <div class="field">
                <label for="new_password_confirm"><?= t('settings.repeat_new_password') ?></label>
                <input type="password" id="new_password_confirm" name="new_password_confirm" required minlength="<?= Auth::MIN_PASSWORD_LENGTH ?>">
            </div>
            <button type="submit" class="ui-btn ui-btn--accent"><?= Icon::svg('check') ?> <?= t('settings.save_password') ?></button>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($tab === 'staff'): ?>
<div class="set-pane">
    <?php require __DIR__ . '/_staff_permissions.php'; ?>
    <?php require __DIR__ . '/_staff_pin.php'; ?>
    <div class="ui-card set-card">
        <h2 class="set-h"><?= t('staff.all_list') ?></h2>
        <div class="table-scroll">
        <table class="data stack-sm">
            <thead><tr><th><?= t('settings.col_name') ?></th><th><?= t('login.username') ?></th><th><?= t('settings.col_role') ?></th><th><?= t('settings.col_status') ?></th><th>Telegram</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($users as $u): ?>
                <tr>
                    <td><?= View::e($u['full_name']) ?></td>
                    <td><code><?= View::e($u['username']) ?></code></td>
                    <td><?= $roleLabels[$u['role']] ?? View::e($u['role']) ?></td>
                    <td>
                        <?php if ((int)$u['is_active']): ?>
                            <span class="ui-chip ui-chip--sm ui-chip--ok"><?= t('settings.status_active') ?></span>
                        <?php else: ?>
                            <span class="ui-chip ui-chip--sm ui-chip--bad"><?= t('settings.status_disabled') ?></span>
                        <?php endif; ?>
                        <?php if (!empty($u['needs_password'])): ?>
                            <span class="ui-chip ui-chip--sm ui-chip--bad" title="<?= View::e(t('restore.no_password_hint')) ?>"><?= t('restore.no_password_badge') ?></span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <?php if (!empty($u['telegram_chat_id'])): ?>
                            <span class="ui-chip ui-chip--sm ui-chip--ok"><?= t('settings.telegram_linked') ?></span>
                        <?php else: ?>
                            <span class="rp-muted">—</span>
                        <?php endif; ?>
                    </td>
                    <td class="set-acts">
                        <form method="post" action="/settings/users/<?= (int)$u['id'] ?>/toggle" class="inline-form">
                            <?= Csrf::field() ?>
                            <button type="submit" class="ui-btn ui-btn--sm">
                                <?= (int)$u['is_active'] ? t('settings.disable') : t('settings.enable') ?>
                            </button>
                        </form>
                        <button type="button" class="ui-btn ui-btn--sm"
                                data-reset-password="<?= (int)$u['id'] ?>" data-name="<?= View::e($u['full_name']) ?>">
                            <?= t('settings.reset_password') ?>
                        </button>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>

        <h2 class="set-h"><?= t('settings.add_employee') ?></h2>
        <form method="post" action="/settings/users" class="set-narrow">
            <?= Csrf::field() ?>
            <div class="field">
                <label for="full_name"><?= t('settings.col_name') ?></label>
                <input type="text" id="full_name" name="full_name" required>
            </div>
            <div class="set-2">
                <div class="field">
                    <label for="username"><?= t('settings.login_for_entry') ?></label>
                    <input type="text" id="username" name="username" placeholder="<?= t('settings.login_placeholder') ?>" required pattern="[a-zA-Z0-9_.]{3,50}">
                </div>
                <div class="field">
                    <label for="role"><?= t('settings.col_role') ?></label>
                    <select id="role" name="role">
                        <option value="cashier"><?= t('role.cashier') ?></option>
                        <option value="manager"><?= t('role.manager') ?></option>
                    </select>
                </div>
            </div>
            <div class="field">
                <label for="phone"><?= t('settings.phone_optional') ?></label>
                <input type="tel" id="phone" name="phone">
            </div>
            <div class="field">
                <label for="password"><?= t('login.password') ?></label>
                <input type="password" id="password" name="password" required minlength="<?= Auth::MIN_PASSWORD_LENGTH ?>">
            </div>
            <button type="submit" class="ui-btn ui-btn--accent"><?= Icon::svg('user-plus') ?> <?= t('settings.add_employee_submit') ?></button>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($tab === 'telegram'): ?>
<div class="set-pane">
    <div class="set-grid">
        <div>
        <?php if ($isOwner): ?>
        <div class="ui-card set-card">
            <h2 class="set-h"><?= t('settings.client_bot_title') ?> <?= Icon::svg('bell', '', 1.6) ?></h2>
            <p class="rp-muted">
                <?= t('settings.client_bot_desc') ?>
            </p>

            <?php if ($clientBotToken): ?>
                <p><span class="ui-chip ui-chip--sm ui-chip--ok"><?= t('settings.connected') ?></span> — <?= t('settings.linked_clients_count') ?>: <strong><?= $linkedClients ?></strong></p>
            <?php else: ?>
                <ol class="set-steps">
                    <li><?= t('settings.bot_step1') ?></li>
                    <li><?= t('settings.bot_step2_client') ?></li>
                    <li><?= t('settings.bot_step3') ?></li>
                </ol>
            <?php endif; ?>

            <form method="post" action="/settings/telegram/client">
                <?= Csrf::field() ?>
                <div class="field">
                    <label for="client_bot_token"><?= t('settings.bot_token') ?></label>
                    <input type="text" id="client_bot_token" name="telegram_bot_token" value="<?= View::e($clientBotToken) ?>" placeholder="123456789:AA...">
                </div>
                <div class="field">
                    <label for="client_bot_user"><?= t('settings.bot_username') ?></label>
                    <input type="text" id="client_bot_user" name="telegram_bot_username" value="<?= View::e($clientBotUser) ?>" placeholder="MyShopClientBot">
                </div>
                <button type="submit" class="ui-btn ui-btn--accent"><?= t('common.save') ?></button>
            </form>

            <?php if ($clientBotToken): ?>
                <form method="post" action="/settings/telegram/client/check" class="set-gap">
                    <?= Csrf::field() ?>
                    <button type="submit" class="ui-btn"><?= t('settings.check_new_connections') ?></button>
                </form>
            <?php endif; ?>
        </div>

        <div class="ui-card set-card">
            <h2 class="set-h"><?= t('settings.staff_bot_title') ?> <?= Icon::svg('bell', '', 1.6) ?></h2>
            <p class="rp-muted">
                <?= t('settings.staff_bot_desc') ?>
            </p>

            <?php if (!$staffBotToken): ?>
                <ol class="set-steps">
                    <li><?= t('settings.bot_step1_staff') ?></li>
                    <li><?= t('settings.bot_step2_staff') ?></li>
                    <li><?= t('settings.bot_step3') ?></li>
                </ol>
            <?php endif; ?>

            <form method="post" action="/settings/telegram/staff">
                <?= Csrf::field() ?>
                <div class="field">
                    <label for="staff_bot_token"><?= t('settings.bot_token') ?></label>
                    <input type="text" id="staff_bot_token" name="telegram_bot_token" value="<?= View::e($staffBotToken) ?>" placeholder="123456789:AA...">
                </div>
                <div class="field">
                    <label for="staff_bot_user"><?= t('settings.bot_username') ?></label>
                    <input type="text" id="staff_bot_user" name="telegram_bot_username" value="<?= View::e($staffBotUser) ?>" placeholder="MyShopStaffBot">
                </div>
                <div class="field">
                    <label for="staff_bot_lang"><?= t('settings.staff_bot_lang_label') ?></label>
                    <select id="staff_bot_lang" name="telegram_bot_lang">
                        <?php foreach (\App\Core\I18n::AVAILABLE as $langCode => $langName): ?>
                            <option value="<?= View::e($langCode) ?>"<?= ($staffBotLang ?? 'ru') === $langCode ? ' selected' : '' ?>><?= View::e($langName) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="field-hint"><?= t('settings.staff_bot_lang_hint') ?></p>
                </div>
                <button type="submit" class="ui-btn ui-btn--accent"><?= t('common.save') ?></button>
            </form>
        </div>
        <?php endif; ?>
        </div>

        <div>
        <?php if ($staffBotToken ?? false): ?>
        <div class="ui-card set-card">
            <h2 class="set-h"><?= t('settings.my_notifications') ?></h2>
            <?php if ($myTelegramLinked): ?>
                <p><span class="ui-chip ui-chip--sm ui-chip--ok"><?= t('settings.connected') ?></span> — <?= t('settings.debt_messages_will_arrive') ?></p>
                <form method="post" action="/settings/telegram/staff/reset" data-confirm="<?= View::e(t('settings.tg_reset_confirm')) ?>">
                    <?= Csrf::field() ?>
                    <button type="submit" class="ui-btn ui-btn--sm"><?= Icon::svg('swap') ?> <?= t('settings.tg_reset') ?></button>
                </form>
            <?php elseif ($myTelegramLinkUrl): ?>
                <p class="rp-muted">
                    <?= t('settings.scan_or_follow_link') ?>
                </p>
                <div id="staffQrBox" data-qr="<?= View::e($myTelegramLinkUrl) ?>" data-qr-size="140" style="margin-bottom:8px;"></div>
                <a href="<?= View::e($myTelegramLinkUrl) ?>" target="_blank" style="font-size:12px; word-break:break-all;">
                    <?= View::e($myTelegramLinkUrl) ?>
                </a>
                <script src="/assets/js/qr-render.js"></script>
                <?php /* QR рисует assets/js/app.js по data-qr. */ ?>
                <form method="post" action="/settings/telegram/staff/check" class="set-gap">
                    <?= Csrf::field() ?>
                    <button type="submit" class="ui-btn"><?= t('settings.i_followed_link') ?></button>
                </form>
            <?php endif; ?>

            <form method="post" action="/settings/telegram/staff/language" class="set-gap">
                <?= Csrf::field() ?>
                <div class="field">
                    <label for="my_bot_lang"><?= t('settings.my_bot_lang_label') ?></label>
                    <select id="my_bot_lang" name="bot_lang">
                        <option value=""<?= ($myBotLang ?? '') === '' ? ' selected' : '' ?>><?= t('settings.my_bot_lang_default') ?></option>
                        <?php foreach (\App\Core\I18n::AVAILABLE as $langCode => $langName): ?>
                            <option value="<?= View::e($langCode) ?>"<?= ($myBotLang ?? '') === $langCode ? ' selected' : '' ?>><?= View::e($langName) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="field-hint"><?= t('settings.my_bot_lang_hint') ?></p>
                </div>
                <button type="submit" class="ui-btn"><?= t('common.save') ?></button>
            </form>
        </div>
        <?php elseif (!$isOwner): ?>
        <div class="ui-card set-card empty-state">
            <div class="empty-icon"><?= Icon::svg('bell') ?></div>
            <p><?= t('settings.owner_not_connected_bot') ?></p>
        </div>
        <?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if ($tab === 'backup'): ?>
<div class="set-pane">
    <div class="set-grid">
        <div class="ui-card set-card">
            <h2 class="set-h"><?= t('settings.db_backup_title') ?> <?= Icon::svg('cloud', '', 1.6) ?></h2>
            <p class="rp-muted">
                <?= t('settings.db_backup_desc') ?>
            </p>
            <a href="/settings/backup.sql" class="ui-btn"><?= Icon::svg('cloud') ?> <?= t('settings.download_backup') ?></a>
        </div>

        <?php if (Auth::can('products.manage')): ?>
        <div class="ui-card set-card" id="uznat">
            <h2 class="set-h"><?= t('uznat.title') ?> <?= Icon::svg('camera', '', 1.6) ?></h2>
            <p class="rp-muted"><?= t('uznat.desc') ?></p>
            <?php if (\App\Services\Uznat::enabled()): ?>
                <p><span class="ui-chip ui-chip--sm ui-chip--ok"><?= t('uznat.on') ?></span> <code><?= View::e(\App\Services\Uznat::settings()['url']) ?></code></p>
                <form method="post" action="/settings/uznat/sync">
                    <?= Csrf::field() ?>
                    <button type="submit" class="ui-btn ui-btn--accent"><?= t('uznat.sync_all') ?></button>
                </form>
                <p class="rp-muted set-gap"><?= t('uznat.sync_hint') ?></p>
            <?php else: ?>
                <p class="rp-muted"><?= t('uznat.off') ?></p>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="ui-card set-card set-wide">
            <h2 class="set-h"><?= t('restore.title') ?></h2>
            <p class="rp-muted"><?= t('restore.desc') ?></p>

            <?php if (!empty($restoreReport)): ?>
                <div class="alert alert-success" role="status" style="display:block;">
                    <strong><?= t('restore.report_title') ?></strong>
                    <div style="font-size:13px; margin-top:6px;">
                        <?php foreach ($restoreReport['tables'] as $table => $n): ?>
                            <span style="display:inline-block; margin-right:12px;"><code><?= View::e((string) $table) ?></code>: <?= (int) $n ?></span>
                        <?php endforeach; ?>
                    </div>
                    <?php if (!empty($restoreReport['no_password'])): ?>
                        <p style="margin-top:8px;"><?= t('restore.report_no_password', ['list' => implode(', ', array_map('strval', $restoreReport['no_password']))]) ?></p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>

            <div class="set-grid">
                <form method="post" action="/settings/restore" enctype="multipart/form-data" data-confirm="<?= View::e(t('restore.confirm_js')) ?>">
                    <?= Csrf::field() ?>
                    <div class="field">
                        <label for="backup_file"><?= t('restore.file') ?></label>
                        <input type="file" id="backup_file" name="backup_file" accept=".sql,text/plain" required>
                    </div>
                    <div class="field">
                        <label for="restore_password"><?= t('restore.password') ?></label>
                        <input type="password" id="restore_password" name="password" required autocomplete="current-password">
                    </div>
                    <div class="field">
                        <label class="set-check">
                            <input type="checkbox" name="confirm_replace" value="1" required>
                            <span><?= t('restore.confirm_label') ?></span>
                        </label>
                    </div>
                    <button type="submit" class="ui-btn ui-btn--danger"><?= t('restore.submit') ?></button>
                </form>

                <div>
                    <p class="rp-muted"><?= t('restore.rollback_desc') ?></p>
                    <?php if ($safetyCopyAt): ?>
                        <p><?= t('restore.safety_copy_at', ['date' => View::e($safetyCopyAt)]) ?></p>
                        <form method="post" action="/settings/restore/rollback" data-confirm="<?= View::e(t('restore.rollback_confirm_js')) ?>">
                            <?= Csrf::field() ?>
                            <div class="field">
                                <label for="rollback_password"><?= t('restore.password') ?></label>
                                <input type="password" id="rollback_password" name="password" required autocomplete="current-password">
                            </div>
                            <div class="field">
                                <label class="set-check">
                                    <input type="checkbox" name="confirm_replace" value="1" required>
                                    <span><?= t('restore.confirm_label') ?></span>
                                </label>
                            </div>
                            <button type="submit" class="ui-btn"><?= Icon::svg('undo') ?> <?= t('restore.rollback_submit') ?></button>
                        </form>
                    <?php else: ?>
                        <p class="rp-muted"><?= t('restore.no_safety_copy') ?></p>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <div class="ui-card set-card">
            <h2 class="set-h"><?= t('settings.cloud_backup_title') ?></h2>
            <p class="rp-muted">
                <?= t('settings.cloud_backup_desc') ?>
            </p>

            <?php if ($cloudBackupLastAt): ?>
                <p>
                    <span class="ui-chip ui-chip--sm ui-chip--ok"><?= t('settings.configured') ?></span>
                    <?= t('settings.last_backup') ?>: <?= View::e($cloudBackupLastAt) ?>
                </p>
            <?php endif; ?>

            <form method="post" action="/settings/backup-cloud">
                <?= Csrf::field() ?>
                <div class="field">
                    <label for="backup_cloud_folder"><?= t('settings.cloud_folder_path') ?></label>
                    <input type="text" id="backup_cloud_folder" name="backup_cloud_folder"
                           value="<?= View::e($cloudBackupFolder) ?>"
                           placeholder="<?= View::e(t('settings.backup_path_placeholder')) ?>">
                    <p class="field-hint">
                        <?= t('settings.cloud_folder_hint') ?>
                    </p>
                </div>
                <button type="submit" class="ui-btn ui-btn--accent"><?= t('common.save') ?></button>
            </form>

            <?php if ($cloudBackupFolder): ?>
                <form method="post" action="/settings/backup-cloud/run" class="set-gap">
                    <?= Csrf::field() ?>
                    <button type="submit" class="ui-btn"><?= t('settings.backup_now') ?></button>
                </form>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if ($tab === 'shop'): ?>
<?php
// «Магазин и логотип» (этап 7.10, макет 12): название и логотип вместо «ShopBase» — в программе, на чеке, наклейке и
// в Windows (ярлык, значок у часов: brand\shop.ico и brand.json пишет App\Services\BrandIcon при сохранении).
$bfLogo = \App\Core\Brand::customLogo();
$bfName = (string) \App\Core\Settings::get('shop_name', '');
$bfRest = array_diff_key(\App\Core\ShopInfo::FIELDS, array_flip(['shop_name', 'shop_phone', 'shop_address']));
?>
<div class="set-pane">
    <form method="post" action="/settings/shop" class="settings-shop bf" enctype="multipart/form-data">
        <?= Csrf::field() ?>
        <div class="ui-card set-card bf-main">
            <h2 class="set-h"><?= Icon::svg('tag') ?> <?= t('bf.title') ?></h2>
            <div class="field">
                <label for="shop_name"><?= t('settings.shop_name') ?></label>
                <input type="text" id="shop_name" name="shop_name" maxlength="100" data-bp-name value="<?= View::e($bfName) ?>" placeholder="<?= View::e($shopInfo['shop_name']) ?>" autocomplete="organization" aria-describedby="bf-name-hint">
                <p class="field-hint" id="bf-name-hint"><?= Icon::svg('pencil') ?> <?= t('bf.name_hint') ?></p>
            </div>
            <div class="field">
                <span class="bf-lbl" id="bf-logo-lbl"><?= t('settings.brand_logo') ?></span>
                <div class="bf-logo" role="group" aria-labelledby="bf-logo-lbl">
                    <span class="bp-mark bp-mark--64" data-bp-mark><?php if ($bfLogo !== null): ?><img src="<?= View::e($bfLogo) ?>" alt=""><?php else: ?><span class="bp-ini"><?= View::e(\App\Core\Brand::initials()) ?></span><?php endif; ?></span>
                    <div class="bf-logo__t">
                        <b data-bp-file data-empty="<?= View::e($bfLogo !== null ? t('bf.logo_yours') : t('bf.logo_none')) ?>"><?= $bfLogo !== null ? t('bf.logo_yours') : t('bf.logo_none') ?></b>
                        <small><?= t('bf.logo_hint') ?></small>
                        <div class="bf-logo__btns">
                            <label class="ui-btn ui-btn--sm bf-file"><?= Icon::svg('camera') ?> <span><?= $bfLogo !== null ? t('bf.logo_replace') : t('bf.logo_pick') ?></span>
                                <input type="file" id="shop_logo" name="shop_logo" accept="image/png,image/jpeg,image/webp,image/gif" data-bp-logo aria-label="<?= View::e(t('settings.brand_logo')) ?>"></label>
                            <?php if ($bfLogo !== null): ?>
                                <label class="ui-btn ui-btn--sm bf-remove"><input type="checkbox" name="shop_logo_remove" value="1" data-bp-remove> <?= Icon::svg('trash') ?> <span><?= t('bf.logo_remove') ?></span></label>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <p class="field-hint"><?= Icon::svg('printer') ?> <?= t('bf.logo_bw') ?></p>
            </div>
            <div class="bf-two">
                <div class="field">
                    <label for="shop_phone"><?= t('bf.phone') ?></label>
                    <input type="text" id="shop_phone" name="shop_phone" maxlength="255" value="<?= View::e($shopInfo['shop_phone']) ?>" inputmode="tel" autocomplete="tel">
                </div>
                <div class="field">
                    <label for="shop_address"><?= t('bf.address') ?></label>
                    <input type="text" id="shop_address" name="shop_address" maxlength="255" value="<?= View::e($shopInfo['shop_address']) ?>" autocomplete="street-address">
                </div>
            </div>
            <div class="field bf-wide">
                <input type="hidden" name="<?= \App\Services\BrandIcon::SETTING_SHORTCUTS ?>" value="0">
                <label class="ui-switch ui-switch--row"><input type="checkbox" role="switch" name="<?= \App\Services\BrandIcon::SETTING_SHORTCUTS ?>" value="1"<?= \App\Services\BrandIcon::shortcutsEnabled() ? ' checked' : '' ?>><span class="ui-switch__track"></span> <?= t('bf.shortcuts') ?></label>
                <p class="field-hint"><?= t('bf.shortcuts_hint') ?></p>
            </div>
            <button type="submit" class="ui-btn ui-btn--accent ui-btn--lg bf-save"><?= Icon::svg('check') ?> <?= t('common.save') ?></button>
        </div>

        <div class="ui-card set-card">
            <h2 class="set-h"><?= Icon::svg('eye') ?> <?= t('bf.preview') ?></h2>
            <?php $bpName = $bfName !== '' ? $bfName : $shopInfo['shop_name']; $bpLogo = $bfLogo; $bpSub = $shopInfo['shop_address']; ?>
            <?php require __DIR__ . '/../partials/brand_preview.php'; ?>
            <details class="bf-honest">
                <summary><?= t('bf.honest_title') ?></summary>
                <p><?= t('bf.honest_text') ?></p>
            </details>
        </div>

        <div class="ui-card set-card">
            <h2 class="set-h"><?= Icon::svg('store') ?> <?= t('bf.more') ?></h2>
            <p class="field-hint"><?= t('settings.shop_contacts_hint') ?></p>
            <?php foreach ($bfRest as $key => $labelKey): ?>
                <?php if ($key === 'shop_legal_name'): ?>
                    <h3 class="bf-h3"><?= t('settings.shop_requisites') ?></h3>
                    <p class="field-hint"><?= t('settings.shop_requisites_hint') ?></p>
                <?php endif; ?>
                <div class="field">
                    <label for="<?= $key ?>"><?= t($labelKey) ?></label>
                    <input type="text" id="<?= $key ?>" name="<?= $key ?>" maxlength="255" value="<?= View::e($shopInfo[$key]) ?>">
                </div>
            <?php endforeach; ?>
            <h3 class="bf-h3"><?= t('settings.regional_title') ?></h3>
            <p class="field-hint"><?= t('settings.regional_hint') ?></p>
            <div class="field">
                <label for="currency_label"><?= t('settings.currency_label') ?></label>
                <input type="text" id="currency_label" name="currency_label" maxlength="12" value="<?= View::e((string) \App\Core\Settings::get('currency_label', '')) ?>" placeholder="<?= View::e(\App\Core\I18n::defaultCurrency()) ?>">
            </div>
            <div class="field">
                <label for="timezone"><?= t('settings.timezone') ?></label>
                <select id="timezone" name="timezone">
                    <?php $tzNow = \App\Core\Clock::zone(); ?>
                    <?php foreach (\App\Core\Clock::CHOICES as $tz): ?>
                        <option value="<?= View::e($tz) ?>"<?= $tz === $tzNow ? ' selected' : '' ?>><?= View::e(\App\Core\Clock::label($tz)) ?></option>
                    <?php endforeach; ?>
                </select>
                <p class="field-hint"><?= t('settings.timezone_hint') ?></p>
            </div>
            <h3 class="bf-h3"><?= t('settings.contract_text') ?></h3>
            <p class="field-hint"><?= View::e(t('settings.contract_text_hint', ['items' => '{items}', 'schedule' => '{schedule}'])) ?></p>
            <details class="contract-placeholders">
                <summary><?= t('settings.contract_placeholders') ?></summary>
                <ul>
                    <?php foreach (array_merge(\App\Core\ContractTemplate::PLACEHOLDERS, ['items', 'schedule']) as $ph): ?>
                        <li><code>{<?= $ph ?>}</code> — <?= t('contract.ph_' . $ph) ?></li>
                    <?php endforeach; ?>
                </ul>
            </details>
            <?php foreach (['ru' => 'settings.contract_ru', 'uz' => 'settings.contract_uz'] as $cLang => $cLabel): ?>
                <?php $cKey = \App\Core\ContractTemplate::settingKey($cLang); ?>
                <div class="field">
                    <label for="<?= $cKey ?>"><?= t($cLabel) ?></label>
                    <textarea id="<?= $cKey ?>" name="<?= $cKey ?>" rows="8" maxlength="<?= \App\Core\ContractTemplate::MAX_LENGTH ?>"><?= View::e((string) \App\Core\Settings::get($cKey, '')) ?></textarea>
                    <details class="contract-sample">
                        <summary><?= t('settings.contract_sample') ?></summary>
                        <textarea rows="8" readonly aria-label="<?= t('settings.contract_sample') ?>"><?= View::e(\App\Core\ContractTemplate::defaultText($cLang)) ?></textarea>
                    </details>
                </div>
            <?php endforeach; ?>
            <h3 class="bf-h3"><?= t('settings.shop_credit') ?></h3>
            <div class="field">
                <label for="creditLimitDefault"><?= t('rating.default_limit') ?></label>
                <input type="text" inputmode="decimal" data-money id="creditLimitDefault" name="credit_limit_default" value="<?= View::e(View::moneyInput($creditLimitDefault, true)) ?>">
                <p class="field-hint"><?= t('rating.default_limit_hint') ?></p>
            </div>
            <p class="field-hint"><?= t('rating.explain') ?></p>
            <button type="submit" class="ui-btn ui-btn--accent"><?= Icon::svg('check') ?> <?= t('common.save') ?></button>
        </div>
    </form>
</div>
<script src="/assets/js/pages/brand-preview.js"></script>
<?php endif; ?>

<?php if ($tab === 'printer'): ?>
<?php require __DIR__ . '/_printer.php'; ?>
<?php endif; ?>

<?php if ($tab === 'phone'): ?>
<?php require __DIR__ . '/_phone.php'; ?>
<?php endif; ?>

<?php if ($tab === 'privacy'): ?>
<?php // «Скрытие сумм» (этап 7.3). Что главная открывается скрытой — не настройка: выключателя нет (решение владельца). ?>
<div class="set-pane">
    <form method="post" action="/settings/privacy" class="ui-card set-card settings-privacy">
        <?= Csrf::field() ?>
        <h2 class="set-h"><?= Icon::svg('eye-off') ?> <?= t('settings.privacy_title') ?></h2>
        <p class="field-hint"><?= t('settings.privacy_hint') ?></p>
        <fieldset class="field">
            <legend><?= t('settings.privacy_autohide') ?></legend>
            <div class="ui-seg" role="radiogroup">
                <?php foreach (\App\Core\Privacy::AUTOHIDE_CHOICES as $m): ?>
                    <label class="privacy-choice"><input type="radio" name="autohide" value="<?= $m ?>"<?= $privacyAutoHide === $m ? ' checked' : '' ?>>
                        <span><?= $m > 0 ? t('settings.privacy_minutes', ['n' => $m]) : t('settings.privacy_never') ?></span></label>
                <?php endforeach; ?>
            </div>
            <p class="field-hint"><?= t('settings.privacy_autohide_hint') ?></p>
        </fieldset>
        <label class="privacy-pin-opt"><input type="checkbox" name="require_pin" value="1"<?= $privacyPin ? ' checked' : '' ?>>
            <span><b><?= t('settings.privacy_pin') ?></b><small><?= t('settings.privacy_pin_hint') ?></small></span></label>
        <button type="submit" class="ui-btn ui-btn--accent"><?= Icon::svg('check') ?> <?= t('common.save') ?></button>
    </form>
</div>
<?php endif; ?>

<?php if ($tab === 'system'): ?>
<div class="set-pane">
    <div class="set-grid">
        <div class="ui-card set-card">
            <h2 class="set-h"><?= t('settings.system_health') ?></h2>
            <p class="rp-muted">
                <?= t('settings.system_health_desc') ?>
            </p>

            <table class="data">
                <tbody>
                    <tr><td class="rp-muted"><?= t('settings.app_version') ?></td><td><strong data-app-version><?= View::e($healthAppVersion) ?></strong></td></tr>
                    <tr><td class="rp-muted"><?= t('settings.data_size') ?></td><td><strong><?= View::e($healthDataSize ?? '—') ?></strong></td></tr>
                    <tr><td class="rp-muted"><?= t('settings.php_version') ?></td><td><?= View::e($healthPhpVersion) ?></td></tr>
                    <tr><td class="rp-muted"><?= t('settings.telegram_send_method') ?></td><td><?= $healthCurl ? t('settings.curl_reliable') : t('settings.fallback_method') ?></td></tr>
                    <tr><td class="rp-muted"><?= t('settings.bot_worker') ?></td><td><?= $botWorkerAlive ? '<span class="ui-chip ui-chip--sm ui-chip--ok">' . t('settings.bot_worker_on') . '</span>' : '<span class="ui-chip ui-chip--sm ui-chip--warn">' . t('settings.bot_worker_off') . '</span>' ?></td></tr>
                </tbody>
            </table>

            <p class="rp-muted">
                <?= t('settings.data_size_explainer') ?>
            </p>

            <?php if (!$healthLog): ?>
                <p class="rp-muted"><?= t('settings.no_errors') ?></p>
            <?php else: ?>
                <details>
                    <summary style="cursor:pointer; font-size:13px; color:var(--ink-secondary);">
                        <?= t('settings.recent_entries') ?> (<?= count($healthLog) ?>)
                    </summary>
                    <div style="max-height:260px; overflow-y:auto; margin-top:8px; background:var(--paper); border-radius:var(--radius-sm); padding:10px 12px;">
                        <?php foreach ($healthLog as $line): ?>
                            <div style="font-family:monospace; font-size:11.5px; color:var(--ink-secondary); white-space:pre-wrap; margin-bottom:4px;"><?= View::e($line) ?></div>
                        <?php endforeach; ?>
                    </div>
                </details>
            <?php endif; ?>
        </div>

        <?php if (Auth::can('support.report')): ?>
        <div class="ui-card set-card">
            <h2 class="set-h"><?= t('settings.support_title') ?></h2>
            <p class="rp-muted"><?= t('settings.support_desc') ?></p>
            <form method="post" action="/settings/support-report">
                <?= Csrf::field() ?>
                <button type="submit" class="ui-btn" data-support-report><?= Icon::svg('package-down') ?> <?= t('settings.support_btn') ?></button>
            </form>
        </div>
        <?php endif; ?>

        <?php if (Auth::can('activity.view')): ?>
        <div class="ui-card set-card">
            <h2 class="set-h"><?= t('settings.activity_log') ?></h2>
            <p class="rp-muted"><?= t('activity.card_desc') ?></p>
            <a href="/settings/activity" class="ui-btn"><?= Icon::svg('receipt') ?> <?= t('activity.open') ?></a>
        </div>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
</div><?php // .set-body ?>
</div><?php // .set ?>

<div class="modal-backdrop" id="resetPwdModal" style="display:none;">
    <div class="modal-box">
        <button type="button" class="modal-close" aria-label="<?= t('common.close') ?>"><?= Icon::svg('x') ?></button>
        <h3 id="resetPwdTitle"><?= t('settings.new_password_title') ?></h3>
        <form method="post" id="resetPwdForm" class="set-left">
            <?= Csrf::field() ?>
            <div class="field">
                <label for="reset_new_password"><?= t('settings.new_password') ?></label>
                <input type="password" id="reset_new_password" name="new_password" required minlength="<?= Auth::MIN_PASSWORD_LENGTH ?>" autocomplete="new-password">
            </div>
            <div class="field">
                <label for="reset_new_password_confirm"><?= t('settings.repeat_password') ?></label>
                <input type="password" id="reset_new_password_confirm" name="new_password_confirm" required minlength="<?= Auth::MIN_PASSWORD_LENGTH ?>" autocomplete="new-password">
            </div>
            <button type="submit" class="ui-btn ui-btn--accent ui-btn--block"><?= Icon::svg('check') ?> <?= t('settings.save_password') ?></button>
        </form>
    </div>
</div>

<?= View::data('settings-data', ['newPasswordFor' => t('settings.new_password_for')]) ?>
<script src="/assets/js/pages/settings.js"></script>
