<?php
/**
 * Образец дизайн-системы 2.0 (этап 7.1): все компоненты в светлой и тёмной теме рядом. Только в режиме разработки
 * (DevController, Config::debug()). Каждая половина — блок .theme-light / .theme-dark: палитра задаётся токенами на
 * самом блоке, поэтому обе темы видны на одной странице независимо от темы пользователя.
 */
use App\Core\Icon;

$sections = [
    ['c-home', 'home', t('nav.home')],
    ['c-sell', 'cart', t('ui.sell')],
    ['c-clients', 'users', t('ui.clients_debts')],
    ['c-goods', 'box', t('nav.products')],
    ['c-codes', 'barcode', t('ui.barcodes')],
    ['c-cash', 'cash', t('nav.cash')],
    ['c-reports', 'chart', t('nav.reports')],
];
$icons = ['home', 'cart', 'users', 'box', 'barcode', 'cash', 'chart', 'gear', 'eye', 'eye-off', 'crown', 'badge', 'wifi', 'qr',
    'truck', 'sun', 'moon', 'search', 'plus', 'minus', 'chevron-down', 'filter', 'scan', 'lock', 'shield', 'user', 'grid', 'list',
    'store', 'printer', 'tag', 'card', 'calendar', 'receipt', 'phone', 'camera', 'check', 'alert', 'x', 'logout'];

