<?php

namespace App\Http\Controllers\CreditCard;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreditCard\ExtractTransactionsRequest;
use App\Models\CreditCard\Category;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Services\CreditCard\Ai\GeminiDailyUsage;
use App\Services\CreditCard\Ai\GeminiException;
use App\Services\CreditCard\Ai\GeminiTransactionExtractor;
use App\Services\CreditCard\Ai\GeminiUsageRecorder;
use App\Services\CreditCard\CategoryKeywordService;
use App\Services\CreditCard\CategoryService;
use App\Services\CreditCard\UserCardService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /thetindung/api/giao-dich/ai-trich-xuat
 *
 * Nhận giọng nói/ảnh, trả các dòng giao dịch NHÁP. KHÔNG ghi gì vào DB: người
 * dùng xác nhận trên màn hình rồi mới lưu từng dòng qua `transactions.store`
 * (giữ nguyên cảnh báo trùng, kỳ sao kê, cashback do pipeline tính).
 *
 * Thẻ và danh mục đưa cho AI là của CHÍNH người dùng (scope theo `auth()->id()`),
 * không nhận từ request.
 */
class TransactionAiController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly GeminiTransactionExtractor $extractor,
        private readonly UserCardService $cards,
        private readonly CategoryService $categories,
        private readonly GeminiUsageRecorder $usage,
        private readonly GeminiDailyUsage $daily,
        private readonly CategoryKeywordService $keywords,
    ) {}

    public function extract(ExtractTransactionsRequest $request): JsonResponse
    {
        $this->authorize('create', Transaction::class);

        if (! $this->extractor->isConfigured()) {
            return response()->json(['message' => 'Tính năng nhập bằng AI chưa được cấu hình.'], 503);
        }

        $userId = (int) $request->user()->id;
        $today = CarbonImmutable::now(config('app.timezone'))->startOfDay();

        $cards = $this->cardLabels($userId);

        if ($cards === []) {
            return response()->json(['message' => 'Bạn chưa có thẻ nào để ghi giao dịch.'], 422);
        }

        // Phí AI trừ ví ngay sau lượt gọi ⇒ ví không đủ thì chặn TRƯỚC khi gọi (không tốn lượt).
        if (! $this->usage->canAfford($userId, count($request->uploads()))) {
            return response()->json(['message' => $this->insufficientMessage(count($request->uploads()))], 402);
        }

        if (! $this->daily->takeQuota($userId, $today)) {
            return response()->json([
                'message' => 'Bạn đã dùng hết lượt nhập bằng AI hôm nay. Vui lòng nhập tay hoặc thử lại ngày mai.',
            ], 429);
        }

        $categories = $this->categories->selectableFor($userId)
            ->mapWithKeys(fn (Category $c): array => [(int) $c->id => (string) $c->name])
            ->all();

        try {
            $result = $this->extractor->extract(
                $request->kind(),
                $request->media(),
                $cards,
                $categories,
                $today,
                $this->keywords->rules($userId),
            );
        } catch (GeminiException $e) {
            return response()->json(['message' => $e->getMessage()], $e->getCode() ?: 502);
        }

        // Chốt chi phí lượt này và trừ ví ngay (đã tốn tiền dù AI không ra dòng nào).
        $this->usage->record($userId, $request->kind(), $result['usage'], count($result['rows']), GeminiUsageRecorder::FEATURE_CARD);

        return response()->json([
            'data' => $result['rows'],
            'warnings' => $result['warnings'],
            // Phí AI hôm nay sau lượt này — client dùng để quyết định có cảnh báo ở lượt sau.
            'daily' => $this->daily->state($userId),
        ]);
    }

    /**
     * POST /thetindung/api/giao-dich/ai-xac-nhan-chi-phi
     *
     * Người dùng chọn "Tiếp tục" ở cảnh báo phí AI trong ngày ⇒ không hỏi lại hôm nay.
     */
    public function acknowledgeCost(Request $request): JsonResponse
    {
        $this->daily->acknowledge((int) $request->user()->id);

        return response()->json(['acknowledged' => true]);
    }

    private function insufficientMessage(int $files): string
    {
        return 'Số dư ví không đủ để dùng AI (cần tối thiểu '
            .number_format($this->usage->requiredBalance($files), 0, ',', '.')
            .'đ). Vui lòng nhập tay.';
    }

    /**
     * Nhãn thẻ đưa cho AI: tên thẻ; hai thẻ trùng tên thì thêm 4 số cuối để
     * phân biệt (vẫn trùng ⇒ extractor bỏ qua, người dùng chọn lại).
     *
     * @return array<int, string>
     */
    private function cardLabels(int $userId): array
    {
        $usable = $this->cards->listFor($userId)->filter(fn (UserCard $card): bool => $card->isUsable());

        $counts = $usable->countBy(fn (UserCard $card): string => $card->name ?: 'Thẻ tín dụng');

        return $usable->mapWithKeys(function (UserCard $card) use ($counts): array {
            $name = $card->name ?: 'Thẻ tín dụng';
            $label = ($counts[$name] ?? 0) > 1 && $card->card_number_last4
                ? $name.' ••••'.$card->card_number_last4
                : $name;

            return [(int) $card->id => $label];
        })->all();
    }
}
