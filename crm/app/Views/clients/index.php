<?php
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Icon;
use App\Core\View;
/**
 * «Клиенты и долги» (этап 7.5, макет docs/mockups/stage7 — экран 4). Панель справа заполняет
 * assets/js/pages/clients-index.js из JSON #clients-data; платёж — общее окно partials/pay_modal.php (POST /debts/{id}/pay).
 * @var bool $masked
 * @var array $state       tab, q, grade, debt, sort
 * @var string $defaultTab
 */

$canPay = Auth::can('sales.create');
$canSell = Auth::can('sales.create');
$canPhoto = Auth::can('clients.create');
$tab = $state['tab'];
// Адрес с изменёнными фильтрами (пустые параметры не пишем; вкладка «по умолчанию» — тоже).
$url = static function (array $over = []) use ($state): string {
    $s = array_merge($state, $over);
    $s = array_filter($s, static fn ($v) => $v !== '' && $v !== null);
    if (($s['tab'] ?? '') === 'all') {
        unset($s['tab']);
    }
    return '/clients' . ($s ? '?' . http_build_query($s) : '');
};
$remindGroup = $tab === 'week' ? 'week' : 'overdue';
?>
<div class="ui-ph cl-ph">
    <h1><?= t('ui.clients_debts') ?></h1>
    <?php if (Auth::can('debts.mass_remind')): ?>
        <a href="/debts/mass?group=<?= $remindGroup ?>" class="ui-btn"><?= Icon::svg('bell') ?> <?= t('remind.button') ?></a>
    <?php endif; ?>
    <?php if (Auth::can('clients.broadcast')): ?>
        <a href="/broadcast" class="ui-btn ui-btn--ghost"><?= Icon::svg('sparkle') ?> <?= t('broadcast.button') ?></a>
    <?php endif; ?>
    <?php if (Auth::can('clients.create')): ?>
        <a href="/clients/create" class="ui-btn ui-btn--accent c-clients"><?= Icon::svg('user-plus') ?> <?= t('clients.new') ?></a>
    <?php endif; ?>
</div>
<?php if ($masked) { require __DIR__ . '/../partials/privacy_veil.php'; return; } // скрыто (этап 7.3): ни списка, ни сумм, ни должников ?>
<?php
/** @var array $rows */
/** @var int $more */
/** @var array $counts */
/** @var array $totals */
/** @var array $ratings */
/** @var array $plans */
/** @var int $selected */
/** @var bool $telegramReady */
$tabs = ['all' => t('cl.tab_all'), 'debtors' => t('cl.tab_debtors'), 'overdue' => t('cl.tab_overdue'), 'today' => t('cl.tab_today'), 'week' => t('cl.tab_week')];
$grades = ['' => t('ui.filter_any'), 'A' => 'A', 'B' => 'B', 'C' => 'C', 'D' => 'D'];
$debts = ['' => t('cl.any_debt'), 'small' => t('cl.debt_small'), 'mid' => t('cl.debt_mid'), 'big' => t('cl.debt_big')];
$sorts = ['late' => t('cl.sort_late'), 'debt' => t('cl.sort_debt'), 'due' => t('cl.sort_due'), 'name' => t('cl.sort_name'), 'new' => t('cl.sort_new')];
$sortNow = $state['sort'] !== '' ? $state['sort'] : \App\Services\ClientDebts::DEFAULT_SORT[$tab];
$filtered = $state['q'] !== '' || $state['grade'] !== '' || $state['debt'] !== '' || $state['sort'] !== '';
$today = date('Y-m-d');

$drop = static function (string $key, string $icon, string $label, array $options, string $current, bool $on) use ($url): string {
    $h = '<details class="ui-drop' . ($on ? ' is-on' : '') . '" data-drop="' . $key . '"><summary>' . Icon::svg($icon) . ' <span class="cl-drop-l">' . View::e($label) . '</span>'
        . ' <small>' . View::e($options[$current] ?? reset($options)) . '</small> ' . Icon::svg('chevron-down', 'ui-drop__chev') . '</summary><div class="ui-drop__menu">';
    foreach ($options as $val => $text) {
        $h .= '<a href="' . View::e($url([$key => (string) $val])) . '"' . ((string) $val === $current ? ' aria-current="true"' : '') . '>' . View::e($text) . '</a>';
    }
    return $h . '</div></details>';
};

