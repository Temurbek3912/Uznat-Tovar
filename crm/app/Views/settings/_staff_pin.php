<?php
/**
 * Настройки → «Сотрудники» → PIN выбранного сотрудника (этап 7.13). Только владелец. Подключается сразу после
 * _staff_permissions.php — выбранный сотрудник ($selected) оттуда.
 */
use App\Core\Csrf;
use App\Core\Icon;
use App\Core\StaffLogin;
use App\Core\View;
/** @var array|null $selected */

if (!$selected) {
    return;
}
$hasPin = !empty($selected['has_pin']);
?>
<div class="ui-card set-card staff-pin" id="staffPin">
    <h2 class="set-h"><?= Icon::svg('lock') ?> <?= t('pin.title', ['name' => View::e($selected['full_name'])]) ?>
        <span class="ui-chip ui-chip--sm <?= $hasPin ? 'ui-chip--ok' : '' ?>"><?= t($hasPin ? 'pin.on' : 'pin.off') ?></span></h2>
    <p class="field-hint"><?= t('pin.hint', ['n' => StaffLogin::PIN_TRIES, 'minutes' => StaffLogin::PIN_LOCK_MINUTES]) ?></p>
    <div class="staff-pin__row">
        <form method="post" action="/settings/users/<?= (int) $selected['id'] ?>/pin" class="staff-pin__form">
            <?= Csrf::field() ?>
            <div class="field">
                <label for="staffPinInput"><?= t($hasPin ? 'pin.new' : 'pin.label', ['min' => StaffLogin::PIN_MIN, 'max' => StaffLogin::PIN_MAX]) ?></label>
                <input type="password" id="staffPinInput" name="pin" required inputmode="numeric" autocomplete="off"
                       pattern="[0-9]{<?= StaffLogin::PIN_MIN ?>,<?= StaffLogin::PIN_MAX ?>}" minlength="<?= StaffLogin::PIN_MIN ?>" maxlength="<?= StaffLogin::PIN_MAX ?>"
                       title="<?= View::e(t('err.pin_format', ['min' => StaffLogin::PIN_MIN, 'max' => StaffLogin::PIN_MAX])) ?>">
            </div>
            <button type="submit" class="ui-btn ui-btn--primary"><?= Icon::svg('check') ?> <?= t('pin.save') ?></button>
        </form>
        <?php if ($hasPin): ?>
        <form method="post" action="/settings/users/<?= (int) $selected['id'] ?>/pin" data-confirm="<?= View::e(t('pin.remove_confirm', ['name' => $selected['full_name']])) ?>">
            <?= Csrf::field() ?>
            <input type="hidden" name="remove" value="1">
            <button type="submit" class="ui-btn"><?= Icon::svg('x') ?> <?= t('pin.remove') ?></button>
        </form>
        <?php endif; ?>
    </div>
</div>
