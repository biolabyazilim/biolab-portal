@echo off
chcp 65001 >nul
title Stok Kontrol - Sunucu kontrolu
REM Her zaman bu dosyanin bulundugu klasorde (portal koku) calis
cd /d "%~dp0"

REM DIKKAT: Bu dosyaya Turkce karakter YAZMAYIN (yalnizca ASCII).
REM Yalnizca okur: Siparis oncesi kontrol ekraninin isini adim adim yapar, hata olursa dosya ve satirini yazar.

set PHP=C:\UsePrograms\InetSrv\php-8.5.11\php.exe
if exist "C:\PHP\8.5\php.exe" set PHP=C:\PHP\8.5\php.exe

%PHP% -d display_errors=1 inv-check.php
echo.
pause
