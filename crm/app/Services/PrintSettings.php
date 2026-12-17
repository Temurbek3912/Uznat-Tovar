<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Settings;

/**
 * Бумага по умолчанию для печатных документов (этап 7.12): Настройки → «Принтер и наклейки».
 *
 * Раньше бумага запоминалась только в браузере (print-format.js, localStorage) — на другом компьютере и после чистки
 * браузера снова «Авто». Теперь умолчание — в настройках магазина (app_settings: paper_receipt, paper_zreport,
 * paper_contract), печатная страница берёт его в data-print-default. Выбор внизу самого документа остаётся и
 * запоминается на этом компьютере, но только пока умолчание магазина то же (ключ браузера содержит умолчание:
 * поменяли в настройках — на всех компьютерах сразу новое).
 *
 * Группы: чек и график платежей — один чековый принтер; отчёт по смене; договор (обычно A4).
 */
final class PrintSettings
{
    public const PAPERS = ['auto', '58', '80', 'a4'];

    /** Группа → [ключ настройки, умолчание программы]. */
    public const GROUPS = [
        'receipt'  => ['paper_receipt', 'auto'],
        'zreport'  => ['paper_zreport', 'auto'],
        'contract' => ['paper_contract', 'a4'],
    ];

    /** Вид документа (print_bar.php $printDoc) → группа. */
    public const DOCS = ['receipt' => 'receipt', 'schedule' => 'receipt', 'zreport' => 'zreport', 'contract' => 'contract'];

    public static function valid(string $paper): bool
    {
        return in_array($paper, self::PAPERS, true);
    }

    /** Бумага по умолчанию для вида документа (receipt | schedule | zreport | contract) или группы. */
    public static function paper(string $doc): string
    {
        $group = self::DOCS[$doc] ?? (isset(self::GROUPS[$doc]) ? $doc : 'receipt');
        [$key, $default] = self::GROUPS[$group];
        $v = (string) Settings::get($key, $default);
        return self::valid($v) ? $v : $default;
    }

    /** @return array<string,string> группа → бумага */
    public static function all(): array
    {
        $out = [];
        foreach (array_keys(self::GROUPS) as $g) {
            $out[$g] = self::paper($g);
        }
        return $out;
    }

    /**
     * Сохранить выбор (группа → бумага); неизвестные группы и бумага пропускаются. Пишет только изменённое.
     *
     * @return list<string> что поменялось («paper_receipt=80») — для журнала
     */
    public static function save(array $choice): array
    {
        $changed = [];
        foreach (self::GROUPS as $g => [$key, $default]) {
            $v = is_string($choice[$g] ?? null) ? $choice[$g] : '';
            if (!self::valid($v) || $v === self::paper($g)) {
                continue;
            }
            Settings::set($key, $v);
            $changed[] = $key . '=' . $v;
        }
        return $changed;
    }
}
