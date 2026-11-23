@echo off
REM =====================================================================
REM  L4 - Dream Job : demarrage complet (planificateur + worker + dashboard)
REM  Double-cliquez ce fichier. Fermez les fenetres avec Ctrl+C.
REM =====================================================================
cd /d "%~dp0"

echo [L4] Lancement du planificateur (l4:sync toutes les 3 min, tokens, analytics)...
start "L4 - Planificateur" cmd /k php artisan schedule:work

echo [L4] Lancement du worker d'uploads (file l4-database)...
start "L4 - Worker d'uploads" cmd /k php artisan queue:work l4-database --timeout=3600 --tries=5

timeout /t 3 /nobreak >nul
echo [L4] Ouverture du dashboard...
start http://l4.ytauto.local/

echo.
echo [L4] Astuce : php artisan l4:doctor pour un diagnostic complet.
pause
