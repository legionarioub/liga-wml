# Configura o PC para atualizar a VPS sozinho (rode no PC, uma vez): instala o Syncthing, cria as DUAS identidades
# (a do PC e a da VPS, ja pareadas uma com a outra) e a pasta compartilhada "liga-deploy":
#     PC  D:\cm0102-web\deploy   <-->   VPS  C:\liga-deploy
# e monta a pasta D:\cm0102-web\instalar-na-vps com tudo o que a VPS precisa (copie essa pasta para a VPS e rode o
# instalar-vps.bat dela). Sem pareamento manual: a VPS ja leva a identidade dela e o ID do PC.
$ErrorActionPreference = 'Stop'
$here = $PSScriptRoot
$base = 'D:\cm0102-web'
$deploy = "$base\deploy"
$pack = "$base\instalar-na-vps"
$st = "$env:LOCALAPPDATA\Syncthing"
function Ok($t) { Write-Host "  OK  $t" -ForegroundColor Green }

# 1. o Syncthing (a versao mais nova para Windows, do GitHub oficial)
function Get-Syncthing($dest) {
    if (Test-Path "$dest\syncthing.exe") { return }
    New-Item -ItemType Directory -Force $dest | Out-Null
    [Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
    $rel = Invoke-RestMethod 'https://api.github.com/repos/syncthing/syncthing/releases/latest' -Headers @{ 'User-Agent' = 'liga-cm0102' }
    $asset = $rel.assets | Where-Object { $_.name -match '^syncthing-windows-amd64-v[\d.]+\.zip$' } | Select-Object -First 1
    if (-not $asset) { throw 'Nao achei o Syncthing para Windows no GitHub.' }
    $zip = "$env:TEMP\$($asset.name)"
    Write-Host "  Baixando $($asset.name)..."
    Invoke-WebRequest $asset.browser_download_url -OutFile $zip -UseBasicParsing
    $tmp = "$env:TEMP\syncthing-unzip"
    if (Test-Path $tmp) { Remove-Item -Recurse -Force $tmp }
    Expand-Archive $zip $tmp
    Copy-Item (Get-ChildItem $tmp -Recurse -Filter syncthing.exe | Select-Object -First 1).FullName "$dest\syncthing.exe"
    Remove-Item -Recurse -Force $tmp, $zip
}
Get-Syncthing $st
Ok "Syncthing em $st"

# 2. as identidades (PC e VPS): "syncthing generate" cria o certificado e diz o ID
function New-Identity($dir) {
    if (Test-Path "$dir\id.txt") { return (Get-Content "$dir\id.txt").Trim() }
    New-Item -ItemType Directory -Force $dir | Out-Null
    # o Syncthing escreve no stderr: com "Stop" o PowerShell 5 pararia no primeiro aviso
    $ErrorActionPreference = 'Continue'
    $out = & "$st\syncthing.exe" generate --home="$dir" --no-default-folder 2>&1 | Out-String
    $m = [regex]::Match($out, '([A-Z0-9]{7}-){7}[A-Z0-9]{7}')
    if (-not $m.Success) {   # versao sem --no-default-folder
        $out = & "$st\syncthing.exe" generate --home="$dir" 2>&1 | Out-String
        $m = [regex]::Match($out, '([A-Z0-9]{7}-){7}[A-Z0-9]{7}')
    }
    $ErrorActionPreference = 'Stop'
    if (-not $m.Success) { throw "Nao consegui criar a identidade em ${dir}: $out" }
    Set-Content -Encoding ASCII "$dir\id.txt" $m.Value
    return $m.Value
}
$pcHome = "$st\home"
$vpsHome = "$pack\syncthing-home"
New-Item -ItemType Directory -Force $pack | Out-Null
$pcId = New-Identity $pcHome
$vpsId = New-Identity $vpsHome
Ok "ID do PC:  $pcId"
Ok "ID da VPS: $vpsId"

# 3. a configuracao de cada um: o outro aparelho e a pasta liga-deploy compartilhada com ele
function Set-Config($dir, $otherId, $otherName, $path) {
    $file = "$dir\config.xml"
    [xml]$x = Get-Content -Raw -Encoding UTF8 $file
    $c = $x.configuration
    if (-not ($c.device | Where-Object { $_.id -eq $otherId })) {
        $d = $x.CreateElement('device')
        $d.SetAttribute('id', $otherId); $d.SetAttribute('name', $otherName); $d.SetAttribute('compression', 'metadata')
        $d.SetAttribute('introducer', 'false')
        $a = $x.CreateElement('address'); $a.InnerText = 'dynamic'; [void]$d.AppendChild($a)
        [void]$c.AppendChild($d)
    }
    foreach ($f in @($c.folder | Where-Object { $_.id -eq 'liga-deploy' })) { [void]$c.RemoveChild($f) }
    $myId = (Get-Content "$dir\id.txt").Trim()
    $f = $x.CreateElement('folder')
    foreach ($kv in @(@('id', 'liga-deploy'), @('label', 'liga-deploy'), @('path', $path), @('type', 'sendreceive'), @('rescanIntervalS', '60'),
                      @('fsWatcherEnabled', 'true'), @('fsWatcherDelayS', '1'))) { $f.SetAttribute($kv[0], $kv[1]) }
    foreach ($id in @($myId, $otherId)) { $e = $x.CreateElement('device'); $e.SetAttribute('id', $id); [void]$f.AppendChild($e) }
    [void]$c.AppendChild($f)
    $o = $c.options
    if ($o -and $o.startBrowser) { $o.startBrowser = 'false' }
    $x.Save($file)
}
New-Item -ItemType Directory -Force "$deploy\entrada", "$deploy\resultado" | Out-Null
Set-Content -Encoding ASCII "$deploy\.stignore" "trabalho"
Set-Config $pcHome $vpsId 'VPS da liga' $deploy
Set-Config $vpsHome $pcId 'PC do Thiago' 'C:\liga-deploy'
Ok "Pasta compartilhada: $deploy (PC)  <->  C:\liga-deploy (VPS)"

# 4. o Syncthing do PC rodando escondido, e abrindo sozinho com o Windows
$stArgs = "serve --home=`"$pcHome`" --no-browser"
Get-Process syncthing -ErrorAction SilentlyContinue | Where-Object { $_.Path -eq "$st\syncthing.exe" } | Stop-Process -Force
Start-Process "$st\syncthing.exe" -ArgumentList $stArgs -WindowStyle Hidden
$ws = New-Object -ComObject WScript.Shell
$l = $ws.CreateShortcut("$([Environment]::GetFolderPath('Startup'))\Syncthing (liga).lnk")
$l.TargetPath = "$st\syncthing.exe"; $l.Arguments = $stArgs; $l.WindowStyle = 7; $l.Save()
Ok 'Syncthing do PC rodando (abre sozinho com o Windows)'

# 5. o pacote da VPS: o atualizador e o instalador (a identidade da VPS ja esta em syncthing-home)
foreach ($n in @('autodeploy.ps1', 'instalar-vps.ps1', 'instalar-vps.bat', 'LEIA-ME.txt')) { Copy-Item -Force "$here\$n" "$pack\$n" }
Ok "Pacote da VPS pronto em $pack"
Write-Host ''
Write-Host "Agora copie a pasta $pack para a VPS (ex.: area de trabalho) e rode o instalar-vps.bat dela." -ForegroundColor Cyan
