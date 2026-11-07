<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SocialReel;
use App\Models\Setting;
use App\Models\SocialReelComment;
use App\Rules\HttpUrl;
use App\Services\Social\MetaConfig;
use App\Services\Social\MetaGraphClient;
use App\Services\Social\MetaTokenExchanger;
use App\Services\Social\ReelCommentService;
use App\Services\UiVersionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Kho Reels: admin nhập tay link Reels của Page Facebook / Instagram Professional HoanTien.
 * Mỗi Reels phải xác minh qua Meta API (thuộc tài khoản đã kết nối) trước khi được dùng.
 */
class SocialReelController extends Controller
{
    /** Số link tối đa mỗi lần nhập hàng loạt (mỗi link gọi Meta API một lần để xác minh). */
    public const BULK_MAX = 30;

    private const SCAN_SESSION_KEY = 'reel_scan';

    public function index(MetaGraphClient $meta, MetaConfig $config): View
    {
        return view('admin.social-reels.index', [
            'reels' => SocialReel::query()->orderByDesc('id')->get(),
            'comments' => SocialReelComment::query()->with(['reel', 'user'])->latest('id')->limit(50)->get(),
            'enabled' => $config->enabled(),
            'multipliers' => [
                SocialReel::FACEBOOK => (string) Setting::get(Setting::REEL_MULTIPLIER_FACEBOOK, ''),
                SocialReel::INSTAGRAM => (string) Setting::get(Setting::REEL_MULTIPLIER_INSTAGRAM, ''),
            ],
            'config' => $config,
            'canEditApi' => (bool) auth()->user()?->hasRole('Admin'),
            'scan' => session(self::SCAN_SESSION_KEY),
            'configured' => [
                SocialReel::FACEBOOK => $meta->configured(SocialReel::FACEBOOK),
                SocialReel::INSTAGRAM => $meta->configured(SocialReel::INSTAGRAM),
            ],
        ]);
    }

    /** Hàng chờ comment: link user bấm "Mua ngay" qua Reels, gộp theo Reels để admin dán 1 lần bằng Page. */
    public function queue(ReelCommentService $service): View
    {
        return view('admin.social-reels.queue', [
            'batches' => $service->queueBatches(),
            'stats' => $service->queueStats(),
        ]);
    }

    /** Số link đang chờ, cho cảnh báo trên màn hình admin (gọi định kỳ). */
    public function queueStatus(ReelCommentService $service): JsonResponse
    {
        return response()->json($service->queueStats());
    }

