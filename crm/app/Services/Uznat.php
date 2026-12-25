<?php

namespace App\Services;

use App\Core\AppLog;
use App\Core\Config;
use App\Core\Paths;
use PDO;
use Throwable;

/**
 * Связка с «Узнать товар» (корень этого репозитория, app/api/routes_integration.py): CRM — главный источник товаров.
 *
 * - Сохранили товар в CRM → копия уходит в «Узнать товар» (название, цена, категория, штрихкод, фото, «снят с продажи»).
 *   Там у него артикул «crm-<id>», поэтому распознавание по фото сразу отвечает номером товара CRM.
 * - На «Продать» кнопка «По фото»: снимок с камеры уходит сюда (POST /sales/identify-photo), отсюда — в «Узнать товар»,
 *   ответ — номер товара CRM, и касса добавляет его, как после сканера.
 *
 * Настройка — адрес и общий секрет: config['uznat'] = ['url' => 'http://…:8000', 'token' => '…'] или переменные окружения
 * UZNAT_URL / UZNAT_TOKEN (docker-compose.crm.yml). Секрет тот же, что CRM_INTEGRATION_TOKEN у «Узнать товар», не короче 16.
 * Не настроено — связки просто нет: товары сохраняются, касса работает, кнопки «По фото» не видно.
 *
 * HTTP — без расширения curl (в установщике для Windows его может не быть): потоки PHP и multipart собираются здесь.
 */
final class Uznat
{
    public const HEADER = 'X-Integration-Token';
    public const MIN_TOKEN = 16;
    private const TIMEOUT_SYNC = 4;      // сохранение товара не должно «висеть», если «Узнать товар» выключен
    private const TIMEOUT_IDENTIFY = 20; // распознавание на процессоре без видеокарты — несколько секунд
    public const MAX_FRAME = 10 * 1024 * 1024;

    /** @return array{url: string, token: string} */
    public static function settings(): array
    {
        $cfg = Config::get('uznat', []);
        $cfg = is_array($cfg) ? $cfg : [];
        $url = (string) (($cfg['url'] ?? '') ?: (getenv('UZNAT_URL') ?: ''));
        $token = (string) (($cfg['token'] ?? '') ?: (getenv('UZNAT_TOKEN') ?: ''));
        return ['url' => rtrim(trim($url), '/'), 'token' => trim($token)];
    }

    /**
     * Адрес «Узнать товар» для БРАУЗЕРА (пункт меню «Узнать товар»): config['uznat']['public_url'] или UZNAT_PUBLIC_URL.
     * Не путать с url — тот для запросов CRM изнутри (в Docker это http://admin-api:8001, браузеру он не откроется).
     * Пусто или не http(s) — пункта в меню нет.
     */
    public static function publicUrl(): string
    {
        $cfg = Config::get('uznat', []);
        $url = trim((string) ((is_array($cfg) ? ($cfg['public_url'] ?? '') : '') ?: (getenv('UZNAT_PUBLIC_URL') ?: '')));
        return preg_match('#^https?://[^\s"\'<>]+$#i', $url) === 1 ? rtrim($url, '/') : '';
    }

    public static function enabled(): bool
    {
        $s = self::settings();
        return preg_match('#^https?://#i', $s['url']) === 1 && strlen($s['token']) >= self::MIN_TOKEN;
    }

    /** Проверка входящего секрета X-Integration-Token от «Узнать товар» за постоянное время. */
    public static function tokenMatches(?string $given): bool
    {
        if (!self::enabled() || $given === null) {
            return false;
        }
        $expected = self::settings()['token'];
        return hash_equals($expected, trim($given));
    }

