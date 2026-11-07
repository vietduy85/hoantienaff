<?php

namespace App\Services\CreditCard\Ai;

use RuntimeException;

/**
 * Lỗi khi gọi AI. `getMessage()` là câu tiếng Việt AN TOÀN để hiện cho người
 * dùng (không chứa key, URL hay thân phản hồi); `getCode()` là mã HTTP trả về.
 */
class GeminiException extends RuntimeException {}
