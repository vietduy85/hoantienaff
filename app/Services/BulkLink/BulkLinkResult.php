<?php

namespace App\Services\BulkLink;

/**
 * Kết quả chuyển đổi cả đoạn văn bản.
 *
 * `output` = văn bản gốc, chỉ các link chuyển thành công bị thay; link lỗi / không hỗ trợ /
 * chưa xử lý được giữ NGUYÊN để không mất nội dung.
 */
final class BulkLinkResult
{
    public const CONVERTED = 'converted';

    public const FAILED = 'failed';

    public const SKIPPED = 'skipped';

    public const PENDING = 'pending';

    /**
     * @param  list<array{url: string, platform: string, status: string, affiliate_url: ?string, message: ?string, occurrences: int}>  $items  mỗi link khác nhau một dòng
     */
    public function __construct(
        public readonly string $output,
        public readonly array $items,
        public readonly int $occurrences,
        // > 0: API link ngắn đang giới hạn tần suất — chờ ngần này giây rồi mới gửi đợt tiếp.
        public readonly int $retryAfter = 0,
    ) {}

    /** @return array<string, int> */
    public function counts(): array
    {
        $counts = [
            'occurrences' => $this->occurrences,
            'unique' => count($this->items),
            self::CONVERTED => 0,
            self::FAILED => 0,
            self::SKIPPED => 0,
            self::PENDING => 0,
        ];

        foreach ($this->items as $item) {
            $counts[$item['status']]++;
        }

        return $counts;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'output' => $this->output,
            'items' => $this->items,
            'counts' => $this->counts(),
            'retry_after' => $this->retryAfter,
        ];
    }
}
