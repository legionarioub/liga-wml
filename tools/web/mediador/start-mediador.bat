@echo off
rem Mediador da liga: abre o jogo como host (ABC) na hora de cada partida marcada no site.
cd /d "%~dp0"
node mediador.js mediador.json
pause
