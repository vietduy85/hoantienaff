<?php

namespace App\Services\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\Report;
use App\Models\CreditCard\SpendingProfile;
use Illuminate\Support\Collection;

/**
 * Bộ chi tiêu theo danh mục: lấy số từ báo cáo, chuẩn hoá, lưu/sửa/xoá.
 *
 * `amounts` luôn là {category_id (int) => VND nguyên > 0}, chỉ gồm danh mục user
 * được dùng (hệ thống đang hoạt động + danh mục riêng của chính họ) — giống điều
 * kiện của endpoint tối ưu, để bộ đã lưu luôn gửi được sang "Tối ưu bộ thẻ".
 */
class SpendingProfileService
{
    public function __construct(
        private readonly CreditCardReportService $reports,
    ) {}

    /**
     * @return Collection<int, SpendingProfile>
     */
    public function forUser(int $userId): Collection
    {
        return SpendingProfile::query()
            ->ownedBy($userId)
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Chi tiêu theo danh mục của một báo cáo ở kỳ đã chọn (đã áp loại trừ của báo
     * cáo). Dòng "Chưa phân loại" bị bỏ vì tối ưu bộ thẻ cần danh mục cụ thể.
     *
     * @return array<int, int>
     */
    public function amountsFromReport(Report $report, string $periodKey): array
    {
        $cards = $report->cards()->with('bank')->get();

        if ($cards->isEmpty()) {
            return [];
        }

        $data = $this->reports->byCategory($cards, $periodKey, $report->excludedCategoryIds());

        // Khoảng nhiều kỳ ("3 / 6 kỳ gần nhất") ⇒ quy về TRUNG BÌNH MỘT KỲ: bộ chi
        // tiêu là chi tiêu dự kiến cho một kỳ ở Tối ưu bộ thẻ.
        $periods = CreditCardReportService::periodCount($periodKey);

        $amounts = [];

        foreach ($data['rows'] as $row) {
            $categoryId = (int) ($row['category_id'] ?? 0);

            if ($categoryId > 0) {
                $amounts[$categoryId] = (int) round(((float) $row['spend_total']) / $periods);
            }
        }

        return $this->sanitize((int) $report->user_id, $amounts);
    }

    /**
     * Giữ danh mục hợp lệ của user và số tiền nguyên > 0.
     *
     * @param  array<int|string, mixed>  $amounts
     * @return array<int, int>
     */
    public function sanitize(int $userId, array $amounts): array
    {
        $usable = array_flip(
            Category::query()->selectableBy($userId)->pluck('id')->map(fn ($id) => (int) $id)->all(),
        );

        $clean = [];

        foreach ($amounts as $categoryId => $amount) {
            $categoryId = (int) $categoryId;
            $amount = (int) round((float) $amount);

            if ($amount > 0 && isset($usable[$categoryId])) {
                $clean[$categoryId] = $amount;
            }
        }

        return $clean;
    }

    /**
     * @param  array<int|string, mixed>  $amounts
     */
    public function create(int $userId, string $name, array $amounts, ?int $reportId = null, ?string $periodKey = null): SpendingProfile
    {
        return SpendingProfile::create([
            'user_id' => $userId,
            'name' => trim($name),
            'amounts' => $this->sanitize($userId, $amounts),
            'source_report_id' => $reportId,
            'source_period_key' => $periodKey,
        ]);
    }

    /**
     * @param  array<int|string, mixed>|null  $amounts
     */
    public function update(SpendingProfile $profile, ?string $name, ?array $amounts): SpendingProfile
    {
        if ($name !== null && trim($name) !== '') {
            $profile->name = trim($name);
        }

        if ($amounts !== null) {
            $profile->amounts = $this->sanitize((int) $profile->user_id, $amounts);
        }

        $profile->save();

        return $profile;
    }

    /**
     * Shape gửi xuống client (tab Tối ưu bộ thẻ).
     *
     * @return array{id: int, name: string, amounts: array<int, int>, total: int, updated_label: string}
     */
    public function toArray(SpendingProfile $profile): array
    {
        // Lọc lại khi đọc: danh mục có thể đã bị ẩn sau lúc lưu.
        $amounts = $this->sanitize((int) $profile->user_id, (array) $profile->amounts);

        return [
            'id' => (int) $profile->id,
            'name' => (string) $profile->name,
            'amounts' => $amounts,
            'total' => (int) array_sum($amounts),
            'updated_label' => optional($profile->updated_at)->format('d/m/Y H:i') ?? '',
        ];
    }
}
