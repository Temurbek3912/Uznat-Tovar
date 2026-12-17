<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\AppLog;
use App\Core\Brand;
use App\Core\Paths;
use App\Core\Settings;

/**
 * Значок магазина для Windows (этап 7.10).
 *
 * При сохранении «Магазин и логотип» (и в мастере первого запуска) программа пишет в папку `brand`
 * (Paths::brand(): в desktop-версии — <папка данных>\brand):
 *   shop.ico    — значок из логотипа (или квадрат с инициалами), кадры 16/24/32/48/64/256 в PNG (Windows Vista+);
 *   brand.json  — название, отпечаток (меняется, когда меняется название или картинка), обновлять ли ярлыки.
 * Лаунчер (installer/launcher/launch.ps1) читает их при каждом запуске: трей, окно «Запускаем…», ярлыки.
 * Пока название и логотип не заданы — brand.json с "custom": false и без shop.ico: лаунчер оставляет значок программы.
 * Тот же упаковщик ICO собирает значок программы при сборке установщика (installer/tools/make_icon.php).
 */
final class BrandIcon
{
    public const SIZES = [16, 24, 32, 48, 64, 256];
    public const ICO = 'shop.ico';
    public const JSON = 'brand.json';
    /** Меняется, если поменяется способ рисования значка: ярлыки пересоздадутся и у старых установок. */
    public const VERSION = 1;
    public const SETTING_SHORTCUTS = 'brand_shortcuts';

    /** Обновлять ли ярлыки на рабочем столе и в «Пуске» (выключатель в «Магазин и логотип», по умолчанию — да). */
    public static function shortcutsEnabled(): bool
    {
        return (string) Settings::get(self::SETTING_SHORTCUTS, '1') !== '0';
    }

    /**
     * Записать shop.ico и brand.json по текущим настройкам. Не бросает исключений: сбой записи не должен мешать
     * сохранению настроек (значок в Windows — не деньги), он уходит в журнал. Возвращает данные brand.json или null.
     */
    public static function sync(): ?array
    {
        try {
            return self::write(Paths::brand());
        } catch (\Throwable $e) {
            AppLog::write('BrandIcon: ' . $e->getMessage());
            return null;
        }
    }

