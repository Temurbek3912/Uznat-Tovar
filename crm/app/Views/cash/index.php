<?php
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\FormOnce;
use App\Core\Icon;
use App\Core\View;
/**
 * «Касса» (этап 7.9 — новый вид, логика смены прежняя): смена закрыта — одна большая форма «Открыть смену»;
 * открыта — три цифры (открыта, в ящике должно быть, карта) и действия «Внести», «Выдать», «Закрыть смену».
 * Кнопки — по правам (cash.shift, cash.pay_out, cash.history). Скрыто (7.3) — суммы «• • •», переплат нет в HTML.
 * @var array|null $current
 * @var array|null $totals
 * @var float $expected
 * @var array $outside
 * @var array $history
 * @var array $overpaid
 */
$masked = \App\Core\Privacy::masked();
$cur = ' <em>' . View::e(t('common.currency')) . '</em>';
$big = static fn ($v): string => $masked ? View::money($v) : number_format((float) $v, 0, '.', ' ') . $cur;
$canShift = Auth::can('cash.shift');
?>
<div class="ui-ph cs-ph">
    <h1><?= t('shift.title') ?></h1>
    <?php if ($current): ?>
        <span class="ui-chip ui-chip--ok"><?= Icon::svg('check') ?> <?= t('cs.open_since', ['time' => date('H:i', strtotime($current['opened_at']))]) ?></span>
        <a href="/cash/shifts/<?= (int) $current['id'] ?>" class="ui-btn"><?= Icon::svg('receipt') ?> <?= t('shift.x_report') ?></a>
    <?php else: ?>
        <span class="ui-chip ui-chip--warn"><?= Icon::svg('alert') ?> <?= t('shift.closed_title') ?></span>
    <?php endif; ?>
    <p><?= t('shift.subtitle') ?></p>
</div>

<?php if ($outside['count'] > 0 && !$masked): ?>
    <p class="ui-chip ui-chip--warn settings-notice" role="status"><?= Icon::svg('alert') ?>
        <span><?= t('shift.outside_hint', ['count' => $outside['count'], 'cash' => View::money($outside['cash']), 'card' => View::money($outside['card'])]) ?></span></p>
<?php endif; ?>

<?php if (!$current): ?>
<section class="ui-card cs-open" aria-labelledby="csOpenH">
    <span class="cs-open__ico" aria-hidden="true"><?= Icon::svg('cash') ?></span>
    <div class="cs-open__body">
        <h2 id="csOpenH"><?= t('shift.closed_title') ?></h2>
        <p class="rp-muted"><?= t('shift.closed_hint') ?></p>
        <?php if ($canShift): ?>
        <form method="post" action="/cash/open" class="cs-form">
            <?= Csrf::field() ?><?= FormOnce::field() ?>
            <div class="field">
                <label for="openingCash"><?= t('shift.opening_cash') ?></label>
                <input type="text" inputmode="decimal" data-money id="openingCash" name="opening_cash" required class="input-lg" autofocus>
                <p class="field-hint"><?= t('shift.opening_hint') ?></p>
            </div>
            <div class="field">
                <label for="openNote"><?= t('shift.note') ?></label>
                <input type="text" id="openNote" name="note" maxlength="255">
            </div>
            <button type="submit" class="ui-btn ui-btn--accent ui-btn--lg c-cash"><?= Icon::svg('check') ?> <?= t('shift.open') ?></button>
        </form>
        <?php else: ?>
        <p class="rp-muted"><?= t('cs.no_right') ?></p>
        <?php endif; ?>
    </div>
</section>
<?php else: ?>
<section class="ui-kpis cs-kpis" aria-label="<?= t('shift.title') ?>">
    <div class="ui-kpi"><span><?= t('shift.opened_at') ?></span><b><?= View::e(date('d.m H:i', strtotime($current['opened_at']))) ?></b>
        <small><?= View::e($current['opened_by_name'] ?? '—') ?> · <?= t('shift.opening_short') ?> <?= View::money($current['opening_cash']) ?></small></div>
    <div class="ui-kpi"><span><?= t('shift.expected') ?></span><b class="money"><?= $big($expected) ?></b>
        <small><?= t('reports.cash_in') ?> <?= View::money($totals['cash']['in']) ?> · <?= t('reports.cash_out') ?> <?= View::money($totals['cash']['out']) ?></small></div>
    <div class="ui-kpi"><span><?= t('common.card') ?></span><b class="money"><?= $big($totals['card']['net']) ?></b>
        <small><?= t('cashday.moves_count', ['count' => $totals['count']]) ?></small></div>
