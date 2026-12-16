<?php

declare(strict_types=1);

/**
 * Связка с «Узнать товар» (App\Services\Uznat) — без базы и без сети:
 *     php tests/uznat_test.php
 * Код возврата 0 — всё прошло. Живой обмен с «Узнать товар» проверяется запуском обеих программ (docker-compose.crm.yml).
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Только из командной строки.\n");
}

require dirname(__DIR__) . '/app/autoload.php';

use App\Services\Uznat;

// Пустой файл настроек: связка берёт адрес и секрет из UZNAT_URL / UZNAT_TOKEN, которые тест меняет сам.
$cfg = tempnam(sys_get_temp_dir(), 'uznat_cfg');
file_put_contents($cfg, "<?php return [];\n");
putenv('QARZ_CONFIG=' . $cfg);
register_shutdown_function(static fn() => @unlink($cfg));

$passed = 0;
$failed = 0;

function check(string $name, bool $ok): void
{
    global $passed, $failed;
    if ($ok) {
        $passed++;
        return;
    }
    $failed++;
    echo "  ПАДЕНИЕ: {$name}\n";
}

echo "Uznat::enabled\n";
putenv('UZNAT_URL');
putenv('UZNAT_TOKEN');
check('без настроек связка выключена', !Uznat::enabled());
putenv('UZNAT_URL=http://api:8000/');
putenv('UZNAT_TOKEN=short');
check('короткий секрет не включает связку', !Uznat::enabled());
putenv('UZNAT_TOKEN=0123456789abcdef');
check('адрес и секрет от 16 символов — включена', Uznat::enabled());
check('косая черта в конце адреса убирается', Uznat::settings()['url'] === 'http://api:8000');
putenv('UZNAT_URL=ftp://api');
check('адрес только http(s)', !Uznat::enabled());
putenv('UZNAT_URL');
putenv('UZNAT_TOKEN');
check('выключенная связка не ходит в сеть', Uznat::request('GET', '/x')['error'] === 'disabled');

echo "Uznat::publicUrl\n";
putenv('UZNAT_PUBLIC_URL');
check('нет адреса — нет пункта меню', Uznat::publicUrl() === '');
putenv('UZNAT_PUBLIC_URL=http://localhost:8000/');
check('адрес для меню без косой черты', Uznat::publicUrl() === 'http://localhost:8000');
foreach (['javascript:alert(1)', 'localhost:8000', 'http://a b', 'http://x"y'] as $bad) {
    putenv('UZNAT_PUBLIC_URL=' . $bad);
    check("плохой адрес меню не проходит: {$bad}", Uznat::publicUrl() === '');
}
putenv('UZNAT_PUBLIC_URL');

echo "Uznat::multipart\n";
$body = Uznat::multipart('BND', ['name' => 'Платье', 'crm_id' => '7'], ['photo' => ['name' => 'a"b.jpg', 'type' => 'image/jpeg', 'data' => "\xFF\xD8xx"]]);
check('поле с UTF-8 как есть', str_contains($body, "name=\"name\"\r\n\r\nПлатье\r\n"));
check('файл с типом', str_contains($body, "filename=\"ab.jpg\"\r\nContent-Type: image/jpeg\r\n\r\n\xFF\xD8xx\r\n"));
check('кавычки из имени файла убраны', !str_contains($body, 'a"b'));
check('закрывающая граница', str_ends_with($body, "--BND--\r\n"));

echo "Uznat::photoFile\n";
check('пусто — нет фото', Uznat::photoFile(null) === null && Uznat::photoFile('') === null);
check('выход из папки не проходит', Uznat::photoFile('/uploads/products/../../config/config.php') === null);
check('чужая папка не проходит', Uznat::photoFile('/uploads/clients/abc.jpg') === null);
check('несуществующий файл — null', Uznat::photoFile('/uploads/products/nofile_' . bin2hex(random_bytes(4)) . '.jpg') === null);

echo "\nИтого: прошло {$passed}, упало {$failed}\n";
exit($failed ? 1 : 0);
