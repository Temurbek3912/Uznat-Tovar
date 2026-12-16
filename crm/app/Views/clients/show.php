<?php
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\Icon;
use App\Core\View;
/** @var array $client */
/** @var array $sales */
/** @var array $plans */
/** @var array $schedules */
/** @var array $paymentsByPlan */
/** @var array $summary */
/** @var array $rating */
/** @var float|null $creditLimit */
/** @var array $events */
/** @var array $openPlans */
/** @var bool $telegramReady */
/** @var string|null $telegramLink */

$statusLabels = [
    'active' => [t('status.active'), 'ok'],
    'overdue' => [t('status.overdue'), 'bad'],
    'paid' => [t('status.paid'), 'info'],
    'cancelled' => [t('status.cancelled'), 'none'],
];
$cid = (int)$client['id'];
$phone = trim((string)$client['phone1']);
$tel = preg_replace('/[^\d+]/', '', $phone);
$today = date('Y-m-d');

$hasTelegram = $telegramReady && !empty($client['telegram_chat_id']);
?>
<div class="cl-card-head">
    <span class="cl-panel__photo">
        <?php if ($client['photo']): ?>
            <img src="<?= View::e($client['photo']) ?>" alt="">
        <?php else: ?>
            <span aria-hidden="true"><?= View::e(View::initials($client['full_name'], 2)) ?></span>
        <?php endif; ?>
    </span>
    <div class="cl-panel__t">
        <h1><?= View::e($client['full_name']) ?></h1>
        <div class="cl-card-meta">
            <?php if ($phone !== ''): ?><a href="tel:<?= View::e($tel) ?>" class="tel-link"><?= Icon::svg('phone') ?> <?= View::e($phone) ?></a><?php endif; ?>
            <?php if ($client['phone2']): ?><a href="tel:<?= View::e(preg_replace('/[^\d+]/', '', $client['phone2'])) ?>" class="tel-link"><?= View::e($client['phone2']) ?></a><?php endif; ?>
            <span><?= t('cl.since', ['year' => date('Y', strtotime((string) $client['created_at']))]) ?> · #<?= $cid ?></span>
            <?= View::gradeBadge($rating) ?>
            <?php if ($hasTelegram): ?><span class="ui-chip ui-chip--sm ui-chip--info">Telegram</span><?php endif; ?>
        </div>
        <?php if (Auth::can('clients.create')): ?>
            <button type="button" class="cl-link" data-photo-open data-photo-client="<?= $cid ?>" data-photo-name="<?= View::e($client['full_name']) ?>"
                    data-photo-redirect="/clients/<?= $cid ?>"><?= Icon::svg('camera') ?> <?= t('cl.photo_change') ?></button>
        <?php endif; ?>
    </div>
    <div class="cl-card-acts">
        <?php if ($openPlans && Auth::can('sales.create')): ?>
            <a class="ui-btn ui-btn--accent c-clients ui-btn--lg" href="#plans" data-pay-auto
               data-pay-plans="<?= View::e(json_encode($openPlans, JSON_UNESCAPED_UNICODE)) ?>"
               data-pay-client="<?= View::e($client['full_name']) ?>"
               data-pay-redirect="/clients/<?= $cid ?>"><?= Icon::svg('cash') ?> <?= t('clients.accept_payment') ?></a>
        <?php endif; ?>
        <?php if ($tel !== ''): ?>
            <a class="ui-btn" href="tel:<?= View::e($tel) ?>"><?= Icon::svg('phone') ?> <?= t('debts.call') ?></a>
        <?php endif; ?>
        <?php if ($hasTelegram && $summary['remaining'] > 0): ?>
            <form method="post" action="/clients/<?= $cid ?>/remind" class="inline-form">
                <?= Csrf::field() ?>
                <button type="submit" class="ui-btn"><?= Icon::svg('bell') ?> <?= t('cl.remind') ?></button>
            </form>
        <?php endif; ?>
        <?php if (Auth::can('sales.create')): ?>
            <a class="ui-btn" href="/sales/create?client=<?= $cid ?>"><?= Icon::svg('cart') ?> <?= t('ui.sell') ?></a>
        <?php endif; ?>
        <?php if (Auth::can('clients.create') || Auth::can('clients.delete')): ?>
        <details class="action-menu">
            <summary aria-label="<?= t('common.actions') ?>"><?= Icon::svg('more') ?></summary>
            <div class="menu">
                <?php if (Auth::can('clients.create')): ?><a href="/clients/<?= $cid ?>/edit"><?= Icon::svg('edit') ?> <?= t('common.edit') ?></a><?php endif; ?>
                <?php if (Auth::can('clients.delete')): ?>
                    <hr>
                    <form method="post" action="/clients/<?= $cid ?>/delete"
                          data-confirm="<?= View::e(t('clients.confirm_delete', ['name' => $client['full_name']])) ?>">
                        <?= Csrf::field() ?>
                        <button type="submit" class="danger"><?= Icon::svg('trash') ?> <?= t('common.delete') ?></button>
                    </form>
                <?php endif; ?>
            </div>
        </details>
        <?php endif; ?>
    </div>
