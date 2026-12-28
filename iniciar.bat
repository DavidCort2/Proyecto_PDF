@echo off
setlocal
title Unir PDF
echo.
echo Preparando Unir PDF. La primera vez puede tardar unos minutos...
echo.
powershell.exe -NoLogo -NoProfile -ExecutionPolicy Bypass -File "%~dp0preparar.ps1" %*
if errorlevel 1 (
    echo.
    echo No se pudo iniciar la aplicacion. Revisa el mensaje anterior.
    echo Si fallo una descarga, comprueba tu conexion y vuelve a abrir este archivo.
    pause
    exit /b 1
)
endlocal
