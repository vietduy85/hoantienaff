#Requires -Version 5.1
<#
    HoanTienAff - Do toc do cac trang web (chi GET), dung de so sanh truoc/sau khi doi may chu.
    -------------------------------------------------------------------
    - "local"      : goi thang http://127.0.0.1 (Host: hoantien.xyz)  => thoi gian PHP/MySQL xu ly.
    - "cloudflare" : goi https://hoantien.xyz qua IP Cloudflare that (bo qua file hosts)
                     => thoi gian nguoi dung cam nhan (gom duong tunnel).
    - Trang can dang nhap: tao phien TAM cho -UserId (perf-session.php), XOA phien trong finally.
    - Moi trang: 1 lan khoi dong (bo) + -Runs lan do. Bao cao median / p90 / min (ms).
    - Ket qua: <OutDir>\perf_<may>_<thoi gian>.csv (tung lan do) + _summary.csv.

    Vi du:
      powershell -NoProfile -ExecutionPolicy Bypass -File scripts\perf\measure-pages.ps1
      powershell -NoProfile -ExecutionPolicy Bypass -File scripts\perf\measure-pages.ps1 -Runs 10 -Target local
#>
[CmdletBinding()]
param(
    [int]$UserId = 5,
    [ValidateRange(3, 50)][int]$Runs = 7,
    [ValidateSet('both', 'local', 'cloudflare')][string]$Target = 'both',
    [string]$OutDir = '',
    [string]$HostName = 'hoantienpro.vn'   # ten mien chinh tu 12/2026 (hoantien.xyz chi con chuyen huong 302)
)

$ErrorActionPreference = 'Stop'
$ProjectDir = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$Php = 'C:\xampp\php\php.exe'
if (-not $OutDir) { $OutDir = Join-Path $ProjectDir 'storage\app\perf' }

$Pages = @(
    @{ G = 'Cong khai';    N = 'Trang chu (khach)';        P = '/';                          A = $false },
    @{ G = 'Cong khai';    N = 'So sanh gia';              P = '/so-sanh-gia';               A = $false },
    @{ G = 'Cong khai';    N = 'Tin khuyen mai';           P = '/tin-tuc-khuyen-mai';        A = $false },
    @{ G = 'Hoan tien';    N = 'Dashboard';                P = '/dashboard';                 A = $true },
    @{ G = 'Hoan tien';    N = 'Vi';                       P = '/wallet';                    A = $true },
    @{ G = 'Hoan tien';    N = 'Don hang';                 P = '/orders';                    A = $true },
    @{ G = 'The tin dung'; N = 'Tong quan';                P = '/thetindung';                A = $true },
    @{ G = 'The tin dung'; N = 'API tong quan (JSON)';     P = '/thetindung/api/tong-quan';  A = $true; J = $true },
    @{ G = 'The tin dung'; N = 'Quan ly the';              P = '/thetindung/quan-ly-the';    A = $true },
    @{ G = 'The tin dung'; N = 'Sao ke';                   P = '/thetindung/sao-ke';         A = $true },
    @{ G = 'The tin dung'; N = 'So thu chi';               P = '/thetindung/so-thu-chi';     A = $true },
    @{ G = 'The tin dung'; N = 'Bao cao';                  P = '/thetindung/bao-cao';        A = $true },
    @{ G = 'The tin dung'; N = 'So sanh the';              P = '/thetindung/so-sanh';        A = $true },
    @{ G = 'The tin dung'; N = 'Tra cuu';                  P = '/thetindung/tra-cuu';        A = $true },
    @{ G = 'The tin dung'; N = 'Chinh sach';               P = '/thetindung/chinh-sach';     A = $true },
    @{ G = 'Quan tri';     N = 'Nguoi dung';               P = '/admin/users';               A = $true },
    @{ G = 'Quan tri';     N = 'Yeu cau rut tien';         P = '/admin/withdraw-requests';   A = $true },
    @{ G = 'Quan tri';     N = 'Dong bo don';              P = '/admin/tiktok-order-sync';   A = $true },
    @{ G = 'Quan tri';     N = 'Thong ke truy cap';        P = '/admin/thong-ke-truy-cap';   A = $true }
)

function Get-Stats {
    param([double[]]$Values)
    $s = @($Values | Sort-Object)
    $n = $s.Count
    $med = if ($n % 2) { $s[[int][math]::Floor($n / 2)] } else { ($s[$n / 2 - 1] + $s[$n / 2]) / 2 }
    $p90 = $s[[int][math]::Ceiling(0.9 * $n) - 1]
    return @{ Med = [math]::Round($med); P90 = [math]::Round($p90); Min = [math]::Round($s[0]) }
}

function Invoke-Probe {
    param([string]$Url, [string[]]$CurlArgs)
    $fmt = '%{http_code} %{time_starttransfer} %{time_total} %{size_download}'
    $o = (& curl.exe -s -o NUL --max-time 60 -A 'Mozilla/5.0 (HoanTienAff perf-check)' -w $fmt @CurlArgs $Url) -join ''
    $p = $o -split ' '
    return [pscustomobject]@{
        Code  = [int]$p[0]
        Ttfb  = [double]::Parse($p[1], [Globalization.CultureInfo]::InvariantCulture) * 1000
        Total = [double]::Parse($p[2], [Globalization.CultureInfo]::InvariantCulture) * 1000
        Bytes = [int64]$p[3]
    }
}

