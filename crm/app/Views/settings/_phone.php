<?php
/**
 * Настройки → «Доступ с телефона» (этап 7.14, макет docs/mockups/stage7 — экран 11): выключатель, адрес и QR,
 * устройства, проверки сети. Только владелец. Включить и «Разрешить» можно лишь на компьютере магазина
 * (DeviceController), закрыть доступ — и с телефона.
 */
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\DeviceGate;
use App\Core\Devices;
use App\Core\Icon;
use App\Core\LocalAccess;
use App\Core\View;
use App\Services\LanAccess;

$gateOn = DeviceGate::enabled();
$here = LocalAccess::isThisComputer();
$lanOn = $gateOn && LanAccess::enabled();
$status = LanAccess::status();
$addresses = $lanOn ? LanAccess::addresses($status) : [];
$main = $addresses[0] ?? null;
$list = $gateOn ? Devices::all() : [];
// Лаунчер сообщает тип сети и тогда, когда сеть ещё не слушает. Важна сеть главного адреса — он и в QR-коде.
$known = $status !== null ? $status['addresses'] : $addresses;
$isPublic = ($known[0]['network'] ?? '') === 'public';
$netError = $status !== null ? LanAccess::errorText($status['error']) : '';
$fwMissing = ($status['firewall'] ?? '') === 'missing';
$noNetwork = $status !== null && $main === null && ($status['listening'] || $status['error'] === 'no_network');
// «Включаем…» — только пока лаунчеру больше нечего сказать: причину ниже объясняют ошибка или плашки.
$starting = $status !== null && $main === null && !$noNetwork && $netError === '' && !$fwMissing && !$isPublic;
$allPrivate = $addresses !== [] && array_unique(array_column($addresses, 'network')) === ['private'];
$when = static function (?string $at): string {
    if (!$at || ($ts = strtotime($at)) === false) {
        return '';
    }
    return date('Y-m-d', $ts) === date('Y-m-d') ? t('dev.today', ['time' => date('H:i', $ts)]) : date('d.m.Y', $ts);
};
?>
<div class="set-pane net-pane" data-device-list<?= $lanOn && $main === null ? ' data-net-mark="' . View::e(LanAccess::mark()) . '"' : '' ?>>
<?php if (!$gateOn): ?>
    <div class="ui-card set-card set-big">
        <span class="set-big__ico" aria-hidden="true"><?= Icon::svg('shield') ?></span>
        <div><h2 class="set-h"><?= t('set.phone_title') ?></h2><p class="rp-muted"><?= t('dev.gate_off') ?></p></div>
    </div>
