@echo off
rem Instala o atualizador automatico da liga (C:\liga-deploy) e abre a janela "Liga - Atualizador".
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0instalar-atualizador.ps1"
pause
