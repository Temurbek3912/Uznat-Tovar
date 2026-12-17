<?php

namespace App\Core;

/**
 * Рендеринг шаблонов. Раньше HTML, PHP и SQL были перемешаны в одном файле —
 * теперь View отвечает только за вывод, а данные ему подаёт контроллер.
 */
class View
{
    public static function render(string $template, array $data = [], bool $withLayout = true): void
    {
        $viewPath = dirname(__DIR__) . '/Views/' . $template . '.php';

        if (!file_exists($viewPath)) {
            http_response_code(500);
            die(I18n::t('fatal.template_not_found', ['template' => $template]));
        }

        extract($data, EXTR_SKIP);

        ob_start();
        require $viewPath;
        $content = ob_get_clean();

        if ($withLayout) {
            $layoutPath = dirname(__DIR__) . '/Views/layout.php';
            require $layoutPath;
        } else {
            echo $content;
        }
    }

    /** Экранирование для вывода в HTML — используется в каждом шаблоне. */
    public static function e(?string $value): string
    {
        return htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
    }

    /**
     * Данные для скрипта страницы: <script type="application/json" id="…"> — браузер его не выполняет, поэтому
     * строгий CSP (script-src 'self') не мешает, а сам скрипт (файл в /assets/js) читает JSON.parse(el.textContent).
     * HEX-флаги не дают строке из базы закрыть тег </script> или сломать разметку.
     */
    public static function data(string $id, mixed $data): string
    {
        $json = json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return '<script type="application/json" id="' . self::e($id) . '">' . $json . '</script>';
    }

    /**
     * Пустое состояние списка: значок, текст и (необязательно) главное действие — «Добавьте первый товар».
     * $text и $actionLabel — уже переведённые строки (t()), экранируются здесь.
     */
    public static function emptyState(string $icon, string $text, ?string $actionHref = null, ?string $actionLabel = null, ?string $hint = null): string
    {
        $html = '<div class="empty-state"><div class="empty-icon">' . Icon::svg($icon) . '</div>'
            . '<p class="empty-title">' . self::e($text) . '</p>';
        if ($hint !== null && $hint !== '') {
            $html .= '<p class="empty-hint">' . self::e($hint) . '</p>';
        }
        if ($actionHref !== null && $actionLabel !== null) {
            $html .= '<a class="btn btn-primary" href="' . self::e($actionHref) . '">' . Icon::svg('plus') . ' ' . self::e($actionLabel) . '</a>';
        }
        return $html . '</div>';
    }

    /** Сумма для поля с маской денег (data-money): «1 250 000», пусто для нуля, если $blankZero. */
    public static function moneyInput($value, bool $blankZero = false): string
    {
        $v = (float) $value;
        if ($blankZero && abs($v) < 0.005) {
            return '';
        }
        $dec = abs($v - round($v)) >= 0.005 ? 2 : 0;
        return number_format($v, $dec, ',', ' ');
    }

    /**
     * Значок надёжности клиента A/B/C/D (App\Services\ClientRisk); без истории — пустая строка.
     * @param array{grade:?string, max_late:int, current_late:int}|null $rating
     */
    public static function gradeBadge(?array $rating): string
    {
        $g = $rating['grade'] ?? null;
        if ($g === null) {
            return '';
        }
        $title = t('rating.title_' . strtolower($g), ['max' => (int) $rating['max_late'], 'now' => (int) $rating['current_late']]);
        return '<span class="badge grade grade-' . strtolower($g) . '" title="' . self::e($title) . '">'
            . '<span class="sr-only">' . self::e(t('rating.label')) . ' </span>' . $g . '</span>';
    }

    /** Форматирование денежной суммы: 1234567 -> "1 234 567 сум" (или "so'm" на узбекском) */
    public static function money($value): string
    {
        // Режим скрытности (этап 7.3): на страницах-«зонах» сумма не попадает в HTML.
        if (Privacy::masked()) {
            return Privacy::maskHtml();
        }
        return number_format((float) $value, 0, '.', ' ') . ' ' . t('common.currency');
    }

    /** Заглавные буквы для фото-заглушки — одна буква для клиента, до двух для товара. */
    public static function initials(string $name, int $count = 1): string
    {
        $words = preg_split('/\s+/u', trim($name)) ?: [];
        $letters = '';
        foreach (array_slice($words, 0, $count) as $w) {
            $letters .= mb_strtoupper(mb_substr($w, 0, 1));
        }
        return $letters !== '' ? $letters : '?';
    }

    /**
     * Один из нескольких фирменных градиентов для фото-заглушки — выбирается
     * стабильно по имени/названию (одно и то же имя всегда получает один и
     * тот же цвет), просто чтобы список карточек без фото не был монотонным.
     */
    public static function avatarGradient(string $seed): string
    {
        $palette = [
            // Этап 7.15: оттенки темнее прежних — белые буквы поверх давали 3.7–4.4:1 вместо 4.5:1.
            ['#7a3a66', '#4e1e44'], // plum
            ['#3f6075', '#27404f'], // blue
            ['#9a6020', '#6f4418'], // copper
            ['#41694f', '#294a38'], // green
            ['#8c463f', '#66302c'], // terracotta
            ['#5b5075', '#39314e'], // indigo
        ];
        $i = crc32($seed) % count($palette);
        [$from, $to] = $palette[$i];
        return "linear-gradient(145deg, {$from} 0%, {$to} 100%)";
    }

    /**
     * Короткий значок изменения в процентах между текущим и предыдущим
     * значением — используется в отчётах для сравнения периодов.
     * Возвращает null, если предыдущее значение было нулевым (сравнивать не с чем).
     */
    public static function delta(float $current, float $previous): ?string
    {
        if ($previous == 0.0) {
            return null;
        }

        $pct = round((($current - $previous) / $previous) * 100);
        if ($pct == 0) {
            return '<span style="font-size:12px; color:var(--ink-secondary);">' . I18n::t('delta.same') . '</span>';
        }

        $tone = $pct > 0 ? 'success' : 'danger';
        $arrow = $pct > 0 ? '↑' : '↓';
        return '<span style="font-size:12px; color:var(--' . $tone . ');">' . $arrow . ' ' . I18n::t('delta.vs_prev', ['pct' => abs($pct)]) . '</span>';
    }
}
