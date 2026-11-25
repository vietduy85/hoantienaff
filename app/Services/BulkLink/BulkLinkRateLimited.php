<?php

namespace App\Services\BulkLink;

use RuntimeException;

/**
 * API tạo link ngắn đang giới hạn tần suất (AddLiveTag: 30 link/phút/key): link này để "chưa xử lý"
 * (giữ nguyên link gốc) thay vì quay về link direct dài; trình duyệt chờ `$seconds` giây rồi gửi đợt tiếp.
 */
final class BulkLinkRateLimited extends RuntimeException
{
    public function __construct(public readonly int $seconds)
    {
        parent::__construct('API AddLiveTag đang giới hạn 30 link/phút — sẽ tự xử lý ở đợt sau.');
    }
}
