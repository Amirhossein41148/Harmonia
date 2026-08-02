@echo off
cd /d "%~dp0"

where php >nul 2>nul
if errorlevel 1 goto nophp

echo.
echo  ==================================================
echo   Harmonia v3.0 - Music Player
echo   --------------------------------------------------
echo   URL for this PC :  http://localhost:8080
echo   URL for phone  :  http://YOUR-IP:8080
echo   (same Wi-Fi network; find IP with: ipconfig)
echo   --------------------------------------------------
echo   Press Ctrl+C to stop the server.
echo  ==================================================
echo.
php -S localhost:8080 router.php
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
