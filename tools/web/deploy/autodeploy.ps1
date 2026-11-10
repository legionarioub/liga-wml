# Atualizador automatico da liga na VPS. Fica numa janela aberta ("Liga - Atualizador") olhando a pasta C:\liga-deploy\entrada:
# cada .zip que chega (pelo Syncthing, do PC do Thiago) e aplicado sozinho, como o atualizar.bat:
#   liga\...                   -> C:\xampp\htdocs\liga      (o config.php e os dados ficam)
#   cm0102\...                 -> C:\xampp\htdocs\cm0102    (o jogo no navegador)
#   mediador.js, *.exe         -> C:\liga-mediador          (so com nenhum jogo do mediador rodando; senao espera)
#   relay\game-relay.js        -> C:\cm0102-relay
# O resultado vai para C:\liga-deploy\resultado (volta para o PC pelo Syncthing). O zip aplicado vai para aplicados.
$ErrorActionPreference = 'Stop'
$root = 'C:\liga-deploy'
$in = "$root\entrada"; $done = "$root\aplicados"; $out = "$root\resultado"; $work = "$root\trabalho"
foreach ($d in @($in, $done, $out, $work)) { New-Item -ItemType Directory -Force $d | Out-Null }
$med = 'C:\liga-mediador'; $web = 'C:\xampp\htdocs\cm0102'; $liga = 'C:\xampp\htdocs\liga'; $relay = 'C:\cm0102-relay'
$host.UI.RawUI.WindowTitle = 'Liga - Atualizador'
Add-Type -AssemblyName System.IO.Compression.FileSystem

function Log($zip, $msg) {
    $line = (Get-Date -Format 'dd/MM HH:mm:ss') + '  ' + $msg
    Write-Host $line
    Add-Content -Encoding UTF8 "$out\$([IO.Path]::GetFileNameWithoutExtension($zip)).txt" $line
    Set-Content -Encoding UTF8 "$out\ultimo.txt" "$([IO.Path]::GetFileName($zip)): $msg"
}
function MediatorGameRunning() {
    try { $conf = Get-Content -Raw -Encoding UTF8 "$med\mediador.json" | ConvertFrom-Json } catch { return $false }
    return [bool](Get-Process -ErrorAction SilentlyContinue | Where-Object { $_.Path -and $_.Path -eq $conf.exe })
}
function StopNode($script) {
    Get-CimInstance Win32_Process -Filter "Name='node.exe'" | Where-Object { $_.CommandLine -match [regex]::Escape($script) } |
        ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
    # a janela do .bat (cmd com "pause") tambem
    Get-CimInstance Win32_Process -Filter "Name='cmd.exe'" | Where-Object { $_.CommandLine -match [regex]::Escape($script.Replace('.js', '')) } |
        ForEach-Object { Stop-Process -Id $_.ProcessId -Force -ErrorAction SilentlyContinue }
}
function Apply($zip) {
    $name = [IO.Path]::GetFileNameWithoutExtension($zip)
    $dir = "$work\$name"
    if (Test-Path $dir) { Remove-Item -Recurse -Force $dir }
    [IO.Compression.ZipFile]::ExtractToDirectory($zip, $dir)
    $touchesMed = (Test-Path "$dir\mediador.js") -or (Get-ChildItem "$dir\*.exe" -ErrorAction SilentlyContinue)
    if ($touchesMed -and (MediatorGameRunning)) { Log $zip 'esperando: tem jogo do mediador rodando (tento de novo em 1 min)'; return $false }
    if (Test-Path "$dir\liga") { Copy-Item -Recurse -Force "$dir\liga\*" $liga; Log $zip "OK site da liga ($liga)" }
    if (Test-Path "$dir\cm0102") { Copy-Item -Recurse -Force "$dir\cm0102\*" $web; Log $zip "OK jogo no navegador ($web)" }
    if (Test-Path "$dir\relay\game-relay.js") {
        StopNode 'game-relay.js'
        Copy-Item -Force "$dir\relay\game-relay.js" "$relay\game-relay.js"
        Start-Process -FilePath "$relay\start-relay.bat" -WorkingDirectory $relay
        Log $zip 'OK relay atualizado e reaberto'
    }
    if ($touchesMed) {
        StopNode 'mediador.js'
        Start-Sleep -Seconds 2
        $conf = Get-Content -Raw -Encoding UTF8 "$med\mediador.json" | ConvertFrom-Json
        $exe = Get-ChildItem "$dir\*.exe" -ErrorAction SilentlyContinue | Select-Object -First 1
        if ($exe) { Copy-Item -Force $exe.FullName $conf.exe; Log $zip "OK $($conf.exe)" }
        if (Test-Path "$dir\mediador.js") { Copy-Item -Force "$dir\mediador.js" "$med\mediador.js"; Log $zip 'OK mediador.js' }
        Start-Process -FilePath "$med\start-mediador.bat" -WorkingDirectory $med
        Log $zip 'OK mediador reaberto'
    }
    Remove-Item -Recurse -Force $dir
    Log $zip 'PRONTO'
    return $true
}

Write-Host 'Liga - Atualizador: olhando' $in '(deixe esta janela aberta)' -ForegroundColor Cyan
while ($true) {
    foreach ($z in Get-ChildItem "$in\*.zip" -ErrorAction SilentlyContinue | Sort-Object Name) {
        # o Syncthing ainda copiando: espera o arquivo parar de mudar
        $s1 = $z.Length; Start-Sleep -Seconds 3; $z.Refresh(); if ($z.Length -ne $s1) { continue }
        try {
            if (Apply $z.FullName) { Move-Item -Force $z.FullName "$done\$($z.Name)" }
        } catch {
            Log $z.FullName ('ERRO: ' + $_.Exception.Message)
            Move-Item -Force $z.FullName "$done\$($z.BaseName)-ERRO$($z.Extension)"
        }
    }
    Start-Sleep -Seconds 60
}
