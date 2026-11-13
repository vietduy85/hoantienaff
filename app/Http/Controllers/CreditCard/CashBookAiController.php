<?php

namespace App\Http\Controllers\CreditCard;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreditCard\ExtractTransactionsRequest;
use App\Services\CreditCard\Ai\GeminiDailyUsage;
use App\Services\CreditCard\Ai\GeminiException;
use App\Services\CreditCard\Ai\GeminiTransactionExtractor;
use App\Services\CreditCard\Ai\GeminiUsageRecorder;
use App\Services\CreditCard\CashBookService;
use App\Services\CreditCard\CreditCardUserSettingService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;

/**
 * POST /thetindung/api/so-thu-chi/ai-trich-xuat
 *
 * Nhận giọng nói/ảnh, trả các khoản thu/chi NHÁP cho Sổ thu chi. KHÔNG ghi gì vào DB:
 * người dùng xác nhận trên màn hình rồi mới lưu từng dòng qua `cash-book.store`.
 *
 * Danh mục đưa cho AI là danh mục Sổ thu chi (hệ thống); chi phí và giới hạn lượt/ngày
 * dùng chung với nhập giao dịch thẻ (`GeminiUsageRecorder`, `GeminiDailyUsage`).
 */
class CashBookAiController extends Controller
{
    public function __construct(
        private readonly GeminiTransactionExtractor $extractor,
        private readonly CashBookService $book,
        private readonly CreditCardUserSettingService $settings,
        private readonly GeminiUsageRecorder $usage,
        private readonly GeminiDailyUsage $daily,
    ) {}

    public function extract(ExtractTransactionsRequest $request): JsonResponse
    {
        $userId = (int) $request->user()->id;

        if (! $this->settings->cashBookEnabledFor($userId)) {
            return response()->json(['message' => 'Hãy bật Sổ thu chi trong Cài đặt trước.'], 403);
        }

        if (! $this->extractor->isConfigured()) {
            return response()->json(['message' => 'Tính năng nhập bằng AI chưa được cấu hình.'], 503);
        }

        $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();
        $files = count($request->uploads());

        // Phí AI trừ ví ngay sau lượt gọi ⇒ ví không đủ thì chặn TRƯỚC khi gọi (không tốn lượt).
        if (! $this->usage->canAfford($userId, $files)) {
            return response()->json([
                'message' => 'Số dư ví không đủ để dùng AI (cần tối thiểu '
                    .number_format($this->usage->requiredBalance($files), 0, ',', '.').'đ). Vui lòng nhập tay.',
            ], 402);
        }

        if (! $this->daily->takeQuota($userId, $today)) {
            return response()->json([
                'message' => 'Bạn đã dùng hết lượt nhập bằng AI hôm nay. Vui lòng nhập tay hoặc thử lại ngày mai.',
            ], 429);
        }

        $categories = $this->book->categories();
        $names = fn (array $list): array => array_column($list, 'name', 'id');
        try {
            $result = $this->extractor->extractCash(
                $request->kind(),
                $request->media(),
                $names($categories['expense']),
                $names($categories['income']),
                $today,
            );
        } catch (GeminiException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 502);
        }

        // Chốt chi phí lượt này và trừ ví ngay (đã tốn tiền dù AI không ra dòng nào).
        $this->usage->record($userId, $request->kind(), $result['usage'], count($result['rows']), GeminiUsageRecorder::FEATURE_CASH_BOOK);

        return response()->json([
            'data' => $result['rows'],
            'warnings' => $result['warnings'],
            'daily' => $this->daily->state($userId),
        ]);
    }
}
