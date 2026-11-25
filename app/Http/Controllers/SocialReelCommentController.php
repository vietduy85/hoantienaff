<?php

namespace App\Http\Controllers;

use App\Models\LinkRequest;
use App\Models\SocialReel;
use App\Services\Social\ReelCommentService;
use App\Services\Social\ReelRefundEstimator;
use App\Services\UiVersionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Nút "Comment lên Reels" trên thẻ kết quả tạo link hoàn tiền. */
class SocialReelCommentController extends Controller
{
    /** Chọn sẵn Reels (chỉ đọc) để mở ngay khi bấm; việc comment gọi riêng bằng store(). */
    public function preview(Request $request, LinkRequest $linkRequest, ReelCommentService $service, ReelRefundEstimator $estimator, UiVersionService $ui): JsonResponse
    {
        abort_unless($service->enabled(), 404);
        abort_unless((int) $linkRequest->user_id === (int) $request->user()->id, 404);

        $validated = $request->validate([
            'platform' => ['required', Rule::in(array_keys(SocialReel::PLATFORMS))],
        ]);

        // Ước tính tiền hoàn theo hệ số khuyến mãi của nền tảng, của đúng Affiliate ID mà link mang
        // (chỉ hiển thị, độc lập với việc có Reels hay không).
        $accountId = app(\App\Services\Social\ReelAccounts::class)->idForLink($linkRequest, $validated['platform']);
        $estimate = $estimator->forLink(
            $linkRequest,
            $ui->reelMultipliers($accountId)[$validated['platform']] ?? null,
            $ui->reelMaxRates($accountId)[$validated['platform']] ?? \App\Services\Social\ReelRefundEstimator::DEFAULT_MAX_RATE,
        );

        return response()->json($service->previewForLink($linkRequest, $validated['platform']) + ['estimate' => $estimate]);
    }

    public function store(Request $request, LinkRequest $linkRequest, ReelCommentService $service): JsonResponse
    {
        abort_unless($service->enabled(), 404);
        abort_unless((int) $linkRequest->user_id === (int) $request->user()->id, 404);

        $validated = $request->validate([
            'platform' => ['required', Rule::in(array_keys(SocialReel::PLATFORMS))],
            'reel_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $result = $service->commentForLink($linkRequest, $validated['platform'], isset($validated['reel_id']) ? (int) $validated['reel_id'] : null);

        return response()->json($result, $result['ok'] ? 200 : 422);
    }
}
