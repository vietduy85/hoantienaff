<?php

namespace App\Services\CreditCard\Rcgv;

use RuntimeException;

/**
 * Điều khiển lượt quét RCGV chạy nền: khởi chạy tiến trình `artisan credit-card:rcgv-scan`
 * (tiến trình PHP riêng, KHÔNG dùng queue worker của site), cờ dừng, trạng thái tiến độ.
 *
 * - Chống chạy trùng bằng khoá file (flock): tiến trình chết thì khoá tự nhả.
 * - Trạng thái ghi ra file JSON nhỏ trong storage/app/rcgv-sync (không phải DB).
 */
class RcgvRunControl
{
    /** @param  string|null  $baseDir  Thư mục trạng thái (mặc định storage/app/rcgv-sync; test truyền thư mục tạm). */
    public function __construct(private ?string $baseDir = null) {}

    public function dir(): string
    {
        $dir = $this->baseDir ?? storage_path('app/rcgv-sync');
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return $dir;
    }

    private function path(string $name): string
    {
        return $this->dir().DIRECTORY_SEPARATOR.$name;
    }

    /** Đang có tiến trình giữ khoá ⇒ đang chạy. */
    public function isRunning(): bool
    {
        $fh = @fopen($this->path('run.lock'), 'c');
        if ($fh === false) {
            return false;
        }
        $free = flock($fh, LOCK_EX | LOCK_NB);
        if ($free) {
            flock($fh, LOCK_UN);
        }
        fclose($fh);

        return ! $free;
    }

    /** Tiến trình gọi khi bắt đầu; trả về handle giữ khoá, hoặc null nếu đã có tiến trình khác. */
    public function acquire()
    {
        $fh = fopen($this->path('run.lock'), 'c');
        if ($fh === false || ! flock($fh, LOCK_EX | LOCK_NB)) {
            return null;
        }
        @unlink($this->path('stop.flag'));

        return $fh;
    }

    /** @return array<string, mixed> */
    public function state(): array
    {
        $raw = @file_get_contents($this->path('state.json'));
        $data = $raw ? json_decode($raw, true) : null;

        $state = is_array($data) ? $data : ['status' => 'idle'];

        // Tiến trình chết đột ngột (tắt máy, restart Apache) ⇒ không còn khoá.
        if (($state['status'] ?? '') === 'running' && ! $this->isRunning()) {
            $state['status'] = 'interrupted';
        }

        return $state;
    }

    /** @param  array<string, mixed>  $changes */
    public function write(array $changes): void
    {
        $state = array_merge(
            (($raw = @file_get_contents($this->path('state.json'))) ? json_decode($raw, true) : null) ?: [],
            $changes,
            ['updated_at' => now()->toIso8601String()],
        );
        file_put_contents($this->path('state.json'), json_encode($state, JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    public function requestStop(): void
    {
        file_put_contents($this->path('stop.flag'), (string) time());
    }

    public function stopRequested(): bool
    {
        return is_file($this->path('stop.flag'));
    }

    /** Khởi chạy nền. Ném lỗi nếu đang chạy hoặc không tìm được php.exe. */
    public function start(): void
    {
        if ($this->isRunning()) {
            throw new RuntimeException('Đang có một lượt quét chạy nền.');
        }

        $this->write([
            'status' => 'running', 'phase' => 'starting', 'message' => 'Đang khởi động…',
            'started_at' => now()->toIso8601String(), 'finished_at' => null, 'summary' => null,
        ]);

        $this->launch($this->buildCommand());
    }

    protected function buildCommand(): string
    {
        $php = $this->phpBinary();
        $log = $this->path('run.log');

        // Chuyển hướng ra file để tiến trình con không giữ handle của Apache.
        return sprintf(
            'start /B "" "%s" "%s" credit-card:rcgv-scan >> "%s" 2>&1',
            $php, $this->winPath(base_path('artisan')), $this->winPath($log)
        );
    }

    private function winPath(string $path): string
    {
        return str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    protected function launch(string $command): void
    {
        $handle = @popen($command, 'r');
        if ($handle === false) {
            $this->write(['status' => 'failed', 'message' => 'Không khởi chạy được tiến trình nền.']);
            throw new RuntimeException('Không khởi chạy được tiến trình nền.');
        }
        pclose($handle);
    }

    /**
     * Dưới Apache (mod_php) `PHP_BINARY` là httpd.exe, nên lấy php.exe cạnh php.ini đang nạp.
     */
    protected function phpBinary(): string
    {
        $candidates = [];
        if (($ini = php_ini_loaded_file()) !== false) {
            $candidates[] = dirname($ini).DIRECTORY_SEPARATOR.'php.exe';
        }
        if (str_ends_with(strtolower(PHP_BINARY), 'php.exe')) {
            $candidates[] = PHP_BINARY;
        }

        foreach ($candidates as $c) {
            if (is_file($c)) {
                return $c;
            }
        }

        throw new RuntimeException('Không tìm thấy php.exe để chạy nền.');
    }
}
