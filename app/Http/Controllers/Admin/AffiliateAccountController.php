<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AffiliateAccount;
use App\Models\AffiliateAccountPlatform;
use App\Models\Setting;
use App\Models\User;
use App\Support\ShopeeFoodCookie;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Quản lý Affiliate ID: nhập ID rồi chọn, cho từng kênh (Shopee, ShopeeFood, Facebook Reels,
 * Instagram Reels), kênh đó dùng ID nào; gán ID riêng cho từng người dùng. Chỉ ảnh hưởng việc
 * TẠO LINK; đồng bộ đơn vẫn chạy theo key cấu hình hệ thống.
 *
 * Mọi ID Shopee đều có đủ 4 dòng kênh trong `affiliate_account_platforms`; dòng `is_default`
 * là ID mà kênh đang dùng.
 *
 * TikTok / Lazada / AccessTrade dùng API với tài khoản mặc định riêng nên không nằm ở đây.
 */
class AffiliateAccountController extends Controller
{
    public function index(): View
    {
        $accounts = AffiliateAccount::query()
            ->with('platformLinks')
            ->withCount('users')
            ->whereIn('affiliate_accounts.id', AffiliateAccountPlatform::query()
                ->select('affiliate_account_id')
                ->whereIn('platform', AffiliateAccount::MANAGED))
            ->orderBy('name')
            ->get();

        $channels = [];

        foreach (AffiliateAccount::MANAGED as $key) {
            $channels[$key] = AffiliateAccount::PLATFORMS[$key] + [
                'key' => $key,
                'default' => $accounts->first(fn (AffiliateAccount $a) => $a->is_active && $a->isDefaultFor($key)),
                'fallback' => $this->systemFallback($key),
            ];
        }

        return view('admin.affiliate-accounts.index', compact('accounts', 'channels'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'external_id' => ['required', 'string', 'max:500'],
            'shopee_username' => self::USERNAME_RULES,
            'sync_api_key' => ['nullable', 'string', 'max:500'],
            'sync_cookie' => ['nullable', 'string', 'max:20000'],
        ], ['shopee_username.regex' => self::USERNAME_MESSAGE], $this->attributeNames());

        $externalId = trim($validated['external_id']);
        $this->assertUniqueId($externalId);
        $username = $this->uniqueUsername($validated['shopee_username'] ?? null);

        $syncApiKey = trim((string) ($validated['sync_api_key'] ?? ''));
        $syncCookie = ShopeeFoodCookie::normalize((string) ($validated['sync_cookie'] ?? ''));
        $this->assertUniqueSecret('sync_api_key', $syncApiKey);
        $this->assertUniqueSecret('sync_cookie', $syncCookie);

        // ID mới dùng được cho mọi kênh (chọn ở ô "Kênh đang dùng"), nhưng chưa tự áp dụng cho kênh nào:
        // hành vi tạo link không đổi cho tới khi admin chọn.
        $account = AffiliateAccount::create([
            'platform' => AffiliateAccount::MANAGED[0],
            'name' => trim($validated['name']),
            'external_id' => $externalId,
            'is_active' => true,
        ]);
        if ($this->hasUsernameColumn()) {
            $account->forceFill(['shopee_username' => $username])->save();
        }
        $account->syncPlatforms(AffiliateAccount::MANAGED);
        $this->saveSyncCredentials($account, $syncApiKey, $syncCookie, false, false);

        return $this->back('Đã thêm Affiliate ID "'.trim($validated['name']).'". Chọn ID này ở mục "Kênh đang dùng" để áp dụng.');
    }

