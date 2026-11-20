<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\PolicyMccCategoryMap;
use App\Models\CreditCard\UserCard;

/**
 * Đối chiếu MCC của giao dịch với bảng ánh xạ MCC → danh mục của MẪU chính sách mà thẻ
 * đang dùng (quy tắc chốt 19/11/2026):
 *
 *   - MCC có trong bảng:
 *       danh mục user chọn nằm trong các danh mục của MCC ⇒ giữ        (`kept`)
 *       ngược lại (chọn sai hoặc chưa chọn)            ⇒ đổi sang danh mục chính (`changed`)
 *     Bảng có cả hai danh mục loại trừ (không hoàn tiền / không tính doanh số) nên
 *     MCC loại trừ cũng đi theo đúng đường này.
 *   - MCC KHÔNG có trong bảng:
 *       user chưa chọn danh mục ⇒ "Chi tiêu khác"       (`other`)
 *       user đã chọn            ⇒ giữ nguyên, cảnh báo   (`unmapped`)
 *   - Thẻ không dùng mẫu chính sách, hoặc mẫu chưa có bảng ánh xạ ⇒ `none`: giữ
 *     danh mục user chọn. Không có MCC ⇒ `null`.
 *
 * Chỉ quyết định DANH MỤC lúc lưu; tiền hoàn do engine tính theo danh mục đó.
 */
class MccCategoryResolver
{
    public const KEPT = 'kept';

    public const CHANGED = 'changed';

    public const OTHER = 'other';

    public const UNMAPPED = 'unmapped';

    // Có MCC nhưng thẻ không dùng mẫu chính sách / mẫu chưa có bảng ánh xạ ⇒ giữ danh mục.
    public const NONE = 'none';

    // User thấy popup MCC lệch danh mục và bấm "Giữ danh mục bạn chọn" (không phải kết quả
    // của resolve(); do CreditCardTransactionService ghi khi lưu).
    public const USER_KEPT = 'user_kept';

    /** @var array<int, bool> template_id => có ánh xạ */
    private array $hasMaps = [];

    public function __construct(
        private readonly SpendCategoryTreatment $treatment,
        private readonly CardPolicyTemplateMatch $templateMatch,
    ) {}

    /**
     * Mẫu hệ thống có bảng ánh xạ áp cho thẻ. CHỈ thẻ dùng đúng chính sách mặc định của mẫu;
     * thẻ User đã chỉnh chính sách (lệch mẫu) ⇒ null ⇒ `none`, giữ cách tính cũ.
     */
    public function templateIdFor(UserCard $card): ?int
    {
        return $this->templateMatch->mappingTemplateIdFor($card);
    }

    /**
     * @return array{category_id: int|null, status: string|null, mapped_category_ids: array<int, int>}
     */
    public function resolve(?int $templateId, ?string $mcc, ?int $chosenCategoryId): array
    {
        $mcc = MccEligibilityService::normalize($mcc);
        $unchanged = ['category_id' => $chosenCategoryId, 'status' => null, 'mapped_category_ids' => []];

        if ($mcc === null) {
            return $unchanged;
        }

        if ($templateId === null || ! $this->templateHasMaps($templateId)) {
            return ['status' => self::NONE] + $unchanged;
        }

        $maps = PolicyMccCategoryMap::query()
            ->where('policy_template_id', $templateId)
            ->where('mcc', $mcc)
            ->orderByDesc('is_primary')
            ->orderBy('id')
            ->pluck('category_id')
            ->map(fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        if ($maps === []) {
            if ($chosenCategoryId === null) {
                $otherId = $this->treatment->otherId();

                return $otherId === null
                    ? ['status' => self::NONE] + $unchanged
                    : ['category_id' => $otherId, 'status' => self::OTHER, 'mapped_category_ids' => []];
            }

            return ['category_id' => $chosenCategoryId, 'status' => self::UNMAPPED, 'mapped_category_ids' => []];
        }

        if ($chosenCategoryId !== null && in_array($chosenCategoryId, $maps, true)) {
            return ['category_id' => $chosenCategoryId, 'status' => self::KEPT, 'mapped_category_ids' => $maps];
        }

        return ['category_id' => $maps[0], 'status' => self::CHANGED, 'mapped_category_ids' => $maps];
    }

    public function templateHasMaps(int $templateId): bool
    {
        return $this->hasMaps[$templateId] ??= PolicyMccCategoryMap::query()
            ->where('policy_template_id', $templateId)
            ->exists();
    }
}
