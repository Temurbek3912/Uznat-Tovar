<?php

namespace App\Core;

/**
 * Лёгкий роутер. Заменяет старую систему main.php?act=1..9, где по номеру
 * было невозможно понять, что делает раздел. Теперь маршруты — это понятные
 * человеку строки: /dashboard, /clients, /products/barcode и т.д.
 */
class Router
{
    private array $routes = [];

    public function get(string $path, callable $handler): void
    {
        $this->routes['GET'][$path] = $handler;
    }

    public function post(string $path, callable $handler): void
    {
        $this->routes['POST'][$path] = $handler;
    }

    public function dispatch(string $method, string $uri): void
    {
        $path = parse_url($uri, PHP_URL_PATH);
        $path = rtrim($path, '/');
        if ($path === '') {
            $path = '/';
        }

        // 1) Точное совпадение — самый частый и самый быстрый случай.
        if (isset($this->routes[$method][$path])) {
            ($this->routes[$method][$path])();
            return;
        }

        // 2) Маршруты с параметрами вида /products/{id}/barcode.
        foreach ($this->routes[$method] ?? [] as $pattern => $handler) {
            if (strpos($pattern, '{') === false) {
                continue;
            }
            $regex = '#^' . preg_replace('/\{[a-zA-Z_]+\}/', '([^/]+)', $pattern) . '$#';
            if (preg_match($regex, $path, $matches)) {
                array_shift($matches);
                $handler(...$matches);
                return;
            }
        }

        http_response_code(404);
        View::render('errors/404', [], withLayout: false);
    }
}
