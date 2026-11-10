@echo off
rem Configura o PC: instala o Syncthing e monta D:\cm0102-web\instalar-na-vps para levar a VPS.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0configurar-pc.ps1"
pause