$sheet = function (string $theme) use ($sections, $icons): void {
    $id = 'dev-' . $theme;
    ?>
    <section class="dev-ui__sheet theme-<?= $theme ?>" aria-labelledby="<?= $id ?>-h" data-sheet="<?= $theme ?>">
        <h2 id="<?= $id ?>-h"><?= Icon::svg($theme === 'dark' ? 'moon' : 'sun') ?> <?= t('theme.' . $theme) ?></h2>

        <div class="dev-ui__sec">
            <h3><?= t('dev.sec_colors') ?></h3>
            <div class="dev-ui__swatches">
                <?php foreach ($sections as [$cls, $ic, $label]): ?>
                    <div class="dev-ui__sw <?= $cls ?>"><span><?= Icon::svg($ic) ?></span><?= $label ?></div>
                <?php endforeach; ?>
            </div>
            <h3><?= t('dev.sec_status') ?></h3>
            <div class="ui-row">
                <span class="ui-chip ui-chip--ok"><span class="ui-dot"></span><?= t('ui.ok_sample') ?></span>
                <span class="ui-chip ui-chip--warn"><span class="ui-dot"></span><?= t('ui.warn_sample') ?></span>
                <span class="ui-chip ui-chip--bad"><span class="ui-dot"></span><?= t('ui.bad_sample') ?></span>
            </div>
        </div>

        <div class="dev-ui__sec dev-ui__type">
            <h3><?= t('dev.sec_type') ?></h3>
            <p class="t-h1"><?= t('ui.type_title') ?> · 26</p>
            <p class="t-h3"><?= t('ui.type_section') ?> · 17</p>
            <p class="t-body"><?= t('ui.type_body') ?></p>
            <p class="t-small"><?= t('ui.type_small') ?> · 13</p>
        </div>

        <div class="dev-ui__sec">
            <h3><?= t('dev.sec_buttons') ?></h3>
            <div class="ui-row">
                <button type="button" class="ui-btn ui-btn--primary ui-btn--sm"><?= Icon::svg('cart') ?> <?= t('ui.size_sm') ?></button>
                <button type="button" class="ui-btn ui-btn--primary"><?= Icon::svg('cart') ?> <?= t('ui.size_md') ?></button>
                <button type="button" class="ui-btn ui-btn--primary ui-btn--lg"><?= Icon::svg('cart') ?> <?= t('ui.size_lg') ?> <kbd>F2</kbd></button>
            </div>
            <div class="ui-row">
                <button type="button" class="ui-btn ui-btn--accent c-clients"><?= Icon::svg('cash') ?> <?= t('ui.take_payment') ?></button>
                <button type="button" class="ui-btn ui-btn--accent c-goods"><?= Icon::svg('plus') ?> <?= t('ui.new_product') ?></button>
                <button type="button" class="ui-btn ui-btn--dark"><?= Icon::svg('printer') ?> <?= t('common.print') ?></button>
                <button type="button" class="ui-btn"><?= Icon::svg('edit') ?> <?= t('common.edit') ?></button>
                <button type="button" class="ui-btn ui-btn--ghost"><?= Icon::svg('x') ?> <?= t('common.cancel') ?></button>
                <button type="button" class="ui-btn ui-btn--danger ui-btn--sm"><?= Icon::svg('trash') ?> <?= t('common.delete') ?></button>
                <button type="button" class="ui-btn ui-btn--icon" aria-label="<?= t('common.print') ?>"><?= Icon::svg('printer') ?></button>
                <button type="button" class="ui-btn" disabled><?= Icon::svg('lock') ?> <?= t('common.save') ?></button>
            </div>
        </div>

        <div class="dev-ui__sec">
            <h3><?= t('dev.sec_tiles') ?></h3>
            <div class="ui-acts">
                <a href="#<?= $id ?>-h" class="ui-act ui-act--big c-sell"><span class="ui-act__ico"><?= Icon::svg('cart') ?></span><b><?= t('ui.sell') ?></b><kbd>F2</kbd></a>
                <a href="#<?= $id ?>-h" class="ui-act c-clients"><span class="ui-act__ico"><?= Icon::svg('cash') ?></span><span><b><?= t('ui.take_payment') ?></b></span></a>
                <a href="#<?= $id ?>-h" class="ui-act c-goods"><span class="ui-act__ico"><?= Icon::svg('truck') ?></span><span><b><?= t('ui.receive') ?></b></span></a>
                <a href="#<?= $id ?>-h" class="ui-act c-codes"><span class="ui-act__ico"><?= Icon::svg('barcode') ?></span><span><b><?= t('ui.labels') ?></b><small><?= t('ui.barcodes') ?></small></span></a>
            </div>
        </div>

        <div class="dev-ui__sec">
            <h3><?= t('dev.sec_kpi') ?></h3>
            <div class="ui-kpis">
                <div class="ui-kpi"><span><?= t('ui.kpi_sold') ?></span><b class="money">3 450 000 <em><?= t('common.currency') ?></em></b><small class="is-up">+12%</small></div>
                <div class="ui-kpi"><span><?= t('ui.kpi_cash') ?></span><b class="ui-mask"><?= Icon::svg('eye-off') ?> • • •</b><small><?= t('ui.hidden') ?></small></div>
                <div class="ui-kpi"><span><?= t('ui.kpi_debt') ?></span><b class="money">18 200 000</b><small><?= t('ui.kpi_clients', ['n' => 41]) ?></small></div>
                <div class="ui-kpi ui-kpi--warn"><span><?= t('ui.kpi_late') ?></span><b class="money">2 100 000</b><small><?= t('ui.kpi_receipts', ['n' => 7]) ?></small></div>
            </div>
        </div>

        <div class="dev-ui__sec">
            <h3><?= t('dev.sec_chips') ?></h3>
            <div class="ui-row">
                <span class="ui-chip ui-chip--ok"><span class="ui-dot"></span><?= t('ui.ok_sample') ?></span>
                <span class="ui-chip ui-chip--warn"><?= Icon::svg('alert') ?><?= t('ui.warn_sample') ?></span>
                <span class="ui-chip ui-chip--bad ui-chip--sm"><?= t('ui.bad_sample') ?></span>
                <span class="ui-chip ui-chip--info ui-chip--sm"><?= t('ui.info_sample') ?></span>
                <span class="ui-chip"><?= t('ui.gray_sample') ?></span>
                <span class="ui-cat c-goods"><?= Icon::svg('tag') ?><?= t('nav.products') ?></span>
            </div>
        </div>

        <div class="dev-ui__sec">
            <h3><?= t('dev.sec_filters') ?></h3>
            <nav class="ui-seg ui-seg--scroll" aria-label="<?= t('ui.clients_debts') ?>">
                <a href="#<?= $id ?>-h" aria-current="page"><?= t('ui.seg_all') ?> <i>48</i></a>
                <a href="#<?= $id ?>-h"><?= t('ui.seg_debtors') ?> <i>31</i></a>
                <a href="#<?= $id ?>-h"><?= t('ui.seg_late') ?> <i class="is-bad">7</i></a>
                <a href="#<?= $id ?>-h"><?= t('ui.seg_today') ?> <i>4</i></a>
            </nav>
            <div class="ui-row">
                <details class="ui-drop" data-drop="grade">
                    <summary><?= Icon::svg('shield') ?> <?= t('ui.filter_grade') ?> <small><?= t('ui.filter_any') ?></small> <?= Icon::svg('chevron-down', 'ui-drop__chev') ?></summary>
                    <div class="ui-drop__menu">
                        <a href="#<?= $id ?>-h" aria-current="true"><?= t('ui.filter_any') ?></a>
                        <a href="#<?= $id ?>-h">A</a><a href="#<?= $id ?>-h">B</a><a href="#<?= $id ?>-h">C</a><a href="#<?= $id ?>-h">D</a>
                    </div>
                </details>
                <details class="ui-drop is-on">
                    <summary><?= Icon::svg('filter') ?> <?= t('ui.filter_sort') ?> <small><?= t('ui.sort_debt') ?></small> <?= Icon::svg('chevron-down', 'ui-drop__chev') ?></summary>
                    <div class="ui-drop__menu">
                        <a href="#<?= $id ?>-h" aria-current="true"><?= t('ui.sort_debt') ?></a>
                        <a href="#<?= $id ?>-h"><?= t('ui.sort_name') ?></a>
                    </div>
                </details>
            </div>
        </div>

        <div class="dev-ui__sec">
            <h3><?= t('dev.sec_controls') ?></h3>
            <div class="ui-row">
                <div class="ui-step" data-ui-step>
                    <button type="button" data-step="-1" aria-label="<?= t('ui.less') ?>"><?= Icon::svg('minus') ?></button>
                    <input type="number" id="<?= $id ?>-qty" value="2" min="0" max="99" step="1" aria-label="<?= t('ui.qty') ?>">
                    <button type="button" data-step="1" aria-label="<?= t('ui.more') ?>"><?= Icon::svg('plus') ?></button>
                </div>
                <div class="ui-step ui-step--sm" data-ui-step>
                    <button type="button" data-step="-1" aria-label="<?= t('ui.less') ?>"><?= Icon::svg('minus') ?></button>
                    <input type="number" value="0" min="0" max="10" step="1" aria-label="<?= t('ui.qty') ?>">
                    <button type="button" data-step="1" aria-label="<?= t('ui.more') ?>"><?= Icon::svg('plus') ?></button>
                </div>
            </div>
            <div class="ui-row">
                <label class="ui-switch"><input type="checkbox" role="switch" checked><span class="ui-switch__track" aria-hidden="true"></span><?= t('ui.switch_logo') ?></label>
                <label class="ui-switch c-reports"><input type="checkbox" role="switch"><span class="ui-switch__track" aria-hidden="true"></span><?= t('ui.switch_quick') ?></label>
            </div>
            <div class="ui-row">
                <span class="ui-mode" role="group" aria-label="<?= t('theme.switch') ?>">
                    <button type="button" aria-pressed="<?= $theme === 'light' ? 'true' : 'false' ?>" aria-label="<?= t('theme.light') ?>"><?= Icon::svg('sun') ?></button>
                    <button type="button" aria-pressed="<?= $theme === 'dark' ? 'true' : 'false' ?>" aria-label="<?= t('theme.dark') ?>"><?= Icon::svg('moon') ?></button>
                </span>
            </div>
        </div>

        <div class="dev-ui__sec">
            <h3><?= t('dev.sec_drawer') ?></h3>
            <aside class="ui-panel" aria-label="<?= t('ui.drawer_title') ?>">
                <div class="ui-card__h"><h3><?= t('ui.drawer_title') ?></h3><span class="ui-chip ui-chip--bad ui-chip--sm"><?= t('ui.bad_sample') ?></span></div>
                <div class="ui-kpis">
                    <div class="ui-kpi"><span><?= t('ui.kpi_debt') ?></span><b class="money">4 800 000</b></div>
                    <div class="ui-kpi ui-kpi--bad"><span><?= t('ui.kpi_late') ?></span><b class="money">600 000</b></div>
                </div>
                <button type="button" class="ui-btn ui-btn--accent c-clients ui-btn--block" data-drawer-open="<?= $id ?>-drawer" aria-expanded="false"><?= Icon::svg('chevron-left') ?> <?= t('ui.drawer_open') ?></button>
            </aside>
            <div class="modal-backdrop ui-drawer-scrim" id="<?= $id ?>-drawer" style="display:none;">
                <div class="modal-box ui-drawer">
                    <h2 id="<?= $id ?>-drawer-h"><?= t('ui.drawer_title') ?></h2>
                    <button type="button" class="modal-close" aria-label="<?= t('common.close') ?>"><?= Icon::svg('x') ?></button>
                    <p><?= t('ui.drawer_text') ?></p>
                    <div class="ui-kpis">
                        <div class="ui-kpi"><span><?= t('ui.kpi_debt') ?></span><b class="money">4 800 000</b></div>
                        <div class="ui-kpi ui-kpi--bad"><span><?= t('ui.kpi_late') ?></span><b class="money">600 000</b></div>
                    </div>
                    <button type="button" class="ui-btn ui-btn--accent c-clients ui-btn--lg ui-btn--block"><?= Icon::svg('cash') ?> <?= t('ui.take_payment') ?></button>
                </div>
            </div>
        </div>

        <div class="dev-ui__sec" data-dev-shell>
            <h3><?= t('dev.sec_shell') ?></h3>
            <nav class="ui-tabs c-goods" aria-label="<?= t('nav.section_tabs') ?>">
                <a href="#" aria-current="page"><?= Icon::svg('box') ?> <?= t('nav.products') ?></a>
                <a href="#"><?= Icon::svg('store') ?> <?= t('nav.warehouse') ?></a>
                <a href="#"><?= Icon::svg('tag') ?> <?= t('products.categories') ?></a>
            </nav>
            <div class="ui-row">
                <span class="ui-chip ui-chip--ok"><span class="ui-dot"></span><?= t('shell.shift_open', ['time' => '09:02']) ?></span>
                <span class="ui-chip ui-chip--warn"><span class="ui-dot"></span><?= t('shell.shift_closed') ?></span>
                <span class="ui-btn"><?= Icon::svg('eye-off') ?> <?= t('shell.hide') ?> <kbd>F8</kbd></span>
            </div>
            <div class="ui-row">
                <span class="snav snav--sell c-sell"><span class="snav__ico"><?= Icon::svg('cart') ?></span><span class="snav__t"><?= t('ui.sell') ?></span><kbd>F2</kbd></span>
                <span class="snav c-clients is-on"><span class="snav__ico"><?= Icon::svg('users') ?></span><span class="snav__t"><?= t('ui.clients_debts') ?></span></span>
                <span class="snav c-reports"><span class="snav__ico"><?= Icon::svg('chart') ?></span><span class="snav__t"><?= t('nav.reports') ?></span></span>
            </div>
        </div>

        <div class="dev-ui__sec">
            <h3><?= t('dev.sec_icons') ?></h3>
            <div class="dev-ui__icons">
                <?php foreach ($icons as $ic): ?>
                    <figure><?= Icon::svg($ic) ?><figcaption><?= $ic ?></figcaption></figure>
                <?php endforeach; ?>
            </div>
        </div>
    </section>
    <?php
};
?>
<div class="dev-ui">
    <div class="ui-ph">
        <h1><?= t('dev.ui_title') ?></h1>
        <p><?= t('dev.ui_sub') ?></p>
    </div>
    <div class="dev-ui__themes">
        <?php $sheet('light'); ?>
        <?php $sheet('dark'); ?>
    </div>
</div>
