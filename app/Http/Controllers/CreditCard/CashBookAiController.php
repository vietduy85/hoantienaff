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

        if (! $this->daily->takeQuota($userId, $today)) {
            return response()->json([
                'message' => 'Bạn đã dùng hết lượt nhập bằng AI hôm nay. Vui lòng nhập tay hoặc thử lại ngày mai.',
            ], 429);
        }

        $categories = $this->book->categories();
        $names = fn (array $list): array => array_column($list, 'name', 'id');
        $file = $request->file('file');

        try {
            $result = $this->extractor->extractCash(
                $request->kind(),
                (string) file_get_contents($file->getRealPath()),
                (string) $file->getMimeType(),
                $names($categories['expense']),
                $names($categories['income']),
                $today,
            );
        } catch (GeminiException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 502);
        }

        // Chốt chi phí lượt này (đã tốn tiền dù AI không ra dòng nào).
        $this->usage->record($userId, $request->kind(), $result['usage'], count($result['rows']));

        return response()->json([
            'data' => $result['rows'],
            'warnings' => $result['warnings'],
            'daily' => $this->daily->state($userId),
        ]);
    }
}
