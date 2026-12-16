<?php
/**
 * «Продать» (этап 7.4, макет docs/mockups/stage7 — экран 3). Слева: большое поле сканера, быстрые категории, корзина
 * с −/+. Справа: покупатель («Без клиента» по умолчанию), три кнопки оплаты Наличные / Карта / Рассрочка, «Покупатель
 * дал» и сдача, условия рассрочки, итог, «Оформить F9». Рассрочка без клиента — сразу окно выбора/создания клиента.
 * Логика денег прежняя (SaleService): форма шлёт те же поля — client_id, cart_json, months, down_payment, cash_payment_method.
 */
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Icon;
use App\Core\View;
/** @var array $errors */
/** @var array|null $initialClient */
/** @var array $categories */
$initialClient = $initialClient ?? null;
$categories = $categories ?? [];
$canCreateClient = Auth::can('clients.create');
?>
<div class="ui-ph">
    <h1><?= t('ui.sell') ?></h1>
    <p><?= t('sell.subtitle') ?></p>
</div>

<?php foreach ($errors as $err): ?>
    <div class="alert alert-danger" role="alert"><?= Icon::svg('alert') ?> <?= View::e($err) ?></div>
<?php endforeach; ?>

<div class="ui-chip ui-chip--ok settings-notice sell-draft" id="draftNote" role="status" hidden>
    <?= Icon::svg('cart') ?> <span id="draftNoteText"></span>
    <button type="button" class="ui-btn ui-btn--sm" id="draftClear"><?= Icon::svg('trash') ?> <?= t('sell.draft_clear') ?></button>
</div>

