<?php

namespace App\Core;

/**
 * Каркас этапа 7.2: восемь разделов меню, вкладки внутри раздела и старые адреса. Одно место для бокового меню,
 * нижней панели телефона, вкладок над страницей и редиректов (public/index.php) — чтобы они не расходились.
 *
 *   Главная · Продать (F2) · Клиенты и долги · Товары · Штрихкоды · Касса · Отчёты · Настройки
 *
 * Нет права — нет кнопки: раздел или вкладка с `ability` показываются только тем, кому Auth::can() это разрешает
 * (сервер всё равно проверяет права в контроллере). Раздел ведёт на свою первую доступную вкладку — у кассира
 * «Отчёты» открываются на «Чеках», «Доходы» и «Товары и клиенты» ему не видны.
 */
final class Nav
{
    /** Старый адрес → новое место (GET; запрос `?…` переносится). Формы (POST) и адреса действий не менялись. */
    public const MOVED = [
        '/debts'              => '/clients/debts',
        '/dashboard/overview' => '/reports/income',
        '/sales'              => '/reports/sales',
        '/returns'            => '/reports/returns',
        '/categories'         => '/products/categories',
    ];

    /**
     * Разделы по порядку. `match` — префиксы адресов, которые подсвечивают раздел (самый длинный совпавший побеждает),
     * `tabs` — вкладки над страницей (если видно больше одной).
     */
    private const SECTIONS = [
        'home' => ['label' => 'nav.home', 'icon' => 'home', 'color' => 'home', 'href' => '/dashboard', 'match' => ['=/dashboard', '=/']],
        'sell' => ['label' => 'ui.sell', 'icon' => 'cart', 'color' => 'sell', 'href' => '/sales/create', 'match' => ['/sales/create'], 'ability' => 'sales.create'],
        // «Клиенты и долги» — один экран (этап 7.5): вкладки Все / Должники / … внутри страницы, полосы вкладок раздела нет.
        'clients' => ['label' => 'ui.clients_debts', 'icon' => 'users', 'color' => 'clients', 'href' => '/clients', 'match' => ['/clients', '/debts', '/broadcast']],
        'goods' => ['label' => 'nav.products', 'icon' => 'box', 'color' => 'goods', 'match' => ['/products', '/categories'],
            'tabs' => [
                ['label' => 'nav.products', 'icon' => 'box', 'href' => '/products', 'match' => ['/products'], 'not' => ['/products/categories', '/products/receive', '/products/stock']],
                ['label' => 'gd.tab_receive', 'icon' => 'truck', 'href' => '/products/receive', 'match' => ['/products/receive'], 'ability' => 'products.receive'],
                // «Склад» (этап 7.7) — свой экран; старое /products?loc=warehouse отвечает 302 сюда.
                ['label' => 'nav.warehouse', 'icon' => 'store', 'href' => '/products/stock', 'match' => ['/products/stock']],
                ['label' => 'products.categories', 'icon' => 'tag', 'href' => '/products/categories', 'match' => ['/products/categories', '/categories'], 'ability' => 'products.manage'],
            ]],
        'codes' => ['label' => 'ui.barcodes', 'icon' => 'barcode', 'color' => 'codes', 'href' => '/barcodes', 'match' => ['/barcodes'], 'ability' => 'labels.print'],
        'cash' => ['label' => 'nav.cash', 'icon' => 'cash', 'color' => 'cash', 'href' => '/cash', 'match' => ['/cash']],
        'reports' => ['label' => 'nav.reports', 'icon' => 'chart', 'color' => 'reports', 'match' => ['/reports', '/sales', '/returns', '/dashboard/overview'],
            'tabs' => [
                ['label' => 'nav.money', 'icon' => 'chart', 'href' => '/reports/income', 'match' => ['/reports/income', '/dashboard/overview'], 'ability' => 'reports.view'],
                ['label' => 'nav.receipts', 'icon' => 'receipt', 'href' => '/reports/sales', 'match' => ['/reports/sales', '/sales'], 'not' => ['/sales/create']],
                ['label' => 'nav.returns', 'icon' => 'undo', 'href' => '/reports/returns', 'match' => ['/reports/returns', '/returns'], 'ability' => 'returns.manage'],
                ['label' => 'nav.goods_clients', 'icon' => 'grid', 'href' => '/reports', 'match' => ['=/reports', '/reports/export'], 'ability' => 'reports.view'],
            ]],
        'settings' => ['label' => 'nav.settings', 'icon' => 'gear', 'color' => 'settings', 'href' => '/settings', 'match' => ['/settings', '/dev']],
    ];

