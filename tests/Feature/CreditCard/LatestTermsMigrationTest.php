<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTier;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\CreditCard\SpendQualification;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use App\Services\CreditCard\MccCategoryResolver;
use App\Services\CreditCard\PolicyCloneService;
use App\Services\CreditCard\PolicyService;
use App\Services\CreditCard\SpendQualificationService;
use Carbon\CarbonImmutable;
use Database\Seeders\CreditCardSeeder;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Migration 2026_11_26_000002: Eximbank + MB JCB Ultimate theo thể lệ mới nhất, áp cho thẻ chưa
 * chỉnh riêng; gỡ "Chi tiêu không tính doanh số" khỏi loại trừ của điều kiện MB JCB Classic/Gold.
 */
class LatestTermsMigrationTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private const MIGRATION = 'database/migrations/creditcard/2026_11_26_000002_apply_eximbank_mb_ultimate_terms_fix_mb_jcb_qualification.php';

    private const MIGRATION_FOLLOW_UP = 'database/migrations/creditcard/2026_11_26_000003_map_eximbank_unlisted_mcc_and_attach_mb_jcb_classic_condition.php';

    private User $user;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
        app(CreditCardSeeder::class)->run();
        $this->user = User::factory()->create();
    }

    #[Test]
    public function eximbank_old_rates_move_to_the_2026_09_terms_on_blueprint_and_unmodified_cards_only(): void
    {
        $template = $this->template('eximbank-visa-platinum-cashback');
        $blueprint = $template->currentBlueprint();
        // Dựng lại cấu hình cũ (thể lệ 01/07/2025) như DB đang chạy.
        $this->setRates($blueprint->id, ['y-te-benh-vien' => '8.000', 'giao-duc-hoc-phi' => '8.000', 'am-thuc-an-uong' => '5.000', 'goi-xe-di-chuyen' => '5.000', 'bao-hiem' => '3.000'], '0.300', '1000000.00');

        $plain = $this->cardFrom($template);
        $custom = $this->cardFrom($template);
        $this->setRates((int) $custom->fresh()->current_policy_id, ['bao-hiem' => '4.000'], null, null);

        (require base_path(self::MIGRATION))->up();

        $expected = ['am-thuc-an-uong' => '3.000', 'bao-hiem' => '2.000', 'giao-duc-hoc-phi' => '3.000', 'goi-xe-di-chuyen' => '10.000', 'other' => '0.000', 'y-te-benh-vien' => '5.000'];
        $this->assertSame($expected, $this->rates($blueprint->id));
        $this->assertSame($expected, $this->rates((int) $plain->fresh()->current_policy_id));
        $this->assertSame('500000.00', PolicyTier::query()->where('policy_id', $plain->fresh()->current_policy_id)->value('max_cashback_per_period'));
        $this->assertSame('4.000', $this->rates((int) $custom->fresh()->current_policy_id)['bao-hiem'], 'Thẻ đã chỉnh riêng giữ nguyên.');
        $this->assertSame('8.000', $this->rates((int) $custom->fresh()->current_policy_id)['y-te-benh-vien']);
        $this->assertStringContainsString('01/09/2026', (string) $template->fresh()->description);

        // Chạy lại: không đổi gì thêm.
        (require base_path(self::MIGRATION))->up();
        $this->assertSame($expected, $this->rates($blueprint->id));
    }

    #[Test]
    public function mb_ultimate_gets_400k_per_field_and_the_blueprint_condition_on_unmodified_cards(): void
    {
        $template = $this->makeSystemTemplate(['slug' => 'mb-ultimate-jcb', 'name' => 'MB Ultimate JCB']);
        $rule = fn (string $slug, ?string $cap): array => [
            'scope_type' => 'category', 'category_id' => $this->category($slug), 'cashback_percent' => '10.000',
            'max_cashback_per_category_per_period' => $cap, 'counts_toward_tier_cap' => true,
        ];
        $blueprint = app(PolicyService::class)->createSystemVersion($template, CarbonImmutable::parse('2026-09-30'), [
            'tiers' => [['name' => 'Bậc 1', 'min_total_spend' => 0, 'max_cashback_per_period' => '800000.00',
                'rules' => [$rule('bao-hiem', '400000.00'), $rule('y-te-benh-vien', null), $rule('giao-duc-hoc-phi', null)]]],
        ]);
        $condition = ['enabled' => true, 'conditions' => [['type' => 'other', 'min_spend' => 2000000, 'excluded_category_ids' => [$this->category('bao-hiem')]]]];

        $withoutCondition = $this->cardFrom($template);                    // tạo trước khi admin gắn điều kiện
        app(SpendQualificationService::class)->persistForPolicyVersion($blueprint->id, $condition, null);
        $withCondition = $this->cardFrom($template);                       // đã có bản sao điều kiện
        $ownCondition = $this->cardFrom($template);
        app(SpendQualificationService::class)->persistForPolicyVersion((int) $ownCondition->fresh()->current_policy_id,
            ['enabled' => true, 'conditions' => [['type' => 'other', 'min_spend' => 3000000, 'excluded_category_ids' => []]]], $this->user->id);

        (require base_path(self::MIGRATION))->up();

        foreach ([$blueprint->id, $withoutCondition->fresh()->current_policy_id, $withCondition->fresh()->current_policy_id] as $policyId) {
            $this->assertSame(['400000.00', '400000.00', '400000.00'], $this->caps((int) $policyId));
        }
        $this->assertTrue(SpendQualification::query()->where('policy_version_id', $withoutCondition->fresh()->current_policy_id)->exists(), 'Thẻ chưa có điều kiện nhận điều kiện của blueprint.');
        $this->assertSame(['400000.00', null, null], $this->caps((int) $ownCondition->fresh()->current_policy_id), 'Thẻ có điều kiện riêng không bị đụng.');
    }

    #[Test]
    public function classic_condition_no_longer_excludes_the_no_spend_category_twice(): void
    {
        $template = $this->template('mb-jcb-classic-gold');
        $blueprint = $template->defaultBlueprint() ?? $template->currentBlueprint();
        $excluded = [$this->category('goi-xe-di-chuyen'), $this->category('chi-tieu-khong-tinh-doanh-so')];
        app(SpendQualificationService::class)->persistForPolicyVersion($blueprint->id, [
            'enabled' => true, 'name' => 'Điều kiện MB JCB: lĩnh vực khác từ 500.000đ/kỳ',
            'conditions' => [['type' => 'other', 'min_spend' => 500000, 'excluded_category_ids' => $excluded]],
        ], null);
        $card = $this->cardFrom($template);

        (require base_path(self::MIGRATION))->up();

        foreach ([$blueprint->id, (int) $card->fresh()->current_policy_id] as $policyId) {
            $payload = app(SpendQualificationService::class)->payloadForPolicyVersion($policyId);
            $this->assertSame([$this->category('goi-xe-di-chuyen')], $payload['conditions'][0]['excluded_category_ids']);
        }
    }

    #[Test]
    public function eximbank_codes_outside_the_profile_map_to_other_spend(): void
    {
        $template = $this->template('eximbank-visa-platinum-cashback');
        // MCC master của test trống ⇒ tạo vài mã với danh mục mặc định như DB thật.
        foreach (['8062' => 'y-te-benh-vien', '8011' => 'y-te-benh-vien', '4121' => 'goi-xe-di-chuyen', '4131' => 'goi-xe-di-chuyen', '5462' => 'am-thuc-an-uong', '5812' => 'am-thuc-an-uong', '5411' => 'sieu-thi-tien-loi'] as $mcc => $slug) {
            MccCode::query()->updateOrCreate(['mcc' => (string) $mcc], ['description_vi' => 'MCC '.$mcc, 'verification_status' => MccCode::STATUS_UNVERIFIED, 'default_category_id' => $this->category($slug)]);
        }
        (require base_path('database/migrations/creditcard/2026_11_20_000002_seed_msb_travel_and_eximbank_cashback_profiles.php'))->up();

        (require base_path(self::MIGRATION_FOLLOW_UP))->up();
        (require base_path(self::MIGRATION_FOLLOW_UP))->up(); // chạy lại không nhân đôi

        $maps = fn (string $mcc): array => DB::connection('creditcard')->table('credit_card_policy_mcc_category_maps')
            ->where('policy_template_id', $template->id)->where('mcc', $mcc)->pluck('category_id')->map(fn ($id): int => (int) $id)->all();
        $other = $this->category('chi-tieu-khac');
        foreach (['8011', '4131', '5462'] as $mcc) {
            $this->assertSame([$other], $maps($mcc), "MCC $mcc ngoài hồ sơ ⇒ Chi tiêu khác.");
        }
        $this->assertSame([$this->category('y-te-benh-vien')], $maps('8062'));
        $this->assertSame([$this->category('goi-xe-di-chuyen')], $maps('4121'));
        $this->assertSame([], $maps('5411'), 'Danh mục không có rule ⇒ không cần ánh xạ (đã là Chi tiêu khác).');

        // User chọn "Y tế" cho phòng khám 8011 ⇒ đổi về Chi tiêu khác; bệnh viện 8062 giữ.
        $resolver = app(MccCategoryResolver::class);
        $this->assertSame($other, $resolver->resolve((int) $template->id, '8011', $this->category('y-te-benh-vien'))['category_id']);
        $this->assertSame(MccCategoryResolver::KEPT, $resolver->resolve((int) $template->id, '8062', $this->category('y-te-benh-vien'))['status']);

        (require base_path(self::MIGRATION_FOLLOW_UP))->down();
        $this->assertSame([], $maps('8011'));
        $this->assertSame([$this->category('y-te-benh-vien')], $maps('8062'), 'down() chỉ gỡ ánh xạ tay đã thêm.');
    }

    #[Test]
    public function classic_cards_without_a_condition_get_the_blueprint_condition_unless_customized(): void
    {
        $template = $this->template('mb-jcb-classic-gold');
        $blueprint = $template->defaultBlueprint() ?? $template->currentBlueprint();

        $plain = $this->cardFrom($template);       // tạo trước khi mẫu có điều kiện
        $customized = $this->cardFrom($template);
        $ruleId = PolicyTierCategory::query()->whereIn('tier_id', PolicyTier::query()->where('policy_id', $customized->fresh()->current_policy_id)->pluck('id'))
            ->where('scope_type', 'category')->value('id');
        PolicyTierCategory::query()->whereKey($ruleId)->update(['cashback_percent' => '7.000']);

        app(SpendQualificationService::class)->persistForPolicyVersion($blueprint->id, [
            'enabled' => true, 'name' => 'Điều kiện MB JCB: lĩnh vực khác từ 500.000đ/kỳ',
            'conditions' => [['type' => 'other', 'min_spend' => 500000, 'excluded_category_ids' => [$this->category('goi-xe-di-chuyen')]]],
        ], null);

        (require base_path(self::MIGRATION_FOLLOW_UP))->up();
        (require base_path(self::MIGRATION_FOLLOW_UP))->up();

        $plainPolicy = (int) $plain->fresh()->current_policy_id;
        $this->assertSame(1, SpendQualification::query()->where('policy_version_id', $plainPolicy)->count());
        $payload = app(SpendQualificationService::class)->payloadForPolicyVersion($plainPolicy);
        $this->assertSame(500000, (int) $payload['conditions'][0]['min_spend']);
        $this->assertSame([$this->category('goi-xe-di-chuyen')], $payload['conditions'][0]['excluded_category_ids']);
        $this->assertFalse(SpendQualification::query()->where('policy_version_id', $customized->fresh()->current_policy_id)->exists(), 'Thẻ đã chỉnh riêng giữ nguyên.');
    }

    #[Test]
    public function mb_jcb_platinum_shopee_tiktok_rules_get_the_500k_cap_unless_the_user_set_one(): void
    {
        $template = $this->template('mb-jcb-platinum');
        $blueprint = $template->defaultBlueprint() ?? $template->currentBlueprint();
        $plain = $this->cardFrom($template);
        $custom = $this->cardFrom($template);
        $rulesOf = fn (int $policyId) => PolicyTierCategory::query()->whereIn('tier_id', PolicyTier::query()->where('policy_id', $policyId)->pluck('id'))
            ->whereIn('category_id', [$this->category('shopee'), $this->category('tiktok')]);
        // Dựng lại trạng thái trước migration: chưa có trần danh mục; thẻ custom tự đặt 300k.
        foreach ([$blueprint->id, (int) $plain->fresh()->current_policy_id] as $policyId) {
            $rulesOf((int) $policyId)->update(['max_cashback_per_category_per_period' => null]);
        }
        $rulesOf((int) $custom->fresh()->current_policy_id)->update(['max_cashback_per_category_per_period' => '300000.00']);

        $migration = require base_path('database/migrations/creditcard/2026_11_26_000004_set_mb_jcb_platinum_category_caps.php');
        $migration->up();

        $caps = fn (int $policyId): array => $rulesOf($policyId)->pluck('max_cashback_per_category_per_period')
            ->map(fn ($v): string => number_format((float) $v, 2, '.', ''))->all();
        $this->assertSame(['500000.00', '500000.00'], $caps((int) $blueprint->id));
        $this->assertSame(['500000.00', '500000.00'], $caps((int) $plain->fresh()->current_policy_id));
        $this->assertSame(['300000.00', '300000.00'], $caps((int) $custom->fresh()->current_policy_id), 'Trần user tự đặt giữ nguyên.');

        $migration->down();
        $this->assertSame([null, null], $rulesOf((int) $blueprint->id)->pluck('max_cashback_per_category_per_period')->all());
    }

    private function template(string $slug): PolicyTemplate
    {
        return PolicyTemplate::query()->system()->where('slug', $slug)->firstOrFail();
    }

    private function category(string $slug): int
    {
        return (int) Category::query()->where('scope', Category::SCOPE_SYSTEM)->where('slug', $slug)->value('id');
    }

    private function cardFrom(PolicyTemplate $template): UserCard
    {
        $card = $this->makeUserCard($this->user->id);
        app(PolicyCloneService::class)->attachTemplateToCard($card, $template->fresh(), CarbonImmutable::parse('2026-11-20'));

        return $card;
    }

    /** @param array<string, string> $rates */
    private function setRates(int $policyId, array $rates, ?string $other, ?string $cap): void
    {
        $tierIds = PolicyTier::query()->where('policy_id', $policyId)->pluck('id');
        foreach ($rates as $slug => $percent) {
            PolicyTierCategory::query()->whereIn('tier_id', $tierIds)->where('category_id', $this->category($slug))->update(['cashback_percent' => $percent]);
        }
        if ($other !== null) {
            PolicyTierCategory::query()->whereIn('tier_id', $tierIds)->where('scope_type', 'other')->update(['cashback_percent' => $other]);
        }
        if ($cap !== null) {
            PolicyTier::query()->whereIn('id', $tierIds)->update(['max_cashback_per_period' => $cap]);
        }
    }

    /** @return array<string, string> */
    private function rates(int $policyId): array
    {
        $slugs = Category::query()->pluck('slug', 'id');
        $out = [];
        foreach (PolicyTierCategory::query()->whereIn('tier_id', PolicyTier::query()->where('policy_id', $policyId)->pluck('id'))->get() as $rule) {
            $out[$rule->scope_type === 'other' ? 'other' : $slugs[$rule->category_id]] = (string) $rule->cashback_percent;
        }
        ksort($out);

        return $out;
    }

    /** @return array<int, string|null> bảo hiểm, y tế, giáo dục */
    private function caps(int $policyId): array
    {
        $rules = PolicyTierCategory::query()->whereIn('tier_id', PolicyTier::query()->where('policy_id', $policyId)->pluck('id'))
            ->whereNotNull('category_id')->pluck('max_cashback_per_category_per_period', 'category_id');

        return array_map(fn (string $slug): ?string => $rules[$this->category($slug)] === null ? null : (string) $rules[$this->category($slug)],
            ['bao-hiem', 'y-te-benh-vien', 'giao-duc-hoc-phi']);
    }
}
