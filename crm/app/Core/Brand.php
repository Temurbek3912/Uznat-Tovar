<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Название и логотип магазина (white-label, этап 6).
 *
 * Владелец задаёт их в «Настройки → Магазин»; отсюда их берут шапка и меню, страница входа, <title>, favicon и
 * manifest, чек, договор, график, Z-отчёт и сообщения ботов ({shop} в текстах переводов подставляется сам —
 * см. I18n). Пока ничего не задано — нейтральное название продукта и его значок, а не чей-то магазин.
 */
final class Brand
{
    public const DEFAULT_NAME = 'ShopBase';
    public const DEFAULT_LOGO = '/assets/img/shopbase-icon.svg';
    public const DEFAULT_ICON = '/assets/img/shopbase-icon.svg';
    /** Общая иконка объединённого режима («Узнать товар» + CRM): используется вместо shopbase-icon.svg, когда CRM работает в составе «Узнать товар». */
    public const COMBINED_LOGO = '/assets/img/uznat-crm-icon.svg';
    public const SETTING_LOGO = 'shop_logo';

    /** Свой логотип: только наши загрузки (/uploads/brand/…) или картинка из комплекта программы (демо). */
    private const LOGO_PATTERN = '#^/(uploads/brand/[A-Za-z0-9_]{1,64}\.(png|jpg|webp)|assets/img/[A-Za-z0-9_-]{1,64}\.(png|gif|jpg|webp|svg))$#';

    private static ?string $name = null;
    private static ?string $logo = null;
    private static bool $logoLoaded = false;

    /** Сбросить запомненное (после сохранения настроек и в тестах). */
    public static function reset(): void
    {
        self::$name = null;
        self::$logo = null;
        self::$logoLoaded = false;
    }

    public static function name(): string
    {
        if (self::$name === null) {
            try {
                $name = ShopInfo::name();
            } catch (\Throwable $e) {
                // Нет базы (страница «база недоступна», мастер до создания таблиц) — название из config.php.
                $name = (string) (Config::get('company', [])['name'] ?? '');
            }
            $name = trim($name);
            self::$name = $name !== '' ? $name : self::DEFAULT_NAME;
        }
        return self::$name;
    }

    /** Адрес загруженного логотипа или null, если свой логотип не задан (или файл пропал). */
    public static function customLogo(): ?string
    {
        if (!self::$logoLoaded) {
            self::$logoLoaded = true;
            try {
                $value = trim((string) Settings::get(self::SETTING_LOGO, ''));
            } catch (\Throwable $e) {
                $value = '';
            }
            self::$logo = self::validLogo($value) ? $value : null;
        }
        return self::$logo;
    }

    /** Значок программы по умолчанию: в объединённом режиме — общая иконка «Узнать товар + CRM», отдельно — ShopBase. */
    public static function defaultLogo(): string
    {
        return \App\Services\Uznat::enabled() ? self::COMBINED_LOGO : self::DEFAULT_LOGO;
    }

    /** Цвет темы программы: бирюзовый в объединённом режиме, сливовый в отдельной CRM. */
    public static function themeColor(): string
    {
        return \App\Services\Uznat::enabled() ? '#0f766e' : self::MARK_COLOR;
    }

    /**
     * Логотип для шапки, входа, чека и т. п.: свой логотип; без него, но с названием магазина — квадрат с инициалами
     * (этап 7.10: «ShopBase» после ввода названия на глаза не попадается); ничего не задано — значок программы.
     */
    public static function logoUrl(): string
    {
        return self::customLogo() ?? (self::hasCustomName() ? self::markUrl() : self::defaultLogo());
    }

    /** Значок вкладки и окна программы — то же правило, что у логотипа. */
    public static function iconUrl(): string
    {
        return self::logoUrl();
    }

    /** Название задано владельцем (а не нейтральное «ShopBase» по умолчанию). */
    public static function hasCustomName(): bool
    {
        return self::name() !== self::DEFAULT_NAME;
    }