// Данные панели: только для строк списка (суммы уже отформатированы — режим скрытности их не пропустил бы).
$panel = [];
$self = $url();
foreach ($rows as $r) {
    $cid = (int) $r['id'];
    $tel = preg_replace('/[^\d+]/', '', (string) $r['phone1']);
    $pp = [];
    $pay = [];
    foreach ($plans[$cid] ?? [] as $p) {
        $title = $p['product'] !== '' ? ($p['items'] > 1 ? t('cl.items_more', ['title' => $p['product'], 'n' => $p['items'] - 1]) : $p['product']) : t('cl.plan');
        $tiles = [];
        foreach ($p['tiles'] as $tl) {
            $tiles[] = ['d' => date('d.m', strtotime($tl['date'])), 's' => $tl['state'],
                't' => match ($tl['state']) {
                    'paid' => t('cl.t_paid'), 'late' => t('cl.t_late', ['n' => $tl['days']]), 'today' => t('cl.t_today'),
                    'next' => $tl['part'] ? t('cl.t_part') : t('cl.t_next'), default => $tl['part'] ? t('cl.t_part') : '',
                }];
        }
        $pp[] = ['id' => $p['id'], 'title' => t('cl.schedule', ['title' => $title, 'months' => $p['months']]), 'tiles' => $tiles];
        $pay[] = ['id' => $p['id'], 'label' => t('clients.plan_label', ['date' => date('d.m.Y', strtotime($p['start'])), 'amount' => View::money($p['remaining'])]),
                  'remaining' => $p['remaining'], 'due' => $p['due']];
    }
    $g = $ratings[$cid] ?? null;
    $panel[$cid] = [
        'id' => $cid, 'name' => (string) $r['full_name'], 'phone' => (string) $r['phone1'], 'tel' => $tel,
        'since' => t('cl.since', ['year' => date('Y', strtotime((string) $r['created_at']))]),
        'photo' => (string) ($r['photo'] ?? ''), 'ini' => View::initials((string) $r['full_name'], 2),
        'debt' => View::money($r['debt']), 'overdue' => View::money($r['overdue']), 'late' => $r['overdue'] > 0,
        'days' => $r['days'] > 0 ? t('debts.days', ['days' => $r['days']]) : '',
        'grade' => $g['grade'] ?? '—', 'gradeTitle' => isset($g['grade']) ? t('rating.title_' . strtolower($g['grade']), ['max' => (int) $g['max_late'], 'now' => (int) $g['current_late']]) : '',
        'tg' => $telegramReady && !empty($r['telegram_chat_id']) && $r['debt'] > 0,
        'plans' => $pp, 'pay' => $pay,
        'redirect' => $self . (str_contains($self, '?') ? '&' : '?') . 'c=' . $cid,
    ];
}
?>

<nav class="ui-seg ui-seg--scroll cl-tabs" aria-label="<?= t('cl.tabs_label') ?>">
    <?php foreach ($tabs as $key => $label): ?>
        <a href="<?= View::e($url(['tab' => $key, 'sort' => ''])) ?>" data-tab="<?= $key ?>"<?= $tab === $key ? ' aria-current="page"' : '' ?>><?= $label ?> <i<?= $key === 'overdue' && $counts[$key] > 0 ? ' class="is-bad"' : '' ?>><?= (int) $counts[$key] ?></i></a>
    <?php endforeach; ?>
</nav>

<div class="cl-filters">
    <form method="get" action="/clients" class="cl-search" role="search">
        <?php foreach (['tab', 'grade', 'debt', 'sort'] as $k): ?>
            <?php if ($state[$k] !== '' && !($k === 'tab' && $state[$k] === 'all')): ?><input type="hidden" name="<?= $k ?>" value="<?= View::e($state[$k]) ?>"><?php endif; ?>
        <?php endforeach; ?>
        <?= Icon::svg('search') ?>
        <input type="search" name="q" value="<?= View::e($state['q']) ?>" placeholder="<?= t('cl.search') ?>" aria-label="<?= t('cl.search') ?>" autocomplete="off">
    </form>
    <?= $drop('grade', 'shield', t('ui.filter_grade') . ':', $grades, $state['grade'], $state['grade'] !== '') ?>
    <?= $drop('sort', 'filter', t('ui.filter_sort') . ':', $sorts, $sortNow, $state['sort'] !== '') ?>
    <?= $drop('debt', 'wallet', t('cl.f_debt') . ':', $debts, $state['debt'], $state['debt'] !== '') ?>
    <?php if ($filtered): ?><a class="ui-btn ui-btn--ghost ui-btn--sm" href="<?= View::e($url(['q' => '', 'grade' => '', 'debt' => '', 'sort' => ''])) ?>"><?= Icon::svg('x') ?> <?= t('cl.reset') ?></a><?php endif; ?>
