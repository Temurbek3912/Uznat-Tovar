<?php
use App\Core\Csrf;
use App\Core\Icon;
use App\Core\View;
/**
 * Возврат по чеку (этап 7.9b — новый вид, поля, адрес и право returns.manage прежние).
 * @var array $sale
 * @var array $items
 * @var array $errors
 */
?>
<div class="ui-ph fm-ph">
    <h1><?= t('returns.by_receipt', ['receipt' => $sale['receipt_number']]) ?></h1>
    <a href="/sales/<?= (int)$sale['id'] ?>/receipt" class="ui-btn ui-btn--ghost"><?= Icon::svg('chevron-left') ?> <?= t('returns.to_receipt') ?></a>
</div>

<?php foreach ($errors as $err): ?>
    <p class="ui-chip ui-chip--bad settings-notice" role="alert"><?= Icon::svg('alert') ?> <span><?= View::e($err) ?></span></p>
<?php endforeach; ?>

<section class="ui-card fm-card fm-narrow">
    <?php
    $available = array_filter($items, fn($it) => ((int)$it['quantity'] - (int)$it['already_returned']) > 0);
    ?>
    <?php if (!$available): ?>
        <?= View::emptyState('undo', t('returns.all_returned')) ?>
    <?php else: ?>
        <p class="fm-lead"><span class="fm-lead__ico c-warn" aria-hidden="true"><?= Icon::svg('undo') ?></span> <span><?= t('returns.refund_hint') ?></span></p>
        <form method="post" action="/sales/<?= (int)$sale['id'] ?>/return">
            <?= Csrf::field() ?><?= \App\Core\FormOnce::field() ?>

            <div class="field">
                <label for="sale_item_id"><?= t('common.product') ?></label>
                <select id="sale_item_id" name="sale_item_id" required>
                    <?php foreach ($available as $it): ?>
                        <?php
                        $left = (int)$it['quantity'] - (int)$it['already_returned'];
                        $methodLabel = $it['payment_method'] === 'installment' ? t('sales.on_credit') : t('sales.cash_word');
                        ?>
                        <option value="<?= (int)$it['id'] ?>">
                            <?= View::e($it['model']) ?><?php if (!empty($it['variant_name'])): ?> · <?= View::e($it['variant_name']) ?><?php endif; ?> (<?= $methodLabel ?>) — <?= t('returns.available_qty', ['qty' => $left]) ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="fm-2">
                <div class="field">
                    <label for="quantity"><?= t('sales.qty') ?></label>
                    <input type="number" id="quantity" name="quantity" min="1" value="1" required>
                </div>
                <div class="field">
                    <label for="refund_method"><?= t('returns.refund_method') ?></label>
                    <select id="refund_method" name="refund_method">
                        <option value="cash" <?= ($sale['cash_payment_method'] ?? 'cash') === 'cash' ? 'selected' : '' ?>><?= t('common.cash') ?></option>
                        <option value="card" <?= ($sale['cash_payment_method'] ?? '') === 'card' ? 'selected' : '' ?>><?= t('common.card') ?></option>
                    </select>
                </div>
            </div>

            <div class="field">
                <label for="reason"><?= t('returns.reason') ?></label>
                <input type="text" id="reason" name="reason" placeholder="<?= t('returns.reason_placeholder') ?>">
            </div>

            <div class="fm-acts">
                <button type="submit" class="ui-btn ui-btn--accent ui-btn--lg c-warn"><?= Icon::svg('undo') ?> <?= t('returns.submit') ?></button>
                <a href="/sales/<?= (int)$sale['id'] ?>/receipt" class="ui-btn ui-btn--ghost ui-btn--lg"><?= t('common.cancel') ?></a>
            </div>
        </form>
    <?php endif; ?>
</section>
