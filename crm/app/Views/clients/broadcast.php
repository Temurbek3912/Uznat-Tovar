<?php
use App\Core\Broadcasts;
use App\Core\Csrf;
use App\Core\Icon;
use App\Core\View;
/**
 * «Рассылка» в Telegram (этап 7.9b — новый вид, поля, адрес и право clients.broadcast прежние).
 * @var int $recipients
 * @var string|null $nextAt
 * @var array $history
 * @var bool $botReady
 * @var array|null $old
 * @var array $templates
 */

$kind = $old['kind'] ?? 'arrival';
$kindLabels = ['arrival' => t('broadcast.kind_arrival'), 'promo' => t('broadcast.kind_promo')];
$kindIcons = ['arrival' => 'box', 'promo' => 'bell'];
?>
<div class="ui-ph fm-ph">
    <h1><?= t('broadcast.title') ?></h1>
    <a href="/clients" class="ui-btn ui-btn--ghost"><?= Icon::svg('chevron-left') ?> <?= t('nav.clients') ?></a>
    <p><?= t('broadcast.subtitle') ?></p>
</div>

<?php if (!$botReady): ?>
<p class="ui-chip ui-chip--warn settings-notice" role="alert"><?= Icon::svg('alert') ?> <span><?= t('remind.no_bot') ?></span></p>
<?php endif; ?>

<div class="fm-cols">
<section class="ui-card fm-card broadcast-card">
    <p class="fm-lead"><span class="fm-lead__ico c-clients" aria-hidden="true"><?= Icon::svg('users') ?></span> <span><?= t('broadcast.recipients', ['n' => $recipients]) ?></span></p>
    <p class="rp-muted"><?= t('broadcast.rules', ['days' => Broadcasts::MIN_DAYS]) ?></p>
    <?php if ($nextAt): ?>
        <p class="ui-chip ui-chip--warn settings-notice" role="status"><?= Icon::svg('clock') ?> <span><?= t('broadcast.next_at', ['date' => date('d.m.Y H:i', strtotime($nextAt))]) ?></span></p>
    <?php else: ?>
    <form method="post" action="/broadcast" class="broadcast-form" data-confirm="<?= View::e(t('broadcast.confirm', ['n' => $recipients])) ?>">
        <?= Csrf::field() ?>
        <fieldset class="field fm-kind">
            <legend><?= t('broadcast.kind') ?></legend>
            <div class="gd-opt2">
                <?php foreach ($kindLabels as $k => $label): ?>
                    <label><input type="radio" name="kind" value="<?= $k ?>" <?= $k === $kind ? 'checked' : '' ?> data-broadcast-kind><span><?= Icon::svg($kindIcons[$k]) ?> <?= $label ?></span></label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <div class="field">
            <label for="textRu"><?= t('broadcast.text_ru') ?></label>
            <textarea id="textRu" name="text_ru" rows="4" maxlength="<?= Broadcasts::MAX_LENGTH ?>"><?= View::e($old['text_ru'] ?? $templates[$kind]['ru']) ?></textarea>
        </div>
        <div class="field">
            <label for="textUz"><?= t('broadcast.text_uz') ?></label>
            <textarea id="textUz" name="text_uz" rows="4" maxlength="<?= Broadcasts::MAX_LENGTH ?>"><?= View::e($old['text_uz'] ?? $templates[$kind]['uz']) ?></textarea>
            <p class="field-hint"><?= t('broadcast.text_hint') ?></p>
        </div>
        <button type="submit" class="ui-btn ui-btn--accent ui-btn--lg c-clients" <?= ($recipients === 0 || !$botReady) ? 'disabled' : '' ?>><?= Icon::svg('bell') ?> <?= t('broadcast.send', ['n' => $recipients]) ?></button>
    </form>
    <?= View::data('broadcast-data', ['templates' => $templates]) ?>
    <script src="/assets/js/pages/broadcast.js"></script>
    <?php endif; ?>
</section>

<section class="ui-card fm-card" aria-labelledby="bcHistH">
    <div class="ui-card__h"><h2 id="bcHistH"><?= Icon::svg('calendar') ?> <?= t('broadcast.history') ?></h2></div>
    <?php if (!$history): ?>
        <?= View::emptyState('bell', t('broadcast.history_empty')) ?>
    <?php else: ?>
    <div class="table-scroll">
    <table class="data dense stack-sm rp-table">
        <thead><tr><th><?= t('remind.date') ?></th><th><?= t('broadcast.kind') ?></th><th><?= t('broadcast.text') ?></th><th class="num"><?= t('broadcast.delivered') ?></th></tr></thead>
        <tbody>
        <?php foreach ($history as $h): ?>
            <tr>
                <td data-label="<?= t('remind.date') ?>"><?= View::e(date('d.m.Y H:i', strtotime($h['created_at']))) ?><br><span class="muted"><?= View::e($h['author'] ?? '') ?></span></td>
                <td data-label="<?= t('broadcast.kind') ?>"><span class="ui-chip ui-chip--sm"><?= $kindLabels[$h['kind']] ?? View::e($h['kind']) ?></span></td>
                <td data-label="<?= t('broadcast.text') ?>"><?= nl2br(View::e(mb_strimwidth((string) $h['text_ru'], 0, 140, '…'))) ?></td>
                <td class="num" data-label="<?= t('broadcast.delivered') ?>"><?= (int) $h['sent'] ?> / <?= (int) $h['recipients'] ?><?= (int) $h['queued'] > 0 ? '<br><span class="muted">' . t('broadcast.queued', ['n' => (int) $h['queued']]) . '</span>' : '' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</section>
</div>