    public function update(Request $request, AffiliateAccount $account): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            // Bỏ trống = giữ ID hiện tại.
            'external_id' => ['nullable', 'string', 'max:500'],
            'is_active' => ['required', 'boolean'],
            // Bỏ trống = xoá tên (đơn quay về gắn nhãn theo API key đã lấy đơn).
            'shopee_username' => self::USERNAME_RULES,
            // Bỏ trống = giữ nguyên; thông tin này không bao giờ được đổ lại vào form.
            'sync_api_key' => ['nullable', 'string', 'max:500'],
            'sync_cookie' => ['nullable', 'string', 'max:20000'],
            'clear_sync_api_key' => ['nullable', 'boolean'],
            'clear_sync_cookie' => ['nullable', 'boolean'],
        ], ['shopee_username.regex' => self::USERNAME_MESSAGE], $this->attributeNames());

        $externalId = trim((string) ($validated['external_id'] ?? ''));
        $username = $this->uniqueUsername($validated['shopee_username'] ?? null, $account->id);

        if ($externalId !== '' && $externalId !== $account->external_id) {
            $this->assertUniqueId($externalId, $account->id);
            $account->external_id = $externalId;
        }

        $syncApiKey = trim((string) ($validated['sync_api_key'] ?? ''));
        $syncCookie = ShopeeFoodCookie::normalize((string) ($validated['sync_cookie'] ?? ''));
        $this->assertUniqueSecret('sync_api_key', $syncApiKey, $account->id);
        $this->assertUniqueSecret('sync_cookie', $syncCookie, $account->id);

        DB::transaction(function () use ($account, $validated, $syncApiKey, $syncCookie, $username) {
            $account->name = trim($validated['name']);
            $account->is_active = (bool) $validated['is_active'];
            if ($this->hasUsernameColumn()) {
                $account->forceFill(['shopee_username' => $username]);
            }
            $account->save();

            $this->saveSyncCredentials(
                $account,
                $syncApiKey,
                $syncCookie,
                ! empty($validated['clear_sync_api_key']),
                ! empty($validated['clear_sync_cookie']),
            );

            // ID bị tắt thôi áp dụng cho mọi kênh: các kênh đó quay về mặc định hệ thống.
            if (! $account->is_active) {
                $account->platformLinks()->update(['is_default' => false]);
            }
        });

        return $this->back('Đã cập nhật Affiliate ID "'.$account->name.'".');
    }

    /**
     * Chọn Affiliate ID cho từng kênh. Giá trị rỗng = không chọn (Shopee / ShopeeFood dùng cấu hình
     * hệ thống, Facebook / Instagram dùng chung link thường).
     */
    public function updateChannels(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'channels' => ['array'],
            'channels.*' => ['nullable', 'integer'],
        ]);

        $selected = $validated['channels'] ?? [];

        DB::transaction(function () use ($selected) {
            foreach (AffiliateAccount::MANAGED as $platform) {
                $accountId = (int) ($selected[$platform] ?? 0);

                AffiliateAccountPlatform::query()
                    ->where('platform', $platform)
                    ->update(['is_default' => false]);

                if ($accountId === 0) {
                    continue;
                }

                $account = AffiliateAccount::query()->active()->forPlatform($platform)->whereKey($accountId)->first();

                if ($account === null) {
                    throw ValidationException::withMessages([
                        'channels.'.$platform => 'Affiliate ID chọn cho '.AffiliateAccount::platformLabel($platform).' không hợp lệ hoặc đã tắt.',
                    ]);
                }

                $account->platformLinks()->where('platform', $platform)->update(['is_default' => true]);
            }
        });

        return $this->back('Đã lưu Affiliate ID cho từng kênh.');
    }

    public function destroy(AffiliateAccount $account): RedirectResponse
    {
        $name = $account->name;

        // Bảng kênh và bảng gán user → tài khoản xoá theo (cascade); những user đó quay về tài khoản mặc định.
        $account->delete();

        return $this->back('Đã xoá Affiliate ID "'.$name.'".');
    }

    /**
     * Gán tài khoản theo từng kênh cho một người dùng. Giá trị rỗng = dùng mặc định.
     * Chỉ xử lý các kênh được quản lý ở đây; gán cũ của kênh khác (nếu có) được giữ nguyên.
     */
    public function assign(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'accounts' => ['array'],
            'accounts.*' => ['nullable', 'integer'],
        ]);

        $selected = $validated['accounts'] ?? [];

        DB::transaction(function () use ($selected, $user) {
            foreach (AffiliateAccount::MANAGED as $platform) {
                $accountId = (int) ($selected[$platform] ?? 0);

                DB::table('affiliate_account_user')
                    ->where('user_id', $user->id)
                    ->where('platform', $platform)
                    ->delete();

                if ($accountId === 0) {
                    continue;
                }

                $exists = AffiliateAccount::query()
                    ->forPlatform($platform)
                    ->whereKey($accountId)
                    ->exists();

                if (! $exists) {
                    throw ValidationException::withMessages([
                        'accounts.'.$platform => 'Tài khoản '.AffiliateAccount::platformLabel($platform).' không hợp lệ.',
                    ]);
                }

                DB::table('affiliate_account_user')->insert([
                    'user_id' => $user->id,
                    'platform' => $platform,
                    'affiliate_account_id' => $accountId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        return redirect()->route('admin.users.show', $user)
            ->with('success', 'Đã cập nhật tài khoản Affiliate của người dùng.');
    }

    /**
     * Ghi API key AddLiveTag / cookie ShopeeFood riêng của ID (mã hoá). Giá trị trống = giữ nguyên,
     * trừ khi bấm xoá. Dùng forceFill vì các cột này không nằm trong $fillable.
     */
    private function saveSyncCredentials(AffiliateAccount $account, string $apiKey, string $cookie, bool $clearApiKey, bool $clearCookie): void
    {
        $changes = [];

        if ($clearApiKey) {
            $changes['sync_api_key'] = null;
        } elseif ($apiKey !== '') {
            $changes['sync_api_key'] = $apiKey;
        }

        if ($clearCookie) {
            $changes['sync_cookie'] = null;
            $changes['sync_cookie_updated_at'] = null;
        } elseif ($cookie !== '') {
            $changes['sync_cookie'] = $cookie;
            $changes['sync_cookie_updated_at'] = now();
        }

        if ($changes !== []) {
            $account->forceFill($changes)->save();
        }
    }

    /**
     * Một API key / cookie chỉ thuộc MỘT ID, nếu không đơn sẽ bị gắn nhãn ID sai. Lưu mã hoá nên so
     * sánh sau khi giải mã.
     */
    private function assertUniqueSecret(string $column, string $value, ?int $ignoreId = null): void
    {
        if ($value === '') {
            return;
        }

        $duplicate = AffiliateAccount::query()
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            ->whereNotNull($column)
            ->get()
            ->first(fn (AffiliateAccount $a) => trim((string) $a->{$column}) === $value);

        if ($duplicate !== null) {
            throw ValidationException::withMessages([
                $column => 'Thông tin này đã được dùng cho "'.$duplicate->name.'".',
            ]);
        }
    }

    /** Chưa chạy migration thêm cột thì bỏ qua tên tài khoản Shopee, form vẫn lưu như cũ. */
    private function hasUsernameColumn(): bool
    {
        return \Illuminate\Support\Facades\Schema::hasColumn('affiliate_accounts', 'shopee_username');
    }

    /** Tên tài khoản Shopee Affiliate: chữ, số, dấu chấm, gạch dưới, gạch ngang. */
    private const USERNAME_RULES = ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'];

    private const USERNAME_MESSAGE = 'Tên tài khoản Shopee chỉ gồm chữ không dấu, số, dấu chấm, gạch dưới, gạch ngang.';

    /** Một tên tài khoản Shopee chỉ thuộc MỘT ID, nếu không đơn sẽ bị gắn nhãn sai. Trống = null. */
    private function uniqueUsername(?string $value, ?int $ignoreId = null): ?string
    {
        $value = trim((string) $value);
        if ($value === '' || ! $this->hasUsernameColumn()) {
            return null;
        }

        $duplicate = AffiliateAccount::query()
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            ->whereRaw('LOWER(shopee_username) = ?', [mb_strtolower($value)])
            ->first();

        if ($duplicate !== null) {
            throw ValidationException::withMessages([
                'shopee_username' => 'Tên tài khoản Shopee này đã được dùng cho "'.$duplicate->name.'".',
            ]);
        }

        return $value;
    }

    /**
     * ID lưu mã hoá nên không dùng unique index được — so sánh sau khi giải mã.
     * Một ID chỉ nhập MỘT lần; kênh nào dùng ID nào chọn ở ô "Kênh đang dùng".
     */
    private function assertUniqueId(string $externalId, ?int $ignoreId = null): void
    {
        $duplicate = AffiliateAccount::query()
            ->whereIn('affiliate_accounts.id', AffiliateAccountPlatform::query()
                ->select('affiliate_account_id')
                ->whereIn('platform', AffiliateAccount::MANAGED))
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            ->get()
            ->first(fn (AffiliateAccount $a) => trim((string) $a->external_id) === $externalId);

        if ($duplicate !== null) {
            throw ValidationException::withMessages([
                'external_id' => 'ID này đã có trong "'.$duplicate->name.'". Hãy sửa mục đó và chọn thêm kênh.',
            ]);
        }
    }

    /**
     * Cấu hình đang dùng khi kênh chưa có ID mặc định (dạng hiển thị an toàn).
     * Facebook / Instagram không có cấu hình hệ thống riêng: link kênh không được tạo
     * riêng mà dùng chung link thường.
     */
    private function systemFallback(string $platform): ?string
    {
        if (in_array($platform, [AffiliateAccount::FACEBOOK, AffiliateAccount::INSTAGRAM], true)) {
            return null;
        }

        $value = trim((string) Setting::get('affiliate.direct.shopee_affiliate_id', ''));

        return $value !== '' ? $value : null;
    }

    private function back(string $message): RedirectResponse
    {
        return redirect()->route('admin.affiliate-accounts.index')->with('success', $message);
    }

    /** @return array<string, string> */
    private function attributeNames(): array
    {
        return [
            'name' => 'tên gợi nhớ',
            'external_id' => 'Affiliate ID',
            'shopee_username' => 'tên tài khoản Shopee',
            'sync_api_key' => 'API key AddLiveTag',
            'sync_cookie' => 'cookie ShopeeFood',
            'is_active' => 'trạng thái',
        ];
    }
}
