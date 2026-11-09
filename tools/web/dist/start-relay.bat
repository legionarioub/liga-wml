@echo off
rem O servidor de rede (relay) dos jogos em rede da versao web. Precisa do Node.js (https://nodejs.org, versao 18 ou mais nova).
rem Escuta so neste computador (127.0.0.1:8090); o Apache repassa wss://<site>/cm0102/net para ele.
cd /d "%~dp0"
node game-relay.js --port 8090
