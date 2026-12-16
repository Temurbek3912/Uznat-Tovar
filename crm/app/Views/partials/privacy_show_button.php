<?php
// Кнопка «Показать F8» на панели «Суммы и долги скрыты» (этап 7.3) — то же, что кнопка-глаз в шапке.
use App\Core\Csrf;
use App\Core\Icon;
use App\Core\Privacy;
use App\Core\View;
?>
<?php if (Privacy::needsPin()): ?>
    <button type="button" class="ui-btn ui-btn--dark" data-pin-open="privacyPin" aria-haspopup="dialog"><?= Icon::svg('eye') ?> <?= t('shell.show') ?> <kbd>F8</kbd></button>
<?php else: ?>
    <form method="post" action="/privacy/show">
        <?= Csrf::field() ?>
        <input type="hidden" name="redirect" value="<?= View::e($_SERVER['REQUEST_URI'] ?? '/dashboard') ?>">
        <button type="submit" class="ui-btn ui-btn--dark" data-privacy-show><?= Icon::svg('eye') ?> <?= t('shell.show') ?> <kbd>F8</kbd></button>
    </form>
<?php endif; ?>
