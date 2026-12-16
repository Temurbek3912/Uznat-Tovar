<?php
/**
 * Страница для устройства без доступа (этап 7.14, App\Core\DeviceGate): ждём разрешения, отключено, выключено, чужая
 * сеть. Сеанса ещё нет, стили и картинки такому устройству не отдаются — всё внутри страницы. Названия магазина здесь
 * нет нарочно: страницу может открыть любой сосед по Wi-Fi.
 */
use App\Core\Devices;
use App\Core\I18n;
use App\Core\Icon;
use App\Core\View;
/** @var string $state pending | blocked | busy | off | foreign */
/** @var string $lang */
/** @var array|null $device */

$tr = static fn (string $key, array $params = []): string => View::e(I18n::tIn($lang, $key, $params));
$titles = [
    'pending' => 'gate.pending_title', 'blocked' => 'gate.blocked_title', 'busy' => 'gate.busy_title',
    'off' => 'gate.off_title', 'foreign' => 'gate.foreign_title',
];
$texts = [
    'pending' => 'gate.pending_text', 'blocked' => 'gate.blocked_text', 'busy' => 'gate.busy_text',
    'off' => 'gate.off_text', 'foreign' => 'gate.foreign_text',
];
$titleKey = $titles[$state] ?? 'gate.off_title';
$code = $state === 'pending' ? (string) ($device['code'] ?? '') : '';
$cooling = $state === 'blocked' && (int) ($device['cooling'] ?? 1) === 1;
$canAsk = $state === 'blocked' && !$cooling;
$icons = ['pending' => 'mobile', 'blocked' => 'lock', 'busy' => 'clock', 'off' => 'wifi', 'foreign' => 'shield'];
?>
<!doctype html>
<html lang="<?= View::e($lang) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title><?= $tr($titleKey) ?></title>
    <link rel="icon" href="data:,">
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; padding: 20px; background: #EEF1F4; color: #15212C;
               font: 17px/1.5 "Segoe UI", system-ui, -apple-system, Roboto, Arial, sans-serif; }
        main { width: 100%; max-width: 430px; padding: 28px 24px; border-radius: 20px; background: #fff; text-align: center;
               box-shadow: 0 6px 24px rgba(21, 33, 44, .1); }
        .ico { width: 76px; height: 76px; margin: 0 auto 16px; display: grid; place-items: center; border-radius: 22px; background: #DFF2EC; color: #0B7560; }
        .ico svg { width: 40px; height: 40px; }
        .is-bad .ico { background: #FCEFDA; color: #A34A08; }
        h1 { margin: 0 0 10px; font-size: 24px; line-height: 1.25; }
        p { margin: 0 0 12px; }
        .code { margin: 18px 0 6px; font-size: 56px; font-weight: 800; line-height: 1.1; letter-spacing: .14em; text-indent: .14em; font-variant-numeric: tabular-nums; }
        .small { color: #56626E; font-size: 15px; }
        button { width: 100%; min-height: 52px; margin-top: 8px; border: 0; border-radius: 14px; background: #0B7560; color: #fff; font: inherit; font-weight: 700; cursor: pointer; }
        button:focus-visible, a:focus-visible { outline: 3px solid #1F5AD6; outline-offset: 2px; }
        .lang { display: flex; justify-content: center; gap: 8px; margin-top: 20px; }
        .lang a { display: inline-flex; align-items: center; min-height: 44px; padding: 0 16px; border-radius: 12px; color: #1F5AD6; text-decoration: none; }
        .lang a[aria-current] { background: #E5EDFE; font-weight: 700; }
        [hidden] { display: none !important; }
    </style>
</head>
<body>
<main class="<?= $state === 'pending' ? '' : 'is-bad' ?>" data-device-state="<?= View::e($state) ?>">
    <div class="ico" aria-hidden="true"><?= Icon::svg($icons[$state] ?? 'lock') ?></div>
    <h1><?= $tr($titleKey) ?></h1>
    <?php if ($code === ''): ?>
        <p><?= $tr($texts[$state] ?? 'gate.off_text') ?></p>
    <?php else: ?>
        <div id="deviceWaiting" role="status">
            <p><?= $tr('gate.pending_text') ?></p>
            <p class="code" id="deviceCode"><?= View::e($code) ?></p>
            <p class="small"><?= $tr('gate.code_hint') ?></p>
            <p class="small"><?= $tr('gate.waiting') ?></p>
        </div>
        <div id="deviceAgain" hidden>
            <p><?= $tr('gate.expired', ['minutes' => Devices::PENDING_MINUTES]) ?></p>
            <form method="post" action="/device/request"><button type="submit"><?= $tr('gate.ask_again') ?></button></form>
        </div>
        <noscript><meta http-equiv="refresh" content="10"></noscript>
    <?php endif; ?>
    <?php if ($canAsk): ?>
        <form method="post" action="/device/request"><button type="submit"><?= $tr('gate.ask_again') ?></button></form>
    <?php elseif ($cooling): ?>
        <p class="small"><?= $tr('gate.cooling', ['minutes' => Devices::COOLDOWN_MINUTES]) ?></p>
    <?php endif; ?>
    <nav class="lang" aria-label="<?= $tr('gate.language') ?>">
        <?php foreach (I18n::AVAILABLE as $langCode => $label): ?>
            <a href="/?lang=<?= $langCode ?>" lang="<?= $langCode ?>"<?= $langCode === $lang ? ' aria-current="true"' : '' ?>><?= View::e($label) ?></a>
        <?php endforeach; ?>
    </nav>
</main>
<?php if ($state === 'pending' || $state === 'blocked' || $state === 'off'): ?><script src="/assets/js/device-wait.js"></script><?php endif; ?>
</body>
</html>
