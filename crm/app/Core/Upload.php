<?php

namespace App\Core;

/**
 * Безопасная загрузка изображений.
 * - Тип файла проверяется по содержимому (getimagesize), а не по расширению —
 *   расширение легко подделать, реальные байты файла подделать нельзя.
 * - Имя файла всегда генерируется заново (случайное) — не берётся из исходного
 *   имени файла пользователя, чтобы нельзя было подсунуть путь вида "../../".
 *
 * Правила сжатия фото (этап 7.6, одни для товаров, категорий и клиентов):
 * - длинная сторона не больше MAX_SIDE раздела (товары 1600 px, клиенты 1280, категории 1000);
 * - WebP качество 82, если в PHP есть imagewebp, иначе JPEG 85 (PNG без WebP — JPEG на белом фоне);
 * - поворот по флагу EXIF (читаем сами, расширение exif не нужно) и сохранение БЕЗ метаданных: GD перерисовывает
 *   только пиксели, поэтому координаты GPS, модель телефона и прочее из EXIF/XMP в файл не попадают;
 * - рядом маленькая копия `имя_t.расш` (длинная сторона 320 px) — для списков и плиток (Upload::thumbUrl);
 * - файл уже маленький (JPEG/WebP, сторона в пределах, ≤ 300 КБ, без EXIF/XMP) — сохраняется как есть, без
 *   повторного пережатия (каждое пережатие с потерями чуть портит картинку).
 * «Без потери качества» = на экране не отличить: снимок телефона 4–8 МБ → 150–300 КБ.
 */
class Upload
{
    private const ALLOWED = [
        IMAGETYPE_JPEG => 'jpg',
        IMAGETYPE_PNG  => 'png',
        IMAGETYPE_WEBP => 'webp',
    ];
    private const MAX_BYTES = 8 * 1024 * 1024; // 8 МБ — телефоны снимают крупно, уменьшаем уже после загрузки
    /** Длинная сторона после обработки, px — по разделу; остальные разделы — DEFAULT_SIDE. */
    public const MAX_SIDE = ['products' => 1600, 'clients' => 1280, 'categories' => 1000];
    private const DEFAULT_SIDE = 1600;
    public const THUMB_SIDE = 320;
    private const JPEG_QUALITY = 85;
    private const WEBP_QUALITY = 82;
    /** Файл не больше этого (и без метаданных, в пределах стороны) не пережимается повторно. */
    private const KEEP_BYTES = 300 * 1024;

    /**
     * @return array{0: bool, 1: string} [успех, путь_для_сохранения_в_БД_или_текст_ошибки]
     */
    public static function image(array $file, string $subdir): array
    {
        if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
            return [true, '']; // фото необязательно
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            return [false, I18n::t('upload.error')];
        }
        if ($file['size'] > self::MAX_BYTES) {
            return [false, I18n::t('upload.too_big')];
        }

        $info = @getimagesize($file['tmp_name']);
        if ($info === false || !isset(self::ALLOWED[$info[2]])) {
            return [false, I18n::t('upload.bad_type')];
        }

        $sourceType = $info[2];
        $maxSide = self::MAX_SIDE[$subdir] ?? self::DEFAULT_SIDE;
        $destDir = self::dirFor($subdir);
        if (!is_dir($destDir)) {
            mkdir($destDir, 0755, true);
        }
        $base = bin2hex(random_bytes(12));

        $gd = function_exists('imagecreatetruecolor');
        $keep = !$gd || self::canKeepAsIs($file['tmp_name'], $info, $maxSide, (int) $file['size']);
        $outputType = $keep ? $sourceType : (function_exists('imagewebp') ? IMAGETYPE_WEBP : IMAGETYPE_JPEG);
        $filename = $base . '.' . self::ALLOWED[$outputType];
        $destPath = $destDir . '/' . $filename;

        $saved = false;
        if (!$keep) {
            $saved = self::optimizeAndSave($file['tmp_name'], $destPath, $sourceType, $outputType, $maxSide);
            if (!$saved) {
                // GD не справился — сохраняем исходный файл без обработки (как было до этапа 7.6).
                $filename = $base . '.' . self::ALLOWED[$sourceType];
                $destPath = $destDir . '/' . $filename;
            }
        }
        if (!$saved && !self::moveFile($file['tmp_name'], $destPath)) {
            return [false, I18n::t('upload.save_failed')];
        }
        if ($gd) {
            self::makeThumb($destPath, self::thumbPath($destPath));
        }

