<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('affiliate:cache-cleanup')->dailyAt('03:00')->timezone('Asia/Ho_Chi_Minh');

Schedule::command('logs:prune --days=7')->dailyAt('03:30')->timezone('Asia/Ho_Chi_Minh');
// Thống kê truy cập: chỉ giữ 60 ngày (App\Models\UsageEvent::prunable).
Schedule::command('model:prune', ['--model' => [App\Models\UsageEvent::class]])->dailyAt('03:40')->timezone('Asia/Ho_Chi_Minh');

// Refresh token Zalo OA hết hạn nếu lâu không dùng — làm mới mỗi ngày khi đã cấu hình.
Schedule::command('zalo-oa:token')->dailyAt('04:00')->timezone('Asia/Ho_Chi_Minh')
    ->when(fn () => app(\App\Services\Zalo\ZaloOaClient::class)->isConfigured());

// Trừ phí AI (Gemini) tuần vừa rồi vào ví người dùng — Thứ Hai 04:30.
// CHỈ chạy khi bật GEMINI_WEEKLY_SETTLEMENT=true (mặc định tắt): xem `gemini:settle-weekly --dry-run` trước.
Schedule::command('gemini:settle-weekly')->weeklyOn(1, '04:30')->timezone('Asia/Ho_Chi_Minh')
    ->when(fn () => (bool) config('services.gemini.weekly_settlement'));
