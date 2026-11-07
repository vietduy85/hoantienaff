<?php

namespace App\Services\Affiliate;

use App\Models\AffiliateSubIdMap;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Schema;

/**
 * SubID của link affiliate: mã ẩn (ngẫu nhiên, chỉ chữ + số) thay cho username.
 *
 * TẠO LINK: `subIdFor()` trả mã chỉ khi sàn đó được bật trong cấu hình admin
 * (`affiliate.subid.platforms`); mặc định không sàn nào bật => vẫn dùng username như cũ.
 *
 * ĐỐI SOÁN ĐƠN: `resolve()` tra mã trước, không có thì tra username (đúng như trước đây),
 * nên link/đơn cũ vẫn khớp. Phải luôn chạy được CẢ HAI cách vì link đã phát hành không thu hồi được.
 *
 * Chống trùng với username:
 *  - Mã luôn có ít nhất 1 chữ HOA; username web chỉ gồm [a-z0-9_] nên không ai đăng ký được username = mã.
 *  - Tra mã trước, nên mã không bị username "chiếm"; khi tạo mã còn kiểm tra không trùng username nào (không phân biệt hoa thường).
 *  - Tra mã không phân biệt hoa thường: hệ thống ngoài có hạ chữ thường thì vẫn khớp.
 */
class AffiliateSubId
{
    public const SETTING_PLATFORMS = 'affiliate.subid.platforms';

    /** Các sàn có thể chọn dùng mã (accesstrade chưa có luồng đối soát đơn trong hệ thống nên không có ở đây). */
    public const PLATFORMS = ['shopee', 'tiktok', 'lazada', 'shopeefood'];

    private const CODE_LENGTH = 12;

    private const UPPER = 'ABCDEFGHJKLMNPQRSTUVWXYZ';

    private const LOWER = 'abcdefghjkmnpqrstuvwxyz';

    private const DIGITS = '23456789';

    /**
     * Cache trong tiến trình: mã (lowercase) => user_id. CHỈ cache kết quả tìm thấy: không cache "không có"
     * vì worker chạy lâu có thể gặp mã vừa được tiến trình khác tạo.
     *
     * @var array<string, int>
     */
    private array $resolved = [];

    private ?bool $tableReady = null;

    public function platformUsesCode(string $platform): bool
    {
        return in_array($platform, $this->enabledPlatforms(), true) && $this->tableReady();
    }

    /** @return string[] */
    public function enabledPlatforms(): array
    {
        $raw = (string) Setting::get(self::SETTING_PLATFORMS, '');

        return array_values(array_intersect(self::PLATFORMS, array_map('trim', explode(',', $raw))));
    }

    /**
     * SubID để đặt vào link. `$legacy` là giá trị cũ của chính chỗ gọi (username / affiliateSubId()),
     * trả nguyên vẹn khi sàn chưa bật mã hoặc không lấy được mã (không bao giờ làm hỏng việc tạo link).
     */
    public function subIdFor(User $user, string $platform, string $legacy): string
    {
        if (! $this->platformUsesCode($platform)) {
            return $legacy;
        }

        try {
            return $this->codeFor($user);
        } catch (\Throwable) {
            return $legacy;
        }
    }

    /** Như subIdFor() nhưng cho nơi chỉ có username (vd link tìm kiếm). Không tìm thấy user => trả nguyên username. */
    public function subIdForUsername(?string $username, string $platform): ?string
    {
        if ($username === null || $username === '' || ! $this->platformUsesCode($platform)) {
            return $username;
        }

        $user = User::where('username', $username)->first();

        return $user !== null ? $this->subIdFor($user, $platform, $username) : $username;
    }

    /** Mã của user, tạo nếu chưa có. */
    public function codeFor(User $user): string
    {
        $existing = AffiliateSubIdMap::where('user_id', $user->id)->value('code');
        if ($existing !== null) {
            return $existing;
        }

        for ($attempt = 0; $attempt < 8; $attempt++) {
            $code = $this->generateCode();

            if ($this->codeTaken($code)) {
                continue;
            }

            try {
                AffiliateSubIdMap::create(['user_id' => $user->id, 'code' => $code]);

                return $code;
            } catch (UniqueConstraintViolationException) {
                // Song song: ai đó vừa tạo mã cho user này (hoặc trùng mã). Đọc lại / thử mã khác.
                $again = AffiliateSubIdMap::where('user_id', $user->id)->value('code');
                if ($again !== null) {
                    return $again;
                }
            }
        }

        throw new \RuntimeException('Không tạo được mã SubID.');
    }

    /**
     * Tìm user từ SubID của đơn.
     *
     * @return array{user: User, via: 'code'|'username'}|null
     */
    public function resolve(?string $subId): ?array
    {
        $subId = $subId !== null ? trim($subId) : '';
        if ($subId === '') {
            return null;
        }

        if ($this->looksLikeCode($subId) && $this->tableReady()) {
            $key = strtolower($subId);

            $userId = $this->resolved[$key] ?? AffiliateSubIdMap::whereRaw('LOWER(code) = ?', [$key])->value('user_id');

            if ($userId !== null) {
                $user = User::find($userId);
                if ($user !== null) {
                    $this->resolved[$key] = (int) $userId;

                    return ['user' => $user, 'via' => 'code'];
                }
            }
        }

        $user = User::where('username', $subId)->first();

        return $user !== null ? ['user' => $user, 'via' => 'username'] : null;
    }

    public function resolveUser(?string $subId): ?User
    {
        return $this->resolve($subId)['user'] ?? null;
    }

    public function looksLikeCode(string $subId): bool
    {
        return (bool) preg_match('/^[A-Za-z0-9]{'.self::CODE_LENGTH.'}$/', $subId);
    }

    private function generateCode(): string
    {
        $all = self::UPPER.self::LOWER.self::DIGITS;
        $chars = [self::UPPER[random_int(0, strlen(self::UPPER) - 1)], self::DIGITS[random_int(0, strlen(self::DIGITS) - 1)]];

        while (count($chars) < self::CODE_LENGTH) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }

        // Xáo trộn (Fisher–Yates) để chữ hoa/chữ số bắt buộc không luôn nằm đầu.
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }

        return implode('', $chars);
    }

    private function codeTaken(string $code): bool
    {
        $lower = strtolower($code);

        return AffiliateSubIdMap::whereRaw('LOWER(code) = ?', [$lower])->exists()
            || User::whereRaw('LOWER(username) = ?', [$lower])->exists();
    }

    /** Chưa chạy migration (deploy dở dang) thì không được làm hỏng tạo link / đối soát. */
    private function tableReady(): bool
    {
        return $this->tableReady ??= Schema::hasTable('affiliate_subid_map');
    }
}
