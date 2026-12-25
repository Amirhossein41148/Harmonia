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
echo   Harmonia v3.1.1 - Music Player
echo   --------------------------------------------------

rem --- Choose available port (try 8080, fall back to 8081) ---
set "PORT=8080"
netstat -ano | findstr /C:":8080 " | findstr LISTENING >nul
if not errorlevel 1 set "PORT=8081"
netstat -ano | findstr /C:":!PORT! " | findstr LISTENING >nul
if not errorlevel 1 goto portbusy

echo   On this PC   :  http://127.0.0.1:!PORT!
if defined LAN_IP (
    echo   From phone   :  http://!LAN_IP!:!PORT!   ^(same Wi-Fi^)
) else (
    echo   From phone   :  http://YOUR-IP:!PORT!   ^(same Wi-Fi; run ipconfig^)
)
echo   --------------------------------------------------
echo   Press Ctrl+C to stop the server.
echo  ==================================================
echo.

rem --- Open in default browser (skip with HARMONIA_NO_BROWSER=1) ---
if /I not "%HARMONIA_NO_BROWSER%"=="1" (
    start "" /b cmd /c "timeout /t 1 /nobreak >nul & start http://127.0.0.1:!PORT!"
)

php -S 0.0.0.0:!PORT! router.php
echo.
echo  Server stopped.
pause
exit /b 0

:portbusy
echo.
echo  [ERROR] Neither port 8080 nor 8081 is available.
echo  Close the app using the port, then try again.
echo.
pause
exit /b 1

:nophp
echo.
echo  [ERROR] PHP was not found in PATH.
echo  Check with:  where php
echo  Install:     https://windows.php.net/download/
echo.
pause
exit /b 1
