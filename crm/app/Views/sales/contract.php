<?php
/**
 * Договор рассрочки (этап 4.6). Две формы: страница для печати в магазине ($standalone = false) и самодостаточный
 * HTML-файл для клиента в Telegram ($standalone = true: стили встроены, без скриптов и кнопок).
 * Текст — ЧЕРНОВИК (ключи contract.* в lang/ru.php и lang/uz.php): его должен проверить владелец или юрист.
 */
use App\Core\Auth;
use App\Core\ContractTemplate;
use App\Core\Csrf;
use App\Core\I18n;
use App\Core\Icon;
use App\Core\TelegramNotifier;
use App\Core\View;
/** @var array $sale */
/** @var array $plan */
/** @var array $client */
/** @var array $items */
/** @var array $schedule */
/** @var float $remaining */
/** @var array $shop */
/** @var string $docLang */
/** @var bool $standalone */
/** @var string|null $inlineCss */

$T = fn(string $key, array $p = []) => I18n::tIn($docLang, $key, $p + ['cur' => I18n::tIn($docLang, 'common.currency')]);
$fmt = fn($v) => number_format((float) $v, 0, '.', ' ');
$blank = '____________';
$val = fn(?string $v) => trim((string) $v) !== '' ? View::e(trim((string) $v)) : $blank;
$sid = (int) $sale['id'];
$creditTotal = (float) $plan['total_amount'];
$passport = trim(($client['passport_series'] ?? '') . ' ' . ($client['passport_number'] ?? ''));
$seller = $shop['shop_legal_name'] !== '' ? $shop['shop_legal_name'] : $shop['shop_name'];
// Свой текст владельца из «Настройки → Магазин» (этап 5.2); пусто — текст по умолчанию ниже.
$customText = ContractTemplate::custom($docLang);
ob_start(); ?>
    <table>
        <thead><tr><th><?= View::e($T('contract.col_item')) ?></th><th class="num"><?= View::e($T('contract.col_qty')) ?></th><th class="num"><?= View::e($T('contract.col_price')) ?></th><th class="num"><?= View::e($T('print.col_amount')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($items as $it): ?>
            <tr><td><?= View::e($it['model']) ?><?php if (!empty($it['variant_name'])): ?> · <?= View::e($it['variant_name']) ?><?php endif; ?></td><td class="num"><?= (int) $it['quantity'] ?></td><td class="num"><?= $fmt($it['unit_price']) ?></td><td class="num"><?= $fmt($it['line_total']) ?></td></tr>
        <?php endforeach; ?>
        <tr class="doc-total"><td colspan="3"><?= View::e($T('contract.total')) ?></td><td class="num"><?= $fmt($creditTotal) ?></td></tr>
        </tbody>
    </table>
<?php $itemsTable = (string) ob_get_clean();
ob_start(); ?>
    <table>
        <thead><tr><th>№</th><th><?= View::e($T('print.col_due')) ?></th><th class="num"><?= View::e($T('print.col_amount')) ?></th></tr></thead>
        <tbody>
        <?php foreach ($schedule as $row): ?>
            <tr><td><?= (int) $row['seq'] ?></td><td><?= View::e(date('d.m.Y', strtotime($row['due_date']))) ?></td><td class="num"><?= $fmt($row['amount_due']) ?></td></tr>
        <?php endforeach; ?>
        </tbody>
    </table>
<?php $scheduleTable = (string) ob_get_clean();
?>
<!doctype html>
<html lang="<?= View::e($docLang) ?>"<?= $standalone ? ' data-paper="a4"' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= View::e($T('contract.title', ['n' => $sale['receipt_number']])) ?></title>
    <?php if ($standalone): ?>
        <style><?= $inlineCss ?? '' ?>
            body { margin: 0; font-family: Arial, sans-serif; }
            @media screen and (max-width: 820px) { html[data-paper="a4"] .print-doc { padding: 6mm; } }
        </style>
    <?php else: ?>
        <?php require __DIR__ . '/../partials/head_brand.php'; ?>
        <link rel="stylesheet" href="/assets/css/app.css">
        <link rel="stylesheet" href="/assets/css/print.css">
    <?php endif; ?>
</head>
<body class="print-page">
<?php if (!$standalone): ?>
    <?php require __DIR__ . '/../partials/print_flash.php'; ?>
    <div class="alert alert-warning no-print doc-draft" role="note"><?= Icon::svg('alert') ?> <span><?= t($customText !== null ? 'contract.custom_note' : 'contract.draft_note') ?></span></div>
    <nav class="print-actions no-print" aria-label="<?= t('print.lang_switch') ?>">
        <a href="/sales/<?= $sid ?>/contract?lang=ru" class="btn btn-ghost btn-sm<?= $docLang === 'ru' ? ' active' : '' ?>">RU</a>
        <a href="/sales/<?= $sid ?>/contract?lang=uz" class="btn btn-ghost btn-sm<?= $docLang === 'uz' ? ' active' : '' ?>">UZ</a>
    </nav>
<?php endif; ?>
<main class="print-doc contract">
    <img src="<?= View::e(\App\Core\Brand::logoUrl()) ?>" alt="" class="doc-logo">
    <h2><?= View::e($T('contract.title', ['n' => $sale['receipt_number']])) ?></h2>
    <div class="doc-sub"><?= View::e(trim($shop['shop_address'] !== '' ? $shop['shop_address'] . ', ' : '') . date('d.m.Y', strtotime($sale['created_at']))) ?></div>

    <?php if ($customText !== null): ?>
    <div class="doc-custom">
    <?= ContractTemplate::render($customText, [
        'receipt' => (string) $sale['receipt_number'], 'date' => date('d.m.Y', strtotime($sale['created_at'])),
        'client' => (string) ($client['full_name'] ?? ''), 'passport' => $passport !== '' ? $passport : $blank,
        'address' => trim((string) ($client['address'] ?? '')) ?: $blank, 'phone' => trim((string) ($client['phone1'] ?? '')) ?: $blank,
        'total' => $fmt($creditTotal), 'down' => $fmt($plan['down_payment']), 'rest' => $fmt($creditTotal - (float) $plan['down_payment']),
        'months' => (string) (int) $plan['months'], 'cur' => $T('common.currency'),
        'shop' => $shop['shop_name'], 'seller' => $seller, 'inn' => $shop['shop_inn'] !== '' ? $shop['shop_inn'] : $blank,
        'director' => $shop['shop_director'] !== '' ? $shop['shop_director'] : $blank,
        'shop_address' => $shop['shop_address'] !== '' ? $shop['shop_address'] : $blank,
        'shop_phone' => $shop['shop_phone'] !== '' ? $shop['shop_phone'] : $blank,
    ], ['items' => $itemsTable, 'schedule' => $scheduleTable]) ?>
    </div>
    <?php else: ?>
    <div class="doc-parties">
        <p><?= $T('contract.parties', [
            'seller'   => View::e($seller),
            'inn'      => $shop['shop_inn'] !== '' ? View::e($T('contract.inn', ['inn' => $shop['shop_inn']])) : '',
            'director' => $val($shop['shop_director']),
            'buyer'    => View::e($client['full_name'] ?? ''),
            'passport' => $val($passport),
            'address'  => $val($client['address'] ?? ''),
            'phone'    => $val($client['phone1'] ?? ''),
        ]) ?></p>
    </div>

    <h3><?= View::e($T('contract.s1')) ?></h3>
    <p><?= View::e($T('contract.p1')) ?></p>
    <?= $itemsTable ?>

    <h3><?= View::e($T('contract.s2')) ?></h3>
    <p><?= View::e($T('contract.p2_1', [
        'total' => $fmt($creditTotal), 'down' => $fmt($plan['down_payment']),
        'rest' => $fmt($creditTotal - (float) $plan['down_payment']), 'months' => (int) $plan['months'],
    ])) ?></p>
    <?= $scheduleTable ?>
    <p><?= View::e($T('contract.p2_2')) ?></p>

    <h3><?= View::e($T('contract.s3')) ?></h3>
    <ol>
        <li><?= View::e($T('contract.p3_1')) ?></li>
        <li><?= View::e($T('contract.p3_2')) ?></li>
        <li><?= View::e($T('contract.p3_3')) ?></li>
        <li><?= View::e($T('contract.p3_4')) ?></li>
    </ol>

    <h3><?= View::e($T('contract.s4')) ?></h3>
    <ol>
        <li><?= View::e($T('contract.p4_1')) ?></li>
        <li><?= View::e($T('contract.p4_2')) ?></li>
    </ol>

    <?php endif; ?>

    <div class="doc-sign">
        <div><?= View::e($T('contract.sign_seller')) ?>: <?= View::e($seller) ?><br><?= View::e($T('contract.sign_line')) ?></div>
        <div><?= View::e($T('contract.sign_buyer')) ?>: <?= View::e($client['full_name'] ?? '') ?><br><?= View::e($T('contract.sign_line')) ?></div>
    </div>
</main>
<?php if (!$standalone): ?>
    <?php $printDoc = 'contract'; require __DIR__ . '/../partials/print_bar.php'; ?>
    <div class="print-actions no-print">
        <?php if (!empty($client['telegram_chat_id']) && TelegramNotifier::isConfigured(TelegramNotifier::CLIENT)): ?>
            <form method="post" action="/sales/<?= $sid ?>/contract/send?lang=<?= View::e($docLang) ?>" data-confirm="<?= View::e(t('print.send_confirm', ['name' => $client['full_name'] ?? ''])) ?>">
                <?= Csrf::field() ?>
                <button type="submit" class="btn btn-accent"><?= Icon::svg('bell') ?> <?= t('print.send_contract') ?></button>
            </form>
        <?php else: ?>
            <span class="field-hint"><?= t('print.contract_no_telegram') ?></span>
        <?php endif; ?>
        <a href="/sales/<?= $sid ?>/receipt" class="btn btn-ghost"><?= Icon::svg('chevron-left') ?> <?= t('sales.receipt') ?></a>
        <a href="/sales/<?= $sid ?>/schedule" class="btn btn-ghost"><?= Icon::svg('calendar') ?> <?= t('print.schedule_title') ?></a>
    </div>
<?php endif; ?>
</body>
</html>
