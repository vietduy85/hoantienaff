<?php

namespace App\Services\BulkLink;

use RuntimeException;

/** Lỗi nghiệp vụ khi chuyển MỘT link — message là câu tiếng Việt hiển thị cho admin. */
final class BulkLinkException extends RuntimeException {}