</section>

<?php if ($canShift): // внести, выдать, закрыть смену (этап 7.8) ?>
<div class="cs-acts">
    <section class="ui-card cs-act" aria-labelledby="csInH">
        <h2 id="csInH" class="cs-h"><span class="cs-h__ico c-sell"><?= Icon::svg('plus') ?></span> <?= t('shift.cash_in') ?></h2>
        <form method="post" action="/cash/move" class="cs-form">
            <?= Csrf::field() ?><?= FormOnce::field() ?>
            <input type="hidden" name="direction" value="in">
            <div class="field">
                <label for="inAmount"><?= t('common.amount') ?></label>
                <input type="text" inputmode="decimal" data-money data-money-min="1" id="inAmount" name="amount" required>
            </div>
            <div class="field">
                <label for="inReason"><?= t('shift.reason') ?></label>
                <select id="inReason" name="reason">
                    <option value="change"><?= t('shift.reason_change') ?></option>
                    <option value="other_in"><?= t('shift.reason_other_in') ?></option>
                </select>
            </div>
            <div class="field">
                <label for="inNote"><?= t('shift.note') ?></label>
                <input type="text" id="inNote" name="note" maxlength="255">
            </div>
            <button type="submit" class="ui-btn"><?= Icon::svg('plus') ?> <?= t('shift.cash_in_btn') ?></button>
        </form>
    </section>

    <?php if (Auth::can('cash.pay_out')): ?>
    <section class="ui-card cs-act" aria-labelledby="csOutH">
        <h2 id="csOutH" class="cs-h"><span class="cs-h__ico c-warn"><?= Icon::svg('swap') ?></span> <?= t('shift.cash_out') ?></h2>
        <form method="post" action="/cash/move" class="cs-form">
            <?= Csrf::field() ?><?= FormOnce::field() ?>
            <input type="hidden" name="direction" value="out">
            <div class="field">
                <label for="outAmount"><?= t('common.amount') ?></label>
                <input type="text" inputmode="decimal" data-money data-money-min="1" id="outAmount" name="amount" required>
            </div>
            <div class="field">
                <label for="outReason"><?= t('shift.reason') ?></label>
                <select id="outReason" name="reason">
                    <option value="expense"><?= t('shift.reason_expense') ?></option>
                    <option value="collection"><?= t('shift.reason_collection') ?></option>
                    <option value="other_out"><?= t('shift.reason_other_out') ?></option>
                </select>
            </div>
            <div class="field">
                <label for="outNote"><?= t('shift.note_required') ?></label>
                <input type="text" id="outNote" name="note" maxlength="255" required>
            </div>
            <button type="submit" class="ui-btn"><?= Icon::svg('swap') ?> <?= t('shift.cash_out_btn') ?></button>
        </form>
    </section>
    <?php endif; ?>

    <section class="ui-card cs-act cs-close" aria-labelledby="csCloseH">
        <h2 id="csCloseH" class="cs-h"><span class="cs-h__ico c-cash"><?= Icon::svg('check') ?></span> <?= t('shift.close_title') ?></h2>
        <form method="post" action="/cash/close" class="cs-form">
            <?= Csrf::field() ?><?= FormOnce::field() ?>
            <div class="field">
                <label for="countedCash"><?= t('shift.counted') ?></label>
                <input type="text" inputmode="decimal" data-money id="countedCash" name="counted_cash" required class="input-lg">
                <p class="field-hint"><?= t('shift.counted_hint') ?></p>
            </div>
            <div class="field">
                <label for="closeNote"><?= t('shift.note') ?></label>
                <input type="text" id="closeNote" name="note" maxlength="255">
            </div>
            <button type="submit" class="ui-btn ui-btn--accent ui-btn--wrap c-cash"><?= Icon::svg('receipt') ?> <?= t('shift.close') ?></button>
        </form>
    </section>
</div>
<?php endif; ?>
<?php endif; ?>

