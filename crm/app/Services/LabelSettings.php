<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Settings;

/**
 * Наклейки со штрихкодом (этап 7.11): размеры ленты, раскладка наклейки и что на ней печатать.
 *
 * Размер и набор полей запоминаются в настройках магазина (app_settings: label_size, label_fields) — одни на весь
 * магазин, как лента в принтере. Раскладка — сетка с фиксированными строками (правка владельца 20.11.2026): шапка,
 * блок названия в 2 строки, полосы, цифры, воздух, цена. Длина названия ничего не сдвигает: на всех наклейках
 * одной печати штрихкод и цена начинаются на одной и той же высоте. Высоты в мм; сумма строк + поля = высота наклейки.
 *
 * module — ширина модуля штриха EAN-13 (мм): не меньше 0,33; на 50 и 58 мм — целое число точек термопринтера
 * 203 dpi (8 точек/мм): 0,375 = 3 точки, 0,5 = 4 точки — полосы одинаковой толщины, без «дрожания» на растре.
 * EAN-13 с полями тишины 11 + 7 модулей занимает 113 модулей: 42,4 мм на 50 × 30, 56,5 на 58 × 40, 37,3 на 40 × 25.
 */
final class LabelSettings
{
    public const DEFAULT_SIZE = '50x30';   // решение владельца
    public const MAX_LABELS = 500;         // за одну печать
    public const FIELDS = ['logo', 'name', 'price', 'category', 'size'];
    public const DEFAULT_FIELDS = ['logo', 'name', 'price', 'category'];
    /** Промежуток между наклейками на рулоне (мм) — для подсчёта «метров ленты». */
    public const GAP_MM = 2.0;

    public const SIZES = [
        '50x30' => ['w' => 50, 'h' => 30, 'pad' => 1.5, 'padx' => 2.5, 'head' => 3.6, 'gap' => 0.2, 'name' => 5.4, 'bars' => 9.7,
            'digits' => 2.0, 'air' => 2.1, 'price' => 3.8, 'shop_fs' => 2.2, 'name_fs' => 2.6, 'name_min' => 2.0, 'price_fs' => 3.8,
            'small_fs' => 2.0, 'module' => 0.375],
        '58x40' => ['w' => 58, 'h' => 40, 'pad' => 2.0, 'padx' => 3.0, 'head' => 4.4, 'gap' => 0.4, 'name' => 6.6, 'bars' => 15.0,
            'digits' => 2.4, 'air' => 2.4, 'price' => 4.4, 'shop_fs' => 2.6, 'name_fs' => 3.1, 'name_min' => 2.4, 'price_fs' => 4.4,
            'small_fs' => 2.4, 'module' => 0.5],
        '40x25' => ['w' => 40, 'h' => 25, 'pad' => 1.2, 'padx' => 1.8, 'head' => 3.0, 'gap' => 0.2, 'name' => 4.6, 'bars' => 7.6,
            'digits' => 1.8, 'air' => 2.0, 'price' => 3.2, 'shop_fs' => 1.9, 'name_fs' => 2.2, 'name_min' => 1.7, 'price_fs' => 3.2,
            'small_fs' => 1.7, 'module' => 0.33],
    ];

    public static function validSize(string $size): bool
    {
        return isset(self::SIZES[$size]);
    }

    public static function size(): string
    {
        $s = (string) Settings::get('label_size', self::DEFAULT_SIZE);
        return self::validSize($s) ? $s : self::DEFAULT_SIZE;
    }

    /** @return list<string> */
    public static function fields(): array
    {
        $raw = Settings::get('label_fields');
        return $raw === null ? self::DEFAULT_FIELDS : self::cleanFields(explode(',', $raw));
    }

    /** Только известные поля, в постоянном порядке, без повторов. */
    public static function cleanFields(array $fields): array
    {
        $fields = array_map(static fn ($f) => trim((string) $f), $fields);
        return array_values(array_filter(self::FIELDS, static fn ($f) => in_array($f, $fields, true)));
    }

    public static function save(string $size, array $fields): void
    {
        Settings::set('label_size', self::validSize($size) ? $size : self::DEFAULT_SIZE);
        Settings::set('label_fields', implode(',', self::cleanFields($fields)));
    }

    /**
     * CSS-переменные наклейки (мм) для style="…": размеры строк сетки и шрифтов. Выключенные шапка, название и цена
     * отдают свою высоту полосам — у всех наклеек одной печати одинаково.
     */
    public static function cssVars(string $size, array $fields): string
    {
        $s = self::SIZES[$size] ?? self::SIZES[self::DEFAULT_SIZE];
        $head = in_array('logo', $fields, true) ? $s['head'] : 0.0;
        $name = in_array('name', $fields, true) ? $s['name'] : 0.0;
        $bottom = array_intersect(['price', 'category', 'size'], $fields) ? $s['price'] : 0.0;
        $vars = [
            'w' => $s['w'], 'h' => $s['h'], 'pad' => $s['pad'], 'padx' => $s['padx'],
            'head' => $head, 'gap1' => $head > 0 ? $s['gap'] : 0, 'name' => $name, 'gap2' => $name > 0 ? $s['gap'] : 0,
            'digits' => $s['digits'], 'air' => $bottom > 0 ? $s['air'] : 0, 'price' => $bottom,
            'shop-fs' => $s['shop_fs'], 'name-fs' => $s['name_fs'], 'price-fs' => $s['price_fs'], 'small-fs' => $s['small_fs'],
        ];
        $css = '';
        foreach ($vars as $k => $v) {
            $num = rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.');
            $css .= '--l-' . $k . ':' . ($num === '' ? '0' : $num) . 'mm;';
        }
        return $css;
    }

    /** Метры ленты: наклейки + промежутки между ними. */
    public static function tapeMeters(string $size, int $labels): float
    {
        $s = self::SIZES[$size] ?? self::SIZES[self::DEFAULT_SIZE];
        return round($labels * ($s['h'] + self::GAP_MM) / 1000, 1);
    }

    /** Цена на наклейке — всегда цифрами (режим скрытности касается экранов, не ценника). */
    public static function price($value): string
    {
        return number_format((float) $value, 0, '.', ' ') . ' ' . t('common.currency');
    }
}
