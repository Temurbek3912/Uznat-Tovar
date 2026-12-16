<?php

namespace App\Core;

/**
 * Простая система переводов — без внешних библиотек, без Composer, как и
 * весь остальной проект. Язык хранится в сессии (выбирается один раз,
 * действует, пока не разлогинились или не переключили заново).
 *
 * Переводы лежат в lang/ru.php и lang/uz.php — обычные PHP-файлы,
 * возвращающие массив ['ключ' => 'текст']. Если для какого-то ключа нет
 * перевода на выбранный язык — используется русский текст (а не сам
 * ключ), чтобы интерфейс не "ломался" на непереведённых кусках, а просто
 * показывал то же, что и раньше.
 */
class I18n
{
    public const AVAILABLE = ['ru' => 'Русский', 'uz' => "O'zbekcha"];
    public const DEFAULT = 'ru';

    private static ?string $lang = null;
    private static array $strings = [];
    private static array $fallback = [];
    /** @var array<string, array<string,string>> Языковые файлы, прочитанные для tIn() (по коду языка). */
    private static array $loaded = [];

    public static function init(): void
    {
        $lang = $_SESSION['lang'] ?? self::DEFAULT;
        if (!array_key_exists($lang, self::AVAILABLE)) {
            $lang = self::DEFAULT;
        }
        self::$lang = $lang;

        $dir = dirname(__DIR__, 2) . '/lang';
        self::$fallback = is_file($dir . '/' . self::DEFAULT . '.php') ? require $dir . '/' . self::DEFAULT . '.php' : [];
        self::$strings = ($lang !== self::DEFAULT && is_file($dir . '/' . $lang . '.php'))
            ? require $dir . '/' . $lang . '.php'
            : self::$fallback;
    }

    public static function lang(): string
    {
        if (self::$lang === null) {
            self::init();
        }
        return self::$lang;
    }

    public static function setLang(string $lang): bool
    {
        if (!array_key_exists($lang, self::AVAILABLE)) {
            return false;
        }
        $_SESSION['lang'] = $lang;
        self::$lang = null; // следующий t()/init() перечитает файл заново
        return true;
    }

    public static function t(string $key, array $params = []): string
    {
        if (self::$lang === null) {
            self::init();
        }
        if ($key === 'common.currency' && ($custom = self::currencyOverride()) !== null) {
            return $custom;
        }
        $text = self::$strings[$key] ?? self::$fallback[$key] ?? $key;
        return self::fill($text, $params);
    }

    /**
     * Приводит произвольное значение к коду поддерживаемого языка —
     * неизвестное или пустое превращается в язык по умолчанию. Нужно там,
     * где код языка приходит снаружи (форма, колонка в базе).
     */
    public static function normalize(mixed $lang): string
    {
        // mixed, а не ?string: значение приходит из $_POST, где вместо строки
        // можно прислать массив (language[]=x) — это не должно ронять страницу.
        return (is_string($lang) && array_key_exists($lang, self::AVAILABLE)) ? $lang : self::DEFAULT;
    }

    /**
     * Перевод на ЯВНО указанный язык — независимо от языка текущей сессии.
     *
     * Нужен для сообщений, которые уходят не тому, кто сейчас сидит за
     * компьютером: Telegram клиенту (язык берётся из карточки клиента) и
     * Telegram сотрудникам (язык из настроек). Обычный t() здесь не годится —
     * он выдал бы язык того сотрудника, чей браузер случайно запустил отправку.
     * Правило запасного языка то же, что в t(): нет ключа в нужном языке —
     * берётся русский текст.
     */
    public static function tIn(string $lang, string $key, array $params = []): string
    {
        $lang = self::normalize($lang);
        if ($key === 'common.currency' && ($custom = self::currencyOverride()) !== null) {
            return $custom;
        }
        $text = self::loadFile($lang)[$key] ?? self::loadFile(self::DEFAULT)[$key] ?? $key;
        return self::fill($text, $params);
    }

    /**
     * Подстановка {параметров}. {shop} — название магазина (white-label, этап 6): тексты ботов и интерфейса
     * пишутся с {shop}, а не с названием конкретного магазина; явно переданный 'shop' важнее.
     */
    private static function fill(string $text, array $params): string
    {
        if (!array_key_exists('shop', $params) && str_contains($text, '{shop}')) {
            $params['shop'] = Brand::name();
        }
        foreach ($params as $k => $v) {
            $text = str_replace('{' . $k . '}', (string) $v, $text);
        }
        return $text;
    }

    /** Валюта из языкового файла (сум / so'm) — то, что показывается, пока владелец не задал свою. */
    public static function defaultCurrency(): string
    {
        if (self::$lang === null) {
            self::init();
        }
        return (string) (self::$strings['common.currency'] ?? self::$fallback['common.currency'] ?? '');
    }

    private static ?string $currency = null;
    private static bool $currencyLoaded = false;

    /** Своя валюта магазина («Настройки → Магазин»): одна на все языки, например «₸», «руб.», «$». */
    private static function currencyOverride(): ?string
    {
        if (!self::$currencyLoaded) {
            self::$currencyLoaded = true;
            try {
                $value = trim((string) Settings::get('currency_label', ''));
                self::$currency = $value !== '' ? $value : null;
            } catch (\Throwable $e) {
                self::$currency = null;
            }
        }
        return self::$currency;
    }

    /** Забыть запомненную валюту (после сохранения настроек и в тестах). */
    public static function resetCurrency(): void
    {
        self::$currency = null;
        self::$currencyLoaded = false;
    }

    /** @return array<string,string> */
    private static function loadFile(string $lang): array
    {
        if (!isset(self::$loaded[$lang])) {
            $file = dirname(__DIR__, 2) . '/lang/' . $lang . '.php';
            $data = is_file($file) ? require $file : [];
            self::$loaded[$lang] = is_array($data) ? $data : [];
        }
        return self::$loaded[$lang];
    }
}