</div>

<?php if (!$openPlans && Auth::can('sales.create')): // пришли из «Принять платёж», а долга нет (этап 7.15) ?>
<p class="ui-chip ui-chip--info cl-pay-none" role="status" data-pay-none hidden><?= Icon::svg('check') ?> <?= t('cl.pay_none') ?></p>
<?php endif; ?>
<div class="cl-trio cl-card-trio">
    <div>
        <span><?= t('cl.card_debt') ?></span>
        <b><?= View::money($summary['remaining']) ?></b>
        <?php if ($creditLimit !== null): ?><small class="<?= $summary['remaining'] > $creditLimit ? 'cl-bad' : 'muted' ?>"><?= t('rating.limit_of', ['limit' => View::money($creditLimit)]) ?></small><?php endif; ?>
    </div>
    <div<?= $summary['overdue'] > 0 ? ' class="is-bad"' : '' ?>>
        <span><?= t('cl.col_overdue') ?></span>
        <b><?= View::money($summary['overdue']) ?></b>
        <?php if ($summary['overdue'] > 0): ?><small><?= t('debts.days', ['days' => $summary['overdue_days']]) ?></small><?php endif; ?>
    </div>
    <div>
        <span><?= t('cl.card_next') ?></span>
        <?php if ($summary['next_date']): ?>
            <b><?= View::money($summary['next_amount']) ?></b>
            <small class="<?= $summary['next_date'] < $today ? 'cl-bad' : 'muted' ?>"><?= View::e(date('d.m.Y', strtotime($summary['next_date']))) ?></small>
        <?php else: ?>
            <b class="muted">—</b>
        <?php endif; ?>
    </div>
    <div>
        <span><?= t('cl.card_bought') ?></span>
        <b><?= View::money($summary['bought']) ?></b>
        <small class="muted"><?= t('clients.purchases_count', ['count' => $summary['purchases']]) ?></small>
    </div>
</div>

