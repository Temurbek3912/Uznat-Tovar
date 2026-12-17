<?php

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Config;
use App\Core\View;

/**
 * Служебные страницы разработчика — только в режиме разработки (Config::debug(), APP_DEBUG). В программе у магазина
 * их нет: адрес отвечает 404, как несуществующий.
 */
class DevController
{
    /** Образец дизайн-системы 2.0 (этап 7.1): все компоненты в светлой и тёмной теме рядом. */
    public function ui(): void
    {
        if (!Config::debug()) {
            http_response_code(404);
            View::render('errors/404', [], withLayout: false);
            return;
        }
        Auth::requireLogin();
        View::render('dev/ui');
    }
}
