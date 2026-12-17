<?php

declare(strict_types=1);

/**
 * Тестовый «снимок с телефона» для проверки сжатия фото (этап 7.6): JPEG 4000×3000 качества 95 с блоком EXIF —
 * флаг поворота 6 («лёжа», как сохраняют телефоны), описание и координаты GPS (строка QARZ-GPS-40.3834N-71.7870E,
 * её не должно быть в сохранённом файле). Картинка — плавные градиенты, круги и полосы, похоже на фото по весу.
 *
 *   docker compose exec -T app php tests/make_test_photo.php > photo.jpg
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

$w = 4000;
$h = 3000;
$img = imagecreatetruecolor($w, $h);
for ($y = 0; $y < $h; $y += 4) {
    $c = imagecolorallocate($img, (int) (60 + 150 * $y / $h), (int) (90 + 80 * sin($y / 300)), (int) (200 - 120 * $y / $h));
    imagefilledrectangle($img, 0, $y, $w, $y + 3, $c);
}
mt_srand(76);
for ($k = 0; $k < 160; $k++) {
    $c = imagecolorallocatealpha($img, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255), mt_rand(30, 90));
    imagefilledellipse($img, mt_rand(0, $w), mt_rand(0, $h), mt_rand(60, 700), mt_rand(60, 700), $c);
}
for ($k = 0; $k < 40; $k++) {
    imagesetthickness($img, mt_rand(2, 12));
    imageline($img, mt_rand(0, $w), mt_rand(0, $h), mt_rand(0, $w), mt_rand(0, $h), imagecolorallocate($img, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255)));
}
ob_start();
imagejpeg($img, null, 95);
$jpeg = (string) ob_get_clean();

// EXIF (TIFF, порядок байтов II): IFD0 — Orientation = 6, ImageDescription, указатель на GPS IFD; GPS IFD — версия
// и ссылка «N». Строка с «координатами» лежит в описании — её легко найти поиском по байтам.
$desc = "QARZ-GPS-40.3834N-71.7870E\0";
$entries0 = 3;
$ifd0 = 8;
$ifd0Size = 2 + $entries0 * 12 + 4;
$descOff = $ifd0 + $ifd0Size;
$gpsOff = $descOff + strlen($desc);
$entry = static fn (int $tag, int $type, int $count, string $value): string => pack('vvV', $tag, $type, $count) . str_pad($value, 4, "\0");
$tiff = 'II' . pack('v', 42) . pack('V', $ifd0)
    . pack('v', $entries0)
    . $entry(0x0112, 3, 1, pack('v', 6))
    . $entry(0x010E, 2, strlen($desc), pack('V', $descOff))
    . $entry(0x8825, 4, 1, pack('V', $gpsOff))
    . pack('V', 0)
    . $desc
    . pack('v', 2)
    . $entry(0x0000, 1, 4, "\x02\x03\x00\x00")
    . $entry(0x0001, 2, 2, "N\0")
    . pack('V', 0);
$app1 = "Exif\0\0" . $tiff;
$segment = "\xFF\xE1" . pack('n', strlen($app1) + 2) . $app1;
// После SOI (FFD8) — сразу наш APP1.
echo substr($jpeg, 0, 2) . $segment . substr($jpeg, 2);