<div class="client-layout">
    <div class="client-main">
        <section class="ui-card cl-sec" id="plans">
            <div class="ui-card__h"><h2><?= t('clients.installments_title') ?></h2></div>
            <?php if (!$plans): ?>
                <?= View::emptyState('wallet', t('clients.no_installments')) ?>
            <?php else: ?>
                <?php foreach ($plans as $p): ?>
                    <?php
                    [$label, $tone] = $statusLabels[$p['status']] ?? [$p['status'], 'none'];
                    $total = (float)$p['total_amount'];
                    $paidPct = $total > 0 ? max(0, min(100, round(($total - (float)$p['remaining']) / $total * 100))) : 100;
                    $sched = $schedules[$p['id']] ?? [];
                    $isOpen = in_array($p['status'], ['active', 'overdue'], true);
                    ?>
                    <div class="plan-row<?= $isOpen ? '' : ' plan-closed' ?>">
                        <div class="plan-row-head">
                            <span class="ui-chip ui-chip--sm ui-chip--<?= $tone ?>"><?= $label ?></span>
                            <span class="muted"><?= t('clients.plan_start') ?> <?= View::e(date('d.m.Y', strtotime($p['start_date']))) ?> · <?= (int)$p['months'] ?> <?= t('common.months_short') ?> · <?= View::money($p['monthly_amount']) ?>/<?= t('common.months_short') ?></span>
                            <span class="plan-remaining"><?= t('overview.remaining') ?>: <strong class="money-strong"><?= View::money($p['remaining']) ?></strong> <span class="muted"><?= t('debts.of_total', ['amount' => View::money($total)]) ?></span></span>
                        </div>
                        <div class="progress" role="img" aria-label="<?= t('clients.paid_percent', ['pct' => $paidPct]) ?>"><span style="width:<?= $paidPct ?>%"></span></div>
                        <?php if ($isOpen && $p['overdue']['count'] > 0): ?>
                            <p class="plan-alert"><?= Icon::svg('alert') ?> <?= t('debts.overdue_full', ['count' => $p['overdue']['count'], 'days' => $p['overdue']['days'], 'amount' => View::money($p['overdue']['amount'])]) ?></p>
                        <?php endif; ?>
                        <?php if ($sched): ?>
                            <details class="plan-schedule"<?= $isOpen && count($plans) === 1 ? ' open' : '' ?>>
                                <summary><?= t('schedule.title') ?> (<?= count($sched) ?>)</summary>
                                <ol class="schedule-strip">
                                    <?php foreach ($sched as $row): ?>
                                        <?php
                                        $rowPaid = (float)$row['amount_paid'] + 0.005 >= (float)$row['amount_due'];
                                        $rowLate = !$rowPaid && $row['due_date'] < $today;
                                        $rowPart = !$rowPaid && (float)$row['amount_paid'] > 0;
                                        $state = $rowPaid ? 'paid' : ($rowLate ? 'late' : ($rowPart ? 'part' : 'due'));
                                        ?>
                                        <li class="sch-<?= $state ?>">
                                            <span class="sch-n"><?= (int)$row['seq'] ?></span>
                                            <span class="sch-date"><?= View::e(date('d.m.Y', strtotime($row['due_date']))) ?></span>
                                            <span class="sch-amount"><?= View::money($row['amount_due']) ?></span>
                                            <span class="sch-state"><?= $rowPaid ? '✓ ' . t('schedule.state_paid') : ($rowPart ? t('schedule.state_part', ['amount' => View::money($row['amount_paid'])]) : ($rowLate ? t('status.overdue') : t('schedule.state_due'))) ?></span>
                                        </li>
                                    <?php endforeach; ?>
                                </ol>
                            </details>
                        <?php endif; ?>
                        <p class="plan-docs">
                            <a href="/sales/<?= (int) $p['sale_id'] ?>/schedule" class="ui-btn ui-btn--sm"><?= Icon::svg('printer') ?> <?= t('print.schedule_title') ?></a>
                            <a href="/sales/<?= (int) $p['sale_id'] ?>/contract" class="ui-btn ui-btn--sm"><?= Icon::svg('receipt') ?> <?= t('print.contract_short') ?></a>
                        </p>
                    </div>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>

        <section class="ui-card cl-sec">
            <div class="ui-card__h"><h2><?= t('clients.timeline') ?></h2></div>
            <?php if (!$events): ?>
                <?= View::emptyState('receipt', t('clients.no_purchases'), Auth::can('sales.create') ? '/sales/create?client=' . $cid : null, Auth::can('sales.create') ? t('nav.new_sale') : null) ?>
            <?php else: ?>
                <ol class="timeline">
                    <?php foreach ($events as $ev): ?>
                        <?php $when = View::e(date('d.m.Y H:i', strtotime($ev['at']))); ?>
                        <?php if ($ev['type'] === 'sale'): ?>
                            <?php $s = $ev['sale']; ?>
                            <li class="tl-sale">
                                <span class="tl-icon"><?= Icon::svg('cart') ?></span>
                                <div class="tl-body">
                                    <div class="tl-title"><?= $s['sale_type'] === 'installment' ? t('clients.ev_sale_installment') : t('clients.ev_sale') ?>
                                        <a href="/sales/<?= (int)$s['id'] ?>/receipt"><?= View::e($s['receipt_number']) ?></a></div>
                                    <div class="tl-meta"><?= $when ?></div>
                                </div>
                                <span class="tl-amount"><?= View::money($ev['amount']) ?></span>
                            </li>
                        <?php elseif ($ev['type'] === 'return'): ?>
                            <?php $r = $ev['return']; ?>
                            <li class="tl-return">
                                <span class="tl-icon"><?= Icon::svg('undo') ?></span>
                                <div class="tl-body">
                                    <div class="tl-title"><?= t('clients.ev_return') ?>: <?= View::e($r['model']) ?> × <?= (int)$r['quantity'] ?></div>
                                    <div class="tl-meta"><?= $when ?> · <?= View::e($r['receipt_number']) ?>
                                        <?php if ((float)$r['debt_credit'] > 0): ?> · <?= t('clients.ev_return_credit', ['amount' => View::money($r['debt_credit'])]) ?><?php endif; ?>
                                        <?php if ((float)$r['refund_amount'] > 0): ?> · <?= t('clients.ev_return_refund', ['amount' => View::money($r['refund_amount'])]) ?><?php endif; ?>
                                        <?php if ($r['reason'] !== ''): ?> · <?= View::e($r['reason']) ?><?php endif; ?>
                                    </div>
                                </div>
                                <span class="tl-amount">−<?= View::money($ev['amount']) ?></span>
                            </li>
                        <?php else: ?>
                            <?php $pay = $ev['payment']; ?>
                            <li class="tl-pay tl-<?= View::e($ev['type']) ?>">
                                <span class="tl-icon"><?= Icon::svg($pay['payment_method'] === 'card' ? 'card' : 'cash') ?></span>
                                <div class="tl-body">
                                    <div class="tl-title"><?= $ev['type'] === 'down_payment' ? t('clients.ev_down_payment') : ($ev['type'] === 'return_credit' ? t('clients.ev_credit') : t('clients.ev_payment')) ?></div>
                                    <div class="tl-meta"><?= $when ?><?php if ($ev['type'] !== 'return_credit'): ?> · <?= $pay['payment_method'] === 'card' ? t('common.card') : t('common.cash') ?><?php endif; ?>
                                        <?php if (!empty($pay['received_by_name'])): ?> · <?= View::e($pay['received_by_name']) ?><?php endif; ?>
                                        <?php if (!empty($pay['note'])): ?> · <?= View::e($pay['note']) ?><?php endif; ?>
                                    </div>
                                </div>
                                <span class="tl-amount">+<?= View::money($ev['amount']) ?></span>
                            </li>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </section>
    </div>

    <aside class="ui-card client-info cl-sec">
        <div class="ui-card__h"><h2><?= t('clients.contacts') ?></h2></div>
        <dl class="info-list">
            <dt><?= t('clients.phone1') ?></dt>
            <dd><?php if ($phone !== ''): ?><a href="tel:<?= View::e($tel) ?>"><?= View::e($phone) ?></a><?php else: ?>—<?php endif; ?><?= $client['phone2'] ? ', ' . View::e($client['phone2']) : '' ?></dd>
            <?php if ($client['address']): ?>
                <dt><?= t('clients.address') ?></dt>
                <dd><?= View::e($client['address']) ?></dd>
            <?php endif; ?>
            <?php if ($client['passport_series'] || $client['passport_number']): ?>
                <dt><?= t('clients.passport') ?></dt>
                <dd><?= View::e($client['passport_series']) ?> <?= View::e($client['passport_number']) ?></dd>
            <?php endif; ?>
            <?php if ($client['note']): ?>
                <dt><?= t('clients.note') ?></dt>
                <dd><?= nl2br(View::e($client['note'])) ?></dd>
            <?php endif; ?>
        </dl>

        <?php if ($telegramReady): ?>
            <div class="info-telegram">
                <?php if ($client['telegram_chat_id']): ?>
                    <p><span class="ui-chip ui-chip--sm ui-chip--ok"><?= Icon::svg('check') ?> <?= t('clients.telegram_connected') ?></span></p>
                    <form method="post" action="/clients/<?= $cid ?>/remind">
                        <?= Csrf::field() ?>
                        <button type="submit" class="ui-btn ui-btn--block"><?= Icon::svg('bell') ?> <?= t('clients.remind_debt') ?></button>
                    </form>
                <?php elseif ($telegramLink): ?>
                    <p class="field-hint"><?= t('clients.telegram_not_connected') ?></p>
                    <div id="qrBox" data-qr="<?= View::e($telegramLink) ?>" data-qr-size="140" class="qr-box"></div>
                    <a href="<?= View::e($telegramLink) ?>" target="_blank" rel="noopener" class="qr-link"><?= View::e($telegramLink) ?></a>
                    <script src="/assets/js/qr-render.js"></script>
                    <?php /* QR рисует assets/js/app.js по data-qr; если не получится — останется текстовая ссылка выше. */ ?>
                <?php endif; ?>
                <?php if (\App\Core\Auth::can('clients.telegram_reset')): ?>
                    <form method="post" action="/clients/<?= $cid ?>/telegram-reset" class="tg-reset" data-confirm="<?= View::e(t('clients.telegram_reset_confirm')) ?>">
                        <?= Csrf::field() ?>
                        <button type="submit" class="ui-btn ui-btn--sm ui-btn--ghost"><?= Icon::svg('swap') ?> <?= t('clients.telegram_reset') ?></button>
                        <p class="field-hint"><?= t('clients.telegram_reset_hint') ?></p>
                    </form>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </aside>
</div>

<?php require __DIR__ . '/../partials/pay_modal.php'; ?>
<script src="/assets/js/pay-modal.js"></script>
<?php if (Auth::can('clients.create')): // «Сменить фото» — файл или камера (этап 7.5) ?>
<?php require __DIR__ . '/../partials/photo_modal.php'; ?>
<script src="/assets/js/webcam-capture.js"></script>
<?php endif; ?>

<?php if (!empty($_GET['paid_plan']) && ctype_digit((string) $_GET['paid_plan'])): ?>
<?php /* Тихо, в фоне — страница уже показана, ждать ответ от Telegram не нужно. */ ?>
<div hidden data-beacon="/debts/<?= (int) $_GET['paid_plan'] ?>/notify-payment"></div>
<?php endif; ?>
