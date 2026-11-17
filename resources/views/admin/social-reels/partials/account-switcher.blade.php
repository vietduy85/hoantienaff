{{-- Affiliate ID đang chạy Reels: Kho Reels, Page + hồ sơ bot, hệ số khuyến mãi, token API lưu riêng theo ID này. --}}
@php
    $reelAccounts = app(\App\Services\Social\ReelAccounts::class);
    $activeAccount = $reelAccounts->active();
    $accountChoices = $reelAccounts->choices();
    $missing = [];
    if ($activeAccount !== null) {
        if (trim((string) $reelAccounts->get(\App\Services\Social\ReelBotService::PAGE_KEY)) === '') {
            $missing[] = 'Page cho bot (Hàng chờ Reels / Cấu hình Bot)';
        }
        if ((float) str_replace(',', '.', (string) $reelAccounts->get(\App\Models\Setting::REEL_MULTIPLIER_FACEBOOK)) <= 0) {
            $missing[] = 'hệ số khuyến mãi Facebook';
        }
        if (! $reelAccounts->reels()->usable()->exists()) {
            $missing[] = 'Reels trong Kho';
        }
    }
@endphp
<div class="bg-indigo-50 border border-indigo-200 rounded-2xl p-4 text-sm space-y-2" data-testid="reel-account">
    <div class="flex flex-wrap items-center gap-2">
        <span class="text-indigo-900">🆔 Affiliate ID đang chạy Reels:</span>
        <b class="text-indigo-900" data-testid="reel-account-active">{{ $activeAccount?->name ?? 'Chưa chọn (link Facebook dùng chung link thường)' }}</b>
        @if (auth()->user()?->hasRole('Admin') && $accountChoices->count() > 0)
            <form method="POST" action="{{ route('admin.social-reels.account') }}" class="flex items-center gap-2 sm:ml-auto"
                  onsubmit="return confirm('Chuyển Reels sang Affiliate ID này? Link Facebook/Instagram tạo từ giờ sẽ mang ID mới.')">
                @csrf
                @method('PUT')
                <select name="account_id" class="rounded-lg border-indigo-200 text-sm py-1">
                    @foreach ($accountChoices as $choice)
                        <option value="{{ $choice->id }}" @selected($choice->id === $activeAccount?->id)>{{ $choice->name }}</option>
                    @endforeach
                </select>
                <button type="submit" class="px-3 py-1 rounded-lg bg-indigo-600 text-white text-sm font-semibold hover:bg-indigo-700">Chuyển</button>
            </form>
        @endif
    </div>
    <p class="text-xs text-indigo-800">Kho Reels, Page + hồ sơ trình duyệt của bot, hệ số khuyến mãi và token API Facebook bên dưới là của ID này. Comment đang chờ vẫn được đăng lên Reels đã chọn lúc user bấm.</p>
    @if ($missing)
        <p class="text-xs text-amber-800" data-testid="reel-account-missing">⚠️ ID này chưa có: {{ implode(', ', $missing) }}.</p>
    @endif
</div>
