<?php
/**
 * Настройки → «Принтер и наклейки» (этап 7.12): всё о печати в одном месте.
 *  - бумага по умолчанию для чека/графика, отчёта по смене и договора (App\Services\PrintSettings; право settings.manage,
 *    остальным — только показ); выбор внизу самого документа остаётся;
 *  - размер и поля наклеек — те же App\Services\LabelSettings, что на экране «Штрихкоды» (право labels.print);
 *  - «Проверить принтер» — тестовые страницы /settings/printer/test?kind=receipt|label.
 * Сам принтер выбирается в окне печати браузера (Windows запоминает последний) — в программе списка принтеров нет.
 */
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Icon;
use App\Core\View;
use App\Services\LabelSettings;
use App\Services\PrintSettings;

$papers = ['auto' => t('print.auto'), '58' => t('print.mm', ['n' => 58]), '80' => t('print.mm', ['n' => 80]), 'a4' => 'A4'];
$groups = [
    'receipt' => ['set.printer_doc_receipt', 'set.printer_doc_receipt_sub'],
    'zreport' => ['set.printer_doc_z', 'set.printer_doc_z_sub'],
    'contract' => ['set.printer_doc_contract', 'set.printer_doc_contract_sub'],
];
$current = PrintSettings::all();
$canPaper = Auth::can('settings.manage');
$canLabels = Auth::can('labels.print');
$size = LabelSettings::size();
$fields = LabelSettings::fields();
$sizeNames = ['50x30' => t('bc.size_normal'), '58x40' => t('bc.size_big'), '40x25' => t('bc.size_small')];
$fieldNames = ['logo' => t('bc.f_logo'), 'name' => t('bc.f_name'), 'price' => t('bc.f_price'), 'category' => t('bc.f_category'), 'size' => t('bc.f_size')];
?>
<div class="set-pane pr-pane">
    <?php if ($canPaper): ?>
    <form method="post" action="/settings/printer" class="ui-card set-card set-card--narrow pr-card" id="prPaper">
        <?= Csrf::field() ?>
    <?php else: ?>
    <div class="ui-card set-card set-card--narrow pr-card" id="prPaper">
    <?php endif; ?>
        <h2 class="set-h"><?= Icon::svg('receipt') ?> <?= t('set.printer_receipt') ?></h2>
        <p class="rp-muted"><?= t('set.printer_receipt_hint') ?></p>
        <?php foreach ($groups as $g => [$title, $sub]): ?>
            <fieldset class="pr-row">
                <legend class="pr-row__t"><b><?= t($title) ?></b><small><?= t($sub) ?></small></legend>
                <?php if ($canPaper): ?>
                    <div class="ui-seg" role="radiogroup">
                        <?php foreach ($papers as $v => $label): ?>
                            <label class="privacy-choice"><input type="radio" name="paper[<?= $g ?>]" value="<?= $v ?>"<?= $current[$g] === (string) $v ? ' checked' : '' ?>><span><?= View::e($label) ?></span></label>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <span class="ui-chip" data-paper-now="<?= $g ?>"><?= View::e($papers[$current[$g]]) ?></span>
                <?php endif; ?>
            </fieldset>
        <?php endforeach; ?>
        <p class="field-hint"><?= t('set.printer_auto_hint') ?></p>
        <?php if ($canPaper): ?>
            <button type="submit" class="ui-btn ui-btn--accent"><?= Icon::svg('check') ?> <?= t('common.save') ?></button>
    </form>
        <?php else: ?>
            <p class="field-hint"><?= t('set.printer_owner_only') ?></p>
    </div>
        <?php endif; ?>

    <?php if ($canLabels): ?>
    <form method="post" action="/settings/labels" class="ui-card set-card set-card--narrow pr-card" id="prLabels">
        <?= Csrf::field() ?>
        <h2 class="set-h"><?= Icon::svg('barcode') ?> <?= t('set.printer_labels') ?></h2>
        <p class="rp-muted"><?= t('set.printer_labels_hint') ?></p>
        <fieldset class="pr-sect">
            <legend class="bc-lbl"><?= t('bc.size') ?></legend>
            <div class="gd-opt2 bc-sizes pr-sizes">
                <?php foreach (LabelSettings::SIZES as $key => $s): ?>
                    <label><input type="radio" name="size" value="<?= $key ?>"<?= $key === $size ? ' checked' : '' ?>><span><?= $s['w'] ?> × <?= $s['h'] ?><small><?= View::e($sizeNames[$key]) ?></small></span></label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <fieldset class="pr-sect">
            <legend class="bc-lbl"><?= t('bc.what') ?></legend>
            <div class="bc-chips">
                <?php foreach (LabelSettings::FIELDS as $f): ?>
                    <label><input type="checkbox" name="f[]" value="<?= $f ?>"<?= in_array($f, $fields, true) ? ' checked' : '' ?>><span><?= Icon::svg('check') ?><?= View::e($fieldNames[$f]) ?></span></label>
                <?php endforeach; ?>
            </div>
        </fieldset>
        <div class="pr-actions">
            <button type="submit" class="ui-btn ui-btn--accent"><?= Icon::svg('check') ?> <?= t('common.save') ?></button>
            <a class="ui-btn ui-btn--ghost" href="/barcodes"><?= Icon::svg('barcode') ?> <?= t('ui.barcodes') ?></a>
        </div>
    </form>
    <?php endif; ?>

    <div class="ui-card set-card set-card--narrow pr-card" id="prTest">
        <h2 class="set-h"><?= Icon::svg('printer') ?> <?= t('set.printer_test') ?></h2>
        <p class="rp-muted"><?= t('set.printer_test_hint') ?></p>
        <div class="pr-actions">
            <a class="ui-btn" href="/settings/printer/test?kind=receipt" target="_blank" rel="noopener"><?= Icon::svg('receipt') ?> <?= t('set.printer_test_receipt') ?></a>
            <?php if ($canLabels): ?>
                <a class="ui-btn" href="/settings/printer/test?kind=label" target="_blank" rel="noopener"><?= Icon::svg('barcode') ?> <?= t('set.printer_test_label', ['size' => str_replace('x', ' × ', $size)]) ?></a>
            <?php endif; ?>
        </div>
        <ul class="pr-tips">
            <li><?= t('set.printer_tip_ruler') ?></li>
            <li><?= t('set.printer_tip_scale') ?></li>
            <li><?= t('set.printer_tip_bars') ?></li>
        </ul>
    </div>
</div>
