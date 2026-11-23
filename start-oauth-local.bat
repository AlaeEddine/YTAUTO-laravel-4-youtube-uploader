@echo off
REM Serveur loopback dedie a l'OAuth Google (et TikTok). Gardez cette fenetre
REM OUVERTE pendant la connexion des chaines.
REM
REM *** CORRECTIF « Erreur 400 : redirect_uri_mismatch » — regle EXACTE ***
REM Google n'accepte en http QUE les hotes de bouclage. Pour un client OAuth
REM « Application Web », la correspondance est OCTET PAR OCTET : l'HOTE compte
REM (localhost et 127.0.0.1 sont DEUX URI differentes), le PORT compte, le
REM CHEMIN compte et le SLASH FINAL compte. La regle « le port de bouclage est
REM ignore » n'existe QUE pour les clients « Application de bureau » (Desktop).
REM Un client Web nouvellement cree n'a AUCUNE URI pre-enregistree.
REM
REM => AVANT la connexion, dans CHAQUE projet Google Cloud (FR et AR) :
REM    API et Services > Identifiants > votre client OAuth >
REM    « URI de redirection autorisees » > AJOUTER (a l'identique) :
REM      http://127.0.0.1:8000/
REM      http://localhost:8000/
REM
REM L4 envoie l'origine EXACTE du navigateur (http://127.0.0.1:8000/ ou
REM http://localhost:8000/ selon l'hote utilise) : le retour OAuth atterrit
REM TOUJOURS sur ce serveur, et l'ancienne route /oauth/callback reste active
REM si vous avez declares cette variante dans la console.
REM
REM YouTube : http://127.0.0.1:8000/l4/oauth/fr  (ou /ar)
REM TikTok  : http://127.0.0.1:8000/l4/social/oauth/tiktok/fr  (ou /ar)
cd /d "%~dp0"
echo.
echo   1) Verifiez dans la console Google Cloud de CHAQUE projet (FR et AR) :
echo      API et Services ^> Identifiants ^> client OAuth ^> URI de redirection autorisees :
echo        http://127.0.0.1:8000/   ET   http://localhost:8000/   (slash final compris)
echo   2) Connectez les chaines depuis CE serveur (gardez la fenetre ouverte) :
echo.
echo      YouTube : http://127.0.0.1:8000/l4/oauth/fr   (ou /ar)
echo      TikTok  : http://127.0.0.1:8000/l4/social/oauth/tiktok/fr   (ou /ar)
echo.
echo      Retour OAuth intercepte automatiquement sur http://127.0.0.1:8000/
echo.
set "PHP=C:\xampp\php\php.exe"
if not exist "%PHP%" set "PHP=php"
netstat -ano | findstr /R /C:":8000 .*LISTENING" >nul 2>&1
if not errorlevel 1 (
    echo [ATTENTION] Le port 8000 est deja occupe : fermez l'autre serveur
    echo              ou ajoutez aussi son URI dans la console Google Cloud.
    echo.
)
"%PHP%" artisan serve --host=127.0.0.1 --port=8000
pause
