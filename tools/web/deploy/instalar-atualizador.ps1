# Instala o atualizador automatico na VPS: C:\liga-deploy\autodeploy.ps1 e o atalho "Liga - Atualizador" na area de
# trabalho e na inicializacao do Windows (abre sozinho quando voce entra na VPS).
$r = 'C:\liga-deploy'
New-Item -ItemType Directory -Force $r, "$r\entrada" | Out-Null
Copy-Item -Force (Join-Path $PSScriptRoot 'autodeploy.ps1') "$r\autodeploy.ps1"
# o Syncthing nao copia a pasta de trabalho (descompactacao temporaria)
Set-Content -Encoding ASCII "$r\.stignore" "trabalho"
$ws = New-Object -ComObject WScript.Shell
foreach ($d in @([Environment]::GetFolderPath('Desktop'), [Environment]::GetFolderPath('Startup'))) {
    $l = $ws.CreateShortcut("$d\Liga - Atualizador.lnk")
    $l.TargetPath = 'powershell.exe'
    $l.Arguments = '-NoProfile -ExecutionPolicy Bypass -File C:\liga-deploy\autodeploy.ps1'
    $l.WorkingDirectory = $r
    $l.Save()
}
Write-Host 'Pronto: atalho "Liga - Atualizador" na area de trabalho e na inicializacao do Windows.' -ForegroundColor Green
Write-Host 'Agora sincronize a pasta C:\liga-deploy com o PC pelo Syncthing (veja o LEIA-ME).' -ForegroundColor Cyan
Start-Process powershell.exe -ArgumentList '-NoProfile -ExecutionPolicy Bypass -File C:\liga-deploy\autodeploy.ps1' -WorkingDirectory $r
