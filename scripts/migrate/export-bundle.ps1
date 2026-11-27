#Requires -Version 5.1
<#
    HoanTienAff - Dong goi moi thu NGOAI git de chuyen sang may chu moi.
    -------------------------------------------------------------------
    - Chay tren MAY CU, PowerShell "Run as Administrator".
    - Chi DOC du lieu production + chay backup-database.ps1 (giong lich backup hang ngay).
      KHONG dung dich vu, KHONG sua cau hinh, KHONG xoa gi.
    - Goi ket qua CHUA BI MAT (.env, credentials tunnel, hash mat khau MySQL):
      chi de trong may / mang LAN, XOA sau khi chuyen xong. KHONG dua len git / cloud.
    - Xem docs/SERVER_MIGRATION_RUNBOOK.md.

    Vi du:
      powershell -NoProfile -ExecutionPolicy Bypass -File scripts\migrate\export-bundle.ps1
      powershell -NoProfile -ExecutionPolicy Bypass -File scripts\migrate\export-bundle.ps1 -SkipDatabase   # chay thu
#>
[CmdletBinding()]
param(
    [string]$OutRoot = 'D:\hoantienaff\migrate-bundle',
    [switch]$SkipDatabase
)

$ErrorActionPreference = 'Stop'

$ProjectDir   = 'C:\xampp\htdocs\hoantienaff'
$Xampp        = 'C:\xampp'
$MysqlExe     = 'C:\xampp\mysql\bin\mysql.exe'
$NssmExe      = 'C:\tools\nssm\nssm.exe'
$BackupScript = Join-Path $ProjectDir 'scripts\database-backup\backup-database.ps1'
$BackupDaily  = 'D:\hoantienaff\backup\daily'
$Databases    = @('hoantienaff', 'hoantien_creditcard')
$TaskNames    = @(
    'WindowScheduleSync',
    'HoanTien-Shopee-Missing-Check',
    'HoanTienAff-Database-Backup',
    'HoanTien-UsageEvents-Prune',
    'HoanTien Reel Bot',
    'HoanTien-TikTok-Sync',
    'Cloudflare Tunnel',
    'Daukhi-8090'
)
$XamppFiles   = @(
    'apache\conf\httpd.conf',
    'apache\conf\extra\httpd-vhosts.conf',
    'apache\conf\extra\httpd-xampp.conf',
    'apache\conf\extra\httpd-ssl.conf',
    'php\php.ini',
    'mysql\bin\my.ini'
)

$ts       = (Get-Date).ToString('yyyyMMdd_HHmmss')
$Out      = Join-Path $OutRoot $ts
$utf8     = New-Object System.Text.UTF8Encoding($false)
$problems = New-Object System.Collections.Generic.List[string]

New-Item -ItemType Directory -Path $Out -Force | Out-Null

function Write-Step { param([string]$Msg) Write-Host ("[{0}] {1}" -f (Get-Date).ToString('HH:mm:ss'), $Msg) }

function Copy-FileInto {
    param([string]$Src, [string]$RelDest, [switch]$Critical)
    if (-not (Test-Path -LiteralPath $Src)) {
        $msg = "Khong thay file: $Src"
        if ($Critical) { $problems.Add($msg) } else { Write-Warning $msg }
        return
    }
    $dest = Join-Path $Out $RelDest
    New-Item -ItemType Directory -Path (Split-Path $dest -Parent) -Force | Out-Null
    Copy-Item -LiteralPath $Src -Destination $dest -Force
}

function Copy-DirInto {
    param([string]$Src, [string]$RelDest, [string[]]$ExcludeDirs = @(), [switch]$Critical)
    if (-not (Test-Path -LiteralPath $Src)) {
        $msg = "Khong thay thu muc: $Src"
        if ($Critical) { $problems.Add($msg) } else { Write-Warning $msg }
        return
    }
    $dest = Join-Path $Out $RelDest
    $rcArgs = @($Src, $dest, '/E', '/R:1', '/W:1', '/NFL', '/NDL', '/NJH', '/NJS', '/NP')
    if ($ExcludeDirs.Count -gt 0) { $rcArgs += '/XD'; $rcArgs += $ExcludeDirs }
    & robocopy @rcArgs | Out-Null
    if ($LASTEXITCODE -ge 8) { $problems.Add("robocopy loi ($LASTEXITCODE): $Src") }
}

