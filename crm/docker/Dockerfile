# Среда разработки ShopBase: тот же PHP 8.3 и встроенный сервер `php -S`, что и в установщике для Windows.
FROM php:8.3-cli

RUN apt-get update \
 && apt-get install -y --no-install-recommends libpng-dev libjpeg62-turbo-dev libfreetype6-dev libwebp-dev mariadb-client unzip \
 && docker-php-ext-configure gd --with-jpeg --with-freetype --with-webp \
 && docker-php-ext-install -j"$(nproc)" pdo_mysql gd \
 && rm -rf /var/lib/apt/lists/*

# Те же настройки, что пишет installer/launcher/launch.ps1 (Write-PhpIni).
COPY php.ini /usr/local/etc/php/conf.d/qarz.ini

WORKDIR /app
EXPOSE 8000
CMD ["sh", "-c", "php scripts/migrate.php && exec php -S 0.0.0.0:8000 -t public scripts/router.php"]
