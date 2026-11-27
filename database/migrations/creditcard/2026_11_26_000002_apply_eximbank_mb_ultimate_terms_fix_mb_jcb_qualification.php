<?php

use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\UserCard;
use App\Services\CreditCard\CashbackRecordService;
use App\Services\CreditCard\SpendQualificationService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Đưa chính sách về thể lệ mới nhất trong hồ sơ MCC (26/11/2026, user duyệt).
 *
 * 1. Eximbank Visa Platinum Cash Back — thể lệ hiệu lực 01/09/2026 (thay bản 01/07/2025):
 *    taxi/gọi xe 4121 10%, bệnh viện 5%, giáo dục 3%, nhà hàng 3%, bảo hiểm 2%, khác 0%; tối đa
 *    500.000đ/tháng (cũ: 5/8/8/5/3/0,3%, 1.000.000đ).
 * 2. MB JCB Ultimate — thể lệ 09/10/2026: tối đa 400.000đ/LĨNH VỰC (bảo hiểm, y tế, giáo dục),
 *    tổng 800.000đ/kỳ. Migration 2026_11_21_000007 đã bỏ trần 400k của y tế + giáo dục theo bản
 *    cũ ⇒ đặt lại. Hồ sơ: nguồn mới + ưu đãi chào mừng.
 * 3. MB JCB Classic/Gold: điều kiện "lĩnh vực khác ≥ 500k" loại trừ cả "Chi tiêu không tính doanh
 *    số" — gate đã tự bỏ danh mục này khỏi tổng ⇒ bị trừ HAI lần. Gỡ khỏi danh sách loại trừ.
 * 4. Tính lại kỳ đang mở của các thẻ được đổi (kể cả 11 thẻ MB JCB Platinum đã gắn điều kiện ở
 *    migration 2026_11_26_000001, vốn chưa tính lại).
 *
 * Thẻ người dùng: chỉ đổi thẻ CHƯA chỉnh riêng — bậc/luật/trần của chính sách hiện tại giống hệt
 * blueprint (trước khi sửa) và điều kiện chi tiêu giống blueprint hoặc chưa có. Đổi TẠI CHỖ (giữ
 * id rule, như "Sửa thẻ") rồi tính lại kỳ đang mở; kỳ đã chốt không đụng. Blueprint cũng sửa tại
 * chỗ (như "Lưu lại" trong quản trị). Chạy lại an toàn: chỉ sửa khi còn đúng cấu hình cũ.
 *
 * down(): không tự hoàn tác (khôi phục từ credit-card:backup).
 */
