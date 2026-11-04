# Đổi lịch đồng bộ đơn (chạy bằng PowerShell "Run as Administrator"):
#   - WindowScheduleSync: bắt đầu 07:00, cứ 3 giờ một lần tới 22:00 (07/10/13/16/19/22).
#   - HoanTien-Shopee-Missing-Check: 12:00–22:00 mỗi giờ. Nếu quá 12h chưa có đơn Shopee hôm qua
#     thì lấy lại đơn Shopee và gửi cảnh báo cho admin; đã có đơn thì thoát ngay, không gọi API.

$main = Get-ScheduledTask -TaskName 'WindowScheduleSync' -ErrorAction Stop

$trigger = New-ScheduledTaskTrigger -Daily -At '07:00'
$trigger.Repetition = (New-ScheduledTaskTrigger -Once -At '07:00' `
    -RepetitionInterval (New-TimeSpan -Hours 3) -RepetitionDuration (New-TimeSpan -Hours 15 -Minutes 30)).Repetition
Set-ScheduledTask -TaskName 'WindowScheduleSync' -Trigger $trigger | Out-Null

$action = New-ScheduledTaskAction -Execute 'C:\xampp\php\php.exe' `
    -Argument 'artisan affiliate:sync-all --shopee-only --if-shopee-missing --lock-wait=300' `
    -WorkingDirectory $main.Actions[0].WorkingDirectory
$check = New-ScheduledTaskTrigger -Daily -At '12:00'
$check.Repetition = (New-ScheduledTaskTrigger -Once -At '12:00' `
    -RepetitionInterval (New-TimeSpan -Hours 1) -RepetitionDuration (New-TimeSpan -Hours 10 -Minutes 30)).Repetition
Register-ScheduledTask -TaskName 'HoanTien-Shopee-Missing-Check' -Action $action -Trigger $check `
    -Principal $main.Principal -Settings $main.Settings `
    -Description 'Qua 12h ma chua co don Shopee hom qua: dong bo lai Shopee moi gio va bao admin' -Force | Out-Null

foreach ($name in 'WindowScheduleSync', 'HoanTien-Shopee-Missing-Check') {
    $t = Get-ScheduledTask -TaskName $name
    $i = $t | Get-ScheduledTaskInfo
    "{0}: {1} | moi {2}, trong {3} | lan chay toi: {4}" -f $name, $t.Actions[0].Arguments,
        $t.Triggers[0].Repetition.Interval, $t.Triggers[0].Repetition.Duration, $i.NextRunTime
}