function Write-Text { param([string]$RelPath, [string]$Text)
    $p = Join-Path $Out $RelPath
    New-Item -ItemType Directory -Path (Split-Path $p -Parent) -Force | Out-Null
    [System.IO.File]::WriteAllText($p, $Text, $utf8)
}

Write-Step "Goi chuyen may: $Out"

# 1) Database: chay backup chuan (child process vi script do goi exit), lay bo moi nhat
if (-not $SkipDatabase) {
    Write-Step 'Backup database (backup-database.ps1)...'
    $before = @(Get-ChildItem -LiteralPath $BackupDaily -Directory -ErrorAction SilentlyContinue | ForEach-Object Name)
    & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $BackupScript -SkipManualCopy | Out-Null
    $code = $LASTEXITCODE
    $newSet = Get-ChildItem -LiteralPath $BackupDaily -Directory | Where-Object { $before -notcontains $_.Name } |
        Sort-Object Name | Select-Object -Last 1
    if ($code -ne 0 -or -not $newSet) {
        $problems.Add("Backup database THAT BAI (exit=$code). Xem D:\hoantienaff\backup\logs")
    } else {
        Copy-DirInto -Src $newSet.FullName -RelDest 'db' -Critical
        Write-Step "Database: bo $($newSet.Name)"
    }
} else {
    Write-Step 'Bo qua database (-SkipDatabase)'
}

# 2) Du lieu ung dung ngoai git
Write-Step 'Chep .env, storage\app, reel-bot .env...'
Copy-FileInto -Src (Join-Path $ProjectDir '.env') -RelDest 'app\.env' -Critical
Copy-DirInto  -Src (Join-Path $ProjectDir 'storage\app') -RelDest 'app\storage-app' -ExcludeDirs @('temp') -Critical
Copy-FileInto -Src (Join-Path $ProjectDir 'tools\reel-bot\.env') -RelDest 'app\reel-bot.env'

# 3) Cau hinh XAMPP + chung chi SSL
Write-Step 'Chep cau hinh XAMPP...'
foreach ($rel in $XamppFiles) { Copy-FileInto -Src (Join-Path $Xampp $rel) -RelDest (Join-Path 'xampp' $rel) -Critical }
Copy-DirInto -Src (Join-Path $Xampp 'apache\conf\ssl.crt\hoantien') -RelDest 'xampp\apache\conf\ssl.crt\hoantien'

# 4) Cloudflare tunnel
Write-Step 'Chep Cloudflare tunnel...'
Copy-DirInto  -Src 'C:\Users\Administrator\.cloudflared' -RelDest 'cloudflared\dot-cloudflared' -Critical
Copy-FileInto -Src 'C:\cloudflared.exe' -RelDest 'cloudflared\cloudflared.exe'

# 5) Task Scheduler (XML UTF-16 de schtasks /create /xml doc duoc)
Write-Step 'Xuat Task Scheduler...'
foreach ($n in $TaskNames) {
    try {
        $xml = Export-ScheduledTask -TaskName $n -ErrorAction Stop
        $p = Join-Path $Out ("tasks\{0}.xml" -f $n)
        New-Item -ItemType Directory -Path (Split-Path $p -Parent) -Force | Out-Null
        [System.IO.File]::WriteAllText($p, $xml, [System.Text.Encoding]::Unicode)
    } catch { Write-Warning "Khong xuat duoc task '$n': $($_.Exception.Message)" }
}