    /**
     * Инициалы для квадрата без логотипа: «Lola in Moda» → «LM» (слова с большой буквы — первое и последнее),
     * «Лавка «Ромашка»» → «ЛР», одно слово — одна буква. Только буквы и цифры, не больше двух.
     */
    public static function initials(?string $name = null): string
    {
        $name = $name ?? self::name();
        preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\'’-]*/u', $name, $m);
        $words = $m[0];
        if ($words === []) {
            return '?';
        }
        $first = static fn(string $w): string => mb_strtoupper(mb_substr($w, 0, 1));
        $big = array_values(array_filter($words, static function (string $w): bool {
            $c = mb_substr($w, 0, 1);
            return preg_match('/\p{N}/u', $c) === 1 || ($c !== mb_strtolower($c));
        }));
        $use = count($big) >= 2 ? $big : $words;
        if (count($use) === 1) {
            return $first($use[0]);
        }
        return $first($use[0]) . $first($use[count($use) - 1]);
    }

    /** Цвет квадрата с инициалами (фирменный цвет программы, белые буквы читаются в обеих темах). */
    public const MARK_COLOR = '#6d2c5e';

    /** Адрес квадрата с инициалами; ?v= меняется вместе с инициалами, чтобы браузер не держал старый. */
    public static function markUrl(): string
    {
        return '/brand/mark.svg?v=' . substr(sha1(self::initials()), 0, 8);
    }

    /** SVG квадрата с инициалами (отдаётся по /brand/mark.svg без входа — он нужен и на странице входа). */
    public static function markSvg(): string
    {
        $ini = self::initials();
        $size = mb_strlen($ini) > 1 ? 27 : 34;
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" width="64" height="64">'
            . '<rect width="64" height="64" rx="14" fill="' . self::MARK_COLOR . '"/>'
            . '<text x="32" y="33" text-anchor="middle" dominant-baseline="central" fill="#fff" font-size="' . $size . '"'
            . ' font-weight="800" font-family="Manrope, \'Segoe UI\', Arial, sans-serif" letter-spacing="-0.5">'
            . htmlspecialchars($ini, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '</text></svg>';
    }

    public static function iconType(): string
    {
        return match (strtolower(pathinfo((string) parse_url(self::iconUrl(), PHP_URL_PATH), PATHINFO_EXTENSION))) {
            'svg'  => 'image/svg+xml',
            'jpg'  => 'image/jpeg',
            'webp' => 'image/webp',
            'gif'  => 'image/gif',
            default => 'image/png',
        };
    }

    /** Безопасен ли сохранённый адрес логотипа и есть ли файл на диске. */
    public static function validLogo(string $url): bool
    {
        if ($url === '' || !preg_match(self::LOGO_PATTERN, $url)) {
            return false;
        }
        if (str_starts_with($url, '/uploads/brand/')) {
            return is_file(Paths::uploads() . '/brand/' . basename($url));
        }
        return is_file(Paths::root() . '/public' . $url);
    }

    /** Файл загруженного логотипа на диске (для удаления при замене) или null. */
    public static function uploadedFile(?string $url): ?string
    {
        if ($url === null || !preg_match('#^/uploads/brand/[A-Za-z0-9_]{1,64}\.(png|jpg|webp)$#', $url)) {
            return null;
        }
        $file = Paths::uploads() . '/brand/' . basename($url);
        return is_file($file) ? $file : null;
    }

    /** Web App Manifest с названием и значком магазина. */
    public static function manifest(): array
    {
        $icon = self::iconUrl();
        $type = self::iconType();
        return [
            'name'             => self::name(),
            'short_name'       => mb_substr(self::name(), 0, 12),
            'description'      => I18n::t('app.tagline'),
            'lang'             => I18n::lang(),
            'start_url'        => '/',
            'scope'            => '/',
            'display'          => 'standalone',
            'background_color' => '#f4f1f6',
            'theme_color'      => self::themeColor(),
            'icons'            => [
                ['src' => $icon, 'sizes' => 'any', 'type' => $type, 'purpose' => 'any'],
            ],
        ];
    }
}
