<?php
/** @var string $content Готовый HTML содержимого страницы (собран во View::render) */
use App\Core\Auth;
use App\Core\Csrf;
use App\Core\I18n;
use App\Core\Icon;
use App\Core\Nav;
use App\Core\View;

// Каркас этапа 7.2 (макет docs/mockups/stage7): слева меню из 8 разделов (App\Core\Nav), сверху шапка — поиск Ctrl+K,
// чип смены, «Скрыть», тема «солнце / луна», имя и роль с меню; над страницей — вкладки раздела. На телефоне меню
// уезжает в панель «Ещё», внизу — 5 кнопок. Жёлтых баннеров больше нет: смена — чип в шапке, пароль по умолчанию и
// HTTP по сети — строкой в «Настройках».
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$fullPath = $_SERVER['REQUEST_URI'] ?? '/dashboard';
$sections = Nav::sections();
$active = Nav::activeSection($path);
$tabs = Nav::tabs($path, $_GET);

$roleLabels = ['owner' => t('role.owner'), 'manager' => t('role.manager'), 'cashier' => t('role.cashier')];
$roleLabel = $roleLabels[Auth::role() ?? ''] ?? '';
$userName = (string) (Auth::fullName() ?? '');
$weakPassword = !empty($_SESSION['weak_password']);

// Заголовок вкладки: заголовок самой страницы (первый <h1> её содержимого) + название приложения. Раньше он был один на все
// страницы, и скринридер и история браузера их не различали. Страница без <h1> получает прежний общий заголовок.
$pageHeading = '';
$h1Pos = strpos($content, '<h1');
if ($h1Pos !== false) {
    $h1Open = strpos($content, '>', $h1Pos);
    $h1Close = strpos($content, '</h1>', $h1Pos);
    if ($h1Open !== false && $h1Close !== false && $h1Close > $h1Open) {
        $pageHeading = trim(html_entity_decode(strip_tags(substr($content, $h1Open + 1, $h1Close - $h1Open - 1)), ENT_QUOTES, 'UTF-8'));
    }
}
// На главной <h1> — приветствие («Доброе утро, Имя!»): оно меняется в течение дня и не описывает страницу — берём название пункта меню.
if ($path === '/dashboard') {
    $pageHeading = t('nav.home');
}
$brandName = \App\Core\Brand::name();
$documentTitle = $pageHeading !== '' ? $pageHeading . ' — ' . $brandName : $brandName . ' — ' . t('app.tagline');
// Тема (этап 7.1): светлая по умолчанию, тёмная — только если пользователь сам выбрал (users.theme). Тема Windows
// (prefers-color-scheme) не учитывается — решение владельца.
$theme = Auth::theme();

// Смена «мягкая» (этап 4): продавать можно и без неё. Чип в шапке: зелёный «Смена открыта · с 09:02» или жёлтый
// «Смена не открыта»; щелчок — в «Кассу», где смену открывают и закрывают.
$shift = Auth::check() ? (new \App\Services\ShiftService(\App\Core\Database::connection()))->current((int) Auth::branchId()) : null;
$shiftTime = $shift !== null ? date('H:i', strtotime((string) $shift['opened_at'])) : '';
$shiftText = $shift !== null ? t('shell.shift_open', ['time' => $shiftTime]) : t('shell.shift_closed');

// Доступ с телефона (этап 7.14): у владельца на этом компьютере — окно «Новое устройство просит доступ».
$askDevices = \App\Controllers\DeviceController::watching();

// Режим скрытности (этап 7.3): показаны ли суммы и нужен ли пароль владельца, чтобы их показать.
$amountsShown = \App\Core\Privacy::shown();
$privacyNeedsPin = !$amountsShown && \App\Core\Privacy::needsPin();

$uznatPublic = \App\Services\Uznat::publicUrl();
$uznatHref = $uznatPublic !== '' ? preg_replace('#/ui$#i', '', $uznatPublic) . '/ui/products.html' : '';

