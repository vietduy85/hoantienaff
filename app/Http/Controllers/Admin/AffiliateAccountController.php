<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AffiliateAccount;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Quản lý tài khoản Affiliate ID theo sàn (tên gợi nhớ + sàn + ID) và gán
 * tài khoản cho từng người dùng. Chỉ ảnh hưởng việc TẠO LINK; đồng bộ đơn vẫn
 * chạy theo key cấu hình hệ thống.
 */
class AffiliateAccountController extends Controller
{
    public function index(): View
    {
        $accounts = AffiliateAccount::query()
            ->withCount('users')
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->groupBy('platform');

        $platforms = [];

        foreach (AffiliateAccount::PLATFORMS as $key => $meta) {
            $platforms[$key] = $meta + [
                'key' => $key,
                'accounts' => $accounts->get($key, collect()),
                'fallback' => $this->systemFallback($key),
            ];
        }

        return view('admin.affiliate-accounts.index', compact('platforms'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'platform' => ['required', Rule::in(AffiliateAccount::platformKeys())],
            'name' => ['required', 'string', 'max:100'],
            'external_id' => ['required', 'string', 'max:500'],
            'is_default' => ['nullable', 'boolean'],
        ], [], $this->attributeNames());

        $externalId = trim($validated['external_id']);
        $this->assertUniqueId($validated['platform'], $externalId);

        DB::transaction(function () use ($validated, $externalId) {
            $hasDefault = AffiliateAccount::query()
                ->forPlatform($validated['platform'])
                ->active()
                ->where('is_default', true)
                ->exists();

            $makeDefault = ! $hasDefault || ! empty($validated['is_default']);

            if ($makeDefault) {
                $this->clearDefault($validated['platform']);
            }

            AffiliateAccount::create([
                'platform' => $validated['platform'],
                'name' => trim($validated['name']),
                'external_id' => $externalId,
                'is_default' => $makeDefault,
                'is_active' => true,
            ]);
        });

        return $this->back($validated['platform'], 'Đã thêm tài khoản '.AffiliateAccount::platformLabel($validated['platform']).'.');
    }

    public function update(Request $request, AffiliateAccount $account): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            // Bỏ trống = giữ ID hiện tại (ID bí mật không bao giờ được đổ lại vào form).
            'external_id' => ['nullable', 'string', 'max:500'],
            'is_active' => ['required', 'boolean'],
        ], [], $this->attributeNames());

        $externalId = trim((string) ($validated['external_id'] ?? ''));

        if ($externalId !== '' && $externalId !== $account->external_id) {
            $this->assertUniqueId($account->platform, $externalId, $account->id);
            $account->external_id = $externalId;
        }

        $account->name = trim($validated['name']);
        $account->is_active = (bool) $validated['is_active'];

        // Tài khoản tắt không được là mặc định: link sẽ quay về cấu hình hệ thống.
        if (! $account->is_active) {
            $account->is_default = false;
        }

        $account->save();

        return $this->back($account->platform, 'Đã cập nhật tài khoản "'.$account->name.'".');
    }

    public function makeDefault(AffiliateAccount $account): RedirectResponse
    {
        DB::transaction(function () use ($account) {
            $this->clearDefault($account->platform);

            $account->forceFill(['is_default' => true, 'is_active' => true])->save();
        });

        return $this->back($account->platform, 'Đã đặt "'.$account->name.'" làm mặc định cho '.AffiliateAccount::platformLabel($account->platform).'.');
    }

    public function destroy(AffiliateAccount $account): RedirectResponse
    {
        $platform = $account->platform;
        $name = $account->name;

        // Bảng gán user → tài khoản xoá theo (cascade); những user đó quay về tài khoản mặc định.
        $account->delete();

        return $this->back($platform, 'Đã xoá tài khoản "'.$name.'".');
    }

    /**
     * Gán tài khoản theo từng sàn cho một người dùng. Giá trị rỗng = dùng mặc định.
     */
    public function assign(Request $request, User $user): RedirectResponse
    {
        $validated = $request->validate([
            'accounts' => ['array'],
            'accounts.*' => ['nullable', 'integer'],
        ]);

        $selected = $validated['accounts'] ?? [];

        DB::transaction(function () use ($selected, $user) {
            foreach (AffiliateAccount::platformKeys() as $platform) {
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

    private function clearDefault(string $platform): void
    {
        AffiliateAccount::query()
            ->forPlatform($platform)
            ->where('is_default', true)
            ->update(['is_default' => false]);
    }

    /** ID lưu mã hoá nên không dùng unique index được — so sánh sau khi giải mã. */
    private function assertUniqueId(string $platform, string $externalId, ?int $ignoreId = null): void
    {
        $duplicate = AffiliateAccount::query()
            ->forPlatform($platform)
            ->when($ignoreId !== null, fn ($q) => $q->whereKeyNot($ignoreId))
            ->get()
            ->first(fn (AffiliateAccount $a) => trim((string) $a->external_id) === $externalId);

        if ($duplicate !== null) {
            throw ValidationException::withMessages([
                'external_id' => 'ID này đã có trong tài khoản "'.$duplicate->name.'".',
            ]);
        }
    }

    /**
     * Cấu hình hệ thống đang dùng khi sàn chưa có tài khoản mặc định.
     * Chỉ trả về dạng hiển thị an toàn (token bị che).
     */
    private function systemFallback(string $platform): ?string
    {
        $value = match ($platform) {
            AffiliateAccount::SHOPEE, AffiliateAccount::SHOPEEFOOD => (string) Setting::get('affiliate.direct.shopee_affiliate_id', ''),
            AffiliateAccount::TIKTOK => (string) config('services.riohub.creator_username', ''),
            AffiliateAccount::LAZADA => (string) config('services.lazada.user_token', ''),
            AffiliateAccount::ACCESSTRADE => app(\App\Services\AccessTrade\AccessTradeConfig::class)->token(),
            default => '',
        };

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        return (AffiliateAccount::PLATFORMS[$platform]['secret'] ?? false)
            ? '••••••••'.mb_substr($value, -4)
            : $value;
    }

    private function back(string $platform, string $message): RedirectResponse
    {
        return redirect()->route('admin.affiliate-accounts.index', ['platform' => $platform])
            ->with('success', $message);
    }

    /** @return array<string, string> */
    private function attributeNames(): array
    {
        return [
            'platform' => 'sàn',
            'name' => 'tên gợi nhớ',
            'external_id' => 'ID',
            'is_active' => 'trạng thái',
        ];
    }
}
