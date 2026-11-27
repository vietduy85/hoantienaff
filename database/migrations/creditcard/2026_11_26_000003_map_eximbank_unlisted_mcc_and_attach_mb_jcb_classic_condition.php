<?php

use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\UserCard;
use App\Services\CreditCard\CardPolicyTemplateMatch;
use App\Services\CreditCard\CashbackRecordService;
use App\Services\CreditCard\PolicyMccCategoryMapBuilder;
use App\Services\CreditCard\SpendQualificationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Tiếp theo 2026_11_26_000002 (26/11/2026, user duyệt).
 *
 * 1. Eximbank Visa Platinum Cash Back: thể lệ 01/09/2026 chỉ hoàn đúng các MCC trong hồ sơ (bệnh
 *    viện 8062, giáo dục 8211/8220/8299, nhà hàng 5812–5814, taxi 4121, bảo hiểm 6300). MCC khác
 *    có danh mục mặc định thuộc 5 nhóm đó (xe buýt, bác sĩ, tiệm bánh, trường dạy nghề…) ⇒ ánh xạ
 *    tay về "Chi tiêu khác" (0%), như Liobank. Chỉ ảnh hưởng giao dịch lưu SAU khi chạy, trên thẻ
 *    dùng đúng mẫu (đã kiểm tra 26/11/2026: không có giao dịch cũ nào dùng các mã này).
 * 2. MB JCB Classic/Gold: thẻ tạo trước khi mẫu có điều kiện "lĩnh vực khác từ 500.000đ/kỳ" và
 *    chính sách còn giống mẫu ⇒ chép điều kiện của blueprint, rồi tính lại kỳ đang mở.
 *
 * Chạy lại an toàn. down(): gỡ ánh xạ tay đã thêm ở (1); điều kiện ở (2) khôi phục qua
 * credit-card:backup.
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const EXIMBANK = 'eximbank-visa-platinum-cashback';

    private const CLASSIC = 'mb-jcb-classic-gold';

    private const MAP_NOTE = 'Eximbank (thể lệ 01/09/2026): chỉ hoàn đúng MCC trong hồ sơ; mã này ngoài danh sách ⇒ Chi tiêu khác.';

    public function up(): void
    {
        $this->mapEximbankUnlistedCodes();
        $this->attachClassicCondition();
    }

    public function down(): void
    {
        $templateId = $this->templateId(self::EXIMBANK);
        if ($templateId !== null) {
            DB::connection($this->connection)->table('credit_card_policy_mcc_category_maps')
                ->where('policy_template_id', $templateId)->where('source', 'admin')->where('note', self::MAP_NOTE)->delete();
        }
    }

    private function mapEximbankUnlistedCodes(): void
    {
        $db = DB::connection($this->connection);
        $template = PolicyTemplate::query()->system()->where('slug', self::EXIMBANK)->first();
        $blueprint = $template === null ? null : ($template->defaultBlueprint() ?? $template->currentBlueprint());
        $otherId = $db->table('credit_card_categories')->where('scope', 'system')->where('slug', 'chi-tieu-khac')->value('id');

        $profileIds = $template === null ? collect() : $db->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $template->id)->pluck('id')
            ->merge($db->table('credit_card_policy_mcc_profile_template_links')->where('policy_template_id', $template->id)->pluck('policy_mcc_profile_id'));
        if ($blueprint === null || $otherId === null || $profileIds->isEmpty()) {
            return; // DB mới chưa có mẫu/hồ sơ.
        }

        $ruleCategories = $db->table('credit_card_policy_tier_categories')
            ->whereIn('tier_id', $db->table('credit_card_policy_tiers')->where('policy_id', $blueprint->id)->pluck('id'))
            ->where('scope_type', 'category')->whereNotNull('category_id')->pluck('category_id')->unique();

        $listed = $db->table('credit_card_policy_mcc_row_codes as c')
            ->join('credit_card_policy_mcc_rows as r', 'r.id', '=', 'c.policy_mcc_row_id')
            ->whereIn('r.policy_mcc_profile_id', $profileIds)
            ->pluck('c.mcc')->map(fn ($m): string => (string) $m)->unique()->all();

        $hasAdmin = $db->table('credit_card_policy_mcc_category_maps')->where('policy_template_id', $template->id)
            ->where('source', 'admin')->pluck('mcc')->map(fn ($m): string => (string) $m)->flip();

        $codes = $db->table('credit_card_mcc_codes')->whereIn('default_category_id', $ruleCategories)
            ->pluck('mcc')->map(fn ($m): string => (string) $m)
            ->reject(fn (string $mcc): bool => in_array($mcc, $listed, true) || isset($hasAdmin[$mcc]));

        $now = now();
        foreach ($codes as $mcc) {
            $db->table('credit_card_policy_mcc_category_maps')->insert([
                'policy_template_id' => $template->id,
                'mcc' => $mcc,
                'category_id' => $otherId,
                'is_primary' => true,
                'source' => 'admin',
                'policy_mcc_row_id' => null,
                'note' => self::MAP_NOTE,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        app(PolicyMccCategoryMapBuilder::class)->build($template->refresh(), true);
    }

    private function attachClassicCondition(): void
    {
        $template = PolicyTemplate::query()->system()->where('slug', self::CLASSIC)->first();
        $blueprint = $template === null ? null : ($template->defaultBlueprint() ?? $template->currentBlueprint());
        if ($blueprint === null) {
            return;
        }

        $service = app(SpendQualificationService::class);
        $payload = $service->payloadForPolicyVersion((int) $blueprint->id);
        if (empty($payload['enabled']) || empty($payload['conditions'])) {
            return; // Mẫu chưa có điều kiện.
        }

        $db = DB::connection($this->connection);
        $match = app(CardPolicyTemplateMatch::class);
        $cards = UserCard::query()->whereNull('deleted_at')
            ->whereIn('current_policy_id', $db->table('credit_card_policies')->where('template_id', $template->id)
                ->whereNotNull('user_card_id')->where('is_locked', false)->pluck('id'))
            ->get();

        foreach ($cards as $card) {
            $policyId = (int) $card->current_policy_id;
            if ($db->table('credit_card_spend_qualifications')->where('policy_version_id', $policyId)->exists()
                || $match->classify($card)['status'] !== CardPolicyTemplateMatch::DEFAULT) {
                continue; // đã có điều kiện riêng hoặc đã chỉnh chính sách
            }

            $service->persistForPolicyVersion($policyId, [
                'enabled' => $payload['enabled'],
                'name' => $payload['name'],
                'note' => $payload['note'],
                'source_template_id' => $payload['source_template_id'],
                'conditions' => $payload['conditions'],
            ], (int) $card->user_id);

            app(CashbackRecordService::class)->recalculateOpenPeriods($card->refresh());
        }
    }

    private function templateId(string $slug): ?int
    {
        $id = DB::connection($this->connection)->table('credit_card_policy_templates')
            ->where('scope', 'system')->where('slug', $slug)->value('id');

        return $id === null ? null : (int) $id;
    }
};
