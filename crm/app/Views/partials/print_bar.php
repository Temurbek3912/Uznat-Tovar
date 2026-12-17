<?php
/**
 * Панель печати (этап 4.6): формат бумаги + «Печать». «Авто» — документ занимает ширину бумаги выбранного в окне
 * печати принтера. Логика — assets/js/print-format.js.
 *
 * Этап 7.12: бумага по умолчанию — из настроек магазина (App\Services\PrintSettings, Настройки → «Принтер и
 * наклейки»). Выбор здесь запоминается на этом компьютере, пока умолчание магазина не поменяли.
 *
 * @var string $printDoc      вид документа: receipt | schedule | contract | zreport | printtest
 * @var ?string $printDefault только для вида, которого нет в PrintSettings::DOCS (по умолчанию auto)
 */
use App\Core\Auth;
use App\Core\Icon;
use App\Services\PrintSettings;

$printDefault = isset(PrintSettings::DOCS[$printDoc]) ? PrintSettings::paper($printDoc) : ($printDefault ?? 'auto');
$formats = ['auto' => t('print.auto'), '58' => t('print.mm', ['n' => 58]), '80' => t('print.mm', ['n' => 80]), 'a4' => 'A4'];
?>
<div class="print-bar no-print" data-print-doc="<?= htmlspecialchars($printDoc, ENT_QUOTES, 'UTF-8') ?>" data-print-default="<?= htmlspecialchars($printDefault, ENT_QUOTES, 'UTF-8') ?>">
    <span class="print-bar-label" id="printFmtLabel"><?= t('print.paper') ?></span>
    <div class="segmented print-formats" role="radiogroup" aria-labelledby="printFmtLabel">
        <?php foreach ($formats as $value => $label): ?>
            <label><input type="radio" name="print_format" value="<?= $value ?>"> <?= $label ?></label>
        <?php endforeach; ?>
    </div>
    <button type="button" class="btn btn-primary" data-print><?= Icon::svg('printer') ?> <?= t('common.print') ?></button>
    <?php if (isset(PrintSettings::DOCS[$printDoc]) && Auth::can('settings.manage')): ?>
        <a class="print-bar-set" href="/settings?tab=printer"><?= t('print.default_link', ['paper' => $formats[$printDefault]]) ?></a>
    <?php endif; ?>
</div>
<script src="/assets/js/print-format.js"></script>
