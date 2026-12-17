<?php
/**
 * Заголовок «Отчётов» (этап 7.9, макет 13): «Отчёты», период Сегодня / Неделя / Месяц / Год / Свой период,
 * «Печать» и «Excel». Период — те же ?from=&to= (App\Services\ReportPeriod), вкладки раздела рисует каркас (Nav).
 * «Excel» — прежняя выгрузка /reports/export.csv (право reports.view); при скрытых суммах её не показываем.
 * @var array  $period  from, to, key (today|week|month|year|custom)
 * @var string $base    адрес текущей вкладки (/reports/income, /reports/sales …)
 * @var array  $keep    другие параметры адреса, которые сохраняются при смене периода (например, q)
 */
use App\Core\Auth;
use App\Core\Icon;
use App\Core\Privacy;
use App\Core\View;
use App\Services\ReportPeriod;

$keep = $keep ?? [];
$link = static function (string $from, string $to) use ($base, $keep): string {
    return $base . '?' . http_build_query(array_merge(array_filter($keep, static fn ($v) => $v !== '' && $v !== null), ['from' => $from, 'to' => $to]));
};
$labels = ['today' => t('rp.today'), 'week' => t('rp.week'), 'month' => t('rp.month'), 'year' => t('rp.year')];
$isCustom = $period['key'] === 'custom';
$fmt = static fn (string $d): string => date('d.m.Y', strtotime($d));
?>
<div class="ui-ph rp-ph">
    <h1><?= t('nav.reports') ?></h1>
    <nav class="ui-seg rp-seg no-print" aria-label="<?= t('rp.period') ?>">
        <?php foreach (ReportPeriod::presets() as $key => [$pf, $pt]): ?>
            <a href="<?= View::e($link($pf, $pt)) ?>"<?= $period['key'] === $key ? ' aria-current="page"' : '' ?>><?= $labels[$key] ?></a>
        <?php endforeach; ?>
    </nav>
    <details class="ui-drop ui-drop--right rp-custom no-print<?= $isCustom ? ' is-on' : '' ?>">
        <summary><?= Icon::svg('calendar') ?> <span><?= t('rp.custom') ?></span><?php if ($isCustom): ?> <small><?= View::e($fmt($period['from']) . ' — ' . $fmt($period['to'])) ?></small><?php endif; ?> <?= Icon::svg('chevron-down', 'ui-drop__chev') ?></summary>
        <form method="get" action="<?= View::e($base) ?>" class="ui-drop__menu rp-custom__form">
            <?php foreach ($keep as $k => $v): if ($v === '' || $v === null) { continue; } ?>
                <input type="hidden" name="<?= View::e((string) $k) ?>" value="<?= View::e((string) $v) ?>">
            <?php endforeach; ?>
            <div class="field"><label for="rpFrom"><?= t('reports.from_date') ?></label><input type="date" id="rpFrom" name="from" value="<?= View::e($period['from']) ?>" max="<?= date('Y-m-d') ?>"></div>
            <div class="field"><label for="rpTo"><?= t('reports.to_date') ?></label><input type="date" id="rpTo" name="to" value="<?= View::e($period['to']) ?>" max="<?= date('Y-m-d') ?>"></div>
            <button type="submit" class="ui-btn ui-btn--accent c-reports"><?= Icon::svg('check') ?> <?= t('reports.show') ?></button>
        </form>
    </details>
    <button type="button" class="ui-btn no-print" data-print><?= Icon::svg('printer') ?> <?= t('common.print') ?></button>
    <?php if (Auth::can('reports.view') && Privacy::shown()): ?>
        <a class="ui-btn no-print" href="/reports/export.csv?<?= View::e(http_build_query(['from' => $period['from'], 'to' => $period['to']])) ?>"><?= Icon::svg('grid') ?> <?= t('rp.excel') ?></a>
    <?php endif; ?>
    <p class="rp-range"><?= t('rp.range', ['from' => $fmt($period['from']), 'to' => $fmt($period['to'])]) ?></p>
</div>
