@echo off
chcp 65001 >nul
REM Biolab QMS - okuma onayi gunluk isi (esitleme + hatirlatma + gecikme bildirimi)
REM Gorev Zamanlayici bu dosyayi calistirir; cikti storage\logs\qms-read-ack-job.log dosyasina eklenir.
REM Kurulum (yonetici komut isteminde, bir kez; her gun 07:15):
REM   schtasks /Create /TN "Biolab QMS okuma onayi" /SC DAILY /ST 07:15 /RU SYSTEM /RL HIGHEST /TR "\"<proje klasoru>\qms-read-ack-job.bat\""
REM Elle deneme: qms-read-ack-job.bat --dry-run
cd /d "%~dp0"

set PHP=C:\UsePrograms\InetSrv\php-8.5.11\php.exe
if exist "C:\PHP\8.5\php.exe" set PHP=C:\PHP\8.5\php.exe

if not exist storage\logs mkdir storage\logs
"%PHP%" -d display_errors=1 qms-read-ack-job.php %* >> storage\logs\qms-read-ack-job.log 2>&1
exit /b %ERRORLEVEL%
