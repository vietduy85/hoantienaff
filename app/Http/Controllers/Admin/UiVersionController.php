<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\SocialReel;
use App\Services\Social\MetaGraphClient;
use App\Services\Social\ReelCommentService;
use App\Services\UiVersionService;
use App\Support\StalePages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Trang Admin "Giao diện": chọn phiên bản giao diện trang chủ/menu (1 = hiện tại, 2 = mới)
 * và bật/tắt hàng Facebook/Instagram (link Reels) ở giao diện 2. Chỉ lưu bảng `settings`.
 */
class UiVersionController extends Controller
{
    public function index(UiVersionService $ui, ReelCommentService $reels, MetaGraphClient $meta, StalePages $stalePages): View
    {
        return view('admin.ui-version.index', [
            'stalePages' => $stalePages->recent(),
            'mode' => $ui->mode(),
            'showFacebook' => $ui->flag(Setting::UI_V2_SHOW_FACEBOOK),
            'showInstagram' => $ui->flag(Setting::UI_V2_SHOW_INSTAGRAM),
            'reelsEnabled' => $reels->enabled(),
            'reelStatus' => collect(SocialReel::PLATFORMS)->map(fn ($label, $p) => [
                'label' => $label,
                'configured' => $meta->configured($p),
                // Reels của Affiliate ID đang chạy Reels.
                'usable' => app(\App\Services\Social\ReelAccounts::class)->reels()->usable()->where('platform', $p)->count(),
            ]),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'mode' => ['required', Rule::in(UiVersionService::MODES)],
            'show_facebook' => ['nullable', 'boolean'],
            'show_instagram' => ['nullable', 'boolean'],
        ]);

        Setting::set(Setting::UI_HOME_VERSION, $validated['mode']);
        Setting::set(Setting::UI_V2_SHOW_FACEBOOK, $request->boolean('show_facebook') ? 'true' : 'false');
        Setting::set(Setting::UI_V2_SHOW_INSTAGRAM, $request->boolean('show_instagram') ? 'true' : 'false');

        return redirect()->route('admin.ui-version.index')->with('success', 'Đã lưu cấu hình giao diện.');
    }
}
