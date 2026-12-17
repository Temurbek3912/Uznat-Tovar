<?php

namespace App\Core;

/**
 * Небольшой набор собственных line-иконок (без внешних библиотек и шрифтов)
 * — используется на главном экране, в боковом меню и в паре ключевых мест
 * интерфейса, где важен цельный, а не "иконка из первого попавшегося набора",
 * вид. Каждая иконка — простой SVG 24×24, stroke=currentColor, наследует
 * цвет и размер от обёртки (.tile-icon, .btn и т.д.).
 */
class Icon
{
    private const PATHS = [
        // Значки категорий (этап 7.6, макет 6).
        'pencil' => '<path d="M4 20h4L19 9l-4-4L4 16z"/><path d="m13 7 4 4"/>',
        'shirt' => '<path d="M8 3 3 6l2 4 2-1v12h10V9l2 1 2-4-5-3a4 4 0 0 1-8 0z"/>',
        'dress' => '<path d="M9 3h6l-1 5 4 13H6l4-13z"/>',
        'shoe' => '<path d="M3 16V8h5l2 4 8 2a3 3 0 0 1 3 3v1H3z"/><path d="M3 19.5h18"/>',
        'bag' => '<path d="M5 8h14l-1 13H6z"/><path d="M9 8V6a3 3 0 0 1 6 0v2"/>',
        'jeans' => '<path d="M6 3h12l1 18h-5l-2-11-2 11H5z"/>',
        'gem' => '<path d="M6 3h12l3 6-9 12L3 9z"/><path d="M3 9h18"/>',
        'jacket' => '<path d="M9 3h6l5 4v14h-5V9M9 3 4 7v14h5V9M9 3l3 4 3-4M12 7v14"/>',
        'cart' => '<circle cx="9" cy="20" r="1.4"/><circle cx="18" cy="20" r="1.4"/><path d="M2.5 3h2.2l1.9 11.2a2 2 0 0 0 2 1.66h8.6a2 2 0 0 0 1.97-1.63L20.6 7.5H6.1"/>',
        'users' => '<circle cx="8.5" cy="8" r="3.2"/><path d="M2.8 19.2c.7-3.3 3-5.1 5.7-5.1s5 1.8 5.7 5.1"/><circle cx="17" cy="8.6" r="2.6"/><path d="M15.7 14.3c2.2.3 3.9 1.9 4.5 4.9"/>',
        'user-plus' => '<circle cx="9.5" cy="8" r="3.4"/><path d="M3 19.4c.7-3.5 3.1-5.3 6.5-5.3s5.8 1.8 6.5 5.3"/><path d="M18.5 4.5v6M15.5 7.5h6"/>',
        'box' => '<path d="M3.3 7.4 12 3l8.7 4.4L12 11.8 3.3 7.4Z"/><path d="M3.3 7.4v9.2L12 21l8.7-4.4V7.4"/><path d="M12 11.8V21"/>',
        'wallet' => '<path d="M3 7.2A2.2 2.2 0 0 1 5.2 5h12.6A2.2 2.2 0 0 1 20 7.2v10.1a2.2 2.2 0 0 1-2.2 2.2H5.2A2.2 2.2 0 0 1 3 17.3V7.2Z"/><path d="M14.5 12.2h4.8v3.4h-4.8a1.7 1.7 0 0 1 0-3.4Z"/>',
        'chart' => '<path d="M4 20V10M10.5 20V4M17 20v-7"/><path d="M3 20.5h18"/>',
        'undo' => '<path d="M7.5 9.5H3.8V5.8"/><path d="M4 9.7A8 8 0 1 1 5.6 17"/>',
        'gear' => '<circle cx="12" cy="12" r="3.1"/><path d="M12 3.5v2.3M12 18.2v2.3M20.5 12h-2.3M5.8 12H3.5M17.8 6.2l-1.6 1.6M7.8 16.2l-1.6 1.6M17.8 17.8l-1.6-1.6M7.8 7.8 6.2 6.2"/>',
        'logout' => '<path d="M9.5 4.5H5.8A1.8 1.8 0 0 0 4 6.3v11.4a1.8 1.8 0 0 0 1.8 1.8h3.7"/><path d="M20 12H10.3M17 8.5 20.5 12 17 15.5"/>',
        'camera' => '<path d="M4 8.2A1.8 1.8 0 0 1 5.8 6.4h1.6l1-1.7h7.2l1 1.7h1.6A1.8 1.8 0 0 1 20 8.2v9A1.8 1.8 0 0 1 18.2 19H5.8A1.8 1.8 0 0 1 4 17.2v-9Z"/><circle cx="12" cy="12.4" r="3.3"/>',
        'barcode' => '<path d="M4 5v14M8 5v14M11 5v14M15 5v14M17.6 5v14M20 5v14" stroke-width="1.6"/>',
        'search' => '<circle cx="10.5" cy="10.5" r="6.2"/><path d="M20 20l-4.8-4.8"/>',
        'mobile' => '<rect x="7" y="2.5" width="10" height="19" rx="2.5"/><path d="M10.8 18.5h2.4"/>',
        'copy' => '<rect x="8.5" y="8.5" width="11" height="11.5" rx="2"/><path d="M15.5 5.6V5a1.5 1.5 0 0 0-1.5-1.5H6A1.5 1.5 0 0 0 4.5 5v9A1.5 1.5 0 0 0 6 15.5"/>',
        'phone' => '<path d="M6 3.5 9 4l1 3.6-2 1.7a11.3 11.3 0 0 0 5.7 5.7l1.7-2 3.6 1v3a1.4 1.4 0 0 1-1.5 1.4A16 16 0 0 1 4.6 5.1 1.4 1.4 0 0 1 6 3.5Z"/>',
        'home' => '<path d="M4 11.2 12 4l8 7.2"/><path d="M6 9.7V20h12V9.7"/><path d="M9.8 20v-5.4h4.4V20"/>',
        'receipt' => '<path d="M6 3.5h12v17l-2.3-1.5-2 1.5-2-1.5-2 1.5-2-1.5L6 20.5v-17Z"/><path d="M8.5 8h7M8.5 11.3h7M8.5 14.6h4"/>',
        'tag' => '<path d="M11.6 3.5h5A1.9 1.9 0 0 1 18.5 5.4v5L9.6 19.3a1.9 1.9 0 0 1-2.7 0L3.7 16.1a1.9 1.9 0 0 1 0-2.7L11.6 3.5Z"/><circle cx="14.4" cy="8.6" r="1.4"/>',
        'check' => '<path d="M4 12.5 9.5 18 20 6.2"/>',
        'plus' => '<path d="M12 4.5v15M4.5 12h15"/>',
        'edit' => '<path d="M14.2 4.8 19.2 9.8 8.3 20.7 3.8 21.2l.5-4.5 9.9-10.9Z"/><path d="M12.1 6.9l5 5"/>',
        'trash' => '<path d="M4.5 7h15M9.5 7V5a1.5 1.5 0 0 1 1.5-1.5h2A1.5 1.5 0 0 1 14.5 5v2"/><path d="M6.5 7 7.3 19a2 2 0 0 0 2 1.9h5.4a2 2 0 0 0 2-1.9L17.5 7"/>',
        'bell' => '<path d="M6 10.2a6 6 0 0 1 12 0c0 4 1.3 5.4 1.3 5.4H4.7S6 14.2 6 10.2Z"/><path d="M10 19a2 2 0 0 0 4 0"/>',
        'cloud' => '<path d="M7.3 18.2a4.1 4.1 0 0 1-.4-8.2 5.6 5.6 0 0 1 10.8-1.6 3.9 3.9 0 0 1-.6 9.8H7.3Z"/>',
        'printer' => '<path d="M6.5 8.5V4h11v4.5"/><rect x="4" y="8.5" width="16" height="7" rx="1.6"/><path d="M6.5 14.5h11V20h-11v-5.5Z"/>',
        'menu' => '<path d="M4 6.5h16M4 12h16M4 17.5h16"/>',
        'chevron-right' => '<path d="M9 5.5 15.5 12 9 18.5"/>',
        'chevron-left' => '<path d="M15 5.5 8.5 12 15 18.5"/>',
        'card' => '<rect x="3.3" y="5.5" width="17.4" height="13" rx="2"/><path d="M3.3 9.7h17.4M6.5 15h4"/>',
        'calendar' => '<rect x="3.8" y="5.2" width="16.4" height="15" rx="2"/><path d="M3.8 9.8h16.4M8 3.3v3.4M16 3.3v3.4"/>',
        'alert' => '<path d="M12 3.8 21 19.5H3L12 3.8Z"/><path d="M12 10v4M12 16.8v.1"/>',
        'sparkle' => '<path d="M12 3.5 13.6 9.4 19.5 11 13.6 12.6 12 18.5 10.4 12.6 4.5 11 10.4 9.4 12 3.5Z"/>',
        'eye' => '<path d="M2.8 12S6 6 12 6s9.2 6 9.2 6-3.2 6-9.2 6-9.2-6-9.2-6Z"/><circle cx="12" cy="12" r="2.6"/>',
        'package-down' => '<path d="M3.3 7.4 12 3l8.7 4.4L12 11.8 3.3 7.4Z"/><path d="M3.3 7.4v9.2L12 21l8.7-4.4V7.4"/><path d="M12 11.8V21"/><path d="M12 6.5v3M10.3 8l1.7 1.7L13.7 8" stroke="var(--accent, #b9783a)"/>',
        'swap' => '<path d="M4 8h13.5M14 4.5 17.5 8 14 11.5"/><path d="M20 16H6.5M10 12.5 6.5 16l3.5 3.5"/>',
        'x' => '<path d="M5.5 5.5 18.5 18.5M18.5 5.5 5.5 18.5"/>',
        'more' => '<circle cx="5.5" cy="12" r="1.3" fill="currentColor"/><circle cx="12" cy="12" r="1.3" fill="currentColor"/><circle cx="18.5" cy="12" r="1.3" fill="currentColor"/>',
        'clock' => '<circle cx="12" cy="12" r="8.3"/><path d="M12 7.5V12l3 2"/>',
        'cash' => '<rect x="2.8" y="6.2" width="18.4" height="11.6" rx="1.8"/><circle cx="12" cy="12" r="2.6"/><path d="M6 9.5v5M18 9.5v5"/>',
        // Этап 7.1 (дизайн-система 2.0): скрытие сумм, роли, сеть и доступ с телефона, склад, тема, элементы управления.
        'eye-off' => '<path d="M3 3l18 18"/><path d="M10.6 5.1A10 10 0 0 1 12 5c6.5 0 9.2 7 9.2 7a17 17 0 0 1-3.2 4.2M6.6 6.6C3.9 8.4 2.8 12 2.8 12S6 18 12 18a9.6 9.6 0 0 0 5.4-1.6"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/>',
        'crown' => '<path d="M3.5 8.2 7.8 12 12 5.2 16.2 12l4.3-3.8L18.6 19H5.4L3.5 8.2Z"/>',
        'badge' => '<rect x="5" y="3.2" width="14" height="17.6" rx="2"/><circle cx="12" cy="10" r="2.8"/><path d="M8.6 16.8c.6-1.7 1.9-2.5 3.4-2.5s2.8.8 3.4 2.5"/>',
        'wifi' => '<path d="M2.5 8.8a14.5 14.5 0 0 1 19 0M5.3 12.2a10 10 0 0 1 13.4 0M8.4 15.5a5.4 5.4 0 0 1 7.2 0"/><circle cx="12" cy="19" r=".9" fill="currentColor"/>',
        'qr' => '<rect x="3.5" y="3.5" width="6.5" height="6.5" rx="1"/><rect x="14" y="3.5" width="6.5" height="6.5" rx="1"/><rect x="3.5" y="14" width="6.5" height="6.5" rx="1"/><path d="M14 14h2.6v2.6H14zM18 18h2.5v2.5H18zM14 18.5v2M18 14h2.5"/>',
        'truck' => '<path d="M3 6.5h11v9.5H3zM14 9.5h3.8l3.2 3.2v3.3h-7"/><circle cx="7" cy="17.8" r="1.7"/><circle cx="17" cy="17.8" r="1.7"/>',
        'sun' => '<circle cx="12" cy="12" r="3.8"/><path d="M12 2.8v2M12 19.2v2M2.8 12h2M19.2 12h2M5.5 5.5l1.4 1.4M17.1 17.1l1.4 1.4M5.5 18.5l1.4-1.4M17.1 6.9l1.4-1.4"/>',
        'moon' => '<path d="M19.8 14.6A8 8 0 0 1 9.4 4.2a8 8 0 1 0 10.4 10.4Z"/>',
        'minus' => '<path d="M5 12h14"/>',
        'chevron-down' => '<path d="M6 9.5 12 15.5 18 9.5"/>',
        'filter' => '<path d="M3.5 5h17l-6.6 7.6v5.6l-3.8 1.8v-7.4L3.5 5Z"/>',
        'scan' => '<path d="M3.5 8V5.5a2 2 0 0 1 2-2H8M16 3.5h2.5a2 2 0 0 1 2 2V8M20.5 16v2.5a2 2 0 0 1-2 2H16M8 20.5H5.5a2 2 0 0 1-2-2V16M7 12h10"/>',
        'lock' => '<rect x="4.5" y="10.5" width="15" height="10" rx="2"/><path d="M8 10.5V7.5a4 4 0 0 1 8 0v3"/>',
        'shield' => '<path d="M12 3.2 19.5 6v5.6c0 4.4-3.2 7.8-7.5 9.2-4.3-1.4-7.5-4.8-7.5-9.2V6L12 3.2Z"/><path d="m8.8 12 2.3 2.3 4.2-4.6"/>',
        'user' => '<circle cx="12" cy="8.2" r="3.8"/><path d="M4.6 20.2c.8-3.8 3.8-5.8 7.4-5.8s6.6 2 7.4 5.8"/>',
        'grid' => '<rect x="4" y="4" width="6.8" height="6.8" rx="1.5"/><rect x="13.2" y="4" width="6.8" height="6.8" rx="1.5"/><rect x="4" y="13.2" width="6.8" height="6.8" rx="1.5"/><rect x="13.2" y="13.2" width="6.8" height="6.8" rx="1.5"/>',
        'list' => '<path d="M9 6.5h11M9 12h11M9 17.5h11"/><circle cx="4.8" cy="6.5" r=".9" fill="currentColor"/><circle cx="4.8" cy="12" r=".9" fill="currentColor"/><circle cx="4.8" cy="17.5" r=".9" fill="currentColor"/>',
        'store' => '<path d="M3.5 20.5V9.2L12 3.5l8.5 5.7v11.3"/><path d="M7.5 20.5v-7h9v7M7.5 17h9"/>',
    ];

    public static function svg(string $name, string $class = '', float $strokeWidth = 0): string
    {
        $body = self::PATHS[$name] ?? self::PATHS['sparkle'];
        $sw = $strokeWidth > 0 ? $strokeWidth : 1.8;
        $cls = $class !== '' ? ' class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '"' : '';
        return '<svg' . $cls . ' viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="' . $sw . '" '
            . 'stroke-linecap="round" stroke-linejoin="round" xmlns="http://www.w3.org/2000/svg">' . $body . '</svg>';
    }
}