function Get-CpuLoad { [math]::Round((Get-CimInstance Win32_Processor | Measure-Object LoadPercentage -Average).Average) }

New-Item -ItemType Directory -Path $OutDir -Force | Out-Null
$stamp = (Get-Date).ToString('yyyyMMdd_HHmmss')
$rawCsv = Join-Path $OutDir ("perf_{0}_{1}.csv" -f $env:COMPUTERNAME, $stamp)
$sumCsv = Join-Path $OutDir ("perf_{0}_{1}_summary.csv" -f $env:COMPUTERNAME, $stamp)

$targets = switch ($Target) { 'both' { @('local', 'cloudflare') } default { @($Target) } }
$cfIp = $null
if ($targets -contains 'cloudflare') {
    $cfIp = (Resolve-DnsName $HostName -Server 1.1.1.1 -Type A | Where-Object { $_.Type -eq 'A' } | Select-Object -First 1).IPAddress
    if (-not $cfIp) { throw "Khong lay duoc IP Cloudflare cho $HostName" }
}

$cpu = (Get-CimInstance Win32_Processor | Select-Object -First 1).Name.Trim()
$ramFree = [math]::Round((Get-CimInstance Win32_OperatingSystem).FreePhysicalMemory / 1MB, 1)
$cpuBefore = Get-CpuLoad
$commit = (git -C $ProjectDir rev-parse --short HEAD) -join ''
Write-Host "May: $env:COMPUTERNAME | $cpu | RAM trong $ramFree GB | CPU luc bat dau $cpuBefore% | commit $commit | runs=$Runs"

# --- Phien dang nhap tam ---
$tmpJson = [System.IO.Path]::GetTempFileName()
& $Php (Join-Path $PSScriptRoot 'perf-session.php') create $UserId $tmpJson | Out-Null
if ($LASTEXITCODE -ne 0) { Remove-Item $tmpJson -Force -ErrorAction SilentlyContinue; throw 'Khong tao duoc phien tam' }
$sess = Get-Content -LiteralPath $tmpJson -Raw | ConvertFrom-Json
Remove-Item -LiteralPath $tmpJson -Force
$cookieHeader = "Cookie: $($sess.cookie)=$($sess.value)"

$raw = New-Object System.Collections.Generic.List[object]
$summary = New-Object System.Collections.Generic.List[object]
try {
    foreach ($t in $targets) {
        Write-Host ""
        Write-Host "=== $t ==="
        foreach ($pg in $Pages) {
            $args2 = @()
            if ($pg.A) { $args2 += @('-H', $cookieHeader) }
            if ($pg.J) { $args2 += @('-H', 'Accept: application/json') }
            if ($t -eq 'local') {
                $url = "http://127.0.0.1$($pg.P)"
                $args2 += @('-H', "Host: $HostName")
            } else {
                $url = "https://$HostName$($pg.P)"
                $args2 += @('--resolve', "${HostName}:443:$cfIp")
            }

            [void](Invoke-Probe -Url $url -CurlArgs $args2)   # khoi dong (cache/opcache)
            $samples = @()
            for ($i = 1; $i -le $Runs; $i++) {
                $r = Invoke-Probe -Url $url -CurlArgs $args2
                $samples += $r
                $raw.Add([pscustomobject]@{ Target = $t; Group = $pg.G; Page = $pg.N; Path = $pg.P; Run = $i; Code = $r.Code; TtfbMs = [math]::Round($r.Ttfb, 1); TotalMs = [math]::Round($r.Total, 1); Bytes = $r.Bytes })
                Start-Sleep -Milliseconds 150
            }
            $codes = ($samples | ForEach-Object Code | Sort-Object -Unique) -join ','
            $tt = Get-Stats ($samples | ForEach-Object Ttfb)
            $to = Get-Stats ($samples | ForEach-Object Total)
            $kb = [math]::Round((($samples | Measure-Object Bytes -Average).Average) / 1KB)
            $ok = if ($codes -eq '200') { 'OK' } else { "LOI($codes)" }
            $summary.Add([pscustomobject]@{ Target = $t; Group = $pg.G; Page = $pg.N; Path = $pg.P; Status = $ok; TtfbMed = $tt.Med; TtfbP90 = $tt.P90; TtfbMin = $tt.Min; TotalMed = $to.Med; TotalP90 = $to.P90; KB = $kb })
            Write-Host ("{0,-28} {1,-8} TTFB med {2,5} ms  p90 {3,5} ms | tong med {4,5} ms | {5,4} KB" -f $pg.N, $ok, $tt.Med, $tt.P90, $to.Med, $kb)
        }
    }
} finally {
    & $Php (Join-Path $PSScriptRoot 'perf-session.php') delete $sess.id | Out-Null
    $cookieHeader = $null
}

$cpuAfter = Get-CpuLoad
$raw | Export-Csv -LiteralPath $rawCsv -NoTypeInformation -Encoding UTF8
$summary | Export-Csv -LiteralPath $sumCsv -NoTypeInformation -Encoding UTF8
Write-Host ""
Write-Host "CPU luc ket thuc: $cpuAfter% | Ket qua: $sumCsv"
