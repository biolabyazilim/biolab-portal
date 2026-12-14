@echo off
chcp 65001 >nul
title Stok Kontrol - Netsis tablo inceleme
REM Her zaman bu dosyanin bulundugu klasorde (portal koku) calis
cd /d "%~dp0"

REM DIKKAT: Bu dosyaya Turkce karakter YAZMAYIN (yalnizca ASCII).
REM Yalnizca okur: config.php icindeki db_netsis ile baglanir, sonucu storage\logs\inv-netsis-inspect.txt dosyasina yazar.

set PHP=C:\UsePrograms\InetSrv\php-8.5.11\php.exe
if exist "C:\PHP\8.5\php.exe" set PHP=C:\PHP\8.5\php.exe

%PHP% -d display_errors=1 inv-netsis-inspect.php
echo.
pause
