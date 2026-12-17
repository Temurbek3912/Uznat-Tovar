@echo off
chcp 65001 >nul
cd /d "%~dp0"
echo ShopBase - sborka ustanovshchika. Nuzhen internet. Ne zakryvayte okno.
echo.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0make_installer.ps1" %*
echo.
pause
