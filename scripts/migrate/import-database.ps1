#Requires -Version 5.1
<#
    HoanTienAff - Nhap 2 database tu goi chuyen may vao MAY MOI.
    -------------------------------------------------------------------
    - Chi chay tren MAY MOI. Thu muc -DbDir = <goi>\db (tu export-bundle.ps1).
    - Kiem tra SHA-256 cua file dump theo MANIFEST.sha256 truoc khi nhap.
    - TU CHOI neu database dich da co bang (khong bao gio ghi de du lieu).
    - Sau khi nhap: so so dong TUNG BANG voi counts_<db>_*.txt luc backup.
    - Xem docs/SERVER_MIGRATION_RUNBOOK.md.

    Vi du (may moi, root chua dat mat khau):
      powershell -NoProfile -ExecutionPolicy Bypass -File scripts\migrate\import-database.ps1 -DbDir D:\migrate\20261128_230000\db
    Neu root da co mat khau: them -DefaultsFile <file .cnf co user/password> (KHONG commit file do).
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)][string]$DbDir,
    [string]$MysqlBin = 'C:\xampp\mysql\bin',
    [string]$DefaultsFile = '',
    [string[]]$Databases = @('hoantienaff', 'hoantien_creditcard')
)

$ErrorActionPreference = 'Stop'
$MysqlExe = Join-Path $MysqlBin 'mysql.exe'
$auth = if ($DefaultsFile) { @("--defaults-extra-file=$DefaultsFile") } else { @('-u', 'root') }

function Invoke-Sql {
    param([string]$Sql)
    $e = [System.IO.Path]::GetTempFileName()
    try {
        $out = & $MysqlExe @auth -N -B -e $Sql 2> $e
        if ($LASTEXITCODE -ne 0) { throw "mysql loi: $((Get-Content -LiteralPath $e -Raw))" }
        return @($out | Where-Object { $_ -ne $null -and "$_" -ne '' })
    } finally { Remove-Item -LiteralPath $e -Force -ErrorAction SilentlyContinue }
}

if (-not (Test-Path -LiteralPath $DbDir)) { throw "Khong thay thu muc: $DbDir" }

# ---------- Kiem tra truoc: file, checksum, database dich trong ----------
$sumFile = Join-Path $DbDir 'MANIFEST.sha256'
if (-not (Test-Path -LiteralPath $sumFile)) { throw "Thieu MANIFEST.sha256 trong $DbDir" }
$expectedSums = @{}
foreach ($line in Get-Content -LiteralPath $sumFile) {
    if ($line -match '^([0-9A-Fa-f]{64})\s+(\S+)$') { $expectedSums[$Matches[2]] = $Matches[1].ToUpper() }
}

$plan = @()
foreach ($db in $Databases) {
    $sql = @(Get-ChildItem -LiteralPath $DbDir -Filter "${db}_*.sql" -File)
    if ($sql.Count -ne 1) { throw "Can dung 1 file ${db}_*.sql trong $DbDir (thay $($sql.Count))" }
    $sql = $sql[0]
    $hash = (Get-FileHash -LiteralPath $sql.FullName -Algorithm SHA256).Hash.ToUpper()
    if ($expectedSums[$sql.Name] -ne $hash) { throw "SHA-256 KHONG KHOP: $($sql.Name) (file hong khi chep?)" }

    $counts = @(Get-ChildItem -LiteralPath $DbDir -Filter "counts_${db}_*.txt" -File)
    if ($counts.Count -ne 1) { throw "Can dung 1 file counts_${db}_*.txt trong $DbDir" }

    $tables = @(Invoke-Sql "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$db';")[0]
    if ([int]$tables -gt 0) { throw "TU CHOI: database '$db' tren may nay da co $tables bang. Khong ghi de." }

    $plan += [pscustomobject]@{ Db = $db; Sql = $sql.FullName; Counts = $counts[0].FullName }
    Write-Host "[OK] $db : $($sql.Name) checksum khop, database dich trong."
}

# ---------- Nhap ----------
foreach ($p in $plan) {
    Invoke-Sql "CREATE DATABASE IF NOT EXISTS ``$($p.Db)`` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;" | Out-Null
    Write-Host "[..] Dang nhap $($p.Db) ..."
    $err = [System.IO.Path]::GetTempFileName()
    $out = [System.IO.Path]::GetTempFileName()
    $argList = $auth + @('--default-character-set=utf8mb4', $p.Db)
    $proc = Start-Process -FilePath $MysqlExe -ArgumentList $argList -NoNewWindow -Wait -PassThru `
        -RedirectStandardInput $p.Sql -RedirectStandardOutput $out -RedirectStandardError $err
    $errText = Get-Content -LiteralPath $err -Raw
    Remove-Item -LiteralPath $err, $out -Force -ErrorAction SilentlyContinue
    if ($proc.ExitCode -ne 0) { Write-Host "[FAIL] Nhap $($p.Db) exit=$($proc.ExitCode)`n$errText" -ForegroundColor Red; exit 3 }
    Write-Host "[OK] Da nhap $($p.Db)."
}

# ---------- So so dong tung bang ----------
$mismatch = 0; $checked = 0
foreach ($p in $plan) {
    foreach ($line in Get-Content -LiteralPath $p.Counts) {
        if ($line -notmatch '^([A-Za-z0-9_]+)=(\d+)$') { continue }
        $tbl = $Matches[1]; $exp = [int64]$Matches[2]
        $got = [int64](@(Invoke-Sql "SELECT COUNT(*) FROM ``$($p.Db)``.``$tbl``;")[0])
        $checked++
        if ($got -ne $exp) { $mismatch++; Write-Host ("[LECH] {0}.{1}: backup={2} may moi={3}" -f $p.Db, $tbl, $exp, $got) -ForegroundColor Yellow }
    }
}
Write-Host "[INFO] Da so $checked bang, lech $mismatch."
if ($mismatch -gt 0) { Write-Host '[FAIL] Co bang lech so dong - DUNG LAI, khong bat tunnel.' -ForegroundColor Red; exit 4 }
Write-Host '[PASS] Nhap database xong, so dong khop 100%.' -ForegroundColor Green
exit 0
