<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\BulkLink\BulkLinkConverter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Tạo link affiliate HÀNG LOẠT: nhập một đoạn văn bản, nhận lại đúng đoạn đó với mọi link
 * sản phẩm đã được đổi thành link affiliate. Chỉ Admin/Operator (xem route).
 *
 * Không ghi DB: chỉ đọc văn bản gửi lên và trả văn bản đã đổi — mọi quy tắc tạo link
 * nằm trong `BulkLinkConverter` (gọi lại service của từng sàn).
 */
class BulkLinkController extends Controller
{
    /** Văn bản tối đa (ký tự): đủ cho một bài đăng dài, chặn dán cả trang web. */
    private const MAX_TEXT_LENGTH = 20000;

    public function __construct(private readonly BulkLinkConverter $converter) {}

    public function index(): View
    {
        return view('admin.bulk-link.index', [
            'maxLinks' => BulkLinkConverter::MAX_LINKS,
            'maxLength' => self::MAX_TEXT_LENGTH,
        ]);
    }

    public function convert(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'text' => ['required', 'string', 'max:'.self::MAX_TEXT_LENGTH],
            // "Chuyển đổi tiếp": chỉ xử lý các link chưa xử lý / lỗi của lần trước.
            'only' => ['sometimes', 'array', 'max:500'],
            'only.*' => ['string', 'max:2048'],
        ], [
            'text.required' => 'Vui lòng dán đoạn văn bản có chứa link sản phẩm.',
            'text.max' => 'Văn bản quá dài (tối đa '.self::MAX_TEXT_LENGTH.' ký tự).',
        ]);

        // Mỗi link có thể gọi API ngoài (TikTok/Lazada); nới trần thời gian cho RIÊNG request này.
        // Bộ chuyển đổi tự dừng sớm hơn (TIME_BUDGET_SECONDS) nên không bao giờ chạm trần này.
        if (function_exists('set_time_limit')) {
            @set_time_limit(BulkLinkConverter::TIME_BUDGET_SECONDS + 45);
        }

        $only = array_key_exists('only', $validated) ? array_values($validated['only']) : null;
        $result = $this->converter->convert($validated['text'], $request->user(), $only);

        return response()->json(['success' => true] + $result->toArray());
    }
}
