<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AffiliateDetectRule;
use App\Models\Setting;
use App\Services\AccessTrade\AccessTradeConfig;
use App\Services\AddLiveTag\ShopeeLinkClient;
use App\Services\Affiliate\AffiliateSubId;
use App\Services\Url\CodeDetectRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AffiliateConfigController extends Controller
{
    public function __construct(
        private readonly CodeDetectRules $codeDetectRules,
        private readonly AccessTradeConfig $accessTradeConfig,
    ) {}

    public function index(): View
    {
        $settings = [
            'extension_enabled' => Setting::extensionShortlinkEnabled() ? 'true' : 'false',
            'dashboard_strategy' => Setting::get('affiliate.dashboard.strategy', 'direct'),
            'admin_strategy' => Setting::get('affiliate.admin.strategy', 'extension'),
            'affiliate_id' => Setting::get('affiliate.direct.shopee_affiliate_id', ''),
            'resolve' => Setting::get('affiliate.direct.resolve_shortlink', 'true'),
            'shopee_link_source' => ShopeeLinkClient::source(),
            'addlivetag_key_set' => filled(config('services.addlivetag.api_key')),
        ];

        $providers = $this->buildProviders($settings);

        // Thiết lập có thể sửa ngay trên thẻ nền tảng.
        $codePlatforms = app(AffiliateSubId::class)->enabledPlatforms();
        foreach ($providers as &$provider) {
            $provider['subid_supported'] = in_array($provider['key'], AffiliateSubId::PLATFORMS, true);
            $provider['subid_mode'] = in_array($provider['key'], $codePlatforms, true) ? 'code' : 'username';
        }
        unset($provider);

        $shopeeMethod = $settings['extension_enabled'] === 'true' && $settings['dashboard_strategy'] === 'extension'
            ? 'extension'
            : ($settings['shopee_link_source'] === ShopeeLinkClient::SOURCE_API ? 'addlivetag' : 'direct');
        $shopeeChoices = [
            'current' => $shopeeMethod,
            'extension_enabled' => $settings['extension_enabled'] === 'true',
            'addlivetag_key_set' => $settings['addlivetag_key_set'],
        ];

        $dbRules = AffiliateDetectRule::query()
            ->orderBy('priority')
            ->orderBy('id')
            ->get();

        $campaignSnapshot = json_decode((string) Setting::get('accesstrade.campaigns_snapshot', '[]'), true);

        $accessTrade = [
            'enabled' => $this->accessTradeConfig->enabled(),
            'has_token' => $this->accessTradeConfig->hasToken(),
            'masked_token' => $this->accessTradeConfig->maskedToken(),
            'base_url' => $this->accessTradeConfig->baseUrl(),
            'last_check_at' => $this->accessTradeConfig->lastCheckAt(),
            'last_check_ok' => $this->accessTradeConfig->lastCheckOk(),
            'last_check_message' => $this->accessTradeConfig->lastCheckMessage(),
            'campaigns' => is_array($campaignSnapshot) ? $campaignSnapshot : [],
        ];

        return view('admin.affiliate-config.index', compact('settings', 'providers', 'dbRules', 'accessTrade', 'shopeeChoices'));
    }

    /**
     * Read-only trạng thái nhà cung cấp / phương thức tạo link cho tab
     * "Connect Partner AFF". CHỈ trả về nhãn trạng thái + boolean cấu hình,
     * KHÔNG trả về giá trị API key/secret/cookie. Không đọc/ghi gì ngoài
     * settings hiện có và config services (chỉ kiểm tra có/không).
     *
     * @param  array<string, string>  $settings
     * @return array<int, array<string, mixed>>
     */
    private function buildProviders(array $settings): array
    {
        $extensionEnabled = $settings['extension_enabled'] === 'true';
        $shopeeViaApi = $settings['shopee_link_source'] === ShopeeLinkClient::SOURCE_API && $settings['addlivetag_key_set'];
        $shopeeMethod = $extensionEnabled && $settings['dashboard_strategy'] === 'extension'
            ? 'Extension Worker'
            : ($shopeeViaApi ? 'API AddLiveTag' : 'Direct Link');

        $shopeeAffiliateIdSet = trim((string) $settings['affiliate_id']) !== '';
        $shopeeReady = $shopeeMethod === 'Extension Worker' || $shopeeAffiliateIdSet;

        $riohubReady = filled(config('services.riohub.base_url'))
            && filled(config('services.riohub.api_key'));

        $lazadaReady = filled(config('services.lazada.app_key'))
            && filled(config('services.lazada.user_token'));

        $shopeeFoodReady = filled(config('services.shopeefood.cookie'))
            || filled(config('services.shopeefood.base_url'));

        $detectRules = $this->codeDetectRules->all();

        $accessTradeReady = $this->accessTradeConfig->enabled() && $this->accessTradeConfig->hasToken();

        return [
            [
                'key' => 'shopee',
                'detect' => $detectRules['shopee'],
                'name' => 'Shopee',
                'method' => $shopeeMethod,
                'status' => $shopeeReady ? 'configured' : 'incomplete',
                'status_label' => $shopeeReady ? 'Đã cấu hình' : 'Thiếu cấu hình',
                'methods' => [
                    ['label' => 'Direct Link', 'state' => $shopeeMethod === 'Direct Link' ? 'active' : 'available'],
                    ['label' => 'API AddLiveTag', 'state' => $shopeeMethod === 'API AddLiveTag' ? 'active' : 'available'],
                    ['label' => 'Extension Worker', 'state' => $shopeeMethod === 'Extension Worker' ? 'active' : 'available'],
                    ['label' => 'AccessTrade API', 'state' => 'not_implemented'],
                ],
            ],
            [
                'key' => 'tiktok',
                'detect' => $detectRules['tiktok'],
                'name' => 'TikTok Shop',
                'method' => 'Direct Link (RioHub API)',
                'status' => $riohubReady ? 'configured' : 'incomplete',
                'status_label' => $riohubReady ? 'Đã cấu hình' : 'Thiếu cấu hình',
                'methods' => [
                    ['label' => 'Direct Link (RioHub API)', 'state' => 'active'],
                    ['label' => 'AccessTrade API', 'state' => 'not_implemented'],
                ],
            ],
            [
                'key' => 'lazada',
                'detect' => $detectRules['lazada'],
                'name' => 'Lazada',
                'method' => 'Direct Link (Lazada API)',
                'status' => $lazadaReady ? 'configured' : 'incomplete',
                'status_label' => $lazadaReady ? 'Đã cấu hình' : 'Thiếu cấu hình',
                'methods' => [
                    ['label' => 'Direct Link (Lazada API)', 'state' => 'active'],
                    ['label' => 'AccessTrade API', 'state' => 'not_implemented'],
                ],
            ],
            [
                'key' => 'shopeefood',
                'detect' => $detectRules['shopeefood'],
                'name' => 'ShopeeFood',
                'method' => 'ShopeeFood Deep Link',
                'status' => $shopeeFoodReady ? 'configured' : 'incomplete',
                'status_label' => $shopeeFoodReady ? 'Đã cấu hình' : 'Thiếu cấu hình',
                'methods' => [
                    ['label' => 'ShopeeFood Deep Link', 'state' => 'active'],
                    ['label' => 'AccessTrade API', 'state' => 'not_implemented'],
                ],
            ],
            [
                'key' => 'accesstrade',
                'detect' => $detectRules['accesstrade'],
                'name' => 'AccessTrade',
                'method' => $accessTradeReady ? 'AccessTrade API' : '—',
                'status' => $accessTradeReady ? 'configured' : 'not_configured',
                'status_label' => $accessTradeReady ? 'Đã kết nối' : 'Chưa kết nối',
                'methods' => [
                    ['label' => 'AccessTrade API', 'state' => $accessTradeReady ? 'active' : 'not_implemented'],
                ],
            ],
        ];
    }

    /**
     * Lưu thiết lập tạo link của MỘT nền tảng ngay trên thẻ nền tảng (tab Connect Partner AFF):
     *  - Shopee: chọn phương thức tạo link (Direct / API AddLiveTag / Extension Worker).
     *  - Shopee, TikTok, Lazada, ShopeeFood: SubID dùng username (như cũ) hay mã ẩn.
     * Tác động chỉ tới link TẠO MỚI; đơn đối soát luôn nhận cả mã lẫn username cũ.
     */
    public function updateProvider(Request $request, string $platform): RedirectResponse
    {
        abort_unless(in_array($platform, AffiliateSubId::PLATFORMS, true), 404);

        $rules = ['subid_mode' => 'required|in:username,code'];
        if ($platform === 'shopee') {
            $rules['method'] = 'required|in:direct,addlivetag,extension';
        }
        $validated = $request->validate($rules);

        $back = redirect()->route('admin.affiliate-config.index', ['tab' => 'partner']);

        if ($platform === 'shopee') {
            if ($validated['method'] === 'extension' && ! Setting::extensionShortlinkEnabled()) {
                return $back->with('error', 'Extension Worker đang tắt trong cấu hình hệ thống, hãy bật ở tab Extension trước.');
            }

            if ($validated['method'] === 'addlivetag' && blank(config('services.addlivetag.api_key'))) {
                return $back->with('error', 'Chưa có ADDLIVETAG_API_KEY trong cấu hình nên chưa thể chọn API AddLiveTag.');
            }

            Setting::set('affiliate.dashboard.strategy', $validated['method'] === 'extension' ? 'extension' : 'direct');
            Setting::set(ShopeeLinkClient::SETTING_SOURCE, $validated['method'] === 'addlivetag'
                ? ShopeeLinkClient::SOURCE_API
                : ShopeeLinkClient::SOURCE_SELF);
        }

        $platforms = app(AffiliateSubId::class)->enabledPlatforms();
        $platforms = $validated['subid_mode'] === 'code'
            ? array_values(array_unique([...$platforms, $platform]))
            : array_values(array_diff($platforms, [$platform]));
        Setting::set(AffiliateSubId::SETTING_PLATFORMS, implode(',', $platforms));

        return $back->with('success', 'Đã lưu thiết lập '.ucfirst($platform).'.');
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'extension_enabled' => 'required|in:true,false',
            'dashboard_strategy' => 'required|in:extension,direct',
            'admin_strategy' => 'required|in:extension,direct',
            'affiliate_id' => 'nullable|string|max:100',
            'resolve' => 'required|in:true,false',
            'shopee_link_source' => 'nullable|in:'.ShopeeLinkClient::SOURCE_SELF.','.ShopeeLinkClient::SOURCE_API,
        ]);

        // Chỉ ghi khi form gửi lên (form cũ không có trường này thì giữ nguyên cấu hình hiện tại).
        if (! empty($validated['shopee_link_source'])) {
            Setting::set(ShopeeLinkClient::SETTING_SOURCE, $validated['shopee_link_source']);
        }

        Setting::set(Setting::EXTENSION_SHORTLINK_ENABLED, $validated['extension_enabled']);

        // Extension Worker off: both short-link flows are forced onto Direct Link
        // so stored config matches the effective runtime behaviour.
        $strategy = $validated['extension_enabled'] === 'true'
            ? ['dashboard' => $validated['dashboard_strategy'], 'admin' => $validated['admin_strategy']]
            : ['dashboard' => 'direct', 'admin' => 'direct'];

        Setting::set('affiliate.dashboard.strategy', $strategy['dashboard']);
        Setting::set('affiliate.admin.strategy', $strategy['admin']);
        Setting::set('affiliate.direct.shopee_affiliate_id', $validated['affiliate_id'] ?? '');
        Setting::set('affiliate.direct.resolve_shortlink', $validated['resolve']);

        return redirect()->route('admin.affiliate-config.index')
            ->with('success', 'Đã lưu cấu hình.');
    }
}
