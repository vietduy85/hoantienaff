<?php

namespace Tests\Feature\CreditCard;

use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Alpine tự gọi `destroy()` của component khi gỡ nó khỏi trang — với Turbo Drive là MỖI lần
 * rời trang. Lỗi 30/11/2026: hàm xoá giao dịch tên `destroy(id)` ⇒ bấm "quay lại" hiện hộp
 * "Xoá giao dịch này?". `destroy` chỉ được dùng để dọn dẹp (không tham số), không cho thao tác xoá.
 */
class AlpineDestroyHookGuardTest extends TestCase
{
    #[Test]
    public function no_credit_card_view_uses_destroy_as_a_delete_action(): void
    {
        $offenders = [];

        foreach (File::allFiles(resource_path('views/credit-card')) as $file) {
            $source = $file->getContents();

            // Định nghĩa `destroy(<tham số>)` hoặc gọi `destroy(<đối số>)` từ markup.
            if (preg_match('/(?:async\s+)?\bdestroy\s*\(\s*[^)\s]/', $source)) {
                $offenders[] = $file->getRelativePathname();
            }
        }

        $this->assertSame([], $offenders, 'Đổi tên hàm xoá (ví dụ removeX) — Alpine gọi destroy() khi rời trang.');
    }
}