return new class extends Migration
{
    protected $connection = 'creditcard';

    private const NO_SPEND_SLUG = 'chi-tieu-khong-tinh-doanh-so';

    private const CLASSIC_CONDITION = 'Điều kiện MB JCB: lĩnh vực khác từ 500.000đ/kỳ';

    private const PLATINUM_CONDITION = 'Điều kiện MB JCB Platinum: lĩnh vực khác từ 2.000.000đ/kỳ';

    /** @var array<string, int> */
    private array $cat = [];

    /** @var array<int, true> thẻ cần tính lại kỳ đang mở */
    private array $recalc = [];

    public function up(): void
    {
        $db = DB::connection($this->connection);
        $this->cat = $db->table('credit_card_categories')->where('scope', 'system')->pluck('id', 'slug')->map(fn ($i): int => (int) $i)->all();

        if (! isset($this->cat['y-te-benh-vien'], $this->cat['giao-duc-hoc-phi'], $this->cat['bao-hiem'])) {
            return; // DB mới chưa seed.
        }

        $db->transaction(function (): void {
            $this->eximbank();
            $this->mbUltimate();
            $this->classicQualification();
        });

        foreach ($this->platinumCards() as $cardId) {
            $this->recalc[$cardId] = true;
        }

        $records = app(CashbackRecordService::class);
        foreach (array_keys($this->recalc) as $cardId) {
            $card = UserCard::query()->find($cardId);
            if ($card !== null) {
                $records->recalculateOpenPeriods($card);
            }
        }
    }

    public function down(): void
    {
        // Không tự hoàn tác; khôi phục qua credit-card:backup.
    }

    private function eximbank(): void
    {
        $c = $this->cat;
        $old = [$c['y-te-benh-vien'] => '8.000', $c['giao-duc-hoc-phi'] => '8.000', $c['am-thuc-an-uong'] => '5.000', $c['goi-xe-di-chuyen'] => '5.000', $c['bao-hiem'] => '3.000'];
        $new = [$c['y-te-benh-vien'] => '5.000', $c['giao-duc-hoc-phi'] => '3.000', $c['am-thuc-an-uong'] => '3.000', $c['goi-xe-di-chuyen'] => '10.000', $c['bao-hiem'] => '2.000'];

        $this->applyToTemplate('eximbank-visa-platinum-cashback',
            fn (int $policyId): bool => $this->rates($policyId) === $this->sorted($old + ['other' => '0.300']),
            function (int $policyId) use ($new): void {
                $db = DB::connection($this->connection);
                $tierIds = $db->table('credit_card_policy_tiers')->where('policy_id', $policyId)->pluck('id');
                foreach ($new as $categoryId => $percent) {
                    $db->table('credit_card_policy_tier_categories')->whereIn('tier_id', $tierIds)->where('scope_type', 'category')
                        ->where('category_id', $categoryId)->update(['cashback_percent' => $percent, 'updated_at' => now()]);
                }
                $db->table('credit_card_policy_tier_categories')->whereIn('tier_id', $tierIds)->where('scope_type', 'other')
                    ->update(['cashback_percent' => '0.000', 'updated_at' => now()]);
                $db->table('credit_card_policy_tiers')->whereIn('id', $tierIds)->where('max_cashback_per_period', 1000000)
                    ->update(['max_cashback_per_period' => '500000.00', 'updated_at' => now()]);
            });

        $this->updateTemplateAndProfile('eximbank-visa-platinum-cashback',
            'Eximbank Visa Platinum Cash Back (thể lệ hiệu lực 01/09/2026): taxi/gọi xe công nghệ (MCC 4121) 10%, bệnh viện (8062) 5%, giáo dục (8211, 8220, 8299) 3%, nhà hàng (5812–5814) 3%, bảo hiểm (6300) 2%, chi tiêu khác 0%; tối đa 500.000đ/tháng dương lịch. Mức tối thiểu để được hoàn 100.000đ/tháng không cấu hình.',
            'Nguồn: Eximbank — "Điều kiện và điều khoản chương trình hoàn tiền cho chủ thẻ Visa Platinum Cash Back" (có hiệu lực từ 01/09/2026, thay bản 01/07/2025; file đính kèm). Taxi/gọi xe công nghệ 10%, bệnh viện 5%, giáo dục 3%, nhà hàng 3%, bảo hiểm 2%, chi tiêu khác 0%. Tính theo tháng dương lịch (ngày 1 đến cuối tháng); tối đa 500.000đ/tháng, phần vượt không cộng dồn; mức tối thiểu để hoàn tiền 100.000đ/tháng; tiền hoàn ghi có vào ngày làm việc cuối cùng của tháng kế tiếp. Không hoàn giao dịch không có MCC (QR, thanh toán hoá đơn qua Edigi). Biểu phí thẻ Eximbank hiệu lực 10/02/2025.',
            null);
    }

    private function mbUltimate(): void
    {
        $health = $this->cat['y-te-benh-vien'];
        $education = $this->cat['giao-duc-hoc-phi'];

        $this->applyToTemplate('mb-ultimate-jcb',
            fn (int $policyId): bool => $this->categoryCaps($policyId, [$health, $education]) === [null, null]
                && $this->categoryCaps($policyId, [$this->cat['bao-hiem']]) === ['400000.00'],
            function (int $policyId) use ($health, $education): void {
                $db = DB::connection($this->connection);
                $db->table('credit_card_policy_tier_categories')
                    ->whereIn('tier_id', $db->table('credit_card_policy_tiers')->where('policy_id', $policyId)->pluck('id'))
                    ->where('scope_type', 'category')->whereIn('category_id', [$health, $education])
                    ->whereNull('max_cashback_per_category_per_period')
                    ->update(['max_cashback_per_category_per_period' => '400000.00', 'updated_at' => now()]);
            },
            copyQualification: true);

        $this->updateTemplateAndProfile('mb-ultimate-jcb',
            'MB Ultimate JCB (thể lệ áp dụng từ 09/10/2026): khi doanh số lĩnh vực khác từ 2.000.000đ/kỳ, hoàn 10% bảo hiểm, y tế, giáo dục — tối đa 400.000đ mỗi lĩnh vực, tổng tối đa 800.000đ/kỳ sao kê.',
            'Nguồn: MB — "Thể lệ hoàn tiền thẻ MB JCB Ultimate" áp dụng từ 09/10/2026 (file đính kèm; thay thể lệ 01/11/2025). Điều kiện: doanh số lĩnh vực khác ≥ 2.000.000đ/kỳ sao kê (không tính lĩnh vực được hoàn và MCC rủi ro 4111, 4131, 4789, 4829, 6011, 6051, 6211, 7801, 7995). Hoàn 10% Bảo hiểm (5960, 6300, bảo hiểm MBAL/MIC trên App MBBank), Y tế (4119, 5047, 5122, 5912, 5975, 5976, 8011, 8021, 8031, 8041–8044, 8049, 8050, 8062, 8071, 8082, 8099), Giáo dục (7295, 8211, 8220, 8241, 8244, 8249, 8299, 8351); tối đa 400.000đ/lĩnh vực/kỳ, tổng tối đa 800.000đ/kỳ sao kê.',
            'Hoàn 2.000.000đ khi phát sinh 5 giao dịch và chi tiêu từ 30.000.000đ trong 60 ngày kể từ ngày kích hoạt — thẻ tín dụng MB có hạn mức đầu tiên, kích hoạt từ 09/10/2026.');
    }

    private function classicQualification(): void
    {
        $db = DB::connection($this->connection);
        $noSpend = $this->cat[self::NO_SPEND_SLUG] ?? null;
        if ($noSpend === null) {
            return;
        }

        $rows = $db->table('credit_card_spend_qualifications as q')
            ->join('credit_card_spend_qualification_conditions as c', 'c.qualification_id', '=', 'q.id')
            ->join('credit_card_spend_qualification_condition_excluded_categories as e', 'e.condition_id', '=', 'c.id')
            ->where('q.name', self::CLASSIC_CONDITION)->where('e.category_id', $noSpend)
            ->get(['e.id', 'q.policy_version_id']);

        $db->table('credit_card_spend_qualification_condition_excluded_categories')->whereIn('id', $rows->pluck('id'))->delete();

        foreach ($db->table('credit_card_user_cards')->whereIn('current_policy_id', $rows->pluck('policy_version_id'))->pluck('id') as $cardId) {
            $this->recalc[(int) $cardId] = true;
        }
    }

    /**
     * Sửa blueprint + chính sách hiện tại của thẻ chưa chỉnh riêng.
     *
     * @param  callable(int): bool  $isOld  cấu hình còn là bản cũ
     * @param  callable(int): void  $apply
     */
    private function applyToTemplate(string $slug, callable $isOld, callable $apply, bool $copyQualification = false): void
    {
        $db = DB::connection($this->connection);
        $template = PolicyTemplate::query()->system()->where('slug', $slug)->first();
        $blueprint = $template?->currentBlueprint();

        if ($blueprint === null || ! $isOld((int) $blueprint->id)) {
            return;
        }

        $rulesSig = $this->signature((int) $blueprint->id);
        $qualificationSig = $this->qualificationSignature((int) $blueprint->id);
        $service = app(SpendQualificationService::class);

        $cards = $db->table('credit_card_user_cards as c')
            ->join('credit_card_policies as p', 'p.id', '=', 'c.current_policy_id')
            ->where('p.template_id', $template->id)->whereNull('c.deleted_at')->where('p.is_locked', false)
            ->get(['c.id', 'c.user_id', 'c.current_policy_id']);

        foreach ($cards as $card) {
            $policyId = (int) $card->current_policy_id;
            $cardQualification = $this->qualificationSignature($policyId);

            if ($this->signature($policyId) !== $rulesSig || ($cardQualification !== null && $cardQualification !== $qualificationSig)) {
                continue; // đã chỉnh riêng
            }

            $apply($policyId);

            if ($copyQualification && $cardQualification === null && $qualificationSig !== null) {
                $payload = $service->payloadForPolicyVersion((int) $blueprint->id);
                $service->persistForPolicyVersion($policyId, [
                    'enabled' => $payload['enabled'],
                    'name' => $payload['name'],
                    'note' => $payload['note'],
                    'source_template_id' => $payload['source_template_id'],
                    'conditions' => $payload['conditions'],
                ], (int) $card->user_id);
            }

            $this->recalc[(int) $card->id] = true;
        }

        $apply((int) $blueprint->id);
    }

    private function updateTemplateAndProfile(string $slug, string $description, string $note, ?string $welcome): void
    {
        $db = DB::connection($this->connection);
        $templateId = $db->table('credit_card_policy_templates')->where('scope', 'system')->where('slug', $slug)->value('id');
        if ($templateId === null) {
            return;
        }

        $db->table('credit_card_policy_templates')->where('id', $templateId)->update(['description' => $description, 'updated_at' => now()]);
        $db->table('credit_card_policy_mcc_profiles')->where('policy_template_id', $templateId)
            ->update(['note' => $note, 'updated_at' => now()] + ($welcome === null ? [] : ['welcome_offer' => $welcome]));
    }

    /** @return array<int|string, string> category_id ⇒ % (rule danh mục) + 'other' ⇒ % */
    private function rates(int $policyId): array
    {
        $db = DB::connection($this->connection);
        $rules = $db->table('credit_card_policy_tier_categories')
            ->whereIn('tier_id', $db->table('credit_card_policy_tiers')->where('policy_id', $policyId)->pluck('id'))->get();
        $out = [];
        foreach ($rules as $rule) {
            $out[$rule->scope_type === 'other' ? 'other' : (int) $rule->category_id] = number_format((float) $rule->cashback_percent, 3, '.', '');
        }

        return $this->sorted($out);
    }

    /**
     * @param  array<int|string, string>  $map
     * @return array<int|string, string>
     */
    private function sorted(array $map): array
    {
        ksort($map, SORT_STRING);

        return $map;
    }

    /**
     * @param  array<int, int>  $categoryIds
     * @return array<int, string|null>
     */
    private function categoryCaps(int $policyId, array $categoryIds): array
    {
        $db = DB::connection($this->connection);

        return $db->table('credit_card_policy_tier_categories')
            ->whereIn('tier_id', $db->table('credit_card_policy_tiers')->where('policy_id', $policyId)->pluck('id'))
            ->where('scope_type', 'category')->whereIn('category_id', $categoryIds)
            ->orderBy('category_id')->pluck('max_cashback_per_category_per_period')
            ->map(fn ($v): ?string => $v === null ? null : number_format((float) $v, 2, '.', ''))->all();
    }

    /** @return array<int, int> */
    private function platinumCards(): array
    {
        $db = DB::connection($this->connection);
        $policyIds = $db->table('credit_card_spend_qualifications')->where('name', self::PLATINUM_CONDITION)->pluck('policy_version_id');

        return $db->table('credit_card_user_cards')->whereIn('current_policy_id', $policyIds)->whereNull('deleted_at')
            ->pluck('id')->map(fn ($id): int => (int) $id)->all();
    }

    private function qualificationSignature(int $policyId): ?string
    {
        $payload = app(SpendQualificationService::class)->payloadForPolicyVersion($policyId);
        if ($payload === null) {
            return null;
        }

        $conditions = array_map(function (array $c): array {
            $excluded = $c['excluded_category_ids'] ?? [];
            sort($excluded);

            return [$c['type'], $c['category_id'], (string) $c['min_spend'], $excluded];
        }, $payload['conditions']);

        return md5(json_encode([(bool) $payload['enabled'], $conditions]));
    }

    /** Cấu hình tính tiền của một policy (bỏ id, tên, thứ tự, thời điểm, điều kiện). */
    private function signature(int $policyId): string
    {
        $db = DB::connection($this->connection);
        $policy = $db->table('credit_card_policies')->where('id', $policyId)->first();
        $out = [(string) $policy->min_total_spend, (string) $policy->max_cashback_total_per_period, (string) $policy->rounding_mode];

        foreach ($db->table('credit_card_policy_tiers')->where('policy_id', $policyId)->orderBy('sort_order')->orderBy('id')->get() as $tier) {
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
