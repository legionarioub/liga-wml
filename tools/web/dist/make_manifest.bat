@echo off
rem Lista dos arquivos da pasta do jogo para a versao web (manifest.txt) e copias gzip dos arquivos grandes.
rem Uso: make_manifest.bat [pasta do jogo] [pasta do site]
rem Padrao: C:\xampp\htdocs\cm0102\game e C:\xampp\htdocs\cm0102
setlocal
set "GAME=%~1"
set "SITE=%~2"
if "%GAME%"=="" set "GAME=C:\xampp\htdocs\cm0102\game"
if "%SITE%"=="" set "SITE=C:\xampp\htdocs\cm0102"
if not exist "%GAME%\" (
  echo Pasta do jogo nao encontrada: %GAME%
  exit /b 1
)
if not exist "%GAME%\.htaccess" copy "%~dp0game.htaccess" "%GAME%\.htaccess" >nul
where python >nul 2>nul
if %errorlevel%==0 (
  python "%~dp0make_manifest.py" "%GAME%" "%SITE%\manifest.txt" --skip Data-3.9.60 --skip Data-3.9.65
) else (
  powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0make_manifest.ps1" -Game "%GAME%" -Out "%SITE%\manifest.txt" -Skip Data-3.9.60,Data-3.9.65
)
endlocal
