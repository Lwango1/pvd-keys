@echo off
setlocal
cd /d "%~dp0"

if not exist "web\index.php" (
    echo Erreur : web\index.php est introuvable. Placez ce script dans le dossier du projet.
    pause
    exit /b 1
)

where php >nul 2>nul
if errorlevel 1 (
    echo Erreur : PHP est introuvable. Installez PHP et ajoutez-le au PATH.
    pause
    exit /b 1
)

powershell -NoProfile -Command "$client = New-Object System.Net.Sockets.TcpClient; try { $client.Connect('127.0.0.1', 7380); exit 0 } catch { exit 1 } finally { $client.Dispose() }" >nul 2>nul
if errorlevel 1 (
    echo Demarrage du serveur PHP local sur le port 7380...
    start "Olive PVD - Serveur PHP" /D "%~dp0" php -S 127.0.0.1:7380 -t web
    timeout /t 2 /nobreak >nul
)

echo Ouverture d'Olive PVD dans le navigateur par defaut.
start "" "http://127.0.0.1:7380/"
echo Si le serveur vient d'etre demarre, gardez sa fenetre ouverte.
echo Fermez-la avec Ctrl+C pour arreter le serveur PHP.
