<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Thông số CPU / RAM của máy chủ, chỉ để HIỂN THỊ cho Admin ở thanh menu.
 *
 * Đọc bằng lệnh hệ điều hành cố định (không có đầu vào từ người dùng) nên không có
 * nguy cơ chèn lệnh; kết quả cache ngắn để nhiều tab/nhiều lần gọi không chạy lệnh liên tục
 * (WMIC trên Windows mất ~1-2 giây). Không đọc được thì trả null, giao diện hiện "—".
 */
class ServerStatsService
{
    private const CACHE_KEY = 'server-stats';

    private const LAST_KEY = 'server-stats:last';

    // Lệnh WMIC tốn ~1,6 giây và tự đẩy CPU lên: chỉ chạy tối đa 1 lần/phút cho mọi tab.
    private const CACHE_SECONDS = 60;

    /**
     * @return array{cpu_percent: int|null, ram_used_gb: float|null, ram_total_gb: float|null, ram_percent: int|null}
     */
    public function snapshot(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached)) {
            return $cached;
        }

        // Một request đọc, các request cùng lúc nhận số gần nhất thay vì cùng chạy WMIC.
        $lock = Cache::lock(self::CACHE_KEY.':lock', 15);

        if (! $lock->get()) {
            return Cache::get(self::LAST_KEY, $this->empty());
        }

        try {
            $stats = $this->read();
            Cache::put(self::CACHE_KEY, $stats, self::CACHE_SECONDS);
            Cache::forever(self::LAST_KEY, $stats);

            return $stats;
        } finally {
            $lock->release();
        }
    }

    /** @return array{cpu_percent: null, ram_used_gb: null, ram_total_gb: null, ram_percent: null} */
    private function empty(): array
    {
        return ['cpu_percent' => null, 'ram_used_gb' => null, 'ram_total_gb' => null, 'ram_percent' => null];
    }

    /** @return array{cpu_percent: int|null, ram_used_gb: float|null, ram_total_gb: float|null, ram_percent: int|null} */
    private function read(): array
    {
        try {
            [$cpu, $totalKb, $freeKb] = PHP_OS_FAMILY === 'Windows' ? $this->readWindows() : $this->readLinux();
        } catch (Throwable) {
            [$cpu, $totalKb, $freeKb] = [null, null, null];
        }

        $hasRam = $totalKb !== null && $freeKb !== null && $totalKb > 0;
        $usedKb = $hasRam ? max(0, $totalKb - $freeKb) : null;

        return [
            'cpu_percent' => $cpu === null ? null : max(0, min(100, (int) round($cpu))),
            'ram_used_gb' => $hasRam ? round($usedKb / 1024 / 1024, 1) : null,
            'ram_total_gb' => $hasRam ? round($totalKb / 1024 / 1024, 1) : null,
            'ram_percent' => $hasRam ? (int) round($usedKb / $totalKb * 100) : null,
        ];
    }

    /** @return array{0: float|null, 1: int|null, 2: int|null} [cpu %, tổng RAM KB, RAM trống KB] */
    private function readWindows(): array
    {
        $output = (string) @shell_exec('wmic cpu get loadpercentage /value & wmic OS get FreePhysicalMemory,TotalVisibleMemorySize /value 2>NUL');

        $values = [];
        if (preg_match_all('/(LoadPercentage|FreePhysicalMemory|TotalVisibleMemorySize)=(\d+)/', $output, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $values[$m[1]] ??= (int) $m[2];
            }
        }

        if (! isset($values['LoadPercentage'], $values['TotalVisibleMemorySize'], $values['FreePhysicalMemory'])) {
            return [null, null, null];
        }

        return [(float) $values['LoadPercentage'], $values['TotalVisibleMemorySize'], $values['FreePhysicalMemory']];
    }

    /** @return array{0: float|null, 1: int|null, 2: int|null} */
    private function readLinux(): array
    {
        $meminfo = @file_get_contents('/proc/meminfo') ?: '';
        $total = preg_match('/MemTotal:\s+(\d+)/', $meminfo, $t) ? (int) $t[1] : null;
        $available = preg_match('/MemAvailable:\s+(\d+)/', $meminfo, $a) ? (int) $a[1] : null;

        // Xấp xỉ: tải trung bình 1 phút / số nhân CPU (đủ cho mục đích hiển thị).
        $load = function_exists('sys_getloadavg') ? (sys_getloadavg()[0] ?? null) : null;
        $cores = max(1, (int) preg_match_all('/^processor\s*:/m', (string) @file_get_contents('/proc/cpuinfo')));
        $cpu = $load === null ? null : min(100.0, $load / $cores * 100);

        return [$cpu, $total, $available];
    }
}
