<?php

namespace App\Services;

/**
 * Период «Отчётов» (этап 7.9, макет 13): Сегодня / Неделя / Месяц / Год / Свой период.
 * Адрес — те же ?from=ГГГГ-ММ-ДД&to=ГГГГ-ММ-ДД, что и раньше (старые ссылки и выгрузка CSV не меняются);
 * кнопки периода — просто готовые from/to. По умолчанию — текущий месяц (как было в «Отчётах»).
 */
final class ReportPeriod
{
    public const PRESETS = ['today', 'week', 'month', 'year'];

    /** @return array<string, array{0:string,1:string}> ключ → [from, to] */
    public static function presets(?string $today = null): array
    {
        $t = new \DateTimeImmutable($today ?? date('Y-m-d'));
        $d = $t->format('Y-m-d');
        return [
            'today' => [$d, $d],
            'week'  => [$t->modify('-6 days')->format('Y-m-d'), $d],
            'month' => [$t->format('Y-m-01'), $d],
            'year'  => [$t->format('Y-01-01'), $d],
        ];
    }

    /**
     * Читает ?from=&to= (неверная дата — по умолчанию), меняет местами, если перепутаны.
     * @return array{from:string, to:string, key:string}  key — today|week|month|year|custom
     */
    public static function resolve(array $get): array
    {
        $presets = self::presets();
        $ok = static fn ($v): bool => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) === 1 && strtotime($v) !== false;
        $from = $ok($get['from'] ?? null) ? (string) $get['from'] : $presets['month'][0];
        $to = $ok($get['to'] ?? null) ? (string) $get['to'] : $presets['month'][1];
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $key = 'custom';
        foreach ($presets as $k => [$pf, $pt]) {
            if ($pf === $from && $pt === $to) {
                $key = $k;
                break;
            }
        }
        return ['from' => $from, 'to' => $to, 'key' => $key];
    }

    /** Период той же длины непосредственно перед [$from, $to] — для «▲ 12% к прошлому периоду». */
    public static function previous(string $from, string $to): array
    {
        $fromDate = new \DateTimeImmutable($from);
        $days = (new \DateTimeImmutable($to))->diff($fromDate)->days + 1;
        $prevTo = $fromDate->modify('-1 day');
        return [$prevTo->modify('-' . ($days - 1) . ' days')->format('Y-m-d'), $prevTo->format('Y-m-d')];
    }

    /** Сколько дней в периоде (для подписи и выбора «по дням / по месяцам» на графике). */
    public static function days(string $from, string $to): int
    {
        return (new \DateTimeImmutable($to))->diff(new \DateTimeImmutable($from))->days + 1;
    }
}
