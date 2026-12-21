@echo off
chcp 65001 >nul
REM Biolab Stok Kontrol - sabah / aksam uyari maili (acil, gecikmis, siparis zamani, eksik kalan talepler)
REM Gorev Zamanlayici bu dosyayi calistirir; cikti storage\logs\inv-alert-mail.log dosyasina eklenir.
REM Alicilar: Stok Kontrol rolu (INV_MANAGER, INV_PURCHASE) olan, etkin ve mng_user.EMAIL'i dolu kullanicilar.
REM Ayar: config.php icinde 'mail' (SMTP) blogu. Ayrinti: inv-alert-mail.php
REM Tek adrese deneme: inv-alert-mail.bat --to=ad@alan.com
REM Kurulum (yonetici komut isteminde, bir kez):
REM   schtasks /Create /TN "Biolab stok uyarisi sabah" /SC WEEKLY /D MON,TUE,WED,THU,FRI,SAT /ST 08:00 /RU SYSTEM /RL HIGHEST /TR "\"<proje klasoru>\inv-alert-mail.bat\" --slot=sabah"
REM   schtasks /Create /TN "Biolab stok uyarisi aksam" /SC WEEKLY /D MON,TUE,WED,THU,FRI,SAT /ST 17:00 /RU SYSTEM /RL HIGHEST /TR "\"<proje klasoru>\inv-alert-mail.bat\" --slot=aksam"
REM Elle deneme (gondermez, onizleme yazar): inv-alert-mail.bat --dry-run
cd /d "%~dp0"

set PHP=C:\UsePrograms\InetSrv\php-8.5.11\php.exe
if exist "C:\PHP\8.5\php.exe" set PHP=C:\PHP\8.5\php.exe

if not exist storage\logs mkdir storage\logs
"%PHP%" -d display_errors=1 inv-alert-mail.php %* >> storage\logs\inv-alert-mail.log 2>&1
exit /b %ERRORLEVEL%
