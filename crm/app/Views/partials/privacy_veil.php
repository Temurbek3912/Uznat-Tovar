<?php
// Панель «Суммы и долги скрыты» (этап 7.3) вместо списков с суммами и именами на страницах-«зонах»: касса, отчёты,
// «Клиенты и долги». Сами данные в HTML не попадают — страница после неё дальше не выводится.
use App\Core\Icon;
?>
<section class="ui-veil" aria-labelledby="veilTitle">
    <span class="ui-veil__ico"><?= Icon::svg('eye-off') ?></span>
    <h2 id="veilTitle"><?= t('privacy.veil_title') ?></h2>
    <p><?= t('privacy.veil_text') ?></p>
    <?php require __DIR__ . '/privacy_show_button.php'; ?>
</section>
