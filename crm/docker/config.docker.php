<?php
/**
 * Конфигурация для Docker-среды разработки (docker compose up).
 * Подключается через переменную окружения QARZ_CONFIG — config/config.php на диске не нужен и не трогается.
 */

// «Этот компьютер» (этап 7.13, App\Core\LocalAccess). В Docker запрос с хоста приходит не с 127.0.0.1, а от шлюза сети.
// Доверяем одному этому адресу (не всей подсети — в ней другие контейнеры) и только пока порт проброшен на 127.0.0.1.
$localClients = [];
if (getenv('QARZ_PUBLISH_BIND') === '127.0.0.1') {
    foreach (@file('/proc/net/route') ?: [] as $line) {
        $col = preg_split('/\s+/', trim($line));
        if (($col[1] ?? '') === '00000000' && preg_match('/^[0-9A-F]{8}$/', $col[2] ?? '') && $col[2] !== '00000000') {
            $localClients[] = implode('.', array_reverse(array_map('hexdec', str_split($col[2], 2))));
        }
    }
}

return [
    'local_clients' => $localClients,
    'db' => [
        'host'     => getenv('QARZ_DB_HOST') ?: 'db',
        'port'     => (int) (getenv('QARZ_DB_PORT') ?: 3306),
        'database' => getenv('QARZ_DB_NAME') ?: 'qarz_pro',
        'user'     => getenv('QARZ_DB_USER') ?: 'qarz',
        'password' => getenv('QARZ_DB_PASSWORD') ?: 'qarz',
        'charset'  => 'utf8mb4',
    ],
    'company' => [
        'name' => 'ShopBase', // своё название владелец задаёт в «Настройки → Магазин»
    ],
    // Связка с «Узнать товар» (app/Services/Uznat.php): docker-compose.crm.yml в корне задаёт UZNAT_URL и UZNAT_TOKEN.
    'uznat' => [
        'url'   => getenv('UZNAT_URL') ?: '',
        'token' => getenv('UZNAT_TOKEN') ?: '',
        'public_url' => getenv('UZNAT_PUBLIC_URL') ?: '',   // для пункта меню «Узнать товар» в браузере
    ],
    'force_https_cookies'   => false,
    'login_max_attempts'    => 5,
    'login_lockout_minutes' => 15,
    'session_idle_minutes'  => 30,
    'overdue_critical_days' => 14,
    // Режим разработки: образец компонентов /dev/ui (этап 7.1). У магазина (установщик, config.php) его нет.
    'app_debug'             => true,
];