    /** Кнопки нижней панели телефона (пятая — «Ещё», открывает всё меню). */
    public const PHONE = ['home', 'clients', 'sell', 'goods'];

    /** Новый адрес для старого (с тем же запросом) или null. */
    public static function movedTo(string $uri): ?string
    {
        $path = rtrim((string) parse_url($uri, PHP_URL_PATH), '/');
        if (!isset(self::MOVED[$path])) {
            return null;
        }
        $query = (string) parse_url($uri, PHP_URL_QUERY);
        return self::MOVED[$path] . ($query !== '' ? '?' . $query : '');
    }

    /**
     * Видимые текущему пользователю разделы.
     * @return array<string, array{key:string,label:string,icon:string,color:string,href:string}>
     */
    public static function sections(): array
    {
        $out = [];
        foreach (self::SECTIONS as $key => $s) {
            if (isset($s['ability']) && !Auth::can($s['ability'])) {
                continue;
            }
            $href = $s['href'] ?? null;
            if (isset($s['tabs'])) {
                $tabs = self::visibleTabs($s['tabs']);
                if ($tabs === []) {
                    continue;
                }
                $href = $tabs[0]['href'];
            }
            $out[$key] = ['key' => $key, 'label' => t($s['label']), 'icon' => $s['icon'], 'color' => $s['color'], 'href' => (string) $href];
        }
        return $out;
    }

    /** Ключ раздела для адреса (самый длинный подходящий префикс) или ''. */
    public static function activeSection(string $path): string
    {
        $path = self::norm($path);
        $best = '';
        $bestLen = -1;
        foreach (self::SECTIONS as $key => $s) {
            foreach ($s['match'] as $m) {
                $len = self::matchLen($path, $m);
                if ($len > $bestLen) {
                    $best = $key;
                    $bestLen = $len;
                }
            }
        }
        return $best;
    }

    /**
     * Вкладки раздела, в котором находится адрес; пусто, если вкладка одна или раздел без вкладок.
     * @param array<string, mixed> $query
     * @return list<array{label:string,icon:string,href:string,current:bool}>
     */
    public static function tabs(string $path, array $query = []): array
    {
        $section = self::activeSection($path);
        $tabs = self::visibleTabs(self::SECTIONS[$section]['tabs'] ?? []);
        if (count($tabs) < 2) {
            return [];
        }
        $path = self::norm($path);
        $best = -1;
        $bestLen = -1;
        foreach ($tabs as $i => $tab) {
            foreach ($tab['match'] as $m) {
                $len = self::matchLen($path, $m);
                foreach ($tab['not'] ?? [] as $not) {
                    if (self::matchLen($path, $not) >= 0) {
                        $len = -1;
                    }
                }
                foreach ($tab['query'] ?? [] as $param => $allowed) {
                    if (!in_array((string) ($query[$param] ?? ''), $allowed, true)) {
                        $len = -1;
                    }
                }
                if ($len > $bestLen) {
                    $best = $i;
                    $bestLen = $len;
                }
            }
        }
        return array_map(fn (array $t, int $i) => [
            'label' => t($t['label']), 'icon' => $t['icon'], 'href' => $t['href'], 'current' => $i === $best,
        ], $tabs, array_keys($tabs));
    }

    /** Цвет раздела (класс .c-*) для адреса — вкладки и заголовок окрашены цветом своего раздела. */
    public static function color(string $path): string
    {
        $key = self::activeSection($path);
        return self::SECTIONS[$key]['color'] ?? 'home';
    }

    private static function visibleTabs(array $tabs): array
    {
        return array_values(array_filter($tabs, fn (array $t) => !isset($t['ability']) || Auth::can($t['ability'])));
    }

    private static function norm(string $path): string
    {
        $path = rtrim($path, '/');
        return $path === '' ? '/' : $path;
    }

    /** Длина совпадения (-1 — нет). «=/x» — только ровно этот адрес; «/x» — он и всё под ним (/x/…). */
    private static function matchLen(string $path, string $m): int
    {
        if ($m[0] === '=') {
            return $path === substr($m, 1) ? strlen($m) : -1;
        }
        return ($path === $m || str_starts_with($path, $m . '/')) ? strlen($m) : -1;
    }
}