</div>

<p class="cl-sum">
    <span><?= t('cl.sum_clients', ['n' => count($rows) + $more]) ?></span>
    <?php if ($totals['debt'] > 0): ?><span><?= t('cl.sum_debt') ?> <b data-sum="debt"><?= View::money($totals['debt']) ?></b></span><?php endif; ?>
    <?php if ($totals['overdue'] > 0): ?><span class="is-bad"><?= t('cl.sum_overdue') ?> <b data-sum="overdue"><?= View::money($totals['overdue']) ?></b></span><?php endif; ?>
</p>

<div class="cl-layout">
    <div class="ui-card cl-list">
        <?php if (!$rows): ?>
            <?= $filtered
                ? View::emptyState('search', t('clients.nothing_found'), $url(['q' => '', 'grade' => '', 'debt' => '', 'sort' => '']), t('cl.reset'))
                : View::emptyState('users', $tab === 'all' ? t('clients.empty') : t('cl.empty_' . $tab),
                    $tab === 'all' && Auth::can('clients.create') ? '/clients/create' : null, $tab === 'all' && Auth::can('clients.create') ? t('clients.add') : null) ?>
        <?php else: ?>
            <table class="cl-table">
                <thead>
                    <tr>
                        <th scope="col"><?= t('cl.col_client') ?></th>
                        <th scope="col" class="num"><?= t('cl.col_debt') ?></th>
                        <th scope="col" class="num cl-hide-sm"><?= t('cl.col_overdue') ?></th>
                        <th scope="col"><?= t('cl.col_when') ?></th>
                        <th scope="col"><span class="sr-only"><?= t('common.actions') ?></span></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $r): ?>
                    <?php
                    $cid = (int) $r['id'];
                    $p = $panel[$cid];
                    ?>
                    <tr data-client="<?= $cid ?>"<?= $selected === $cid ? ' class="is-sel"' : '' ?>>
                        <td>
                            <div class="cl-who">
                                <?php if (!empty($r['photo'])): ?>
                                    <img class="cl-ava" src="<?= View::e(\App\Core\Upload::thumbUrl($r['photo'])) ?>" alt="" loading="lazy">
                                <?php else: ?>
                                    <span class="cl-ava<?= $r['overdue'] > 0 ? ' is-bad' : '' ?>" aria-hidden="true"><?= View::e($p['ini']) ?></span>
                                <?php endif; ?>
                                <span class="cl-who__t">
                                    <a href="/clients/<?= $cid ?>" data-client-open="<?= $cid ?>" aria-controls="clientPanel"><b><?= View::e($r['full_name']) ?></b></a>
                                    <small><?= View::e((string) $r['phone1']) ?></small>
                                </span>
                                <?= View::gradeBadge($ratings[$cid] ?? null) ?>
                            </div>
                        </td>
                        <td class="num"><?= $r['debt'] > 0 ? '<b>' . View::money($r['debt']) . '</b>' : '<span class="muted">—</span>' ?></td>
                        <td class="num cl-hide-sm"><?= $r['overdue'] > 0 ? '<b class="cl-bad">' . View::money($r['overdue']) . '</b>' : '<span class="muted">—</span>' ?></td>
                        <td>
                            <?php if ($r['overdue'] > 0): ?>
                                <span class="ui-chip ui-chip--bad ui-chip--sm"><?= t('debts.days', ['days' => $r['days']]) ?></span>
                            <?php elseif ($r['due_today'] > 0): ?>
                                <span class="ui-chip ui-chip--warn ui-chip--sm"><?= t('cl.t_today') ?></span>
                            <?php elseif ($r['next_due']): ?>
                                <span class="ui-chip ui-chip--sm<?= $r['due_week'] > 0 ? ' ui-chip--info' : '' ?>"><?= View::e(date('d.m.Y', strtotime((string) $r['next_due']))) ?></span>
                            <?php else: ?>
                                <span class="muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td class="cl-act">
                            <?php if ($canPay && $p['pay']): ?>
                                <a class="ui-btn ui-btn--sm ui-btn--accent c-clients" href="/clients/<?= $cid ?>"
                                   data-pay-plans="<?= View::e(json_encode($p['pay'], JSON_UNESCAPED_UNICODE)) ?>"
                                   data-pay-client="<?= View::e($r['full_name']) ?>"
                                   data-pay-redirect="<?= View::e($p['redirect']) ?>"><?= t('debts.accept') ?></a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php if ($more > 0): ?><p class="cl-more"><?= t('cl.more', ['n' => count($rows), 'more' => $more]) ?></p><?php endif; ?>
        <?php endif; ?>
    </div>

    <aside class="ui-panel cl-panel" id="clientPanel" aria-labelledby="cpName" tabindex="-1" hidden>
        <button type="button" class="modal-close cl-panel__close" data-panel-close aria-label="<?= t('common.close') ?>"><?= Icon::svg('x') ?></button>
        <div class="cl-panel__head">
            <span class="cl-panel__photo">
                <img data-f="photo" alt="" hidden>
                <span data-f="ini" aria-hidden="true"></span>
            </span>
            <div class="cl-panel__t">
                <h2 id="cpName" data-f="name"></h2>
                <small><span data-f="phone"></span> · <span data-f="since"></span></small>
                <?php if ($canPhoto): ?><button type="button" class="cl-link" data-photo-open><?= Icon::svg('camera') ?> <?= t('cl.photo_change') ?></button><?php endif; ?>
            </div>
        </div>
        <div class="cl-trio">
            <div><span><?= t('cl.owes') ?></span><b data-f="debt"></b></div>
            <div data-f-late><span><?= t('cl.col_overdue') ?></span><b data-f="overdue"></b><small data-f="days"></small></div>
            <div><span><?= t('rating.label') ?></span><b data-f="grade"></b></div>
        </div>
        <?php if ($canPay): ?>
            <a class="ui-btn ui-btn--accent c-clients ui-btn--lg ui-btn--block" href="#" data-panel-pay><?= Icon::svg('cash') ?> <?= t('clients.accept_payment') ?></a>
        <?php endif; ?>
        <div class="cl-btns">
            <a class="ui-btn" href="#" data-panel-call><?= Icon::svg('phone') ?> <?= t('debts.call') ?></a>
            <form method="post" action="#" data-panel-remind>
                <?= Csrf::field() ?>
                <input type="hidden" name="redirect" value="">
                <button type="submit" class="ui-btn"><?= Icon::svg('bell') ?> <?= t('cl.remind') ?></button>
            </form>
            <?php if ($canSell): ?><a class="ui-btn" href="#" data-panel-sell><?= Icon::svg('cart') ?> <?= t('ui.sell') ?></a><?php endif; ?>
        </div>
        <p class="cl-hint" data-panel-notg hidden><?= t('cl.no_tg') ?></p>
        <div data-panel-plans></div>
        <a class="cl-link cl-history" href="#" data-panel-history><?= t('cl.history') ?> <?= Icon::svg('chevron-right') ?></a>
    </aside>
</div>

<?php if ($canPhoto) { require __DIR__ . '/../partials/photo_modal.php'; } ?>
<?php require __DIR__ . '/../partials/pay_modal.php'; ?>
<?= View::data('clients-data', ['clients' => (object) $panel, 'selected' => $selected]) ?>
<?php if (!empty($_GET['paid_plan']) && ctype_digit((string) $_GET['paid_plan'])): ?>
<div hidden data-beacon="/debts/<?= (int) $_GET['paid_plan'] ?>/notify-payment"></div>
<?php endif; ?>
<script src="/assets/js/pay-modal.js"></script>
<?php if ($canPhoto): ?><script src="/assets/js/webcam-capture.js"></script><?php endif; ?>
<script src="/assets/js/pages/clients-index.js"></script>
