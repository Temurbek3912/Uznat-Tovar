<?php

namespace App\Core;

/**
 * Свой текст договора рассрочки (этап 5.2): владелец пишет его в «Настройки → Магазин», отдельно на русском и
 * узбекском. Пустое поле — встроенный текст (sales/contract.php и ключи contract.* в lang/).
 *
 * Формат простой, без HTML: каждая строка — абзац, строка с «## » в начале — заголовок раздела, строка
 * «{items}» — таблица товаров, «{schedule}» — график платежей. Подстановки {receipt}, {client} и т. д. — PLACEHOLDERS.
 * Весь текст владельца и все подставляемые значения экранируются: HTML из настроек или из карточки клиента
 * в договоре не сработает.
 */
final class ContractTemplate
{
    public const MAX_LENGTH = 20000;

    /** Подстановки: имя => ключ подписи в lang (contract.ph_*). Таблицы {items} и {schedule} — отдельно. */
    public const PLACEHOLDERS = [
        'receipt', 'date', 'client', 'passport', 'address', 'phone',
        'total', 'down', 'rest', 'months', 'cur',
        'shop', 'seller', 'inn', 'director', 'shop_address', 'shop_phone',
    ];

    public static function settingKey(string $lang): string
    {
        return 'contract_template_' . I18n::normalize($lang);
    }

    /** Свой текст владельца или null, если поле пустое (тогда печатается текст по умолчанию). */
    public static function custom(string $lang): ?string
    {
        $text = trim((string) Settings::get(self::settingKey($lang), ''));
        return $text !== '' ? $text : null;
    }

    /**
     * Текст по умолчанию в формате шаблона — показывается в настройках как образец, с которого удобно начать.
     */
    public static function defaultText(string $lang): string
    {
        $T = fn(string $k, array $p = []) => I18n::tIn($lang, $k, $p);
        $lines = [
            $T('contract.parties', [
                'seller' => '{seller}', 'inn' => $T('contract.inn', ['inn' => '{inn}']), 'director' => '{director}',
                'buyer' => '{client}', 'passport' => '{passport}', 'address' => '{address}', 'phone' => '{phone}',
            ]),
            '## ' . $T('contract.s1'),
            $T('contract.p1'),
            '{items}',
            '## ' . $T('contract.s2'),
            $T('contract.p2_1', ['total' => '{total}', 'down' => '{down}', 'rest' => '{rest}', 'months' => '{months}', 'cur' => '{cur}']),
            '{schedule}',
            $T('contract.p2_2'),
            '## ' . $T('contract.s3'),
        ];
        for ($i = 1; $i <= 4; $i++) {
            $lines[] = "3.{$i}. " . $T("contract.p3_{$i}");
        }
        $lines[] = '## ' . $T('contract.s4');
        for ($i = 1; $i <= 2; $i++) {
            $lines[] = "4.{$i}. " . $T("contract.p4_{$i}");
        }
        return implode("\n", $lines);
    }

    /**
     * Текст владельца → HTML. $vars — значения подстановок (обычный текст, экранируется здесь),
     * $blocks — готовый HTML таблиц ('items', 'schedule'). Таблицы, которых в тексте нет, добавляются в конец:
     * без графика платежей договор рассрочки неполный.
     *
     * @param array<string,string> $vars
     * @param array<string,string> $blocks
     */
    public static function render(string $template, array $vars, array $blocks): string
    {
        $map = [];
        foreach ($vars as $k => $v) {
            $map['{' . $k . '}'] = View::e($v);
        }
        $used = [];
        $html = '';
        foreach (preg_split('/\R/u', $template) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $block = preg_match('/^\{(items|schedule)\}$/', $line, $m) ? $m[1] : null;
            if ($block !== null) {
                $html .= $blocks[$block] ?? '';
                $used[$block] = true;
                continue;
            }
            // Сначала экранируем текст владельца, потом подставляем (уже экранированные) значения:
            // фигурные скобки и имена подстановок экранирование не меняет.
            if (str_starts_with($line, '## ')) {
                $html .= '<h3>' . strtr(View::e(trim(substr($line, 3))), $map) . "</h3>\n";
            } else {
                $html .= '<p>' . strtr(View::e($line), $map) . "</p>\n";
            }
        }
        foreach ($blocks as $name => $blockHtml) {
            if (empty($used[$name])) {
                $html .= $blockHtml;
            }
        }
        return $html;
    }
}