<?php if ($masked): ?>
<?php require __DIR__ . '/../partials/privacy_veil.php'; ?>
<?php elseif ($overpaid): ?>
<section class="ui-card cs-block" aria-labelledby="csOverH">
    <div class="ui-card__h"><h2 id="csOverH"><?= t('shift.overpaid_title') ?></h2></div>
    <p class="rp-muted"><?= t('shift.overpaid_hint') ?></p>
    <div class="table-scroll">
    <table class="data dense stack-sm rp-table">
        <thead><tr><th><?= t('common.client') ?></th><th><?= t('shift.receipt') ?></th><th class="num"><?= t('shift.overpaid') ?></th><th></th></tr></thead>
        <tbody>
        <?php foreach ($overpaid as $o): ?>
            <tr>
                <td data-label="<?= t('common.client') ?>"><a href="/clients/<?= $o['client_id'] ?>"><?= View::e($o['client_name']) ?></a></td>
                <td data-label="<?= t('shift.receipt') ?>"><?= View::e($o['receipt_number']) ?></td>
                <td class="num" data-label="<?= t('shift.overpaid') ?>"><strong><?= View::money($o['overpaid']) ?></strong></td>
                <td>
                    <form method="post" action="/cash/payout/<?= $o['plan_id'] ?>" class="inline-form" data-confirm="<?= View::e(t('shift.payout_confirm', ['amount' => View::money($o['overpaid']), 'name' => $o['client_name']])) ?>">
                        <?= Csrf::field() ?><?= FormOnce::field() ?>
                        <label class="sr-only" for="payoutMethod<?= $o['plan_id'] ?>"><?= t('sales.payment_method_label') ?></label>
                        <select name="method" id="payoutMethod<?= $o['plan_id'] ?>">
                            <option value="cash"><?= t('common.cash') ?></option>
                            <option value="card"><?= t('common.card') ?></option>
                        </select>
                        <button type="submit" class="ui-btn ui-btn--sm"><?= t('shift.payout') ?></button>
                    </form>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
</section>
<?php endif; ?>

<?php if (Auth::can('cash.history')): ?>
<section class="ui-card cs-block" aria-labelledby="csHistH">
    <div class="ui-card__h"><h2 id="csHistH"><?= t('shift.history') ?></h2></div>
    <?php if (!$history): ?>
        <?= View::emptyState('cash', t('shift.history_empty')) ?>
    <?php else: ?>
    <div class="table-scroll">
    <table class="data dense stack-sm rp-table">
        <thead><tr>
            <th>№</th><th><?= t('shift.opened_at') ?></th><th><?= t('shift.closed_at') ?></th>
            <th class="num"><?= t('shift.opening_short') ?></th><th class="num"><?= t('shift.expected_short') ?></th>
            <th class="num"><?= t('shift.counted_short') ?></th><th class="num"><?= t('shift.difference') ?></th>
        </tr></thead>
        <tbody>
        <?php foreach ($history as $h): ?>
            <?php $diff = $h['difference'] !== null ? (float) $h['difference'] : null; ?>
            <tr class="<?= $diff !== null && abs($diff) >= 0.005 ? 'row-warning' : '' ?>">
                <td data-label="№"><a href="/cash/shifts/<?= (int) $h['id'] ?>"><?= (int) $h['id'] ?></a></td>
                <td data-label="<?= t('shift.opened_at') ?>"><?= View::e(date('d.m.Y H:i', strtotime($h['opened_at']))) ?> · <?= View::e($h['opened_by_name'] ?? '—') ?></td>
                <td data-label="<?= t('shift.closed_at') ?>"><?= $h['closed_at'] ? View::e(date('d.m.Y H:i', strtotime($h['closed_at']))) . ' · ' . View::e($h['closed_by_name'] ?? '—') : '<span class="ui-chip ui-chip--sm ui-chip--ok">' . t('shift.is_open') . '</span>' ?></td>
                <td class="num" data-label="<?= t('shift.opening_short') ?>"><?= View::money($h['opening_cash']) ?></td>
                <td class="num" data-label="<?= t('shift.expected_short') ?>"><?= $h['expected_cash'] !== null ? View::money($h['expected_cash']) : '—' ?></td>
                <td class="num" data-label="<?= t('shift.counted_short') ?>"><?= $h['counted_cash'] !== null ? View::money($h['counted_cash']) : '—' ?></td>
                <td class="num" data-label="<?= t('shift.difference') ?>"><?= $diff === null ? '—' : '<span class="' . ($diff < -0.004 ? 'text-danger' : '') . '">' . ($diff > 0.004 ? '+' : '') . View::money($diff) . '</span>' ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>
    <?php endif; ?>
</section>
<?php endif; ?>