    public static function write(string $dir): array
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('cannot create ' . $dir);
        }
        Brand::reset();
        $name = Brand::name();
        $logo = Brand::customLogo();
        $custom = $logo !== null || Brand::hasCustomName();
        $ico = $dir . '/' . self::ICO;

        $source = '';
        if ($custom) {
            $file = $logo !== null ? self::logoFile($logo) : null;
            $bytes = self::ico(self::frames($file, Brand::initials()));
            $source = $file !== null ? 'logo:' . sha1_file($file) : 'initials:' . Brand::initials();
            self::atomicWrite($ico, $bytes);
        } elseif (is_file($ico)) {
            @unlink($ico);
        }

        $data = [
            'version'     => self::VERSION,
            'custom'      => $custom,
            'name'        => $name,
            // Имя ярлыка — без символов, которые Windows не разрешает в именах файлов.
            'shortcut'    => self::shortcutName($name),
            'icon'        => $custom ? self::ICO : '',
            'fingerprint' => substr(sha1(self::VERSION . "\n" . $name . "\n" . $source), 0, 16),
            'shortcuts'   => self::shortcutsEnabled(),
            'updated_at'  => date('c'),
        ];
        self::atomicWrite($dir . '/' . self::JSON, (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
        return $data;
    }

    /** Имя ярлыка Windows из названия: без \ / : * ? " < > |, без точек и пробелов по краям, не длиннее 60. */
    public static function shortcutName(string $name): string
    {
        $clean = (string) preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', ' ', $name);
        $clean = trim((string) preg_replace('/\s+/u', ' ', $clean), " .\t");
        $clean = mb_substr($clean, 0, 60);
        $clean = trim($clean, " .");
        // Зарезервированные имена устройств Windows.
        if ($clean === '' || preg_match('/^(con|prn|aux|nul|com\d|lpt\d)$/i', $clean)) {
            return Brand::DEFAULT_NAME;
        }
        return $clean;
    }

    /** Файл логотипа на диске по адресу из настроек (/uploads/brand/… или /assets/img/…). */
    private static function logoFile(string $url): ?string
    {
        $file = str_starts_with($url, '/uploads/brand/')
            ? Paths::uploads() . '/brand/' . basename($url)
            : Paths::root() . '/public' . $url;
        return is_file($file) ? $file : null;
    }

    /**
     * PNG-кадры значка: логотип вписан в квадрат с прозрачными полями (не обрезается), без логотипа — квадрат
     * с инициалами. @return string[] PNG по SIZES
     */
    public static function frames(?string $logoFile, string $initials): array
    {
        if (!function_exists('imagecreatetruecolor')) {
            throw new \RuntimeException('GD is required');
        }
        $big = $logoFile !== null ? self::logoSquare($logoFile) : null;
        if ($big === null) {
            $big = self::initialsSquare($initials, 512);
        }
        $out = [];
        foreach (self::SIZES as $size) {
            $im = self::canvas($size);
            imagecopyresampled($im, $big, 0, 0, 0, 0, $size, $size, imagesx($big), imagesy($big));
            ob_start();
            imagepng($im, null, 9);
            $out[] = (string) ob_get_clean();
            imagedestroy($im);
        }
        imagedestroy($big);
        return $out;
    }

    /** Собрать ICO из PNG-кадров (размеры берутся из самих кадров). */
    public static function ico(array $pngFrames): string
    {
        $head = pack('vvv', 0, 1, count($pngFrames));
        $dir = '';
        $body = '';
        $offset = 6 + 16 * count($pngFrames);
        foreach ($pngFrames as $png) {
            $info = getimagesizefromstring($png);
            if ($info === false || $info[2] !== IMAGETYPE_PNG) {
                throw new \InvalidArgumentException('ICO frame must be PNG');
            }
            $w = $info[0] >= 256 ? 0 : $info[0];
            $h = $info[1] >= 256 ? 0 : $info[1];
            $dir .= pack('CCCCvvVV', $w, $h, 0, 0, 1, 32, strlen($png), $offset);
            $offset += strlen($png);
            $body .= $png;
        }
        return $head . $dir . $body;
    }

    /**
     * Разобрать ICO (для проверок): список кадров [w, h, png-байты] или null, если файл не ICO из PNG-кадров.
     * @return array<int,array{0:int,1:int,2:string}>|null
     */
    public static function parse(string $bytes): ?array
    {
        if (strlen($bytes) < 6) {
            return null;
        }
        $h = unpack('vreserved/vtype/vcount', substr($bytes, 0, 6));
        if ($h['reserved'] !== 0 || $h['type'] !== 1 || $h['count'] < 1 || strlen($bytes) < 6 + 16 * $h['count']) {
            return null;
        }
        $frames = [];
        for ($i = 0; $i < $h['count']; $i++) {
            $e = unpack('Cw/Ch/Ccolors/Creserved/vplanes/vbpp/Vsize/Voffset', substr($bytes, 6 + 16 * $i, 16));
            $png = substr($bytes, $e['offset'], $e['size']);
            $info = strlen($png) === $e['size'] ? getimagesizefromstring($png) : false;
            $w = $e['w'] === 0 ? 256 : $e['w'];
            $hh = $e['h'] === 0 ? 256 : $e['h'];
            if ($info === false || $info[2] !== IMAGETYPE_PNG || $info[0] !== $w || $info[1] !== $hh) {
                return null;
            }
            $frames[] = [$w, $hh, $png];
        }
        return $frames;
    }

    private static function canvas(int $size): \GdImage
    {
        $im = imagecreatetruecolor($size, $size);
        imagealphablending($im, false);
        imagesavealpha($im, true);
        imagefilledrectangle($im, 0, 0, $size, $size, imagecolorallocatealpha($im, 0, 0, 0, 127));
        imagealphablending($im, true);
        return $im;
    }

    /** Логотип, вписанный в квадрат 512 px. null — файл не читается (тогда инициалы). */
    private static function logoSquare(string $file): ?\GdImage
    {
        $info = @getimagesize($file);
        if ($info === false) {
            return null;
        }
        $src = match ($info[2]) {
            IMAGETYPE_PNG  => @imagecreatefrompng($file),
            IMAGETYPE_JPEG => @imagecreatefromjpeg($file),
            IMAGETYPE_GIF  => @imagecreatefromgif($file),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file) : false,
            default => false,
        };
        if (!$src) {
            return null;
        }
        if (!imageistruecolor($src)) {
            imagepalettetotruecolor($src);
        }
        $side = 512;
        $im = self::canvas($side);
        [$w, $h] = [imagesx($src), imagesy($src)];
        $scale = $side / max($w, $h);
        $nw = max(1, (int) round($w * $scale));
        $nh = max(1, (int) round($h * $scale));
        imagealphablending($im, false);
        imagecopyresampled($im, $src, (int) (($side - $nw) / 2), (int) (($side - $nh) / 2), 0, 0, $nw, $nh, $w, $h);
        imagedestroy($src);
        return $im;
    }

    /** Квадрат со скруглёнными углами цвета Brand::MARK_COLOR и белыми инициалами (рисуем крупнее — края гладкие). */
    public static function initialsSquare(string $initials, int $size): \GdImage
    {
        $im = self::canvas($size);
        [$r, $g, $b] = sscanf(Brand::MARK_COLOR, '#%02x%02x%02x');
        $bg = imagecolorallocate($im, (int) $r, (int) $g, (int) $b);
        $white = imagecolorallocate($im, 255, 255, 255);
        $rad = (int) round($size * 14 / 64);
        imagefilledrectangle($im, $rad, 0, $size - 1 - $rad, $size - 1, $bg);
        imagefilledrectangle($im, 0, $rad, $size - 1, $size - 1 - $rad, $bg);
        foreach ([[$rad, $rad], [$size - 1 - $rad, $rad], [$rad, $size - 1 - $rad], [$size - 1 - $rad, $size - 1 - $rad]] as [$cx, $cy]) {
            imagefilledellipse($im, $cx, $cy, 2 * $rad, 2 * $rad, $bg);
        }

        $font = self::fontFor($initials);
        $pt = $size * (mb_strlen($initials) > 1 ? 0.36 : 0.46);
        if ($font !== null && function_exists('imagettfbbox') && ($box = @imagettfbbox($pt, 0, $font, $initials)) !== false) {
            $tw = $box[2] - $box[0];
            $th = $box[1] - $box[7];
            $x = (int) round(($size - $tw) / 2 - $box[0]);
            $y = (int) round(($size + $th) / 2 - $box[1]);
            // Шрифт в комплекте переменный, GD рисует его тонким — утолщаем, рисуя со сдвигами по кругу.
            $bold = str_contains($font, 'manrope') ? max(1, (int) round($size * 1.6 / 64)) : 0;
            for ($dx = -$bold; $dx <= $bold; $dx++) {
                for ($dy = -$bold; $dy <= $bold; $dy++) {
                    if ($dx * $dx + $dy * $dy <= $bold * $bold) {
                        @imagettftext($im, $pt, 0, $x + $dx, $y + $dy, $white, $font, $initials);
                    }
                }
            }
            return $im;
        }
        // Нет шрифта: встроенный шрифт GD, увеличенный (латиница; кириллицу встроенный не умеет — тогда «?»).
        $txt = preg_match('/^[A-Za-z0-9]+$/', $initials) ? $initials : '?';
        $fw = imagefontwidth(5) * strlen($txt);
        $fh = imagefontheight(5);
        $tmp = self::canvas(max($fw, $fh) + 2);
        imagealphablending($tmp, false);
        imagefilledrectangle($tmp, 0, 0, imagesx($tmp), imagesy($tmp), imagecolorallocatealpha($tmp, 0, 0, 0, 127));
        imagealphablending($tmp, true);
        imagestring($tmp, 5, (int) ((imagesx($tmp) - $fw) / 2), (int) ((imagesy($tmp) - $fh) / 2), $txt, imagecolorallocate($tmp, 255, 255, 255));
        $t = (int) round($size * 0.62);
        imagecopyresampled($im, $tmp, (int) (($size - $t) / 2), (int) (($size - $t) / 2), 0, 0, $t, $t, imagesx($tmp), imagesy($tmp));
        imagedestroy($tmp);
        return $im;
    }

    /** Шрифт для инициалов: Manrope из комплекта (кириллица и латиница — разные файлы), иначе шрифты Windows. */
    private static function fontFor(string $text): ?string
    {
        $cyr = preg_match('/\p{Cyrillic}/u', $text) === 1;
        $fonts = Paths::root() . '/public/assets/fonts/';
        $candidates = [
            $fonts . ($cyr ? 'manrope-cyrillic.woff2' : 'manrope-latin.woff2'),
            $fonts . ($cyr ? 'manrope-cyrillic-ext.woff2' : 'manrope-latin-ext.woff2'),
        ];
        $win = getenv('WINDIR') ?: 'C:/Windows';
        foreach (['segoeuib.ttf', 'arialbd.ttf', 'segoeui.ttf', 'arial.ttf'] as $f) {
            $candidates[] = rtrim(str_replace('\\', '/', $win), '/') . '/Fonts/' . $f;
        }
        $candidates[] = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';
        foreach ($candidates as $file) {
            if (is_file($file) && function_exists('imagettfbbox') && @imagettfbbox(12, 0, $file, $text) !== false) {
                return $file;
            }
        }
        return null;
    }

    private static function atomicWrite(string $file, string $bytes): void
    {
        $tmp = $file . '.tmp';
        if (@file_put_contents($tmp, $bytes) !== strlen($bytes) || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException('cannot write ' . $file);
        }
    }
}