# 6) Thong tin dich vu, MySQL user, hosts, phien ban
Write-Step 'Ghi thong tin dich vu / MySQL / hosts...'
$nssmInfo = foreach ($k in 'Application', 'AppParameters', 'AppDirectory', 'AppStdout', 'AppStderr', 'ObjectName', 'Start') {
    '{0}={1}' -f $k, ((& $NssmExe get HoanTienAff-Queue $k 2>$null) -join '' -replace "`0", '')
}
Write-Text 'info\nssm-HoanTienAff-Queue.txt' ($nssmInfo -join "`r`n")

$svc = Get-CimInstance Win32_Service -Filter "Name='Cloudflared'" -ErrorAction SilentlyContinue
if ($svc) { Write-Text 'info\cloudflared-service.txt' ("PathName=" + $svc.PathName + "`r`nStartName=" + $svc.StartName) }

$grants = foreach ($h in 'localhost', '127.0.0.1', '::1') {
    $g = & $MysqlExe -u root -N -B -e "SHOW GRANTS FOR 'hoantien_app'@'$h';" 2>$null
    if ($g) { "-- host $h"; $g | ForEach-Object { "$_;" } }
}
# CHUA HASH MAT KHAU: chay lai tren may moi de tao user giong het (khong can biet mat khau)
Write-Text 'info\mysql-hoantien_app-grants.sql' (($grants | ForEach-Object {
    $_ -replace '^GRANT USAGE ON \*\.\* TO (`hoantien_app`@`[^`]+`) IDENTIFIED BY PASSWORD', 'CREATE USER IF NOT EXISTS $1 IDENTIFIED BY PASSWORD'
}) -join "`r`n")

$hosts = Get-Content 'C:\Windows\System32\drivers\etc\hosts' | Where-Object { $_ -match 'hoantien' -and $_ -notmatch '^\s*#' }
Write-Text 'info\hosts-lines.txt' (($hosts) -join "`r`n")

$ver = @(
    ('PHP=' + (& (Join-Path $Xampp 'php\php.exe') -r 'echo PHP_VERSION;')),
    ('MySQL=' + ((& $MysqlExe -u root -N -B -e 'SELECT VERSION();') -join '')),
    ('Apache=' + ((& (Join-Path $Xampp 'apache\bin\httpd.exe') -v | Select-Object -First 1) -join '')),
    ('TimeZone=' + (Get-TimeZone).Id),
    ('Git=' + ((git -C $ProjectDir rev-parse HEAD) -join '') + ' branch=' + ((git -C $ProjectDir branch --show-current) -join '')),
    ('GitDirty=' + ((git -C $ProjectDir status --porcelain | Measure-Object).Count))
)
Write-Text 'info\versions.txt' ($ver -join "`r`n")

# 7) SHA-256 cho moi file trong goi
Write-Step 'Tinh SHA-256...'
$sums = Get-ChildItem -LiteralPath $Out -Recurse -File | Where-Object { $_.Name -ne 'SHA256SUMS.txt' } | ForEach-Object {
    '{0}  {1}' -f (Get-FileHash -LiteralPath $_.FullName -Algorithm SHA256).Hash, $_.FullName.Substring($Out.Length + 1)
}
Write-Text 'SHA256SUMS.txt' (($sums -join "`r`n") + "`r`n")

$size = (Get-ChildItem -LiteralPath $Out -Recurse -File | Measure-Object Length -Sum).Sum / 1MB
Write-Host ''
if ($problems.Count -gt 0) {
    Write-Host ("THAT BAI - {0} loi:" -f $problems.Count) -ForegroundColor Red
    $problems | ForEach-Object { Write-Host "  - $_" -ForegroundColor Red }
    Write-Host "Goi (khong day du): $Out"
    exit 2
}
Write-Host ("OK - Goi chuyen may: {0}  ({1:N1} MB)" -f $Out, $size) -ForegroundColor Green
Write-Host 'Goi nay CHUA BI MAT. Chi chep qua LAN/USB, xoa sau khi chuyen xong.'
exit 0
