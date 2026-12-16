<?php

declare(strict_types=1);

/**
 * Значок и название магазина для Windows (этап 7.10b): пишет <данные>\brand\shop.ico и brand.json
 * по текущим настройкам (App\Services\BrandIcon::sync()).
 *
 *     php scripts/brand_sync.php
 *
 * Зовёт лаунчер (installer/launcher/launch.ps1) при каждом запуске, сразу после scripts/setup.php: так
 * brand-файлы появляются и у установок, где название и логотип задали ещё до 7.10 (тогда программа их не писала),
 * и остаются верными после восстановления базы из копии. Отпечаток в brand.json при том же названии и логотипе
 * не меняется — ярлыки лаунчер пересоздаёт, только когда он изменился.
 * Код выхода: 0 — записано, 2 — не удалось (причина — в storage/logs/app.log; программа работает и без значка).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Только из командной строки.\n");
}

require dirname(__DIR__) . '/app/autoload.php';
require dirname(__DIR__) . '/app/helpers.php';

use App\Core\Paths;
use App\Services\BrandIcon;

$data = BrandIcon::sync();
if ($data === null) {
    fwrite(STDERR, "brand: не удалось записать файлы в " . Paths::brand() . " (см. app.log)\n");
    exit(2);
}
echo 'brand: ' . Paths::brand() . ' custom=' . ($data['custom'] ? '1' : '0')
    . ' fingerprint=' . $data['fingerprint'] . ' shortcuts=' . ($data['shortcuts'] ? '1' : '0') . "\n";
exit(0);
