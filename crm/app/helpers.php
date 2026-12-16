<?php

/**
 * Короткая глобальная обёртка над App\Core\I18n::t() — чтобы в шаблонах
 * писать t('nav.clients'), а не полное \App\Core\I18n::t('nav.clients').
 * Обычные функции автозагрузчик (app/autoload.php) не подхватывает — он
 * ищет только классы, поэтому этот файл подключается явно один раз в
 * public/index.php, сразу после автозагрузки.
 */
function t(string $key, array $params = []): string
{
    return \App\Core\I18n::t($key, $params);
}
