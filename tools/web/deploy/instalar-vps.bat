@echo off
rem Instala na VPS o Syncthing (ja pareado com o PC) e o atualizador automatico da liga.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0instalar-vps.ps1"
pause
