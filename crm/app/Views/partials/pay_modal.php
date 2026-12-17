<?php
/**
 * Единое окно «Принять платёж» (списки долгов и карточка клиента). Открывает assets/js/pay-modal.js по кнопке
 * с data-pay-plan (id плана), data-pay-client, data-pay-remaining, data-pay-due (сумма по графику / просрочка),
 * data-pay-redirect; на карточке клиента с несколькими планами — выбор плана в самом окне (data-pay-plans на кнопке).
 * Без JavaScript кнопка остаётся обычной ссылкой на карточку клиента.
 */
use App\Core\Csrf;
use App\Core\Icon;
?>
<div class="modal-backdrop" id="payModal" style="display:none;">
    <div class="modal-box modal-box-form">
        <button type="button" class="modal-close" aria-label="<?= t('common.close') ?>"><?= Icon::svg('x') ?></button>
        <h3 id="payModalTitle"><?= t('debts.pay_title') ?></h3>
        <p class="modal-sub" id="payModalClient"></p>
        <form method="post" action="/debts" id="payForm">
            <?= Csrf::field() ?><?= \App\Core\FormOnce::field() ?>
            <input type="hidden" name="redirect" value="/clients/debts">
            <div class="field" id="payPlanField" hidden>
                <label for="payPlan"><?= t('debts.pay_plan') ?></label>
                <select id="payPlan"></select>
            </div>
            <div class="field">
                <label for="payAmount"><?= t('common.amount') ?></label>
                <input type="text" inputmode="decimal" data-money data-money-min="1" id="payAmount" name="amount" required class="input-lg">
                <div class="chip-row">
                    <button type="button" class="chip" data-pay-fill="due"><?= t('debts.pay_by_schedule') ?> <span></span></button>
                    <button type="button" class="chip" data-pay-fill="all"><?= t('debts.pay_all') ?> <span></span></button>
                </div>
            </div>
            <fieldset class="field segmented-field">
                <legend><?= t('sales.payment_method_label') ?></legend>
                <div class="segmented">
                    <label><input type="radio" name="payment_method" value="cash" checked> <?= Icon::svg('cash') ?> <?= t('common.cash') ?></label>
                    <label><input type="radio" name="payment_method" value="card"> <?= Icon::svg('card') ?> <?= t('common.card') ?></label>
                </div>
            </fieldset>
            <div class="field">
                <label for="payNote"><?= t('clients.payment_note_placeholder') ?></label>
                <input type="text" id="payNote" name="note" maxlength="255">
            </div>
            <p class="field-hint" id="payLeft" aria-live="polite"></p>
            <button type="submit" class="ui-btn ui-btn--accent ui-btn--lg ui-btn--block c-clients"><?= Icon::svg('check') ?> <?= t('debts.accept') ?></button>
        </form>
    </div>
</div>
<?= \App\Core\View::data('pay-data', [
    'left'     => t('debts.pay_left', ['amount' => '{amount}']),
    'over'     => t('debts.pay_over', ['amount' => '{amount}']),
    'currency' => t('common.currency'),
]) ?>
