@echo off
REM L4 - Dream Job : diagnostic complet
cd /d "%~dp0"
php artisan l4:doctor
echo.
pause
