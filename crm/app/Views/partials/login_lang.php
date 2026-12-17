<?php
/** Язык RU / UZ на экранах без входа: вход (шаг сохраняется) и мастер первого запуска. */
use App\Core\Csrf;
use App\Core\I18n;
use App\Core\View;
/** @var string $langBack куда вернуться после выбора языка */
?>
<div class="login-lang-switch" role="group" aria-label="<?= t('shell.language') ?>">
    <?php foreach (I18n::AVAILABLE as $code => $label): ?>
        <?php $on = I18n::lang() === $code; ?>
        <form method="post" action="/lang/<?= $code ?>">
            <?= Csrf::field() ?>
            <input type="hidden" name="redirect" value="<?= View::e($langBack) ?>">
            <button type="submit" class="<?= $on ? 'active' : '' ?>" aria-pressed="<?= $on ? 'true' : 'false' ?>" lang="<?= $code ?>" aria-label="<?= View::e($label) ?>" title="<?= View::e($label) ?>"><?= strtoupper($code) ?></button>
        </form>
    <?php endforeach; ?>
</div>
