# The file list of the game folder for the web build, for Windows without Python (same output as make_manifest.py,
# see its help and docs/research/2026-11-08-web-gs-mvp.md).
#
#   powershell -ExecutionPolicy Bypass -File make_manifest.ps1 -Game C:\xampp\htdocs\cm0102\game -Out C:\xampp\htdocs\cm0102\manifest.txt
#
# Lines: "d <path>", "f <size> <path>", "g <path>" (a gzip copy <path>.gz is beside the file), "l <path> <target>".
# Files of 4 MB or more whose first 4 MB pack to less than half get a gzip copy (written again only when the file
# is newer). -NoGzip leaves the copies out. -Skip names folders or files to leave out.
param(
    [Parameter(Mandatory = $true)][string]$Game,
    [Parameter(Mandatory = $true)][string]$Out,
    [string[]]$Skip = @(),
    [switch]$NoGzip
)
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path -LiteralPath $Game).Path.TrimEnd('\')
$MinGzip = 4MB

function Test-PacksWell([string]$path) {
    $fs = [IO.File]::OpenRead($path)
    try {
        $buf = New-Object byte[] ([Math]::Min($fs.Length, 4MB))
        $n = $fs.Read($buf, 0, $buf.Length)
    } finally { $fs.Close() }
    $ms = New-Object IO.MemoryStream
    $gz = New-Object IO.Compression.GZipStream($ms, [IO.Compression.CompressionLevel]::Fastest)
    $gz.Write($buf, 0, $n); $gz.Close()
    return ($ms.ToArray().Length -lt ($n / 2))
}

function Write-Gzip([string]$path) {
    $gzPath = "$path.gz"
    if ((Test-Path -LiteralPath $gzPath) -and ((Get-Item -LiteralPath $gzPath).LastWriteTime -ge (Get-Item -LiteralPath $path).LastWriteTime)) { return }
    Write-Host "  gzip: $path"
    $tmp = "$gzPath.part"
    $src = [IO.File]::OpenRead($path)
    $dst = [IO.File]::Create($tmp)
    $gz = New-Object IO.Compression.GZipStream($dst, [IO.Compression.CompressionLevel]::Optimal)
    try { $src.CopyTo($gz, 1MB) } finally { $gz.Close(); $dst.Close(); $src.Close() }
    Move-Item -LiteralPath $tmp -Destination $gzPath -Force
}

$lines = New-Object System.Collections.Generic.List[string]
$links = New-Object System.Collections.Generic.List[string]
$total = [int64]0; $packed = [int64]0

function Walk([string]$dir, [string]$rel) {
    if ($rel -ne '') { $script:lines.Add("d $rel") }
    $items = Get-ChildItem -LiteralPath $dir -Force | Sort-Object Name
    foreach ($f in ($items | Where-Object { -not $_.PSIsContainer })) {
        $name = $f.Name
        if ($Skip -contains $name -or $name.EndsWith('.gz') -or $name.EndsWith('.gz.part') -or $name -eq 'manifest.txt' -or $name -eq '.htaccess') { continue }
        $path = if ($rel -eq '') { $name } else { "$rel/$name" }
        $script:total += $f.Length
        $script:lines.Add("f $($f.Length) $path")
        if (-not $NoGzip -and $f.Length -ge $MinGzip -and (Test-PacksWell $f.FullName)) {
            Write-Gzip $f.FullName
            $script:packed += (Get-Item -LiteralPath "$($f.FullName).gz").Length
            $script:lines.Add("g $path")
        }
    }
    foreach ($d in ($items | Where-Object { $_.PSIsContainer })) {
        if ($Skip -contains $d.Name) { continue }
        $path = if ($rel -eq '') { $d.Name } else { "$rel/$($d.Name)" }
        if ($d.Attributes -band [IO.FileAttributes]::ReparsePoint) {
            $target = $d.Target
            if ($target -is [array]) { $target = $target[0] }
            if ($target) {
                $full = [IO.Path]::GetFullPath([IO.Path]::Combine($dir, $target))
                if ($full.StartsWith($root + '\')) {
                    $script:links.Add("l $path " + $full.Substring($root.Length + 1).Replace('\', '/'))
                    continue
                }
            }
        }
        Walk $d.FullName $path
    }
}

Walk $root ''
# GS Mod's exe reads its data from Data023: a folder that only has Data gets Data023 as a link to it.
$names = @{}; foreach ($l in $lines) { if ($l.StartsWith('d ')) { $names[$l.Substring(2)] = 1 } }
$linked = @{}; foreach ($l in $links) { $linked[$l.Split(' ')[1]] = 1 }
if (-not $names.ContainsKey('Data023') -and -not $linked.ContainsKey('Data023') -and $names.ContainsKey('Data')) {
    $links.Add('l Data023 Data')
}
foreach ($l in $links) { $lines.Add($l) }
[IO.File]::WriteAllText($Out, ($lines -join "`n") + "`n", (New-Object Text.UTF8Encoding($false)))
Write-Host ("make_manifest.ps1: {0} lines, {1} MB of files, {2} MB of gzip copies, {3} links -> {4}" -f $lines.Count, [int]($total / 1MB), [int]($packed / 1MB), $links.Count, $Out)
if (-not ($lines | Where-Object { $_.StartsWith('f 7389184 ') })) {
    Write-Warning 'no exe of GS Mod v8 (7,389,184 bytes, "cm0102 - DB 2002-03.exe") at the top of the folder: the game will not start.'
}
