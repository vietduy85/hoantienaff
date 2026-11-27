<?php

use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\SpendQualification;
use App\Services\CreditCard\SpendQualificationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * MB JCB Platinum theo thể lệ áp dụng từ 09/10/2026 (26/11/2026, user duyệt).
 *
 * Hồ sơ MCC đã có thể lệ mới (tải lên 22/11/2026), nhưng mẫu vẫn theo thể lệ 01/11/2025
 * (migration 2026_11_21_000006). Thể lệ mới thêm điều kiện: chỉ hoàn khi doanh số LĨNH VỰC
 * KHÁC ≥ 2.000.000đ/kỳ sao kê (không tính Shopee/TikTok Shop và các MCC rủi ro 4111, 4131,
 * 4789, 4829, 6011, 6051, 6211, 7801, 7995). Ưu đãi chào mừng đổi thành 500.000đ khi 5 giao
 * dịch + chi tiêu từ 5 triệu trong 60 ngày.
 *
 * Quy về hệ thống (phương án user chọn): điều kiện "Lĩnh vực khác ≥ 2.000.000đ", loại trừ
 * Shopee, TikTok, Chi tiêu không hoàn tiền. GIỮ nhóm Gọi xe & di chuyển (Grab/taxi 4121 vẫn
 * được tính); các MCC rủi ro chỉ ghi chú trong hồ sơ MCC (dòng "Ngoại trừ…" — builder bỏ qua
 * dòng có cụm "ngoại trừ" nên ánh xạ không đổi). "Chi tiêu không tính doanh số" KHÔNG đưa vào
 * danh sách loại trừ vì gate đã tự bỏ danh mục này khỏi tổng (đưa vào sẽ trừ hai lần).
 *
 * 1. Blueprint mẫu: thêm điều kiện (bỏ qua nếu đã có).
 * 2. Thẻ người dùng đang dùng mẫu này mà CHƯA chỉnh riêng (bậc/luật/trần giống hệt blueprint,
 *    chưa có điều kiện riêng): gắn cùng điều kiện vào chính sách hiện tại của thẻ (tại chỗ —
 *    thể lệ hiệu lực từ 09/10/2026, trước ngày hiệu lực mọi chính sách thẻ đang dùng).
 *    Thẻ đã chỉnh riêng: không đụng.
 * 3. Hồ sơ MCC: nguồn/ghi chú theo thể lệ mới, ưu đãi chào mừng, dòng ghi chú MCC loại trừ.
 *
 * down(): xoá các điều kiện và dòng hồ sơ do migration này tạo (nhận theo tên).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const NAME = 'Điều kiện MB JCB Platinum: lĩnh vực khác từ 2.000.000đ/kỳ';

    private const EXCLUDED_SLUGS = ['shopee', 'tiktok', 'chi-tieu-khong-hoan-tien'];

    private const ROW_NAME = 'Ngoại trừ khỏi doanh số "lĩnh vực khác" (điều kiện từ 2.000.000đ/kỳ)';

    private const ROW_CODES = ['4111', '4131', '4789', '4829', '6011', '6051', '6211', '7801', '7995'];

    private const DESCRIPTION = 'MB JCB Platinum (thể lệ áp dụng từ 09/10/2026): chỉ hoàn khi doanh số lĩnh vực khác (ngoài Shopee/TikTok Shop, trừ vận tải 4111/4131/4789, tiền mặt 4829/6011/6051, chứng khoán 6211, cờ bạc 7801/7995) từ 2.000.000đ/kỳ sao kê; khi đó hoàn 10% Shopee nếu doanh số Shopee từ 2.000.000đ và 10% TikTok Shop (MCC 5399) nếu doanh số TikTok Shop từ 2.000.000đ; tối đa 500.000đ/kỳ cho cả hai. Không hoàn ShopeeFood, ShopeeMart, nạp tiền, hoá đơn, vé, quảng cáo. Chi tiêu khác không hoàn.';

    private const PROFILE_NOTE = 'Nguồn: MB — "Thể lệ hoàn tiền thẻ MB JCB Platinum" áp dụng từ 09/10/2026 (file đính kèm, https://webcdn.mbbank.com.vn/public/media/f07846c9-c4a9-41b3-9dc3-8dba3504f685.pdf, kiểm tra 22/11/2026). Thay thế thể lệ 01/11/2025. Điều kiện chung: doanh số lĩnh vực khác ≥ 2.000.000đ/kỳ sao kê (không tính Shopee/TikTok Shop và các MCC rủi ro 4111, 4131, 4789, 4829, 6011, 6051, 6211, 7801, 7995). Khi đạt: hoàn 10% Shopee (merchant_name chứa "SHOPEE", MID 000109900005175) nếu doanh số Shopee ≥ 2.000.000đ/kỳ; 10% TikTok Shop (MCC 5399) nếu doanh số TikTok Shop ≥ 2.000.000đ/kỳ; tổng tối đa 500.000đ/kỳ sao kê. Hệ thống giữ nhóm Gọi xe & di chuyển trong doanh số lĩnh vực khác (không tách được riêng 4111/4131/4789).';

    private const WELCOME = 'Hoàn 500.000đ khi phát sinh 5 giao dịch và chi tiêu từ 5.000.000đ trong 60 ngày kể từ ngày kích hoạt — thẻ tín dụng MB có hạn mức đầu tiên, kích hoạt từ 09/10/2026.';

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $template = PolicyTemplate::query()->system()->where('slug', 'mb-jcb-platinum')->first();
        $blueprint = $template?->currentBlueprint();

        if ($template === null || $blueprint === null) {
            return;
        }

        $excluded = $db->table('credit_card_categories')->where('scope', 'system')
            ->whereIn('slug', self::EXCLUDED_SLUGS)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if (count($excluded) !== count(self::EXCLUDED_SLUGS)) {
            throw new RuntimeException('Thiếu danh mục hệ thống để loại trừ khỏi điều kiện MB JCB Platinum.');
        }

        $payload = [
            'enabled' => true,
            'name' => self::NAME,
            'note' => 'Theo thể lệ MB JCB Platinum 09/10/2026. MCC rủi ro (vận tải 4111/4131/4789, tiền mặt, chứng khoán, cờ bạc) xem hồ sơ MCC; nhóm Gọi xe & di chuyển vẫn được tính.',
            'conditions' => [[
                'type' => 'other',
                'min_spend' => 2000000,
                'excluded_category_ids' => $excluded,
            ]],
        ];
        $service = app(SpendQualificationService::class);

        $db->transaction(function () use ($db, $template, $blueprint, $payload, $service): void {
            // Chụp cấu hình blueprint TRƯỚC khi gắn điều kiện để so với thẻ.
            $blueprintSignature = $this->signature((int) $blueprint->id);
            $blueprintHasCondition = SpendQualification::query()->where('policy_version_id', $blueprint->id)->exists();

            if (! $blueprintHasCondition) {
                $service->persistForPolicyVersion((int) $blueprint->id, $payload, null);
            }

            $cards = $db->table('credit_card_user_cards as c')
                ->join('credit_card_policies as p', 'p.id', '=', 'c.current_policy_id')
                ->where('p.template_id', $template->id)
                ->whereNull('c.deleted_at')
                ->get(['c.user_id', 'c.current_policy_id']);

            foreach ($cards as $card) {
                $policyId = (int) $card->current_policy_id;

                if (SpendQualification::query()->where('policy_version_id', $policyId)->exists()) {
                    continue; // user đã tự đặt điều kiện ⇒ đã chỉnh riêng
                }

                if (! $blueprintHasCondition && $this->signature($policyId) === $blueprintSignature) {
                    $service->persistForPolicyVersion($policyId, $payload, (int) $card->user_id);
                }
            }

            $db->table('credit_card_policy_templates')->where('id', $template->id)
                ->update(['description' => self::DESCRIPTION, 'updated_at' => now()]);

            $this->updateProfile($db, (int) $template->id);
        });
    }

    public function down(): void
    {
        $db = DB::connection($this->connection);

        SpendQualification::query()->where('name', self::NAME)->get()->each->delete();

        $rowIds = $db->table('credit_card_policy_mcc_rows')->where('category_name', self::ROW_NAME)->pluck('id');
        $db->table('credit_card_policy_mcc_row_codes')->whereIn('policy_mcc_row_id', $rowIds)->delete();
        $db->table('credit_card_policy_mcc_rows')->whereIn('id', $rowIds)->delete();
    }

    private function updateProfile($db, int $templateId): void
    {
        $profile = $db->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $templateId)->orderBy('id')->first();

        if ($profile === null) {
            return;
        }

        $db->table('credit_card_policy_mcc_profiles')->where('id', $profile->id)->update([
            'note' => self::PROFILE_NOTE,
            'welcome_offer' => self::WELCOME,
            'updated_at' => now(),
        ]);

        if ($db->table('credit_card_policy_mcc_rows')->where('policy_mcc_profile_id', $profile->id)->where('category_name', self::ROW_NAME)->exists()) {
            return;
        }

        $rowId = $db->table('credit_card_policy_mcc_rows')->insertGetId([
            'policy_mcc_profile_id' => $profile->id,
            'row_type' => 'excluded',
            'category_name' => self::ROW_NAME,
            'description' => 'Các MCC này không được tính vào doanh số lĩnh vực khác: vận tải 4111, 4131, 4789; chuyển tiền/rút tiền mặt/ngoại tệ 4829, 6011, 6051; môi giới chứng khoán 6211; sòng bạc trực tuyến, cá cược 7801, 7995.',
            'note' => 'Chỉ ghi chú: hệ thống giữ nguyên danh mục của các mã này (Gọi xe & di chuyển vẫn tính vào doanh số lĩnh vực khác).',
            'display_order' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $codeIds = $db->table('credit_card_mcc_codes')->whereIn('mcc', self::ROW_CODES)->pluck('id', 'mcc');

        foreach (self::ROW_CODES as $mcc) {
            $db->table('credit_card_policy_mcc_row_codes')->insert([
                'policy_mcc_row_id' => $rowId,
                'mcc_code_id' => $codeIds[$mcc] ?? null,
                'mcc' => $mcc,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /** Cấu hình tính tiền của một policy (bỏ id, tên, thời điểm) để so blueprint ↔ thẻ. */
    private function signature(int $policyId): string
    {
        $db = DB::connection($this->connection);
        $policy = $db->table('credit_card_policies')->where('id', $policyId)->first();
        $out = [(string) $policy->min_total_spend, (string) $policy->max_cashback_total_per_period, (string) $policy->rounding_mode];

        $tiers = $db->table('credit_card_policy_tiers')->where('policy_id', $policyId)->orderBy('sort_order')->orderBy('id')->get();

        foreach ($tiers as $tier) {
            $rules = $db->table('credit_card_policy_tier_categories')->where('tier_id', $tier->id)
                ->orderBy('scope_type')->orderBy('category_id')->orderBy('combo_id')->orderBy('spend_from')->get()
                ->map(fn ($r): array => [
                    $r->scope_type, $r->category_id, $r->combo_id, (bool) $r->counts_toward_tier_cap, (bool) $r->is_quota_category,
                    (string) $r->spend_from, (string) $r->spend_to, (string) $r->cashback_percent,
                    (string) $r->max_cashback_per_transaction, (string) $r->max_cashback_per_category_per_period,
                    (string) $r->min_transaction_amount, (bool) $r->is_enabled,
                ])->all();

            $out[] = [(string) $tier->min_total_spend, (string) $tier->max_total_spend, (string) $tier->max_cashback_per_period, $rules];
        }

        return md5(json_encode($out));
    }
};
