@echo off
chcp 65001 >nul
title Saha Takip - TEST SIMULASYONU
REM Her zaman bu dosyanin bulundugu klasorde (portal koku) calis
cd /d "%~dp0"

REM DIKKAT: Bu dosyaya Turkce karakter YAZMAYIN (yalnizca ASCII). chcp 65001 acikken cmd Turkce satirlari kaydirarak okur.
REM Yalniz TEST sirketinde (SHTTEST) calisir; gercek sirkete dokunmaz. Ayrinti: sht-test-sim.php, sht-test-coklu.php

set PHP=C:\UsePrograms\InetSrv\php-8.5.11\php.exe
if exist "C:\PHP\8.5\php.exe" set PHP=C:\PHP\8.5\php.exe
set PHP=%PHP% -d display_errors=1

:menu
cls
echo.
echo ==========================================================
echo   SAHA TAKIP - TEST SIMULASYONU  (yalniz test sirketi)
echo ==========================================================
echo   COKLU SAHA (haritada 8 sanal personel)
echo     1. Baslat  (kur + hareket; pencere acik kaldikca surer)
echo     2. Durum   (kim nerede)
echo     3. Temizle (gorevler ve mesailer silinir)
echo.
echo   TELEFON TESTI (sanal hesaplar, simulasyon karti)
echo     4. Gorevleri simdiye ve telefonun konumuna gore yenile
echo        (telefon USB ile bagli olmali)
echo     5. Gorevleri simdiye gore yenile (konum yok, sahte konum ile)
echo     6. Telefon testi gorevlerini temizle
echo.
echo   ONERILER (A7, otomatik oneri kutusu)
echo     8. Oneri bildirimleri canli (sifirlar; 45 sn arayla C1, C2 eklenir - zile bakin)
echo     9. Oneri denemesini temizle
echo.
echo     7. Genel durum (hesaplar, plan, gorev sayisi)
echo     0. Cikis
echo ==========================================================
echo   Hareketi durdurmak icin: Ctrl+C (sonra "N" ile menuye don)
echo.
set SECIM=
set /p SECIM=Secim:
if defined SECIM set SECIM=%SECIM: =%

if "%SECIM%"=="1" goto coklu
if "%SECIM%"=="2" %PHP% sht-test-coklu.php durum
if "%SECIM%"=="3" %PHP% sht-test-coklu.php temizle
if "%SECIM%"=="4" %PHP% sht-test-sim.php simdi --burada
if "%SECIM%"=="5" %PHP% sht-test-sim.php simdi
if "%SECIM%"=="6" %PHP% sht-test-sim.php temizle
if "%SECIM%"=="7" %PHP% sht-test-sim.php durum
if "%SECIM%"=="8" %PHP% sht-test-sim.php oneri
if "%SECIM%"=="9" %PHP% sht-test-sim.php oneri-temizle
if "%SECIM%"=="0" exit /b
if "%SECIM%"=="" exit /b
echo.
pause
goto menu

:coklu
%PHP% sht-test-coklu.php kur --kisi=8
echo.
echo Hareket basliyor (6 kat hizli, en cok 60 dk). Durdurmak icin Ctrl+C.
%PHP% sht-test-coklu.php hareket --hiz=6 --dk=60
echo.
pause
goto menu