<?php else: ?>
    <form method="post" action="/settings/lan" class="ui-card set-card net-toggle<?= $lanOn ? ' is-on' : '' ?>">
        <?= Csrf::field() ?>
        <span class="set-big__ico" aria-hidden="true"><?= Icon::svg('wifi') ?></span>
        <div class="net-toggle__t">
            <h2 class="set-h" id="lanTitle"><?= t('set.phone_title') ?></h2>
            <p class="rp-muted"><?= t($lanOn ? 'dev.on_hint' : 'dev.off_hint') ?></p>
        </div>
        <?php if ($lanOn): ?>
            <span class="ui-chip ui-chip--ok"><?= Icon::svg('check') ?> <?= t('dev.is_on') ?></span>
            <button type="submit" name="on" value="0" class="ui-btn" aria-describedby="lanTitle"><?= Icon::svg('x') ?> <?= t('dev.turn_off') ?></button>
        <?php elseif ($here): ?>
            <button type="submit" name="on" value="1" class="ui-btn ui-btn--primary" aria-describedby="lanTitle"><?= Icon::svg('check') ?> <?= t('dev.turn_on') ?></button>
        <?php else: ?>
            <span class="ui-chip"><?= t('dev.is_off') ?></span>
        <?php endif; ?>
    </form>

    <?php if ($lanOn && ($main || $status === null || $noNetwork || $starting || $netError !== '')): ?>
    <div class="ui-card set-card">
        <?php if ($main): ?>
        <div class="net">
            <div class="net-qr" id="lanQr" data-qr="<?= View::e($main['url']) ?>" data-qr-size="190"></div>
            <div class="net-info">
                <div>
                    <span class="rp-muted"><?= t('dev.address') ?></span>
                    <div class="net-addr">
                        <b id="lanAddress"><?= View::e($main['label']) ?></b>
                        <button type="button" class="ui-btn ui-btn--sm" data-copy="<?= View::e($main['url']) ?>" data-copied="<?= View::e(t('dev.copied')) ?>"><?= Icon::svg('copy') ?> <?= t('dev.copy') ?></button>
                    </div>
                    <?php if (count($addresses) > 1): ?>
                        <p class="rp-muted net-more"><?= t('dev.other_addresses') ?>
                            <?php foreach (array_slice($addresses, 1) as $a): ?><span><?= View::e($a['label']) ?><?= $a['name'] !== '' ? ' (' . View::e($a['name']) . ')' : '' ?></span> <?php endforeach; ?></p>
                    <?php endif; ?>
                </div>
                <ol class="net-how">
                    <li><?= t('dev.how_1') ?></li>
                    <li><?= t('dev.how_2') ?></li>
                    <li><?= t('dev.how_3') ?></li>
                </ol>
            </div>
        </div>
        <script src="/assets/js/qr-render.js"></script>
        <?php elseif ($noNetwork): ?>
            <p class="net-wait"><?= Icon::svg('alert') ?> <span><?= t('dev.no_network') ?></span></p>
        <?php elseif ($starting): ?>
            <p class="net-wait"><?= Icon::svg('clock') ?> <span><?= t('dev.starting') ?></span></p>
        <?php elseif ($status === null): ?>
            <p class="net-wait"><?= Icon::svg('wifi') ?> <span><?= t('dev.no_launcher') ?></span></p>
        <?php endif; ?>
        <?php if ($netError !== ''): ?>
            <p class="ui-chip ui-chip--bad settings-notice" role="note"><?= Icon::svg('alert') ?> <span><?= View::e($netError) ?></span></p>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($lanOn || $list !== []): ?>
    <div class="ui-card set-card">
        <h2 class="set-h"><?= t('dev.list') ?></h2>
        <?php if (!$here): ?><p class="rp-muted"><?= t('dev.only_here') ?></p><?php endif; ?>
        <?php if ($list === []): ?>
            <p class="rp-muted"><?= t('dev.empty') ?></p>
        <?php endif; ?>
        <ul class="dev-list">
        <?php foreach ($list as $d):
            $id = (int) $d['id'];
            $name = $d['name'] !== '' ? $d['name'] : t('dev.unknown');
            $mine = $id === DeviceGate::deviceId(); ?>
            <li class="dev-row dev-row--<?= View::e($d['status']) ?>" data-device="<?= $id ?>">
                <span class="dev-row__ico" aria-hidden="true"><?= Icon::svg($d['kind'] === 'phone' ? 'mobile' : 'grid') ?></span>
                <div class="dev-row__t">
                    <b><?= View::e($name) ?><?= $mine ? ' · ' . t('dev.this_one') : '' ?></b>
                    <small>
                        <?php if ($d['status'] === 'pending'): ?>
                            <?= t('dev.asks', ['when' => $when($d['requested_at'])]) ?> · <?= View::e($d['ip_address']) ?>
                        <?php elseif ($d['status'] === 'allowed'): ?>
                            <?= t('dev.allowed_at', ['when' => $when($d['decided_at'])]) ?><?= $d['last_seen_at'] ? ' · ' . t('dev.seen', ['when' => $when($d['last_seen_at'])]) : '' ?>
                        <?php else: ?>
                            <?= t((int) $d['claimed'] === 1 ? 'dev.blocked_at' : 'dev.denied_at', ['when' => $when($d['decided_at'])]) ?>
                        <?php endif; ?>
                    </small>
                </div>
                <?php if ($d['status'] === 'pending'): ?>
                    <span class="dev-code"><span class="sr-only"><?= t('dev.code') ?> </span><?= View::e($d['code']) ?></span>
                <?php elseif ($d['status'] === 'allowed'): ?>
                    <span class="ui-chip ui-chip--sm ui-chip--ok"><?= t((int) $d['claimed'] === 1 ? 'dev.works' : 'dev.not_opened') ?></span>
                <?php endif; ?>
                <div class="dev-row__acts">
                    <?php if ($d['status'] !== 'allowed' && $here && $lanOn): ?>
                        <form method="post" action="/settings/devices/<?= $id ?>/allow">
                            <?= Csrf::field() ?>
                            <input type="hidden" name="code" value="<?= View::e($d['code']) ?>">
                            <button type="submit" class="ui-btn ui-btn--sm<?= $d['status'] === 'pending' ? ' ui-btn--primary' : '' ?>"><?= Icon::svg('check') ?> <?= t('dev.allow') ?></button>
                        </form>
                    <?php endif; ?>
                    <?php if ($d['status'] === 'blocked'): ?>
                        <form method="post" action="/settings/devices/<?= $id ?>/delete">
                            <?= Csrf::field() ?>
                            <button type="submit" class="ui-btn ui-btn--sm"><?= Icon::svg('trash') ?> <?= t('dev.delete') ?></button>
                        </form>
                    <?php else: ?>
                        <form method="post" action="/settings/devices/<?= $id ?>/block"<?= $d['status'] === 'allowed' ? ' data-confirm="' . View::e(t('dev.block_confirm', ['name' => $name])) . '"' : '' ?>>
                            <?= Csrf::field() ?>
                            <button type="submit" class="ui-btn ui-btn--sm"><?= Icon::svg('x') ?> <?= t($d['status'] === 'pending' ? 'dev.deny' : 'dev.block') ?></button>
                        </form>
                    <?php endif; ?>
                </div>
                <?php if ($d['status'] === 'allowed'): ?>
                <details class="dev-rename">
                    <summary><?= Icon::svg('edit') ?> <?= t('dev.rename') ?></summary>
                    <form method="post" action="/settings/devices/<?= $id ?>/rename">
                        <?= Csrf::field() ?>
                        <label class="sr-only" for="devName<?= $id ?>"><?= t('dev.name') ?></label>
                        <input type="text" id="devName<?= $id ?>" name="name" value="<?= View::e($d['name']) ?>" maxlength="<?= Devices::NAME_MAX ?>" required placeholder="<?= View::e(t('dev.name_example')) ?>">
                        <button type="submit" class="ui-btn ui-btn--sm"><?= t('common.save') ?></button>
                    </form>
                </details>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
        </ul>
    </div>
    <?php endif; ?>

    <?php if ($lanOn): ?>
    <div class="net-checks">
        <?php if ($isPublic): ?>
            <p class="ui-chip ui-chip--bad settings-notice" role="note"><?= Icon::svg('alert') ?> <span><?= t('dev.net_public') ?></span></p>
        <?php elseif ($allPrivate): ?>
            <p class="ui-chip ui-chip--ok settings-notice"><?= Icon::svg('check') ?> <span><?= t('dev.net_private') ?></span></p>
        <?php endif; ?>
        <?php if (($status['firewall'] ?? '') === 'ok'): ?>
            <p class="ui-chip ui-chip--ok settings-notice"><?= Icon::svg('check') ?> <span><?= t('dev.fw_ok') ?></span></p>
        <?php elseif ($fwMissing && $status['error'] !== 'bad_path'): ?>
            <p class="ui-chip ui-chip--bad settings-notice" role="note"><?= Icon::svg('alert') ?> <span><?= t('dev.fw_missing') ?></span></p>
        <?php endif; ?>
        <?php if (!Auth::isSecureRequest() && !Auth::insecureNetworkAccess()): ?>
            <p class="ui-chip ui-chip--warn settings-notice" role="note"><?= Icon::svg('alert') ?> <span><?= t('dev.http_hint') ?></span></p>
        <?php endif; ?>
    </div>
    <?php endif; ?>
<?php endif; ?>
</div>
