<?php
/** Сообщения сервера на печатных страницах (без общего макета): не печатаются. */
use App\Core\Icon;
use App\Core\View;
?>
<?php if (!empty($_SESSION['flash_success'])): ?>
    <div class="alert alert-success no-print" role="status"><?= Icon::svg('check') ?> <span><?= View::e($_SESSION['flash_success']) ?></span></div>
    <?php unset($_SESSION['flash_success']); ?>
<?php endif; ?>
<?php if (!empty($_SESSION['flash_error'])): ?>
    <div class="alert alert-danger no-print" role="alert"><?= Icon::svg('alert') ?> <span><?= View::e($_SESSION['flash_error']) ?></span></div>
    <?php unset($_SESSION['flash_error']); ?>
<?php endif; ?>
