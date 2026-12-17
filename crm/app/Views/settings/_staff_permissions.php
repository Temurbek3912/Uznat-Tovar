<?php
/**
 * Настройки → «Сотрудники»: кто что может (этап 7.8, макет 15). Только владелец (вкладка видна только ему).
 * Слева — список сотрудников, справа — «Что может …»: набор Кассир / Менеджер / Своё и переключатели по 4 группам.
 * Без JS работает обычной формой; JS (assets/js/staff-perms.js) только переключает набор и подсвечивает «Своё».
 */
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Icon;
use App\Core\Permissions;
use App\Core\View;
/** @var array $users */
/** @var array $roleLabels */

$total = count(Permissions::grantable());
$staff = array_values(array_filter($users, fn ($u) => $u['role'] !== 'owner'));
$selectedId = (int) ($_GET['user'] ?? 0);
$selected = null;
foreach ($staff as $u) {
    if ((int) $u['id'] === $selectedId) {
        $selected = $u;
    }
}
$selected ??= $staff[0] ?? null;
$groupIcons = ['sales' => 'cart', 'goods' => 'box', 'clients' => 'users', 'cash' => 'cash'];
$presets = [];
foreach (Permissions::STAFF_ROLES as $r) {
    $presets[$r] = Permissions::preset($r);
}
?>
<div class="staff-perms">
    <nav class="ui-card staff-list" aria-label="<?= t('settings.tab_staff') ?>">
        <?php foreach ($users as $u): ?>
            <?php $isOwnerRow = $u['role'] === 'owner';
            $isSel = $selected && (int) $selected['id'] === (int) $u['id'];
            $sub = $roleLabels[$u['role']] ?? View::e($u['role']);
            if ($isOwnerRow) {
                $sub .= ' · ' . t('staff.all_rights');
            } elseif (!(int) $u['is_active']) {
                $sub .= ' · ' . t('settings.status_disabled');
            } else {
                $sub .= ($u['overrides'] ? ', ' . t('staff.custom_suffix') : '') . ' · ' . t('staff.count', ['n' => count($u['effective']), 'total' => $total]);
            } ?>
            <?php if ($isOwnerRow): ?>
                <div class="staff-row">
                    <span class="staff-ava staff-ava--owner" aria-hidden="true"><?= Icon::svg('crown') ?></span>
                    <span class="staff-row__t"><b><?= View::e($u['full_name']) ?></b><small><?= $sub ?></small></span>
                </div>
            <?php else: ?>
                <a class="staff-row<?= $isSel ? ' is-on' : '' ?>" href="/settings?tab=staff&amp;user=<?= (int) $u['id'] ?>"<?= $isSel ? ' aria-current="true"' : '' ?>>
                    <span class="staff-ava" aria-hidden="true" style="background:<?= View::avatarGradient($u['full_name']) ?>"><?= View::initials($u['full_name'], 1) ?></span>
                    <span class="staff-row__t"><b><?= View::e($u['full_name']) ?></b><small><?= $sub ?></small></span>
                </a>
            <?php endif; ?>
        <?php endforeach; ?>
        <a class="ui-btn ui-btn--block staff-add" href="#addEmployee"><?= Icon::svg('user-plus') ?> <?= t('settings.add_employee') ?></a>
    </nav>

    <?php if ($selected): ?>
    <?php $sid = (int) $selected['id'];
    $baseRole = (string) $selected['role'];
    $isCustom = (bool) $selected['overrides']; ?>
    <form method="post" action="/settings/users/<?= $sid ?>/permissions" class="ui-card staff-card" data-staff-perms
          data-presets="<?= View::e(json_encode($presets)) ?>"
          data-reset-label="<?= View::e(json_encode(array_map(fn ($r) => t('staff.reset_to', ['role' => $roleLabels[$r]]), array_combine(Permissions::STAFF_ROLES, Permissions::STAFF_ROLES)), JSON_UNESCAPED_UNICODE)) ?>">
        <?= Csrf::field() ?>
        <div class="ui-card__h staff-card__h">
            <h3><?= t('staff.what_can', ['name' => View::e($selected['full_name'])]) ?></h3>
            <div class="ui-seg staff-seg" role="radiogroup" aria-label="<?= t('staff.preset_label') ?>">
                <?php foreach (Permissions::STAFF_ROLES as $r): ?>
                    <label class="<?= !$isCustom && $baseRole === $r ? 'is-on' : '' ?>"><input type="radio" name="preset" value="<?= $r ?>"<?= !$isCustom && $baseRole === $r ? ' checked' : '' ?>><?= $roleLabels[$r] ?></label>
                <?php endforeach; ?>
                <label class="<?= $isCustom ? 'is-on' : '' ?>"><input type="radio" name="preset" value="custom"<?= $isCustom ? ' checked' : '' ?>><?= t('staff.preset_custom') ?></label>
            </div>
        </div>
        <input type="hidden" name="base_role" value="<?= View::e($baseRole) ?>">
        <div class="staff-groups">
            <?php foreach (Permissions::GRANTABLE as $group => $abilities): ?>
                <fieldset class="staff-group">
                    <legend><?= Icon::svg($groupIcons[$group]) ?> <?= t('perm.group.' . $group) ?></legend>
                    <?php foreach (array_keys($abilities) as $ab): ?>
                        <label class="ui-switch"><input type="checkbox" role="switch" name="perms[]" value="<?= View::e($ab) ?>"<?= in_array($ab, $selected['effective'], true) ? ' checked' : '' ?>><span class="ui-switch__track" aria-hidden="true"></span><?= t('perm.' . $ab) ?></label>
                    <?php endforeach; ?>
                </fieldset>
            <?php endforeach; ?>
        </div>
        <p class="staff-ownonly"><?= Icon::svg('crown') ?> <span><b><?= t('staff.owner_only') ?></b> <?= t('staff.owner_only_list') ?></span></p>
        <p class="field-hint"><?= Icon::svg('shield') ?> <?= t('staff.applied_now') ?></p>
        <div class="staff-card__foot">
            <button type="submit" name="reset" value="1" class="ui-btn" data-staff-reset><?= t('staff.reset_to', ['role' => $roleLabels[$baseRole] ?? '']) ?></button>
            <button type="submit" class="ui-btn ui-btn--primary"><?= Icon::svg('check') ?> <?= t('staff.save_perms') ?></button>
        </div>
    </form>
    <?php else: ?>
    <div class="ui-card staff-card">
        <p class="muted"><?= t('staff.no_staff') ?></p>
    </div>
    <?php endif; ?>
</div>
<script src="/assets/js/staff-perms.js"></script>