    public function markPosted(Request $request, ReelCommentService $service): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:'.ReelCommentService::QUEUE_BATCH_SIZE],
            'ids.*' => ['integer', 'min:1'],
        ]);

        $count = $service->markPosted(array_map('intval', $validated['ids']));

        return redirect()->route('admin.social-reels.queue')->with(
            $count > 0 ? 'success' : 'error',
            $count > 0 ? "Đã đánh dấu đã đăng $count link." : 'Các link này đã được đánh dấu trước đó.',
        );
    }

    /** Lưu hệ số khuyến mãi (gấp X lần tỉ lệ Shopee) để giao diện 2 tính số tiền hoàn ước tính. Để trống = chưa có khuyến mãi. */
    public function updatePromo(Request $request): RedirectResponse
    {
        $rules = ['nullable', 'string', 'regex:/^\d{1,2}([.,]\d{1,2})?$/'];
        $validated = $request->validate([
            'multiplier_facebook' => $rules,
            'multiplier_instagram' => $rules,
        ], [
            'multiplier_facebook.regex' => 'Hệ số Facebook không hợp lệ (VD 1,2).',
            'multiplier_instagram.regex' => 'Hệ số Instagram không hợp lệ (VD 1,2).',
        ]);

        foreach ([
            Setting::REEL_MULTIPLIER_FACEBOOK => 'multiplier_facebook',
            Setting::REEL_MULTIPLIER_INSTAGRAM => 'multiplier_instagram',
        ] as $key => $field) {
            $value = str_replace(',', '.', trim((string) ($validated[$field] ?? '')));
            Setting::set($key, (float) $value > 0 ? $value : '');
        }

        return redirect()->route('admin.social-reels.index')->with('success', 'Đã lưu khuyến mãi Facebook/Instagram.');
    }

    /** Lưu API Facebook / Instagram (chỉ Admin; token mã hoá, để trống = giữ nguyên). */
    public function updateSettings(Request $request, MetaConfig $config): RedirectResponse
    {
        $validated = $request->validate([
            'enabled' => ['required', 'in:0,1'],
            'page_id' => ['nullable', 'string', 'max:64', 'regex:/^\d*$/'],
            'page_token' => ['nullable', 'string', 'max:1000'],
            'ig_user_id' => ['nullable', 'string', 'max:64', 'regex:/^\d*$/'],
            'ig_token' => ['nullable', 'string', 'max:1000'],
            'clear_page_token' => ['nullable', 'in:0,1'],
            'clear_ig_token' => ['nullable', 'in:0,1'],
        ], [
            'page_id.regex' => 'Page ID chỉ gồm chữ số.',
            'ig_user_id.regex' => 'Instagram User ID chỉ gồm chữ số.',
        ]);

        $config->save([
            'enabled' => $validated['enabled'] === '1',
            'page_id' => $validated['page_id'] ?? '',
            'ig_user_id' => $validated['ig_user_id'] ?? '',
            'page_token' => $validated['page_token'] ?? null,
            'ig_token' => $validated['ig_token'] ?? null,
            'clear_page_token' => ($validated['clear_page_token'] ?? '0') === '1',
            'clear_ig_token' => ($validated['clear_ig_token'] ?? '0') === '1',
        ]);

        // Đổi tài khoản thì kết quả quét cũ và thông tin "kết nối nhanh" không còn đúng.
        session()->forget(self::SCAN_SESSION_KEY);
        if (filled($validated['page_token'] ?? null) || ($validated['clear_page_token'] ?? '0') === '1') {
            $config->recordTokenInfo(null);
        }

        return redirect()->route('admin.social-reels.index')->with('success', 'Đã lưu cấu hình API. Bấm "Quét Reels" để kiểm tra kết nối.');
    }

    /**
     * Kết nối nhanh: nhập token ngắn hạn (+ App ID/Secret lần đầu), hệ thống tự đổi sang token dài hạn,
     * lấy token Page không hết hạn và lưu lại. Chỉ Admin.
     */
    public function connect(Request $request, MetaConfig $config, MetaTokenExchanger $exchanger): RedirectResponse
    {
        $validated = $request->validate([
            'app_id' => ['nullable', 'string', 'max:64', 'regex:/^\d+$/'],
            'app_secret' => ['nullable', 'string', 'max:128'],
            'short_token' => ['required', 'string', 'max:1000'],
            'page_id' => ['nullable', 'string', 'max:64', 'regex:/^\d+$/'],
        ], [
            'app_id.regex' => 'App ID chỉ gồm chữ số.',
            'page_id.regex' => 'Page ID chỉ gồm chữ số.',
            'short_token.required' => 'Chưa nhập token ngắn hạn.',
        ], ['short_token' => 'token ngắn hạn']);

        $config->save([
            'app_id' => $validated['app_id'] ?? $config->appId(),
            'app_secret' => $validated['app_secret'] ?? null,
        ]);

        $result = $exchanger->connect($validated['short_token'], $validated['page_id'] ?? null);

        if ($result['ok']) {
            session()->forget(self::SCAN_SESSION_KEY);
        }

        return redirect()->route('admin.social-reels.index')->with($result['ok'] ? 'success' : 'error', $result['message']);
    }

    /** Quét Reels của Page/IG đã kết nối; chỉ giữ lại Reels CHƯA có trong kho. */
    public function scan(MetaGraphClient $meta): RedirectResponse
    {
        $known = SocialReel::query()->get(['platform', 'media_id', 'permalink']);
        $knownIds = $known->map(fn ($r) => $r->platform.':'.$r->media_id)->filter()->flip();
        $knownLinks = $known->pluck('permalink')->flip();

        $result = ['new' => [], 'skipped' => 0, 'errors' => [], 'scanned' => [], 'at' => now()->format('d/m H:i')];

        foreach (array_keys(SocialReel::PLATFORMS) as $platform) {
            if (! $meta->configured($platform)) {
                continue;
            }

            $list = $meta->listReels($platform);
            $result['scanned'][$platform] = count($list['items']);

            if (! $list['ok']) {
                $result['errors'][$platform] = $list['error'];
            }

            foreach ($list['items'] as $item) {
                if (isset($knownIds[$platform.':'.$item['media_id']]) || isset($knownLinks[$item['permalink']])) {
                    $result['skipped']++;

                    continue;
                }

                $result['new'][$platform.':'.$item['media_id']] = $item + ['platform' => $platform];
            }
        }

        if ($result['scanned'] === [] && $result['errors'] === []) {
            return redirect()->route('admin.social-reels.index')->with('error', 'Chưa cấu hình API Facebook/Instagram nên chưa quét được.');
        }

        session()->put(self::SCAN_SESSION_KEY, $result);

        return redirect()->route('admin.social-reels.index');
    }

    /** Nhập các Reels mới đã chọn từ kết quả quét gần nhất. */
    public function importScan(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:200'],
            'ids.*' => ['string', 'max:100'],
            'keywords' => ['nullable', 'string', 'max:500'],
        ], ['ids.required' => 'Chưa chọn Reels nào để nhập.']);

        $scan = session(self::SCAN_SESSION_KEY);
        if (! is_array($scan)) {
            return redirect()->route('admin.social-reels.index')->with('error', 'Kết quả quét đã hết hạn, hãy quét lại.');
        }

        $added = 0;
        $skipped = 0;

        foreach (array_unique($validated['ids']) as $id) {
            $item = $scan['new'][$id] ?? null;
            $exists = $item !== null && SocialReel::query()
                ->where(fn ($q) => $q->where('platform', $item['platform'])->where('media_id', $item['media_id'])
                    ->orWhere('permalink', $item['permalink']))
                ->exists();

            if ($item === null || $exists) {
                $skipped++;

                continue;
            }

            // Reels lấy từ chính Page/IG đã kết nối nên đánh dấu đã xác minh.
            SocialReel::create([
                'platform' => $item['platform'],
                'media_id' => $item['media_id'],
                'permalink' => mb_substr($item['permalink'], 0, 500),
                'title' => $item['title'],
                'keywords' => filled($validated['keywords'] ?? null) ? $validated['keywords'] : null,
                'is_active' => true,
                'verified_at' => now(),
                'created_by' => $request->user()->id,
            ]);
            $added++;
        }

        session()->forget(self::SCAN_SESSION_KEY);

        return redirect()->route('admin.social-reels.index')
            ->with('success', "Đã nhập $added Reels mới".($skipped ? ", bỏ qua $skipped (đã có)." : '.'));
    }

    /** Comment thử lên một Reels trong kho (đăng thật, công khai). Chỉ Admin. */
    public function testComment(Request $request, SocialReel $reel, ReelCommentService $service): RedirectResponse
    {
        $validated = $request->validate([
            'link' => ['required', 'string', 'max:2048', new HttpUrl],
            'product_name' => ['nullable', 'string', 'max:200'],
        ], [], ['link' => 'link hoàn tiền']);

        $result = $service->postTest($reel, $validated['link'], $validated['product_name'] ?? null, $request->user()->id);

        return redirect()->route('admin.social-reels.index')->with(
            $result['ok'] ? 'success' : 'error',
            $result['ok']
                ? $result['message'].' Mã comment: '.$result['comment_id']
                : 'Comment thử thất bại: '.$result['message'],
        );
    }

    public function store(Request $request, MetaGraphClient $meta): RedirectResponse
    {
        $validated = $request->validate([
            'platform' => ['required', Rule::in(array_keys(SocialReel::PLATFORMS))],
            'permalink' => ['required', 'string', 'max:500', new HttpUrl],
            'media_id' => [
                'nullable', 'string', 'max:64', 'regex:/^[0-9_]+$/',
                Rule::unique('social_reels', 'media_id')->where('platform', (string) $request->input('platform')),
            ],
            'title' => ['nullable', 'string', 'max:150'],
            'keywords' => ['nullable', 'string', 'max:500'],
        ], [], [
            'permalink' => 'link Reels',
            'media_id' => 'Media ID',
            'keywords' => 'từ khoá',
        ]);

        $reel = SocialReel::create($validated + [
            'is_active' => true,
            'created_by' => $request->user()->id,
        ]);

        return $this->runVerify($reel, $meta, 'Đã thêm Reels.');
    }

    /**
     * Nhập nhiều Reels một lần: mỗi dòng `link` hoặc `link | từ khoá`. Nền tảng nhận theo tên miền.
     * Dòng lỗi / trùng được bỏ qua và liệt kê lại cho admin, không chặn các dòng khác.
     */
    public function bulkStore(Request $request, MetaGraphClient $meta): RedirectResponse
    {
        $validated = $request->validate([
            'links' => ['required', 'string', 'max:20000'],
            'keywords' => ['nullable', 'string', 'max:500'],
        ], [], [
            'links' => 'danh sách link',
            'keywords' => 'từ khoá chung',
        ]);

        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/', $validated['links']))));

        if (count($lines) > self::BULK_MAX) {
            return back()->withInput()->withErrors(['links' => 'Mỗi lần nhập tối đa '.self::BULK_MAX.' link.']);
        }

        $report = [];
        $seen = [];

        foreach ($lines as $line) {
            [$url, $keywords] = array_pad(array_map('trim', explode('|', $line, 2)), 2, '');
            $keywords = mb_substr($keywords !== '' ? $keywords : (string) ($validated['keywords'] ?? ''), 0, 500);
            $platform = self::platformOf($url);

            $error = match (true) {
                $platform === null => 'Không phải link Facebook/Instagram hợp lệ.',
                mb_strlen($url) > 500 => 'Link quá dài.',
                isset($seen[$url]) => 'Trùng dòng phía trên.',
                SocialReel::query()->where('permalink', $url)->exists() => 'Đã có trong kho.',
                default => null,
            };
            $seen[$url] = true;

            if ($error !== null) {
                $report[] = ['url' => $url, 'status' => 'skipped', 'message' => $error];

                continue;
            }

            $reel = SocialReel::create([
                'platform' => $platform,
                'permalink' => $url,
                'keywords' => $keywords !== '' ? $keywords : null,
                'is_active' => true,
                'created_by' => $request->user()->id,
            ]);

            $verifyError = $this->verifyReel($reel, $meta);
            $report[] = $verifyError === null
                ? ['url' => $url, 'status' => 'verified', 'message' => 'Đã thêm, đã xác minh.']
                : ['url' => $url, 'status' => 'unverified', 'message' => 'Đã thêm, chưa xác minh: '.$verifyError];
        }

        $counts = array_count_values(array_column($report, 'status'));

        return redirect()->route('admin.social-reels.index')
            ->with('success', sprintf(
                'Nhập %d link: %d đã xác minh, %d chưa xác minh, %d bỏ qua.',
                count($report), $counts['verified'] ?? 0, $counts['unverified'] ?? 0, $counts['skipped'] ?? 0,
            ))
            ->with('bulk_report', $report);
    }

    public function verify(SocialReel $reel, MetaGraphClient $meta): RedirectResponse
    {
        return $this->runVerify($reel, $meta, 'Đã kiểm tra lại Reels.');
    }

    public static function platformOf(string $url): ?string
    {
        if (! filter_var($url, FILTER_VALIDATE_URL) || ! preg_match('#^https?://#i', $url)) {
            return null;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return match (true) {
            $host === 'fb.watch' || $host === 'facebook.com' || str_ends_with($host, '.facebook.com') => SocialReel::FACEBOOK,
            $host === 'instagram.com' || str_ends_with($host, '.instagram.com') => SocialReel::INSTAGRAM,
            default => null,
        };
    }

    public function toggle(SocialReel $reel): RedirectResponse
    {
        $reel->update(['is_active' => ! $reel->is_active]);

        return redirect()->back()->with('success', $reel->is_active ? 'Đã bật Reels.' : 'Đã tạm dừng Reels.');
    }

    public function destroy(SocialReel $reel): RedirectResponse
    {
        $reel->delete();

        return redirect()->route('admin.social-reels.index')->with('success', 'Đã xoá Reels.');
    }

    private function runVerify(SocialReel $reel, MetaGraphClient $meta, string $done): RedirectResponse
    {
        $error = $this->verifyReel($reel, $meta);

        if ($error === null) {
            return redirect()->route('admin.social-reels.index')->with('success', $done.' Đã xác minh, sẵn sàng sử dụng.');
        }

        return redirect()->route('admin.social-reels.index')
            ->with('error', $done.' Chưa xác minh được: '.$error);
    }

    /** Xác minh qua Meta API và lưu kết quả vào Reels. Trả null nếu thành công, ngược lại là lý do lỗi. */
    private function verifyReel(SocialReel $reel, MetaGraphClient $meta): ?string
    {
        $check = $meta->verify($reel->platform, $reel->permalink, $reel->media_id);

        $duplicate = $check['ok'] && SocialReel::query()
            ->where('platform', $reel->platform)
            ->where('media_id', $check['media_id'])
            ->whereKeyNot($reel->id)
            ->exists();

        if ($check['ok'] && ! $duplicate) {
            $reel->update(['media_id' => $check['media_id'], 'verified_at' => now(), 'verify_error' => null]);

            return null;
        }

        $reel->update([
            'verified_at' => null,
            'verify_error' => $duplicate ? 'Reels này đã có trong kho.' : $check['error'],
        ]);

        return $reel->verify_error;
    }
}