<form method="post" action="/sales" id="saleForm" class="sell c-sell">
    <?= Csrf::field() ?><?= \App\Core\FormOnce::field() ?>
    <input type="hidden" name="client_id" id="clientIdInput">
    <input type="hidden" name="cart_json" id="cartJsonInput">
    <input type="hidden" name="cash_payment_method" id="cashMethodInput" value="cash">
    <input type="hidden" name="months" id="months" value="3">

    <div class="sell-left">
        <div class="sell-scan">
            <span class="sell-scan__ico" aria-hidden="true"><?= Icon::svg('scan', '', 1.8) ?></span>
            <input type="text" id="productSearch" placeholder="<?= t('sell.scan_placeholder') ?>" aria-label="<?= t('sell.scan_placeholder') ?>" aria-keyshortcuts="F2" autocomplete="off" autofocus>
            <button type="button" class="ui-btn ui-btn--ghost ui-btn--icon sell-scan__cam" id="scanCamera" hidden title="<?= t('sell.camera') ?>" aria-label="<?= t('sell.camera') ?>"><?= Icon::svg('camera') ?></button>
            <?php if (\App\Services\Uznat::enabled()): ?>
            <button type="button" class="ui-btn ui-btn--ghost ui-btn--icon sell-scan__photo" id="photoIdentify" title="<?= t('sell.photo') ?>" aria-label="<?= t('sell.photo') ?>"><?= Icon::svg('sparkle') ?></button>
            <input type="file" id="photoIdentifyFile" accept="image/*" capture="environment" hidden>
            <?php endif; ?>
            <kbd>F2</kbd>
            <div id="productResults" class="search-dropdown"></div>
        </div>

        <?php if ($categories): ?>
        <div class="sell-cats" role="group" aria-label="<?= t('sell.cats_label') ?>">
            <button type="button" class="sell-cat on" data-cat="" aria-pressed="true"><?= t('sell.cats_all') ?></button>
            <?php foreach ($categories as $c): ?>
                <button type="button" class="sell-cat c-<?= View::e($c['color'] ?? 'goods') ?>" data-cat="<?= (int) $c['id'] ?>" aria-pressed="false"><?= \App\Core\Icon::svg($c['icon'] ?? 'tag') ?><?= View::e($c['name']) ?></button>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <section class="ui-card sell-cart" aria-label="<?= t('sell.cart') ?>">
            <div class="table-scroll">
            <table class="data stack-sm cart-table">
                <thead><tr><th><?= t('common.product') ?></th><th class="num"><?= t('sales.price') ?></th><th><?= t('sell.how_many') ?></th><th class="num"><?= t('common.amount') ?></th><th class="sell-col-credit"><?= t('sales.on_credit_short') ?></th><th></th></tr></thead>
                <tbody id="cartBody">
                    <tr id="cartEmptyRow" class="stack-note"><td colspan="6"><?= t('sell.cart_empty') ?></td></tr>
                </tbody>
            </table>
            </div>
            <p class="field-hint pos-hint"><?= t('sell.keys_hint') ?></p>
        </section>
    </div>

    <aside class="sell-panel" aria-label="<?= t('sell.payment') ?>">
        <div class="sell-block">
            <span class="sell-lbl" id="buyerLbl"><?= t('sell.buyer') ?> <kbd>F4</kbd></span>
            <div id="clientBox" aria-labelledby="buyerLbl" aria-live="polite"></div>
            <p class="pos-limit-warn" id="limitWarning" role="status" hidden></p>
        </div>

        <div class="sell-block">
            <span class="sell-lbl" id="payLbl"><?= t('sell.how_pays') ?></span>
            <div class="sell-pay3" role="group" aria-labelledby="payLbl">
                <button type="button" class="on" data-pay="cash" aria-pressed="true"><?= Icon::svg('cash') ?><?= t('common.cash') ?></button>
                <button type="button" data-pay="card" aria-pressed="false"><?= Icon::svg('card') ?><?= t('common.card') ?></button>
                <button type="button" data-pay="credit" aria-pressed="false"><?= Icon::svg('calendar') ?><?= t('sales.type_installment') ?></button>
            </div>
        </div>

        <div class="sell-block" id="creditBox" hidden>
            <span class="sell-lbl" id="termLbl"><?= t('sell.term') ?></span>
            <div class="sell-terms" role="group" aria-labelledby="termLbl">
                <?php foreach ([3, 6, 9, 12] as $m): ?>
                    <button type="button" data-months="<?= $m ?>" aria-pressed="<?= $m === 3 ? 'true' : 'false' ?>"<?= $m === 3 ? ' class="on"' : '' ?>><b><?= $m ?></b><small><?= t('sell.months_short') ?></small></button>
                <?php endforeach; ?>
            </div>
            <div class="field sell-down">
                <label for="down_payment"><?= t('sell.down') ?></label>
                <input type="text" inputmode="decimal" data-money id="down_payment" name="down_payment" value="0" autocomplete="off">
            </div>
            <div class="sell-kv"><span><?= t('sell.monthly') ?></span><b id="monthlyPreview">—</b></div>
            <p class="field-hint" id="firstDuePreview"></p>
            <div class="sell-mini" id="nowMethodBox" hidden>
                <span class="sell-lbl" id="nowLbl"><?= t('sell.now_paid_by') ?></span>
                <div class="sell-seg2" role="group" aria-labelledby="nowLbl">
                    <button type="button" class="on" data-now="cash" aria-pressed="true"><?= Icon::svg('cash') ?><?= t('common.cash') ?></button>
                    <button type="button" data-now="card" aria-pressed="false"><?= Icon::svg('card') ?><?= t('common.card') ?></button>
                </div>
            </div>
            <p class="field-hint"><?= t('sell.mixed_hint') ?></p>
        </div>

        <div class="sell-block" id="givenBox">
            <span class="sell-lbl" id="givenLbl"><?= t('sell.given') ?></span>
            <div class="sell-given" id="givenQuick" role="group" aria-labelledby="givenLbl"></div>
            <div class="field sell-given-other">
                <label for="receivedInput" class="sr-only"><?= t('sell.given_other') ?></label>
                <input type="text" inputmode="decimal" data-money id="receivedInput" placeholder="<?= t('sell.given_other') ?>" autocomplete="off">
            </div>
            <div class="sell-kv sell-change" id="changeBox" hidden><span><?= t('sales.change') ?></span><b id="changePreview">0</b></div>
            <p class="field-hint danger" id="shortPreview" hidden></p>
        </div>

        <div class="sell-split" id="splitPreview" hidden>
            <div class="sell-kv"><span><?= t('sell.now') ?></span><b id="cashPreview">0</b></div>
            <div class="sell-kv"><span><?= t('sales.on_credit_short') ?></span><b id="creditPreview">0</b></div>
        </div>

        <div class="sell-total"><span><?= t('sell.total') ?> <small id="itemsCount"></small></span><b id="totalPreview">0 <?= t('common.currency') ?></b></div>

        <button type="submit" class="ui-btn ui-btn--primary ui-btn--lg ui-btn--block" id="saleSubmit" disabled aria-keyshortcuts="F9"><?= Icon::svg('check') ?> <?= t('sell.submit') ?> <kbd>F9</kbd></button>
    </aside>
