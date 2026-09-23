@echo off
setlocal EnableDelayedExpansion
cd /d "%~dp0"

where php >nul 2>nul
if errorlevel 1 goto nophp

set "LAN_IP="
for /f "tokens=2 delims=:" %%i in ('ipconfig ^| findstr /c:"IPv4 Address"') do (
    if not defined LAN_IP set "LAN_IP=%%i"
)
if defined LAN_IP set "LAN_IP=!LAN_IP: =!"

echo.
echo  ==================================================
echo   Harmonia v3.0.0-beta.1 - Music Player
echo   --------------------------------------------------
echo   On this PC   :  http://127.0.0.1:8080
if defined LAN_IP (
    echo   From phone   :  http://!LAN_IP!:8080   ^(same Wi-Fi^)
) else (
    echo   From phone   :  http://YOUR-IP:8080   ^(same Wi-Fi; run ipconfig^)
)
echo   --------------------------------------------------
echo   Press Ctrl+C to stop the server.
echo  ==================================================
echo.
php -S 0.0.0.0:8080 router.php
echo.
echo  Server stopped.
pause
exit /b 0

:nophp
echo.
echo  [ERROR] PHP was not found in PATH.
echo  Check with:  where php
echo  Install:     https://windows.php.net/download/
echo.
pause
exit /b 1
