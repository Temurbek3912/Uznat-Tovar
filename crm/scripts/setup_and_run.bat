@echo off
setlocal enabledelayedexpansion
REM =====================================================================
REM  ShopBase — установка и запуск в один клик (ручная установка; магазину — установщик, docs/INSTALLER.md).
REM
REM  Что делает по порядку:
REM    1) Запускает scripts\setup.php — тот создаёт базу данных (если её
REM       нет), накатывает структуру и миграции (владельца программа
REM       попросит создать при первом открытии), пишет
REM       config\config.php.
REM    2) Проверяет, свободен ли порт 8000 — если занят чем-то другим
REM       (частый случай, этот порт любят многие программы), пробует
REM       следующий по номеру, пока не найдёт свободный.
REM    3) Запускает встроенный сервер PHP В ОТДЕЛЬНОМ окне и ждёт, пока
REM       он реально начнёт отвечать — и только ПОСЛЕ ЭТОГО открывает
REM       браузер. Раньше браузер открывался раньше сервера "на глаз"
REM       (через timeout 2 секунды) — если сервер за это время не успевал
REM       подняться, или если порт был занят чем-то посторонним, браузер
REM       открывал не ту страницу или пустую ошибку.
REM
REM  Если поменяли пути к проекту/PHP/MySQL — правьте ИХ ЗДЕСЬ (ниже) И
REM  в scripts\setup.php (там свои константы PROJECT_DIR/MYSQL_BIN/DB_*) —
REM  два места, к сожалению, не связаны автоматически.
REM =====================================================================

title ShopBase — установка и запуск

set PHP_EXE=H:\php\php.exe
set PROJECT_DIR=H:\qarz-pro
set PUBLIC_DIR=%PROJECT_DIR%\public
set SETUP_SCRIPT=%PROJECT_DIR%\scripts\setup.php
set SERVER_HOST=localhost
set SERVER_PORT=8000

echo =====================================================================
echo  ShopBase — установка и запуск
echo =====================================================================
echo.

if not exist "%PHP_EXE%" (
    echo [ОШИБКА] Не найден php.exe по пути: %PHP_EXE%
    echo Поправьте строку "set PHP_EXE=" в начале этого файла.
    pause
    exit /b 1
)

if not exist "%SETUP_SCRIPT%" (
    echo [ОШИБКА] Не найден setup.php по пути: %SETUP_SCRIPT%
    echo Поправьте строку "set PROJECT_DIR=" в начале этого файла.
    pause
    exit /b 1
)

echo --- Шаг 1 из 3: настройка базы данных и конфигурации ---
"%PHP_EXE%" "%SETUP_SCRIPT%"

if errorlevel 1 (
    echo.
    echo [ОШИБКА] Настройка завершилась с ошибкой — сервер запускать не буду.
    echo Смотрите сообщение выше, исправьте и запустите этот файл ещё раз.
    pause
    exit /b 1
)

echo.
echo --- Шаг 2 из 3: ищу свободный порт ---

set PORT_TRIES=0
:check_port
netstat -ano | findstr /C:":%SERVER_PORT% " | findstr "LISTENING" >nul
if not errorlevel 1 (
    echo Порт %SERVER_PORT% уже занят другой программой — пробую следующий.
    set /a SERVER_PORT=%SERVER_PORT%+1
    set /a PORT_TRIES=%PORT_TRIES%+1
    if !PORT_TRIES! GEQ 20 (
        echo [ОШИБКА] Не нашёл свободный порт за 20 попыток. Освободите порт
        echo 8000 ^(закройте программу, которая его использует^) и запустите снова.
        pause
        exit /b 1
    )
    goto check_port
)
echo Использую порт %SERVER_PORT%.

echo.
echo --- Шаг 3 из 3: запуск сервера ---
echo Сервер откроется в отдельном окне с названием "ShopBase — сервер".
echo Не закрывайте то окно, пока работаете в программе — закрыть его можно
echo будет, когда закончите (или просто оставить работать дальше).
echo.

cd /d "%PROJECT_DIR%"
start "ShopBase — сервер" /MIN "%PHP_EXE%" -S %SERVER_HOST%:%SERVER_PORT% -t "%PUBLIC_DIR%" "%~dp0router.php"

REM Ждём, пока сервер реально начнёт слушать порт (обычно доли секунды),
REM и только тогда открываем браузер — вместо того чтобы гадать на
REM фиксированной паузе.
set WAIT_TRIES=0
:wait_server
timeout /t 1 /nobreak >nul
netstat -ano | findstr /C:":%SERVER_PORT% " | findstr "LISTENING" >nul
if errorlevel 1 (
    set /a WAIT_TRIES=%WAIT_TRIES%+1
    if !WAIT_TRIES! GEQ 15 (
        echo [ОШИБКА] Сервер не поднялся за 15 секунд. Посмотрите в окне
        echo "ShopBase — сервер" — там обычно видна причина.
        pause
        exit /b 1
    )
    goto wait_server
)

echo Сервер готов, открываю браузер...
start "" "http://%SERVER_HOST%:%SERVER_PORT%/"

echo.
echo Готово. Если браузер открыл не ту страницу — проверьте адресную
echo строку: должно быть именно http://%SERVER_HOST%:%SERVER_PORT%/
echo.
pause
