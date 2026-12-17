<?php

namespace App\Core;

/**
 * Контакты и реквизиты магазина (Настройки → «Магазин», этап 4): кнопка «Магазин» в клиентском боте,
 * шапка договора рассрочки и печатных форм. Пустое название — из config.php (company.name).
 */
final class ShopInfo
{
    /** Поля формы: ключ в app_settings => ключ подписи (settings.shop_*) */
    public const FIELDS = [
        'shop_name'       => 'settings.shop_name',
        'shop_address'    => 'settings.shop_address',
        'shop_phone'      => 'settings.shop_phone',
        'shop_hours'      => 'settings.shop_hours',
        'shop_map'        => 'settings.shop_map',
        'shop_legal_name' => 'settings.shop_legal_name',
        'shop_inn'        => 'settings.shop_inn',
        'shop_director'   => 'settings.shop_director',
    ];

    /** @return array<string,string> все поля (пустая строка, если не заполнено) */
    public static function all(): array
    {
        $out = [];
        foreach (array_keys(self::FIELDS) as $key) {
            $out[$key] = trim((string) Settings::get($key, ''));
        }
        if ($out['shop_name'] === '') {
            $company = Config::get('company', []);
            $out['shop_name'] = (string) ($company['name'] ?? 'ShopBase');
        }
        return $out;
    }

    public static function name(): string
    {
        return self::all()['shop_name'];
    }
}