$initials = View::initials($userName !== '' ? $userName : '?');
$navLink = function (array $s, string $extra = '') use ($active): string {
    $on = $s['key'] === $active;
    $kbd = $s['key'] === 'sell' ? '<kbd>F2</kbd>' : '';
    return '<a href="' . View::e($s['href']) . '" class="snav snav--' . $s['key'] . ' c-' . $s['color'] . ($on ? ' is-on' : '') . $extra . '"'
        . ($on ? ' aria-current="page"' : '') . ($s['key'] === 'sell' ? ' aria-keyshortcuts="F2"' : '') . '>'
        . '<span class="snav__ico">' . Icon::svg($s['icon']) . '</span><span class="snav__t">' . View::e($s['label']) . '</span>' . $kbd . '</a>';
};
?>
<!doctype html>
<html lang="<?= I18n::lang() ?>"<?= $theme === 'dark' ? ' data-theme="dark"' : '' ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <?php require __DIR__ . '/partials/head_brand.php'; ?>
    <meta name="theme-color" content="<?= $theme === 'dark' ? '#09090B' : '#FFFFFF' ?>">
    <title><?= htmlspecialchars($documentTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="stylesheet" href="/assets/css/app.css">
</head>
<body class="has-shell" data-amounts="<?= $amountsShown ? 'shown' : 'hidden' ?>">
<a class="skip-link" href="#main"><?= t('a11y.skip') ?></a>
<div class="app-shell">
    <aside class="sidebar" id="sidebar" aria-label="<?= t('nav.main_menu') ?>">
        <a class="brand" href="/dashboard">
            <img src="<?= View::e(\App\Core\Brand::logoUrl()) ?>" alt="">
            <span class="brand-name"><?= View::e($brandName) ?></span>
        </a>
        <nav class="snav-list" aria-label="<?= t('nav.main_menu') ?>">
            <?php foreach ($sections as $key => $s): ?>
                <?php if ($key !== 'settings'): ?><?= $navLink($s) ?><?php endif; ?>
            <?php endforeach; ?>
            <?php if ($uznatHref !== ''): ?>
                <a href="<?= View::e($uznatHref) ?>" class="snav snav--uznat c-goods" target="_blank" rel="noopener"><span class="snav__ico"><?= Icon::svg('camera') ?></span><span class="snav__t"><?= t('nav.uznat') ?></span></a>
            <?php endif; ?>
            <span class="snav-grow" aria-hidden="true"></span>
            <?php if (isset($sections['settings'])): ?><?= $navLink($sections['settings']) ?><?php endif; ?>
        </nav>
    </aside>

    <div class="app-main">
        <header class="shell-top">
            <a class="shell-top__brand" href="/dashboard" aria-label="<?= View::e($brandName) ?>"><img src="<?= View::e(\App\Core\Brand::logoUrl()) ?>" alt=""></a>
            <button type="button" class="shell-search" data-open-search aria-keyshortcuts="Control+K" title="<?= t('search.title') ?> (Ctrl+K)">
                <?= Icon::svg('search') ?><span class="shell-search__t"><?= t('search.placeholder') ?></span><kbd>Ctrl K</kbd>
            </button>
            <?php if ($uznatHref !== ''): ?>
            <a href="<?= View::e($uznatHref) ?>" class="ui-btn shell-uznat" target="_blank" rel="noopener" title="<?= t('nav.uznat') ?>">
                <?= Icon::svg('camera') ?><span class="shell-uznat__t"><?= t('nav.uznat') ?></span>
            </a>
            <?php endif; ?>
            <a href="/cash" class="ui-chip shell-shift <?= $shift !== null ? 'ui-chip--ok' : 'ui-chip--warn' ?>" data-shift="<?= $shift !== null ? 'open' : 'closed' ?>"
               aria-label="<?= View::e($shiftText) ?>" title="<?= View::e($shiftText) ?>"><span class="ui-dot"></span><?= Icon::svg('cash', 'shell-shift__ico') ?><span class="shell-shift__t"><?= View::e($shiftText) ?></span></a>
            <?php // «Скрыть» / «Показать» (F8, этап 7.3): состояние в сеансе (App\Core\Privacy), не в браузере. ?>
            <?php if ($amountsShown): ?>
            <form method="post" action="/privacy/hide" class="shell-hide-form" data-privacy-form>
                <?= Csrf::field() ?>
                <input type="hidden" name="redirect" value="<?= View::e($fullPath) ?>">
                <button type="submit" class="ui-btn shell-hide" data-privacy-toggle data-show-label="<?= View::e(t('shell.show')) ?>" aria-keyshortcuts="F8" title="<?= t('shell.hide') ?> (F8)">
                    <?= Icon::svg('eye-off') ?><span class="shell-hide__t"><?= t('shell.hide') ?></span><kbd>F8</kbd>
                </button>
            </form>
            <?php elseif ($privacyNeedsPin): ?>
            <button type="button" class="ui-btn shell-hide is-hidden" data-privacy-toggle data-pin-open="privacyPin" aria-haspopup="dialog" aria-keyshortcuts="F8" title="<?= t('shell.show') ?> (F8)">
                <?= Icon::svg('eye') ?><span class="shell-hide__t"><?= t('shell.show') ?></span><kbd>F8</kbd>
            </button>
            <?php else: ?>
            <form method="post" action="/privacy/show" class="shell-hide-form" data-privacy-form>
                <?= Csrf::field() ?>
                <input type="hidden" name="redirect" value="<?= View::e($fullPath) ?>">
                <button type="submit" class="ui-btn shell-hide is-hidden" data-privacy-toggle aria-keyshortcuts="F8" title="<?= t('shell.show') ?> (F8)">
                    <?= Icon::svg('eye') ?><span class="shell-hide__t"><?= t('shell.show') ?></span><kbd>F8</kbd>
                </button>
            </form>
            <?php endif; ?>
            <form method="post" action="/settings/theme" class="ui-mode" role="group" aria-label="<?= t('theme.switch') ?>">
                <?= Csrf::field() ?>
                <input type="hidden" name="redirect" value="<?= View::e($fullPath) ?>">
                <button type="submit" name="theme" value="light" aria-pressed="<?= $theme === 'light' ? 'true' : 'false' ?>" aria-label="<?= t('theme.light') ?>" title="<?= t('theme.light') ?>"><?= Icon::svg('sun') ?></button>
                <button type="submit" name="theme" value="dark" aria-pressed="<?= $theme === 'dark' ? 'true' : 'false' ?>" aria-label="<?= t('theme.dark') ?>" title="<?= t('theme.dark') ?>"><?= Icon::svg('moon') ?></button>
            </form>
            <details class="ui-drop ui-drop--right shell-user">
                <summary aria-label="<?= t('shell.user_menu') ?>: <?= View::e($userName) ?><?= $roleLabel ? ', ' . $roleLabel : '' ?>">
                    <span class="shell-user__ava<?= $weakPassword ? ' has-dot' : '' ?>" aria-hidden="true"><?= View::e($initials) ?></span>
                    <span class="shell-user__t"><b class="user-name"><?= View::e($userName) ?></b><?php if ($roleLabel): ?><small class="user-role"><?= $roleLabel ?></small><?php endif; ?></span>
                    <?= Icon::svg('chevron-down', 'ui-drop__chev') ?>
                </summary>
                <div class="ui-drop__menu">
                    <a href="/settings"><?= Icon::svg('user') ?> <?= t('shell.profile') ?></a>
                    <?php if ($weakPassword): ?><a href="/settings" class="shell-user__warn"><?= Icon::svg('alert') ?> <?= t('shell.weak_password') ?></a><?php endif; ?>
                    <?php // Этап 7.15: на телефоне «солнце/луна» уезжает сюда, а у «глаза» в шапке появляется подпись. ?>
                    <form method="post" action="/settings/theme" class="shell-user__mode" role="group" aria-label="<?= t('theme.switch') ?>">
                        <?= Csrf::field() ?>
                        <input type="hidden" name="redirect" value="<?= View::e($fullPath) ?>">
                        <button type="submit" name="theme" value="light"<?= $theme === 'light' ? ' class="is-on" aria-pressed="true"' : ' aria-pressed="false"' ?>><?= Icon::svg('sun') ?> <?= t('theme.light') ?></button>
                        <button type="submit" name="theme" value="dark"<?= $theme === 'dark' ? ' class="is-on" aria-pressed="true"' : ' aria-pressed="false"' ?>><?= Icon::svg('moon') ?> <?= t('theme.dark') ?></button>
                    </form>
                    <div class="shell-user__lang" role="group" aria-label="<?= t('shell.language') ?>">
                        <?php foreach (I18n::AVAILABLE as $code => $label): ?>
                            <form method="post" action="/lang/<?= $code ?>">
                                <?= Csrf::field() ?>
                                <input type="hidden" name="redirect" value="<?= View::e($fullPath) ?>">
                                <button type="submit"<?= I18n::lang() === $code ? ' class="is-on" aria-pressed="true"' : ' aria-pressed="false"' ?> lang="<?= $code ?>"><?= View::e($label) ?></button>
                            </form>
                        <?php endforeach; ?>
                    </div>
                    <?php // Смена пользователя (7.13): сеанс закрывается, экран входа; корзина «Продать» ждёт хозяина в sessionStorage. ?>
                    <form method="post" action="/logout">
                        <?= Csrf::field() ?>
                        <button type="submit" class="switch-user"><?= Icon::svg('swap') ?> <?= t('shell.switch_user') ?></button>
                    </form>
                    <form method="post" action="/logout" class="logout-form">
                        <?= Csrf::field() ?>
                        <button type="submit" class="logout-link" aria-keyshortcuts="Alt+Q"><?= Icon::svg('logout') ?> <?= t('nav.logout') ?> <kbd>Alt Q</kbd></button>
                    </form>
                </div>
            </details>
        </header>

        <main class="main" id="main" tabindex="-1">
            <?php if ($tabs !== []): ?>
                <nav class="ui-tabs c-<?= Nav::color($path) ?> no-print" aria-label="<?= t('nav.section_tabs') ?>">
                    <?php foreach ($tabs as $tab): ?>
                        <a href="<?= View::e($tab['href']) ?>"<?= $tab['current'] ? ' aria-current="page"' : '' ?>><?= Icon::svg($tab['icon']) ?> <?= View::e($tab['label']) ?></a>
                    <?php endforeach; ?>
                </nav>
            <?php endif; ?>
            <?= $content ?>
        </main>
    </div>

    <nav class="phone-bar no-print" aria-label="<?= t('nav.phone_bar') ?>">
        <?php foreach (Nav::PHONE as $key): ?>
            <?php if (!isset($sections[$key])): continue; endif; $s = $sections[$key]; $on = $key === $active; ?>
            <a href="<?= View::e($s['href']) ?>" class="phone-bar__btn phone-bar__btn--<?= $key ?><?= $on ? ' is-on' : '' ?>"<?= $on ? ' aria-current="page"' : '' ?>>
                <span class="phone-bar__ico"><?= Icon::svg($s['icon']) ?></span><span><?= View::e($key === 'clients' ? t('nav.clients') : $s['label']) ?></span>
            </a>
        <?php endforeach; ?>
        <button type="button" class="phone-bar__btn" id="menuToggle" aria-controls="sidebar" aria-expanded="false">
            <span class="phone-bar__ico"><?= Icon::svg('grid') ?></span><span><?= t('nav.more') ?></span>
        </button>
    </nav>
</div>
<?php // Общий поиск (Ctrl+K) — assets/js/search-palette.js; фокус и Escape — dialog.js. ?>
<div class="modal-backdrop search-palette" id="searchPalette" style="display:none;">
    <div class="modal-box">
        <h2 id="searchPaletteTitle" class="sr-only"><?= t('search.title') ?></h2>
        <button type="button" class="modal-close" aria-label="<?= t('common.close') ?>"><?= Icon::svg('x') ?></button>
        <div class="sp-input">
            <?= Icon::svg('search') ?>
            <input type="search" id="spInput" placeholder="<?= t('search.placeholder') ?>" aria-label="<?= t('search.placeholder') ?>"
                   autocomplete="off" role="combobox" aria-autocomplete="list" aria-controls="spResults" aria-expanded="false">
        </div>
        <div id="spResults" class="sp-results" role="listbox" aria-label="<?= t('search.title') ?>"></div>
        <div class="sp-foot"><kbd>↑</kbd><kbd>↓</kbd> <?= t('search.foot_choose') ?> · <kbd>Enter</kbd> <?= t('search.foot_open') ?> · <kbd>Esc</kbd> <?= t('common.close') ?></div>
    </div>
</div>
<?php if ($askDevices): // Заявки показывает device-ask.js; ответ — через fetch, страница не перезагружается. ?>
<section class="dev-ask no-print" id="deviceAsk" role="alertdialog" aria-labelledby="deviceAskTitle" aria-describedby="deviceAskText" data-failed="<?= View::e(t('dev.ask_failed')) ?>" hidden>
    <span class="dev-ask__ico" aria-hidden="true"><?= Icon::svg('mobile') ?></span>
    <div class="dev-ask__t">
        <h2 id="deviceAskTitle"><?= t('dev.ask_title') ?></h2>
        <p><b data-ask-name data-unknown="<?= View::e(t('dev.unknown')) ?>"></b> <small class="rp-muted" data-ask-more data-text="<?= View::e(t('dev.ask_more', ['n' => '{n}'])) ?>" hidden></small></p>
        <p id="deviceAskText"><?= t('dev.ask_text') ?> <span class="dev-code" data-ask-code></span></p>
    </div>
    <div class="dev-ask__acts">
        <button type="button" class="ui-btn ui-btn--primary" data-ask-do="allow"><?= Icon::svg('check') ?> <?= t('dev.allow') ?></button>
        <button type="button" class="ui-btn" data-ask-do="block"><?= Icon::svg('x') ?> <?= t('dev.deny') ?></button>
        <button type="button" class="ui-btn" data-ask-later><?= Icon::svg('clock') ?> <?= t('dev.ask_later') ?></button>
    </div>
</section>
<?php endif; ?>
<?php // Сообщения сервера — уведомлениями в углу (assets/js/ui.js: успех исчезает сам, ошибка — по «×»). ?>
<div class="toast-stack">
    <?php if (!empty($_SESSION['flash_success'])): ?>
        <div class="alert alert-success" role="status"><?= Icon::svg('check') ?> <span><?= htmlspecialchars($_SESSION['flash_success'], ENT_QUOTES, 'UTF-8') ?></span></div>
        <?php unset($_SESSION['flash_success']); ?>
    <?php endif; ?>
    <?php if (!empty($_SESSION['flash_error'])): ?>
        <div class="alert alert-danger" role="alert"><?= Icon::svg('alert') ?> <span><?= htmlspecialchars($_SESSION['flash_error'], ENT_QUOTES, 'UTF-8') ?></span></div>
        <?php unset($_SESSION['flash_error']); ?>
    <?php endif; ?>
</div>
<?= View::data('app-data', [
    // Тексты оверлея веб-камеры (assets/js/webcam-capture.js — статический файл, переводов сам не знает).
    'camera' => [
        'dialog'      => t('common.take_photo'),
        'capture'     => t('camera.capture'),
        'cancel'      => t('common.cancel'),
        'unavailable' => t('camera.unavailable'),
        'denied'      => t('camera.denied'),
    ],
    'ui' => [
        'close'    => t('common.close'),
        'sortHint' => t('ui.sort_hint'),
        'sortBy'   => t('ui.sort_by'),
        'moneyMin' => t('ui.money_min'),
    ],
    'search' => [
        'hint'     => t('search.hint'),
        // «Принять платёж» на главной (этап 7.15): тот же поиск, но только клиенты, и сразу окно платежа.
        'payHint'  => t('search.pay_hint'),
        'payPlaceholder' => t('search.pay_placeholder'),
        'nothing'  => t('search.nothing'),
        'failed'   => t('sales.search_failed'),
        'clients'  => t('nav.clients'),
        'products' => t('nav.products'),
        'sales'    => t('search.receipts'),
        'debt'     => t('search.debt'),
        'stock'    => t('search.stock'),
        'noClient' => t('common.no_client'),
        'currency' => t('common.currency'),
    ],
    'idle' => [
        'timeout' => Auth::idleTimeoutSeconds(),
        'warn'    => t('auth.session_warning'),
        'stay'    => t('auth.session_stay'),
    ],
    // Горячие клавиши каркаса: F2 — «Продать» (если раздел виден).
    'shell' => [
        'sell' => isset($sections['sell']) ? $sections['sell']['href'] : null,
    ],
    // Режим скрытности (этап 7.3): показаны ли суммы и через сколько минут простоя спрятать их самим (0 — никогда).
    'privacy' => [
        'shown'    => $amountsShown,
        'autohide' => \App\Core\Privacy::autoHideMinutes(),
        // Страница с суммами — автоскрытие перезагружает её; на остальных (например, «Продать» с корзиной) только
        // меняет кнопку в шапке, чтобы не потерять то, что сотрудник набирает.
        'zone'     => \App\Core\Privacy::isZone(),
    ],
]) ?>
<script src="/assets/js/app.js"></script>
<script src="/assets/js/ui.js"></script>
<script src="/assets/js/search-palette.js"></script>
<script src="/assets/js/dialog.js"></script>
<?php if ($askDevices): ?><script src="/assets/js/device-ask.js"></script><?php endif; ?>
</body>
</html>
