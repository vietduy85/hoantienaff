<?php

use App\Models\CreditCard\PolicyTemplate;
use App\Services\CreditCard\PolicyService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Sửa luật tính tiền mẫu "MB JCB Platinum" (21/11/2026).
 *
 * Bản seed 12/10/2026 dùng nhầm chương trình cũ (Ẩm thực & siêu thị Nhật 5%/10%), trong khi
 * hồ sơ MCC và thể lệ đính kèm (thẻ kích hoạt từ 01/11/2025) là: 10% Shopee khi doanh số
 * Shopee trong kỳ ≥ 2 triệu, 10% TikTok Shop (MCC 5399) khi doanh số TikTok Shop ≥ 2 triệu,
 * tối đa 500.000đ/kỳ cho cả hai; chi tiêu khác 0%.
 *
 * Tạo VERSION MỚI của blueprint (giống nút "Lưu phiên bản mới" trong quản trị) — version cũ
 * giữ nguyên (`superseded`). Chỉ chạy khi blueprint hiện tại vẫn là cấu hình seed cũ (đúng 2
 * danh mục Ẩm thực + Siêu thị) ⇒ không đè chỉnh sửa tay. KHÔNG đụng chính sách đã sao chép
 * trên thẻ người dùng (bản sao độc lập).
 *
 * down(): không tự hoàn tác (version cũ vẫn còn trong lịch sử; khôi phục qua quản trị/backup).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const DESCRIPTION = 'MB JCB Platinum (thể lệ hoàn tiền cho thẻ kích hoạt từ 01/11/2025): hoàn 10% mua sắm tại Shopee khi doanh số Shopee trong kỳ sao kê từ 2.000.000đ, 10% tại TikTok Shop (MCC 5399) khi doanh số TikTok Shop từ 2.000.000đ; tối đa 500.000đ/kỳ cho cả hai. Không hoàn ShopeeFood, ShopeeMart, nạp tiền, hoá đơn, vé, quảng cáo. Chi tiêu khác không hoàn.';

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $template = PolicyTemplate::query()->system()->where('slug', 'mb-jcb-platinum')->first();

        if ($template === null || ($blueprint = $template->currentBlueprint()) === null) {
            return;
        }

        $categoryIds = $db->table('credit_card_categories')->where('scope', 'system')
            ->whereIn('slug', ['am-thuc-an-uong', 'sieu-thi-tien-loi', 'shopee', 'tiktok'])->pluck('id', 'slug');

        if (! isset($categoryIds['shopee'], $categoryIds['tiktok'])) {
            return;
        }

        $current = $db->table('credit_card_policy_tier_categories as r')
            ->join('credit_card_policy_tiers as t', 't.id', '=', 'r.tier_id')
            ->where('t.policy_id', $blueprint->id)
            ->where('r.scope_type', 'category')
            ->pluck('r.category_id')->map(fn ($id): int => (int) $id)->unique()->sort()->values()->all();
        $old = collect([$categoryIds['am-thuc-an-uong'] ?? 0, $categoryIds['sieu-thi-tien-loi'] ?? 0])
            ->map(fn ($id): int => (int) $id)->sort()->values()->all();

        if ($current !== $old) {
            return;
        }

        $rule = fn (int $categoryId): array => [
            'scope_type' => 'category',
            'category_id' => $categoryId,
            'cashback_percent' => '10.000',
            'spend_from' => '2000000.00',
            'counts_toward_tier_cap' => true,
            'is_quota_category' => true,
        ];

        app(PolicyService::class)->createSystemVersion($template, CarbonImmutable::parse('2026-11-21'), [
            'name' => 'MB JCB Platinum',
            'min_total_spend' => '0.00',
            'max_cashback_total_per_period' => null,
            'note' => 'Version 2 (21/11/2026): sửa theo thể lệ thẻ kích hoạt từ 01/11/2025 — Shopee/TikTok Shop 10% khi mỗi sàn ≥ 2 triệu/kỳ, tối đa 500.000đ/kỳ.',
            'tiers' => [[
                'name' => 'Toàn bộ chi tiêu hợp lệ',
                'sort_order' => 1,
                'min_total_spend' => 0,
                'max_total_spend' => null,
                'max_cashback_per_period' => '500000.00',
                'rules' => [
                    $rule((int) $categoryIds['shopee']),
                    $rule((int) $categoryIds['tiktok']),
                    ['scope_type' => 'other', 'cashback_percent' => '0.000', 'counts_toward_tier_cap' => false],
                ],
            ]],
        ]);

        $db->table('credit_card_policy_templates')->where('id', $template->id)
            ->update(['description' => self::DESCRIPTION, 'updated_at' => now()]);
    }

    public function down(): void
    {
        // Version cũ vẫn trong lịch sử blueprint; khôi phục qua quản trị hoặc credit-card:backup.
    }
};
