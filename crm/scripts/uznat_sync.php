<?php

declare(strict_types=1);

/**
 * Выгрузить все товары CRM в «Узнать товар» (то же, что «Настройки → Копии данных → Выгрузить все товары»).
 *
 *     php scripts/uznat_sync.php            все товары всех филиалов
 *     php scripts/uznat_sync.php --branch=2 только филиал 2
 *
 * Нужен один раз — для товаров, которые были в CRM до включения связки; дальше товары уходят сами при сохранении.
 * Повторный запуск безопасен: уже выгруженные товары только обновляются (фото повторно не добавляются).
 * Код выхода: 0 — всё выгружено, 1 — были ошибки, 2 — связка не настроена (UZNAT_URL / UZNAT_TOKEN).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Только из командной строки.\n");
}

require dirname(__DIR__) . '/app/autoload.php';
require dirname(__DIR__) . '/app/helpers.php';

use App\Core\Database;
use App\Services\Uznat;

if (!Uznat::enabled()) {
    fwrite(STDERR, "Связка не настроена: задайте UZNAT_URL и UZNAT_TOKEN (не короче " . Uznat::MIN_TOKEN . " символов) или config['uznat'].\n");
    exit(2);
}
$branch = null;
foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--branch=(\d+)$/', $arg, $m)) {
        $branch = (int) $m[1];
    }
}
$sum = Uznat::pushAll(Database::connection(), $branch);
printf("Отправлено: %d. Новых: %d, обновлено: %d, без фото пропущено: %d, ошибок: %d.\n",
    $sum['sent'], $sum['queued'], $sum['updated'], $sum['skipped'], $sum['failed']);
foreach ($sum['errors'] as $line) {
    fwrite(STDERR, "  - {$line}\n");
}
exit($sum['failed'] ? 1 : 0);