    /**
     * Один запрос к «Узнать товар».
     * @param array<string, string> $fields  поля формы
     * @param array<string, array{name: string, type: string, data: string}> $files  файлы формы
     * @return array{status: int, json: ?array, error: ?string}
     */
    public static function request(string $method, string $path, array $fields = [], array $files = [], int $timeout = self::TIMEOUT_SYNC): array
    {
        if (!self::enabled()) {
            return ['status' => 0, 'json' => null, 'error' => 'disabled'];
        }
        $s = self::settings();
        $headers = [self::HEADER . ': ' . $s['token'], 'Accept: application/json'];
        $body = '';
        if ($method === 'POST') {
            $boundary = '----crm' . bin2hex(random_bytes(12));
            $body = self::multipart($boundary, $fields, $files);
            $headers[] = 'Content-Type: multipart/form-data; boundary=' . $boundary;
            $headers[] = 'Content-Length: ' . strlen($body);
        }
        $context = stream_context_create(['http' => [
            'method'        => $method,
            'header'        => implode("\r\n", $headers),
            'content'       => $body,
            'timeout'       => $timeout,
            'ignore_errors' => true,          // ответ 4xx/5xx тоже читаем: в нём понятная причина
        ]]);
        $raw = @file_get_contents($s['url'] . $path, false, $context);
        if ($raw === false) {
            return ['status' => 0, 'json' => null, 'error' => 'unreachable'];
        }
        $status = 0;
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];       // последний статус (после возможных перенаправлений)
            }
        }
        $json = json_decode($raw, true);
        return ['status' => $status, 'json' => is_array($json) ? $json : null, 'error' => $status >= 200 && $status < 300 ? null : 'http'];
    }

    /** @param array<string, string> $fields @param array<string, array{name: string, type: string, data: string}> $files */
    public static function multipart(string $boundary, array $fields, array $files): string
    {
        $out = '';
        foreach ($fields as $name => $value) {
            $out .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"" . self::q($name) . "\"\r\n\r\n" . $value . "\r\n";
        }
        foreach ($files as $name => $file) {
            $out .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"" . self::q($name) . '"; filename="' . self::q($file['name'])
                . "\"\r\nContent-Type: " . preg_replace('/[^\w\/.+-]/', '', $file['type']) . "\r\n\r\n" . $file['data'] . "\r\n";
        }
        return $out . "--{$boundary}--\r\n";
    }

    private static function q(string $s): string
    {
        return str_replace(['"', "\r", "\n"], '', $s);
    }

    /** Файл фото товара на диске по адресу из базы (/uploads/products/…); null — нет фото или файла. */
    public static function photoFile(?string $url): ?string
    {
        if (!$url || !preg_match('#^/uploads/products/([A-Za-z0-9_]{1,64}\.(jpg|jpeg|png|webp))$#', $url, $m)) {
            return null;
        }
        $path = Paths::uploads() . '/products/' . $m[1];
        return is_file($path) ? $path : null;
    }

    /** Поля формы для товара CRM (то, что нужно «Узнать товар»: закупка и остатки туда не уходят). */
    public static function productFields(PDO $db, int $id): ?array
    {
        $stmt = $db->prepare(
            'SELECT p.id, p.model, p.sale_price, p.barcode, p.is_active, p.photo, c.name AS category
             FROM products p LEFT JOIN categories c ON c.id = p.category_id WHERE p.id = :id'
        );
        $stmt->execute(['id' => $id]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        return [
            'crm_id'   => (string) (int) $row['id'],
            'name'     => (string) $row['model'],
            'price'    => (string) $row['sale_price'],
            'category' => (string) ($row['category'] ?? ''),
            'barcode'  => (string) ($row['barcode'] ?? ''),
            'active'   => ((int) $row['is_active']) === 1 ? '1' : '0',
            '_photo'   => (string) ($row['photo'] ?? ''),
        ];
    }

    /**
     * Выгрузить один товар. $photoChanged — фото сменили сейчас: добавить его к уже выгруженному товару
     * (при первой выгрузке фото уходит всегда — без него «Узнать товар» товар не заводит).
     * @return array{ok: bool, status: string, message: string}
     */
    public static function pushProduct(PDO $db, int $id, bool $photoChanged = false): array
    {
        $fields = self::productFields($db, $id);
        if ($fields === null) {
            return ['ok' => false, 'status' => 'not_found', 'message' => 'Товар не найден'];
        }
        $photo = self::photoFile($fields['_photo']);
        unset($fields['_photo']);
        $fields['photo_changed'] = $photoChanged ? '1' : '0';
        $files = [];
        if ($photo !== null) {
            $data = (string) @file_get_contents($photo);
            $ext = strtolower(pathinfo($photo, PATHINFO_EXTENSION));
            $type = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'image/jpeg';
            if ($data !== '') {
                $files['photo'] = ['name' => basename($photo), 'type' => $type, 'data' => $data];
            }
        }
        $r = self::request('POST', '/api/v1/integration/crm/products', $fields, $files);
        if ($r['error'] === null) {
            $status = (string) ($r['json']['status'] ?? 'ok');
            return ['ok' => true, 'status' => $status, 'message' => implode(' ', (array) ($r['json']['warnings'] ?? []))];
        }
        $detail = $r['json']['detail'] ?? null;
        $message = is_array($detail) ? (string) ($detail['message'] ?? '') : (string) ($detail ?? $r['error']);
        return ['ok' => false, 'status' => (string) ($r['json']['code'] ?? $r['error']), 'message' => $message];
    }

    /** То же при сохранении товара: ошибка связки не мешает CRM — только запись в журнал программы. */
    public static function pushQuietly(PDO $db, int $id, bool $photoChanged = false): void
    {
        if (!self::enabled()) {
            return;
        }
        try {
            $r = self::pushProduct($db, $id, $photoChanged);
            if (!$r['ok']) {
                AppLog::write("uznat: товар {$id} не выгружен: {$r['status']} {$r['message']}");
            }
        } catch (Throwable $e) {
            AppLog::write("uznat: товар {$id} не выгружен: " . $e->getMessage());
        }
    }

    /**
     * Все товары филиала (или все) — для кнопки «Выгрузить все» и scripts/uznat_sync.php.
     * @return array{sent: int, queued: int, updated: int, skipped: int, failed: int, errors: list<string>}
     */
    public static function pushAll(PDO $db, ?int $branchId = null): array
    {
        $sql = 'SELECT id, model FROM products' . ($branchId ? ' WHERE branch_id = :b' : '') . ' ORDER BY id';
        $stmt = $db->prepare($sql);
        $stmt->execute($branchId ? ['b' => $branchId] : []);
        $sum = ['sent' => 0, 'queued' => 0, 'updated' => 0, 'skipped' => 0, 'failed' => 0, 'errors' => []];
        foreach ($stmt->fetchAll() as $row) {
            $r = self::pushProduct($db, (int) $row['id']);
            $sum['sent']++;
            if (!$r['ok']) {
                $sum['failed']++;
                $sum['errors'][] = $row['model'] . ': ' . ($r['message'] ?: $r['status']);
                if ($r['status'] === 'unreachable' || $r['status'] === 'disabled') {
                    break;                         // «Узнать товар» недоступен — дальше будет то же самое
                }
            } elseif ($r['status'] === 'queued') {
                $sum['queued']++;
            } elseif ($r['status'] === 'skipped') {
                $sum['skipped']++;
            } else {
                $sum['updated']++;
            }
        }
        return $sum;
    }

    /**
     * Снимок с кассы → ответ «Узнать товар»: ['status' => matched|uncertain|unknown|empty_catalog|error, 'ids' => [...]].
     * ids — номера товаров CRM: при matched один, при uncertain — варианты для выбора (лучший первым).
     */
    public static function identify(string $data, string $type): array
    {
        $r = self::request('POST', '/api/v1/integration/crm/identify', [],
            ['file' => ['name' => 'frame.jpg', 'type' => $type, 'data' => $data]], self::TIMEOUT_IDENTIFY);
        if ($r['error'] !== null || !is_array($r['json'])) {
            return ['status' => 'error', 'ids' => [], 'reason' => $r['error'] ?? 'bad_answer'];
        }
        $j = $r['json'];
        $ids = [];
        if (($j['status'] ?? '') === 'matched' && isset($j['product']['crm_id'])) {
            $ids[] = (int) $j['product']['crm_id'];
        }
        foreach ((array) ($j['candidates'] ?? []) as $c) {
            if (isset($c['crm_id']) && !in_array((int) $c['crm_id'], $ids, true)) {
                $ids[] = (int) $c['crm_id'];
            }
        }
        return ['status' => (string) ($j['status'] ?? 'unknown'), 'ids' => array_values(array_filter($ids, static fn(int $i): bool => $i > 0))];
    }
}
