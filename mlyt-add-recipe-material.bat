@echo off
chcp 65001 >nul
title Biolab Portal - Malzemeyi testlerin recetesine ekleme
REM Her zaman bu dosyanin bulundugu klasorde (proje koku) calis
cd /d "%~dp0"

REM DIKKAT: Bu dosyaya Turkce karakter YAZMAYIN (yalnizca ASCII).
set PHP=C:\UsePrograms\InetSrv\php-8.5.11\php.exe
if exist "C:\PHP\8.5\php.exe" set PHP=C:\PHP\8.5\php.exe
set PHP=%PHP% -d display_errors=1

set QTY=
set /p QTY=Hasta basi miktar (ornek 1):
if not defined QTY set QTY=1
set QTY=%QTY: =%

:menu
echo.
echo ==========================================
echo   MALZEME EKLEME (liste: mlyt-add-recipe-material.txt)
echo   Miktar: %QTY%
echo ==========================================
echo   1. Deneme (rapor yazar, veritabanina YAZMAZ)
echo   2. Uygula
echo   0. Cikis
echo ==========================================
set SECIM=
set /p SECIM=Secim:
if defined SECIM set SECIM=%SECIM: =%

if "%SECIM%"=="1" %PHP% mlyt-add-recipe-material.php --qty=%QTY%
if "%SECIM%"=="2" %PHP% mlyt-add-recipe-material.php --qty=%QTY% --apply
if "%SECIM%"=="0" exit /b
if "%SECIM%"=="" exit /b

pause
goto menu