        // Адрес в базе прежний (/uploads/clients/…): фото клиента отдаёт маршрут с проверкой входа
        // (ClientController::photo), а не веб-сервер, поэтому старые записи и резервные копии работают как раньше.
        return [true, '/uploads/' . $subdir . '/' . $filename];
    }

    /**
     * Адрес маленькой копии (320 px) для списков и плиток; если её нет (старые фото, демо) — сам адрес фото.
     * Для фото клиентов копия отдаётся тем же маршрутом с проверкой входа, что и само фото.
     */
    public static function thumbUrl(?string $url): string
    {
        $url = (string) $url;
        if (!preg_match('#^/uploads/([a-z]+)/([A-Za-z0-9_]{1,64})\.(jpg|jpeg|png|webp)$#', $url, $m)) {
            return $url;
        }
        $thumb = $m[2] . '_t.' . $m[3];
        return is_file(self::dirFor($m[1]) . '/' . $thumb) ? '/uploads/' . $m[1] . '/' . $thumb : $url;
    }

    /** `…/abc.webp` → `…/abc_t.webp`. */
    public static function thumbPath(string $path): string
    {
        return (string) preg_replace('/\.(jpg|jpeg|png|webp)$/', '_t.$1', $path);
    }

    /**
     * Удаляет файл фото и его маленькую копию по адресу из базы (/uploads/{раздел}/{имя}); чужие адреса не трогает.
     */
    public static function deleteByUrl(?string $url): void
    {
        if (!preg_match('#^/uploads/([a-z]+)/([A-Za-z0-9_]{1,64}\.(jpg|jpeg|png|webp))$#', (string) $url, $m)) {
            return;
        }
        $path = $m[1] === 'clients' ? self::clientPhotoPath($m[2]) : self::dirFor($m[1]) . '/' . $m[2];
        if ($path !== null && is_file($path)) {
            @unlink($path);
            $thumb = self::thumbPath($path);
            if (is_file($thumb)) {
                @unlink($thumb);
            }
        }
    }

    /**
     * Логотип магазина (этап 6). Строже, чем фото: до 2 МБ, PNG/JPEG/WebP/GIF по СОДЕРЖИМОМУ, не больше 4000×4000.
     * Файл ВСЕГДА перерисовывается через GD в чистый PNG (длинная сторона до 512 px, прозрачность сохраняется), поэтому
     * в папку попадают только пиксели — без метаданных, «склеенных» скриптов и прочего, что было в исходном файле.
     * SVG не принимается сознательно: это не картинка, а документ со скриптами и внешними ссылками, надёжно его
     * очистить без сторонней библиотеки нельзя — а PNG с прозрачностью даёт тот же вид.
     *
     * @return array{0: bool, 1: string} [успех, адрес /uploads/brand/… или текст ошибки]
     */
    public static function logo(array $file): array
    {
        if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
            return [false, I18n::t('upload.error')];
        }
        if ($file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file((string) $file['tmp_name']) && PHP_SAPI !== 'cli') {
            return [false, I18n::t('upload.error')];
        }
        if ((int) $file['size'] > self::LOGO_MAX_BYTES || (int) @filesize($file['tmp_name']) > self::LOGO_MAX_BYTES) {
            return [false, I18n::t('upload.logo_too_big')];
        }
        $info = @getimagesize($file['tmp_name']);
        $types = [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP, IMAGETYPE_GIF];
        if ($info === false || !in_array($info[2], $types, true)) {
            return [false, I18n::t('upload.logo_bad_type')];
        }
        [$w, $h] = $info;
        if ($w < 16 || $h < 16 || $w > 4000 || $h > 4000) {
            return [false, I18n::t('upload.logo_bad_size')];
        }
        if (!function_exists('imagecreatetruecolor') || !function_exists('imagepng')) {
            return [false, I18n::t('upload.logo_no_gd')];
        }

        $src = match ($info[2]) {
            IMAGETYPE_PNG  => @imagecreatefrompng($file['tmp_name']),
            IMAGETYPE_JPEG => @imagecreatefromjpeg($file['tmp_name']),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file['tmp_name']) : false,
            IMAGETYPE_GIF  => @imagecreatefromgif($file['tmp_name']),
            default => false,
        };
        if (!$src) {
            return [false, I18n::t('upload.logo_bad_type')];
        }
        $scale = min(1.0, self::LOGO_MAX_SIDE / max($w, $h));
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        $out = imagecreatetruecolor($nw, $nh);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefilledrectangle($out, 0, 0, $nw, $nh, imagecolorallocatealpha($out, 0, 0, 0, 127));
        imagecopyresampled($out, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagedestroy($src);

        $dir = Paths::uploads() . '/brand';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            imagedestroy($out);
            return [false, I18n::t('upload.save_failed')];
        }
        $name = 'logo_' . bin2hex(random_bytes(10)) . '.png';
        $ok = imagepng($out, $dir . '/' . $name, 6);
        imagedestroy($out);
        if (!$ok) {
            return [false, I18n::t('upload.save_failed')];
        }
        return [true, '/uploads/brand/' . $name];
    }

    private const LOGO_MAX_BYTES = 2 * 1024 * 1024;
    private const LOGO_MAX_SIDE = 512;

    /**
     * Папка для файлов раздела. Фото клиентов (там бывают снимки паспортов) лежат вне public/ — в
     * storage/uploads/clients, их по прямой ссылке не открыть. Фото товаров остаются публичными.
     */
    public static function dirFor(string $subdir): string
    {
        return $subdir === 'clients'
            ? Paths::storage() . '/uploads/clients'
            : Paths::uploads() . '/' . $subdir;
    }

    /** Старая публичная папка фото клиентов (до этапа 5.5) — файлы оттуда переносятся в dirFor('clients'). */
    public static function legacyClientDir(): string
    {
        return Paths::uploads() . '/clients';
    }

    /** Имя файла фото, как его создаёт image(): буквы, цифры, «_», расширение картинки. Иначе — null. */
    public static function safeName(string $name): ?string
    {
        return preg_match('/^[A-Za-z0-9_]{1,64}\.(jpg|jpeg|png|webp)$/', $name) ? $name : null;
    }

    /**
     * Путь к фото клиента на диске; если файл ещё в старой публичной папке — сначала переносит его.
     * null — нет такого файла.
     */
    public static function clientPhotoPath(string $name): ?string
    {
        if (self::safeName($name) === null) {
            return null;
        }
        $path = self::dirFor('clients') . '/' . $name;
        if (is_file($path)) {
            return $path;
        }
        $legacy = self::legacyClientDir() . '/' . $name;
        if (is_file($legacy)) {
            self::moveLegacyFile($legacy, $path);
            return is_file($path) ? $path : $legacy;
        }
        return null;
    }

    /**
     * Переносит все фото клиентов из public/uploads/clients в storage/uploads/clients (запускается из
     * scripts/migrate.php и scripts/setup.php при каждом старте; повторный запуск ничего не делает).
     * @return int сколько файлов перенесено
     */
    public static function migrateLegacyClientPhotos(): int
    {
        $legacyDir = self::legacyClientDir();
        if (!is_dir($legacyDir)) {
            return 0;
        }
        $moved = 0;
        foreach (scandir($legacyDir) ?: [] as $name) {
            if (self::safeName($name) === null || !is_file($legacyDir . '/' . $name)) {
                continue;
            }
            if (self::moveLegacyFile($legacyDir . '/' . $name, self::dirFor('clients') . '/' . $name)) {
                $moved++;
            }
        }
        return $moved;
    }

    private static function moveLegacyFile(string $from, string $to): bool
    {
        $dir = dirname($to);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
        if (is_file($to)) {
            // Уже перенесён (например, копия осталась после ручного восстановления) — убираем публичный дубль.
            return @unlink($from);
        }
        if (@rename($from, $to)) {
            return true;
        }
        // rename между дисками/томами может не сработать — копируем и удаляем исходник.
        if (@copy($from, $to)) {
            @unlink($from);
            return true;
        }
        return false;
    }

    /** Загруженный файл → папка. В командной строке (тесты) файл не «загружен» браузером — тогда копия. */
    private static function moveFile(string $tmp, string $dest): bool
    {
        if (is_uploaded_file($tmp)) {
            return move_uploaded_file($tmp, $dest);
        }
        return PHP_SAPI === 'cli' && @copy($tmp, $dest);
    }

    /** Уже маленький JPEG/WebP без метаданных — пережимать незачем. */
    private static function canKeepAsIs(string $path, array $info, int $maxSide, int $size): bool
    {
        if (!in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_WEBP], true) || max($info[0], $info[1]) > $maxSide) {
            return false;
        }
        $bytes = filesize($path);
        if ($bytes === false || $bytes > self::KEEP_BYTES || $size > self::KEEP_BYTES) {
            return false;
        }
        $data = (string) file_get_contents($path);
        return !self::hasMetadata($data, $info[2]);
    }

    /**
     * Есть ли в файле EXIF/XMP/IPTC (там бывают координаты GPS, модель телефона, имя автора).
     * JPEG — сегменты APP1 (EXIF, XMP) и APP13 (IPTC) до начала данных; WebP — блоки EXIF и XMP.
     * Публичный — для проверки в тестах (сохранённое фото должно быть без метаданных).
     */
    public static function hasMetadata(string $data, int $type): bool
    {
        if ($type === IMAGETYPE_JPEG) {
            $len = strlen($data);
            $i = 2;
            while ($i + 4 <= $len && $data[$i] === "\xFF") {
                $marker = ord($data[$i + 1]);
                if ($marker === 0xD9 || $marker === 0xDA) {
                    break; // конец файла или начало данных — дальше метаданных нет
                }
                if ($marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7)) {
                    $i += 2;
                    continue;
                }
                $segLen = (ord($data[$i + 2]) << 8) | ord($data[$i + 3]);
                if ($marker === 0xE1 || $marker === 0xED) {
                    return true;
                }
                $i += 2 + $segLen;
            }
            return false;
        }
        if ($type === IMAGETYPE_WEBP) {
            $len = strlen($data);
            $i = 12;
            while ($i + 8 <= $len) {
                $id = substr($data, $i, 4);
                if ($id === 'EXIF' || $id === 'XMP ') {
                    return true;
                }
                $chunk = unpack('V', substr($data, $i + 4, 4))[1];
                $i += 8 + $chunk + ($chunk & 1);
            }
            return false;
        }
        return false;
    }

    /** @return bool true, если файл записан на диск через GD (уменьшен, повёрнут, без метаданных) */
    private static function optimizeAndSave(string $tmpPath, string $destPath, int $sourceType, int $outputType, int $maxSide): bool
    {
        try {
            $src = self::load($tmpPath, $sourceType);
            if (!$src) {
                return false;
            }
            // Сначала уменьшаем, потом поворачиваем: поворот снимка 12 Мп целиком занял бы ещё ~50 МБ памяти.
            $src = self::fit($src, $maxSide, $outputType, $sourceType === IMAGETYPE_PNG && $outputType === IMAGETYPE_JPEG);
            if ($sourceType === IMAGETYPE_JPEG) {
                $src = self::applyOrientation($src, self::jpegOrientation((string) file_get_contents($tmpPath)));
            }
            $ok = self::encode($src, $destPath, $outputType);
            imagedestroy($src);
            return $ok;
        } catch (\Throwable $e) {
            AppLog::write('Photo optimize failed: ' . $e->getMessage());
            return false;
        }
    }

    /** Маленькая копия рядом с фото (320 px по длинной стороне, тот же формат). Фото уже не больше 320 — копия не нужна. */
    private static function makeThumb(string $path, string $thumbPath): void
    {
        try {
            $info = @getimagesize($path);
            if ($info === false || max($info[0], $info[1]) <= self::THUMB_SIDE) {
                return;
            }
            $img = self::load($path, $info[2]);
            if (!$img) {
                return;
            }
            // Сохранённое фото уже без EXIF и повёрнуто как надо — копия просто уменьшается.
            $img = self::fit($img, self::THUMB_SIDE, $info[2]);
            self::encode($img, $thumbPath, $info[2]);
            imagedestroy($img);
        } catch (\Throwable $e) {
            AppLog::write('Photo thumb failed: ' . $e->getMessage());
        }
    }

    private static function load(string $path, int $type)
    {
        return match ($type) {
            IMAGETYPE_JPEG => function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($path) : false,
            IMAGETYPE_PNG  => function_exists('imagecreatefrompng') ? @imagecreatefrompng($path) : false,
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            default => false,
        };
    }

    /**
     * Уменьшает до $maxSide по длинной стороне. $flatten — PNG в JPEG: прозрачное кладётся на белый (иначе станет
     * чёрным). Палитровые картинки переводятся в полноцветные (WebP палитру не принимает).
     */
    private static function fit($src, int $maxSide, int $outputType, bool $flatten = false)
    {
        $width = imagesx($src);
        $height = imagesy($src);
        $scale = min(1.0, $maxSide / max($width, $height));
        $alpha = $outputType === IMAGETYPE_PNG || $outputType === IMAGETYPE_WEBP;
        if ($scale >= 1.0 && imageistruecolor($src) && !$flatten) {
            if ($alpha) {
                imagesavealpha($src, true);
            }
            return $src;
        }
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));
        $out = imagecreatetruecolor($newWidth, $newHeight);
        if ($alpha) {
            imagealphablending($out, false);
            imagesavealpha($out, true);
            imagefilledrectangle($out, 0, 0, $newWidth, $newHeight, imagecolorallocatealpha($out, 0, 0, 0, 127));
        } else {
            imagefilledrectangle($out, 0, 0, $newWidth, $newHeight, imagecolorallocate($out, 255, 255, 255));
            imagealphablending($out, true);
        }
        imagecopyresampled($out, $src, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        imagedestroy($src);
        return $out;
    }

    private static function encode($img, string $path, int $type): bool
    {
        return (bool) match ($type) {
            IMAGETYPE_JPEG => imagejpeg($img, $path, self::JPEG_QUALITY),
            IMAGETYPE_PNG  => imagepng($img, $path, 6),
            IMAGETYPE_WEBP => function_exists('imagewebp') ? imagewebp($img, $path, self::WEBP_QUALITY) : false,
            default => false,
        };
    }

    /**
     * Флаг поворота из EXIF JPEG (тег 0x0112), 1 — не повёрнут. Читаем сами: расширения exif в PHP может не быть
     * (в Docker его нет), а телефоны почти всегда сохраняют кадр «лёжа» с этим флагом.
     */
    public static function jpegOrientation(string $data): int
    {
        $len = strlen($data);
        $i = 2;
        while ($i + 4 <= $len && $data[$i] === "\xFF") {
            $marker = ord($data[$i + 1]);
            if ($marker === 0xD9 || $marker === 0xDA) {
                break;
            }
            $segLen = (ord($data[$i + 2]) << 8) | ord($data[$i + 3]);
            if ($marker === 0xE1 && substr($data, $i + 4, 6) === "Exif\0\0") {
                $tiff = substr($data, $i + 10, $segLen - 8);
                $le = substr($tiff, 0, 2) === 'II';
                $u16 = static fn (int $o): int => strlen($tiff) >= $o + 2 ? unpack($le ? 'v' : 'n', substr($tiff, $o, 2))[1] : 0;
                $u32 = static fn (int $o): int => strlen($tiff) >= $o + 4 ? unpack($le ? 'V' : 'N', substr($tiff, $o, 4))[1] : 0;
                $ifd = $u32(4);
                $count = $u16($ifd);
                for ($k = 0; $k < $count && $k < 200; $k++) {
                    $entry = $ifd + 2 + $k * 12;
                    if ($u16($entry) === 0x0112) {
                        $v = $u16($entry + 8);
                        return $v >= 1 && $v <= 8 ? $v : 1;
                    }
                }
                return 1;
            }
            $i += 2 + $segLen;
        }
        return 1;
    }

    /** Разворачивает изображение по флагу EXIF (3 — на 180°, 6 — на 90° по часовой, 8 — против; зеркальные — тоже). */
    private static function applyOrientation($image, int $orientation)
    {
        if ($orientation <= 1) {
            return $image;
        }
        if (in_array($orientation, [2, 4, 5, 7], true) && function_exists('imageflip')) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($orientation) {
            3, 4 => 180,
            5, 6 => -90,
            7, 8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);
        if ($rotated === false) {
            return $image;
        }
        imagedestroy($image);
        return $rotated;
    }
}
