<?php

namespace App\Http\Controllers;

use App\Models\LinkRequest;
use App\Models\SocialReel;
use App\Services\Social\ReelCommentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Nút "Comment lên Reels" trên thẻ kết quả tạo link hoàn tiền. */
class SocialReelCommentController extends Controller
{
    public function store(Request $request, LinkRequest $linkRequest, ReelCommentService $service): JsonResponse
    {
        abort_unless($service->enabled(), 404);
        abort_unless((int) $linkRequest->user_id === (int) $request->user()->id, 404);

        $validated = $request->validate([
            'platform' => ['required', Rule::in(array_keys(SocialReel::PLATFORMS))],
        ]);

        $result = $service->commentForLink($linkRequest, $validated['platform']);

        return response()->json($result, $result['ok'] ? 200 : 422);
    }
}