</form>

<?php /* Окно «Кто покупает в рассрочку?»: поиск клиента (надёжность, долг, лимит) и новый клиент (имя + телефон). */ ?>
<div class="modal-backdrop" id="clientModal" style="display:none;">
    <div class="modal-box modal-box-form sell-cmodal">
        <button type="button" class="modal-close" aria-label="<?= t('common.close') ?>"><?= Icon::svg('x') ?></button>
        <h3 id="clientModalTitle"><?= t('sell.client_title') ?></h3>
        <p class="modal-sub"><?= t('sell.client_sub') ?></p>
        <div id="clientPickPane">
            <div class="field sell-csearch">
                <label for="clientSearch" class="sr-only"><?= t('sell.client_search') ?></label>
                <input type="search" id="clientSearch" placeholder="<?= t('sell.client_search') ?>" autocomplete="off">
            </div>
            <div id="clientResults" class="sell-clist" aria-live="polite"></div>
            <?php if ($canCreateClient): ?>
                <button type="button" class="ui-btn ui-btn--block c-clients" id="newClientBtn"><?= Icon::svg('user-plus') ?> <?= t('sell.new_client') ?></button>
            <?php endif; ?>
        </div>
        <?php if ($canCreateClient): ?>
        <div id="clientNewPane" hidden>
            <div class="field">
                <label for="qcName"><?= t('sell.new_client_name') ?></label>
                <input type="text" id="qcName" autocomplete="off" maxlength="150">
            </div>
            <div class="field">
                <label for="qcPhone"><?= t('sell.new_client_phone') ?></label>
                <input type="tel" id="qcPhone" autocomplete="off" maxlength="30" placeholder="+998">
            </div>
            <p class="field-hint danger" id="qcError" role="alert" hidden></p>
            <div class="sell-qc-actions">
                <button type="button" class="ui-btn" id="qcBack"><?= Icon::svg('chevron-left') ?> <?= t('sell.back') ?></button>
                <button type="button" class="ui-btn ui-btn--primary" id="qcSave"><?= Icon::svg('check') ?> <?= t('sell.create_pick') ?></button>
            </div>
            <p class="field-hint"><?= t('sell.new_client_hint') ?></p>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php /* Камера как сканер (телефон): только если браузер умеет читать штрихкоды сам (BarcodeDetector). */ ?>
<div class="modal-backdrop" id="cameraModal" style="display:none;">
    <div class="modal-box sell-camera">
        <button type="button" class="modal-close" aria-label="<?= t('common.close') ?>"><?= Icon::svg('x') ?></button>
        <h3 id="cameraTitle"><?= t('sell.camera_title') ?></h3>
        <video id="cameraVideo" playsinline muted></video>
        <p class="field-hint" id="cameraMsg" role="status"></p>
    </div>
</div>

