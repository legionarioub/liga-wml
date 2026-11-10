# Instala na VPS (uma vez): o Syncthing ja pareado com o PC (a identidade da VPS vem nesta pasta, criada pelo
# configurar-pc), a pasta C:\liga-deploy e a janela "Liga - Atualizador", que aplica sozinha as atualizacoes que o
# Claude manda do PC. Tudo abre sozinho quando voce entra na VPS.
$ErrorActionPreference = 'Stop'
$here = $PSScriptRoot
$st = 'C:\syncthing'
$r = 'C:\liga-deploy'
function Ok($t) { Write-Host "  OK  $t" -ForegroundColor Green }
function Warn($t) { Write-Host "  !!  $t" -ForegroundColor Yellow }
if (-not (Test-Path "$here\syncthing-home\id.txt")) { throw 'Falta a pasta syncthing-home: rode antes o configurar-pc.bat no PC e copie a pasta instalar-na-vps inteira.' }

# 1. o Syncthing
if (-not (Test-Path "$st\syncthing.exe")) {
    New-Item -ItemType Directory -Force $st | Out-Null
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    $rel = Invoke-RestMethod 'https://api.github.com/repos/syncthing/syncthing/releases/latest' -Headers @{ 'User-Agent' = 'liga-cm0102' }
    $asset = $rel.assets | Where-Object { $_.name -match '^syncthing-windows-amd64-v[\d.]+\.zip$' } | Select-Object -First 1
    $zip = "$env:TEMP\$($asset.name)"
    Write-Host "  Baixando $($asset.name)..."
    Invoke-WebRequest $asset.browser_download_url -OutFile $zip -UseBasicParsing
    $tmp = "$env:TEMP\syncthing-unzip"
    if (Test-Path $tmp) { Remove-Item -Recurse -Force $tmp }
    Expand-Archive $zip $tmp
    Copy-Item (Get-ChildItem $tmp -Recurse -Filter syncthing.exe | Select-Object -First 1).FullName "$st\syncthing.exe"
    Remove-Item -Recurse -Force $tmp, $zip
}
Ok "Syncthing em $st"
Get-Process syncthing -ErrorAction SilentlyContinue | Where-Object { $_.Path -eq "$st\syncthing.exe" } | Stop-Process -Force
Start-Sleep -Seconds 1
New-Item -ItemType Directory -Force "$st\home" | Out-Null
Copy-Item -Recurse -Force "$here\syncthing-home\*" "$st\home"
Ok ('Identidade da VPS: ' + (Get-Content "$st\home\id.txt").Trim())

# 2. a pasta sincronizada e o atualizador
New-Item -ItemType Directory -Force $r, "$r\entrada", "$r\resultado" | Out-Null
Set-Content -Encoding ASCII "$r\.stignore" "trabalho"
Copy-Item -Force "$here\autodeploy.ps1" "$r\autodeploy.ps1"
Ok "Pasta $r"

# 3. Syncthing escondido e o atualizador numa janela: agora e sempre que o Windows abrir
$ws = New-Object -ComObject WScript.Shell
$stArgs = "serve --home=`"$st\home`" --no-browser"
$startup = [Environment]::GetFolderPath('Startup')
$l = $ws.CreateShortcut("$startup\Syncthing (liga).lnk"); $l.TargetPath = "$st\syncthing.exe"; $l.Arguments = $stArgs; $l.WindowStyle = 7; $l.Save()
foreach ($d in @([Environment]::GetFolderPath('Desktop'), $startup)) {
    $l = $ws.CreateShortcut("$d\Liga - Atualizador.lnk")
    $l.TargetPath = 'powershell.exe'; $l.Arguments = "-NoProfile -ExecutionPolicy Bypass -File $r\autodeploy.ps1"; $l.WorkingDirectory = $r; $l.Save()
}
Start-Process "$st\syncthing.exe" -ArgumentList $stArgs -WindowStyle Hidden
Get-CimInstance Win32_Process -Filter "Name='powershell.exe'" | Where-Object { $_.CommandLine -match 'autodeploy\.ps1' } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force }
Start-Process powershell.exe -ArgumentList "-NoProfile -ExecutionPolicy Bypass -File $r\autodeploy.ps1" -WorkingDirectory $r
Ok 'Syncthing e "Liga - Atualizador" rodando (abrem sozinhos com o Windows)'

# 4. conferencia do resto da VPS
if (Get-Command node -ErrorAction SilentlyContinue) { Ok ('Node.js ' + (& node -v)) } else { Warn 'Node.js nao instalado (o mediador e o relay precisam): https://nodejs.org (LTS).' }
foreach ($p in @('C:\xampp\htdocs\liga', 'C:\xampp\htdocs\cm0102', 'C:\liga-mediador', 'C:\cm0102-relay')) { if (Test-Path $p) { Ok $p } else { Warn "Nao achei $p" } }
Write-Host ''
Write-Host 'Pronto. Em 1 ou 2 minutos o PC e a VPS se acham sozinhos (pela internet) e a pasta C:\liga-deploy fica igual a D:\cm0102-web\deploy do PC.' -ForegroundColor Cyan
