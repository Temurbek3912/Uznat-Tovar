<?php

/**
 * Автозагрузка классов без Composer — работает на любом обычном PHP-хостинге
 * без SSH-доступа. Пространство имён App\Foo\Bar соответствует файлу
 * app/Foo/Bar.php (правило PSR-4 вручную, без внешних зависимостей).
 */
spl_autoload_register(function (string $class) {
    $prefix = 'App\\';
    if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = dirname(__DIR__) . '/app/' . str_replace('\\', '/', $relative) . '.php';

    if (file_exists($path)) {
        require $path;
    }
});
