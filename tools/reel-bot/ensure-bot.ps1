# Mo lai bot Reels neu khong con chay (Scheduled Task "HoanTien Reel Bot" goi qua ensure-bot.vbs:
# khi dang nhap + moi 5 phut). Bot dang chay (supervisor/bot.mjs, ke ca lenh login) thi khong lam gi.
$dir = $PSScriptRoot
$running = Get-CimInstance Win32_Process -Filter "Name='node.exe'" |
    Where-Object { $_.CommandLine -match 'supervisor\.mjs|bot\.mjs' }

if ($running) { exit 0 }

Start-Process -FilePath (Join-Path $dir 'start-bot.bat') -WorkingDirectory $dir
Add-Content -Path (Join-Path $dir 'ensure-bot.log') -Value ((Get-Date -Format 'yyyy-MM-dd HH:mm:ss') + ' - bot khong chay, da mo lai start-bot.bat')