<?= View::data('sale-data', [
    'trashIcon'      => Icon::svg('trash'),
    'userIcon'       => Icon::svg('user'),
    'plusIcon'       => Icon::svg('plus'),
    'alertIcon'      => Icon::svg('alert'),
    'currency'       => t('common.currency'),
    'canChangePrice' => Auth::can('sales.change_price'),
    'canCreateClient'=> $canCreateClient,
    'initialClient'  => $initialClient,
    // Незаконченная корзина (этап 7.13): чья она, какой это вход и в чём сервер отказал — сейчас (saleFailed) или
    // раньше, до продажи (refused: ключи форм). Без нового входа и без отказа корзина не возвращается.
    'userId'         => Auth::userId(),
    'loginMark'      => Auth::loginMark(),
    'saleFailed'     => $errors !== [],
    'refused'        => \App\Core\FormOnce::refused(),
    'msg'            => [
        'draftBack'    => t('sell.draft_back', ['n' => '{n}']),
        'draftChanged' => t('sell.draft_changed'),
        'stockWord'   => t('sales.stock_word'),
        'inWarehouse' => t('sell.in_warehouse', ['n' => '{n}']),
        // Размеры (этап 7.17): выбор размера плиткой вместо прямого добавления товара.
        'pickSize'    => t('sell.pick_size'),
        'sizeOut'     => t('sell.size_out'),
        'sizeBack'    => t('sell.size_back'),
        'emptyCart'   => t('sell.cart_empty'),
        'needProduct' => t('sales.alert_need_product'),
        'searchFailed'=> t('sales.search_failed'),
        'qty'         => t('sales.qty'),
        'price'       => t('sales.price'),
        'priceLocked' => t('sales.price_locked'),
        'onCredit'    => t('sales.on_credit_short'),
        'remove'      => t('common.delete'),
        'less'        => t('sales.qty_less'),
        'more'        => t('sales.qty_more'),
        'inStock'     => t('sales.in_stock', ['count' => '{count}']),
        'debt'        => t('search.debt'),
        'noDebt'      => t('sell.no_debt'),
        'overdue'     => t('status.overdue'),
        'short'       => t('sales.short', ['amount' => '{amount}']),
        'firstDue'    => t('sales.first_due', ['date' => '{date}']),
        'limit'       => t('rating.limit_short', ['limit' => '{limit}']),
        'overLimit'   => Auth::can('sales.exceed_limit')
            ? t('rating.over_limit_manager', ['debt' => '{debt}', 'limit' => '{limit}'])
            : t('rating.over_limit_cashier', ['debt' => '{debt}', 'limit' => '{limit}']),
        'gradeTitle'  => t('rating.label'),
        'noClient'    => t('sell.no_client'),
        'noClientSub' => t('sell.no_client_sub'),
        'needClientSub' => t('sell.need_client_sub'),
        'addClient'   => t('sell.add_client'),
        'changeClient'=> t('sell.change_client'),
        'removeClient'=> t('sell.remove_client'),
        'nobody'      => t('sell.nobody_found'),
        'exists'      => t('sell.client_exists', ['name' => '{name}']),
        'pickThis'    => t('sell.pick_this'),
        'saveFailed'  => t('sell.save_failed'),
        'notFound'    => t('sell.code_not_found', ['code' => '{code}']),
        'camUnavailable' => t('camera.unavailable'),
        'camDenied'   => t('camera.denied'),
        'exact'       => t('sell.exact'),
        'items'       => t('sell.items', ['n' => '{n}']),
        // «Узнать по фото» (связка с «Узнать товар», app/Services/Uznat.php)
        'photoWait'    => t('sell.photo_wait'),
        'photoUnknown' => t('sell.photo_unknown'),
        'photoChoose'  => t('sell.photo_choose'),
        'photoEmpty'   => t('sell.photo_empty'),
        'photoError'   => t('sell.photo_error'),
    ],
    'csrf'           => \App\Core\Csrf::token(),
]) ?>
<script src="/assets/js/pages/sale-create.js"></script>
