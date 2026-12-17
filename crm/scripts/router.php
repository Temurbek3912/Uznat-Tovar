<?php

/**
 * Роутер для встроенного сервера PHP:  php -S 127.0.0.1:8000 -t public scripts/router.php
 *
 * Без него `php -S` сам отдаёт 404 на любой адрес, похожий на файл (с точкой в конце): поэтому
 * не работали «Экспорт в CSV» (/reports/export.csv) и «Скачать резервную копию» (/settings/backup.sql).
 * .htaccess встроенный сервер не читает, поэтому правило «есть файл — отдать, иначе index.php» — здесь.
 *
 * Существующие статические файлы (css, js, картинки, загруженные фото) отдаются как есть.
 * Любой .php, кроме единой точки входа, НЕ исполняется — даже если он как-то оказался в public/uploads.
 */

$public = realpath(__DIR__ . '/../public');
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));

// Этап 7.14: файлы (стили, фото товаров, логотип) по сети — только разрешённому устройству. Страницы проверяет
// сам index.php. Проверяем всё, что ниже отдаётся мимо index.php: загрузки и любые файлы из public.
require __DIR__ . '/../app/autoload.php';
$asFile = str_starts_with($path, '/uploads/') || (!str_ends_with(strtolower($path), '.php') && is_file($public . $path));
if ($asFile && !\App\Core\DeviceGate::fileAllowed($path)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    return true;
}

// Фото клиентов (бывают снимки паспортов) веб-сервер сам не отдаёт, даже если файл остался в старой папке
// public/uploads/clients: только маршрут /uploads/clients/{file} с проверкой входа (ClientController::photo).
$isClientPhoto = str_starts_with(strtolower(str_replace('\\', '/', $path)), '/uploads/clients/');

// Desktop-версия (этап 6) держит загрузки вне папки программы (QARZ_UPLOADS_DIR, см. App\Core\Paths): фото товаров и
// логотип отдаём отсюда сами — только картинки, только внутри этой папки.
$uploadsDir = getenv('QARZ_UPLOADS_DIR');
if (!$isClientPhoto && is_string($uploadsDir) && $uploadsDir !== '' && str_starts_with($path, '/uploads/')) {
    $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'];
    $base = realpath($uploadsDir);
    $file = $base !== false ? realpath($base . substr($path, strlen('/uploads'))) : false;
    $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if ($file !== false && is_file($file) && isset($types[$ext]) && str_starts_with($file, $base . DIRECTORY_SEPARATOR)) {
        header('Content-Type: ' . $types[$ext]);
        header('Content-Length: ' . filesize($file));
        header('Cache-Control: private, max-age=86400');
        header('X-Content-Type-Options: nosniff');
        readfile($file);
        return true;
    }
    http_response_code(404);
    return true;
}

if ($path !== '/' && !$isClientPhoto && !str_ends_with(strtolower($path), '.php')) {
    $file = realpath($public . $path);
    if ($file !== false && is_file($file) && str_starts_with($file, $public . DIRECTORY_SEPARATOR)) {
        return false; // встроенный сервер отдаст файл сам, с правильным типом
    }
}

$_SERVER['SCRIPT_NAME'] = '/index.php';
require $public . '/index.php';
