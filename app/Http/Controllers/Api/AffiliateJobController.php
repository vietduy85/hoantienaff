<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LinkRequest;
use App\Models\Setting;
use App\Services\AffiliateCacheService;
use App\Services\ShopeeFood\ShopeeFoodPreviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

class AffiliateJobController extends Controller
{
    public function __construct(
        private readonly AffiliateCacheService $cacheService,
        private readonly ShopeeFoodPreviewService $shopeeFoodPreview,
    ) {}

    public function jobs(Request $request): JsonResponse
    {
        // KHÔNG log token (bí mật) và KHÔNG log mỗi lượt gọi: extension hỏi ~1 lần/giây
        // nên dòng log "[ENTER jobs]" cũ ghi ~83.000 dòng/ngày kèm token nguyên văn.
        $token = $request->query('token');
        $expected = config('services.affiliate_extension.token');
        if ($token !== $expected) {
            if (app()->isLocal()) {
                Log::debug('[ENTER jobs] UNAUTHORIZED ip='.$request->ip().' ua='.substr($request->userAgent() ?? 'unknown', 0, 80));
            }

            return response()->json(['error' => 'Unauthorized'], 401);
        }

        if (! Setting::extensionShortlinkEnabled()) {
            return response()->json(['jobs' => []]);
        }

        $jobs = LinkRequest::select('link_requests.id', 'link_requests.original_url', 'users.username')
            ->where('link_requests.status', 'pending')
            ->join('users', 'link_requests.user_id', '=', 'users.id')
            ->orderBy('link_requests.id')
            ->limit(5)
            ->get();

        if ($jobs->isNotEmpty()) {
            LinkRequest::whereIn('id', $jobs->pluck('id'))
                ->update(['status' => 'processing']);
        }

        // Chỉ log khi THỰC SỰ giao việc (tránh một dòng log mỗi giây khi không có job).
        if (app()->isLocal() && $jobs->isNotEmpty()) {
            Log::debug('[RETURN jobs] count='.$jobs->count().' ids='.$jobs->pluck('id')->implode(','));
        }

        return response()->json(['jobs' => $jobs]);
    }

    public function result(Request $request): JsonResponse
    {
        $token = $request->query('token');
        if ($token !== config('services.affiliate_extension.token')) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        $results = $request->input('results', []);

        if (empty($results)) {
            return response()->json(['ok' => false, 'error' => 'Empty results'], 400);
        }

        foreach ($results as $item) {
            if (! isset($item['id'])) {
                continue;
            }
            $lr = LinkRequest::find($item['id']);
            if (! $lr) {
                continue;
            }

            $lr->update([
                'affiliate_url' => $item['affiliate_url'] ?? '',
                'status' => $item['status'] ?? 'completed',
            ]);

            if ($lr->item_id && ! empty($item['affiliate_url'])) {
                $this->cacheService->updateAffiliateUrl($lr->item_id, $item['affiliate_url']);
            }

            try {
                $this->shopeeFoodPreview->enrichFromAffiliateUrl($lr, $item['affiliate_url'] ?? null);
            } catch (Throwable $e) {
                Log::warning('[AffiliateJob] ShopeeFood enrichment failed', [
                    'link_request_id' => $lr->id,
                    'affiliate_url' => $item['affiliate_url'] ?? null,
                    'error' => substr($e->getMessage(), 0, 120),
                ]);
            }
        }

        return response()->json(['ok' => true, 'updated' => count($results)]);
    }
}
