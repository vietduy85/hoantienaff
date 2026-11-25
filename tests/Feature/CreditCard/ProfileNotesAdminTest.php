<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\CategoryCombo;
use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\PolicyMccCategoryMap;
use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyTierCategory;
use App\Models\User;
use App\Services\CreditCard\PolicyService;
use Database\Seeders\CreditCardSeeder;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Thêm MSB Visa Travel + Eximbank Visa Platinum Cash Back (migration hồ sơ 20/11/2026) và trang
 * quản trị "Lưu ý hồ sơ" (thông tin còn thiếu của từng mẫu thẻ + ghi chú admin tự sửa).
 */
class ProfileNotesAdminTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private const MIGRATION = 'database/migrations/creditcard/2026_11_20_000002_seed_msb_travel_and_eximbank_cashback_profiles.php';

    private const FLEXCARD_MIGRATION = 'database/migrations/creditcard/2026_11_20_000003_seed_seabank_flexcard_profile.php';

    private const LPB_COMBO_MIGRATION = 'database/migrations/creditcard/2026_11_21_000001_create_lpbank_tinh_hoa_combo.php';

    private const LPB_PROFILE_MIGRATION = 'database/migrations/creditcard/2026_11_21_000002_seed_lpbank_tinh_hoa_profile.php';

    private const BEAUTY_COMBO_MIGRATION = 'database/migrations/creditcard/2026_11_21_000003_create_beauty_care_combo.php';

    private const VIB_SEA_MIGRATION = 'database/migrations/creditcard/2026_11_21_000004_seed_vib_seabank_cashback_profiles.php';

    private User $admin;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::create(['name' => 'credit-cards.view']);
        Permission::create(['name' => 'credit-cards.manage']);
        Role::create(['name' => 'Admin'])->givePermissionTo(['credit-cards.view', 'credit-cards.manage']);
        Role::create(['name' => 'Operator'])->givePermissionTo(['credit-cards.view']);

        $this->admin = User::factory()->create()->assignRole('Admin');
    }

    private function seedCardsAndProfiles(): void
    {
        app(CreditCardSeeder::class)->run();

        foreach (['5812', '5813', '5814', '7011', '4511', '4582', '4121', '4131', '4011', '4111', '4112', '4789', '5309', '4722', '8062', '8211', '8220', '8299', '6300'] as $code) {
            MccCode::query()->firstOrCreate(['mcc' => $code], ['description_vi' => 'MCC '.$code, 'verification_status' => MccCode::STATUS_UNVERIFIED]);
        }

        (require base_path(self::MIGRATION))->up();
    }

    private function template(string $slug): PolicyTemplate
    {
        return PolicyTemplate::query()->system()->where('slug', $slug)->firstOrFail();
    }

    private function categoryId(string $slug): int
    {
        return (int) Category::query()->where('scope', Category::SCOPE_SYSTEM)->where('slug', $slug)->value('id');
    }

    // ------------------------------------------------------------------
    // Migration hồ sơ 2 thẻ mới
    // ------------------------------------------------------------------

    #[Test]
    public function migration_seeds_profiles_specs_cycle_and_notes_for_the_two_new_cards(): void
    {
        $this->seedCardsAndProfiles();

        $msb = $this->template('msb-visa-travel');
        $exim = $this->template('eximbank-visa-platinum-cashback');

        $msbProfile = PolicyMccProfile::query()->where('policy_template_id', $msb->id)->sole();
        $this->assertNull($msbProfile->annual_fee_primary, 'Chưa có nguồn chính thức ⇒ để trống.');
        $this->assertSame('150000000.00', $msbProfile->annual_spend_for_annual_fee_waiver);
        $this->assertStringContainsString('3000–3298', $msbProfile->note, 'Dải MCC hãng bay chưa có trong master phải ghi vào note.');
        $this->assertSame(6, $msbProfile->includedRows()->count());

        $eximProfile = PolicyMccProfile::query()->where('policy_template_id', $exim->id)->sole();
        $this->assertSame('1200000.00', $eximProfile->annual_fee_primary);
        $this->assertEquals(4.0, (float) $eximProfile->foreign_fee_percent);

        $this->assertSame(PolicyTemplate::CYCLE_CALENDAR_MONTH, $exim->cashback_cycle);
        $this->assertNotSame(PolicyTemplate::CYCLE_CALENDAR_MONTH, $msb->cashback_cycle);
        $this->assertStringContainsString('Phí thường niên', (string) $msb->profile_todo);
        $this->assertStringContainsString('100.000đ/tháng', (string) $exim->profile_todo);
    }

    #[Test]
    public function msb_travel_foreign_dining_maps_keep_foreign_choice_and_move_domestic_dining_to_other(): void
    {
        $this->seedCardsAndProfiles();

        $maps = PolicyMccCategoryMap::query()
            ->where('policy_template_id', $this->template('msb-visa-travel')->id)
            ->where('mcc', '5812')
            ->orderByDesc('is_primary')
            ->get();

        $this->assertSame([$this->categoryId('chi-tieu-khac'), $this->categoryId('chi-tieu-nuoc-ngoai-offline')], $maps->pluck('category_id')->map(fn ($id) => (int) $id)->all());
        $this->assertTrue((bool) $maps[0]->is_primary);
        $this->assertSame(PolicyMccCategoryMap::SOURCE_ADMIN, $maps[0]->source, 'Dòng admin ⇒ mcc-map-build không xoá.');
    }

    #[Test]
    public function migration_is_idempotent_and_never_overwrites_admin_edits(): void
    {
        $this->seedCardsAndProfiles();

        $msb = $this->template('msb-visa-travel');
        $msb->forceFill(['profile_todo' => 'Đã sửa tay'])->save();
        PolicyMccProfile::query()->where('policy_template_id', $msb->id)->update(['annual_fee_primary' => '599000']);

        (require base_path(self::MIGRATION))->up();

        $this->assertSame('Đã sửa tay', $msb->refresh()->profile_todo);
        $this->assertSame(1, PolicyMccProfile::query()->where('policy_template_id', $msb->id)->count());
        $this->assertSame('599000.00', PolicyMccProfile::query()->where('policy_template_id', $msb->id)->value('annual_fee_primary'));
        $this->assertSame(6, PolicyMccCategoryMap::query()->where('policy_template_id', $msb->id)->count(), 'Không nhân đôi dòng ánh xạ tay.');
    }

    #[Test]
    public function migration_does_nothing_when_the_templates_are_not_seeded(): void
    {
        (require base_path(self::MIGRATION))->up();
        (require base_path(self::FLEXCARD_MIGRATION))->up();

        $this->assertSame(0, PolicyMccProfile::query()->count());
    }

    #[Test]
    public function flexcard_migration_seeds_profile_fees_option_hint_note_and_restaurant_maps_idempotently(): void
    {
        app(CreditCardSeeder::class)->run();
        foreach (['5411', '5499', '5814', '8211', '8220', '6300', '4722', '4511', '7011', '5541', '5542', '4900'] as $code) {
            MccCode::query()->firstOrCreate(['mcc' => $code], ['description_vi' => 'MCC '.$code, 'verification_status' => MccCode::STATUS_UNVERIFIED]);
        }

        (require base_path(self::FLEXCARD_MIGRATION))->up();

        $flex = $this->template('seabank-visa-flexcard');
        $profile = PolicyMccProfile::query()->where('policy_template_id', $flex->id)->sole();
        $this->assertSame('660000.00', $profile->annual_fee_primary);
        $this->assertSame('70000000.00', $profile->annual_spend_for_annual_fee_waiver);
        $this->assertNull($profile->foreign_fee_percent, 'Chưa có biểu phí chính thức ⇒ để trống.');
        $this->assertSame(7, $profile->includedRows()->count());
        $this->assertStringContainsString('3000–3294', $profile->note, 'Dải hãng bay chưa có trong master phải ghi vào note.');
        $this->assertStringContainsString('1–3 trong 6 danh mục', (string) $flex->option_hint);
        $this->assertStringContainsString('Phí giao dịch ngoại tệ', (string) $flex->profile_todo);

        $maps = PolicyMccCategoryMap::query()->where('policy_template_id', $flex->id)->whereIn('mcc', ['5812', '5813'])->get();
        $this->assertCount(2, $maps);
        $this->assertSame([$this->categoryId('chi-tieu-khac')], $maps->pluck('category_id')->map(fn ($id) => (int) $id)->unique()->values()->all());
        $this->assertSame(PolicyMccCategoryMap::SOURCE_ADMIN, $maps[0]->source);

        // Danh mục tự chọn được ánh xạ tay (mẫu không có rule cho chúng).
        $primary = fn (string $mcc): int => (int) PolicyMccCategoryMap::query()->where('policy_template_id', $flex->id)
            ->where('mcc', $mcc)->where('is_primary', true)->value('category_id');
        $this->assertSame($this->categoryId('sieu-thi-tien-loi'), $primary('5411'));
        $this->assertSame($this->categoryId('am-thuc-an-uong'), $primary('5814'));
        $this->assertSame($this->categoryId('giao-duc-hoc-phi'), $primary('8211'));
        $this->assertSame($this->categoryId('bao-hiem'), $primary('6300'));
        $this->assertSame($this->categoryId('khach-san-luu-tru'), $primary('7011'));
        $mapCount = PolicyMccCategoryMap::query()->where('policy_template_id', $flex->id)->count();

        $flex->forceFill(['option_hint' => 'Sửa tay'])->save();
        (require base_path(self::FLEXCARD_MIGRATION))->up();

        $this->assertSame('Sửa tay', $flex->refresh()->option_hint);
        $this->assertSame(1, PolicyMccProfile::query()->where('policy_template_id', $flex->id)->count());
        $this->assertSame($mapCount, PolicyMccCategoryMap::query()->where('policy_template_id', $flex->id)->count(), 'Không nhân đôi dòng ánh xạ tay.');
    }

    #[Test]
    public function lpbank_tinh_hoa_migrations_seed_combo_profile_and_copy_package_1_specs_idempotently(): void
    {
        app(CreditCardSeeder::class)->run();
        foreach (['5812', '5813', '5814', '7011', '7298', '9311', '6011'] as $code) {
            MccCode::query()->firstOrCreate(['mcc' => $code], ['description_vi' => 'MCC '.$code, 'verification_status' => MccCode::STATUS_UNVERIFIED]);
        }

        // Gói 1 (mẫu tạo tay trên DB live) có phí/phòng chờ — gói 2 chép sang.
        $package1 = $this->makeSystemTemplate(['slug' => 'lpbank-ultimate-jcb', 'name' => 'LPBank Ultimate JCB']);
        PolicyMccProfile::create([
            'policy_template_id' => $package1->id, 'name' => 'Gói 1',
            'annual_fee_primary' => '1499000', 'foreign_fee_percent' => '3.00', 'lounge_visits_per_year' => 0,
            'annual_fee_note' => 'Phí ngoại tệ 3%.',
        ]);

        (require base_path(self::LPB_COMBO_MIGRATION))->up();
        (require base_path(self::LPB_PROFILE_MIGRATION))->up();

        $combo = CategoryCombo::query()->where('scope', 'system')->where('slug', 'lpb-ultimate-tinh-hoa')->sole();
        $this->assertContains((int) Category::query()->system()->where('slug', 'khach-san-luu-tru')->value('id'), $combo->items()->pluck('category_id')->map(fn ($id) => (int) $id)->all());

        $tinhHoa = $this->template('lpbank-ultimate-jcb-tinh-hoa');
        $profile = PolicyMccProfile::query()->with('rows.codes')->where('policy_template_id', $tinhHoa->id)->sole();

        $this->assertSame('1499000.00', (string) $profile->annual_fee_primary);
        $this->assertSame('3.00', (string) $profile->foreign_fee_percent);
        $this->assertSame(0, (int) $profile->lounge_visits_per_year);
        $this->assertStringContainsString('21/04/2026', (string) $profile->note);
        $this->assertStringContainsString('3501–3808, 3810–3816, 3818–3839', (string) $profile->note, 'Mã khách sạn chuỗi chưa có trong master được ghi vào note.');

        $codes = fn (string $name): array => $profile->rows->firstWhere('category_name', $name)->codes->pluck('mcc')->map(fn ($m) => (string) $m)->sort()->values()->all();
        $this->assertSame(['5812', '5813', '5814'], $codes('Ẩm thực (nhà hàng, quán bar, đồ ăn nhanh)'));
        $this->assertSame(['7011'], $codes('Nghỉ dưỡng – khách sạn, resort'));
        $this->assertSame(['7298'], $codes('Spa (chăm sóc sắc đẹp, sức khoẻ)'));
        $this->assertNotEmpty($tinhHoa->profile_todo);

        // Chạy lại: không nhân đôi, không ghi đè chỉnh tay.
        $tinhHoa->forceFill(['profile_todo' => 'Đã sửa tay'])->save();
        PolicyMccProfile::query()->whereKey($profile->id)->update(['annual_fee_primary' => '999000']);
        (require base_path(self::LPB_COMBO_MIGRATION))->up();
        (require base_path(self::LPB_PROFILE_MIGRATION))->up();

        $this->assertSame('Đã sửa tay', $tinhHoa->refresh()->profile_todo);
        $this->assertSame('999000.00', (string) $profile->refresh()->annual_fee_primary);
        $this->assertSame(1, PolicyMccProfile::query()->where('policy_template_id', $tinhHoa->id)->count());
        $this->assertSame(1, CategoryCombo::query()->where('slug', 'lpb-ultimate-tinh-hoa')->count());
    }

    #[Test]
    public function mb_ultimate_migration_drops_the_400k_cap_except_insurance_and_reactivates_the_blueprint(): void
    {
        app(CreditCardSeeder::class)->run();
        $template = $this->makeSystemTemplate(['slug' => 'mb-ultimate-jcb', 'name' => 'MB Ultimate JCB']);
        $rule = fn (string $slug): array => [
            'scope_type' => 'category', 'category_id' => $this->categoryId($slug), 'cashback_percent' => '10.000',
            'max_cashback_per_category_per_period' => '400000.00', 'counts_toward_tier_cap' => true,
        ];
        $blueprint = app(PolicyService::class)->createSystemVersion($template, now(), [
            'tiers' => [['name' => 'Bậc 1', 'min_total_spend' => 0, 'max_cashback_per_period' => '800000.00',
                'rules' => [$rule('bao-hiem'), $rule('y-te-benh-vien'), $rule('giao-duc-hoc-phi')]]],
        ]);
        // Trạng thái lỗi như DB đang chạy: superseded, effective_to trước effective_from.
        $blueprint->forceFill(['status' => 'superseded', 'effective_to' => now()->subDay()->toDateString()])->save();
        $template->forceFill(['default_version_id' => $blueprint->id])->save();

        (require base_path('database/migrations/creditcard/2026_11_21_000007_fix_mb_ultimate_jcb_category_caps.php'))->up();

        $caps = PolicyTierCategory::query()->whereIn('tier_id', $blueprint->tiers()->pluck('id'))
            ->whereNotNull('category_id')->pluck('max_cashback_per_category_per_period', 'category_id');
        $this->assertSame('400000.00', $caps[$this->categoryId('bao-hiem')]);
        $this->assertNull($caps[$this->categoryId('y-te-benh-vien')]);
        $this->assertNull($caps[$this->categoryId('giao-duc-hoc-phi')]);
        $this->assertSame($blueprint->id, $template->fresh()->currentBlueprint()?->id, 'Blueprint duy nhất được bật lại.');
    }

    #[Test]
    public function vib_seabank_migration_seeds_five_profiles_specs_and_manual_maps_idempotently(): void
    {
        app(CreditCardSeeder::class)->run();
        foreach (['5812', '5813', '5814', '8211', '8062', '8071', '5122', '6300', '7011', '7298', '5541', '4900', '4814'] as $code) {
            MccCode::query()->firstOrCreate(['mcc' => $code], ['description_vi' => 'MCC '.$code, 'verification_status' => MccCode::STATUS_UNVERIFIED]);
        }

        (require base_path(self::BEAUTY_COMBO_MIGRATION))->up();
        (require base_path(self::VIB_SEA_MIGRATION))->up();

        $profile = fn (string $slug): PolicyMccProfile => PolicyMccProfile::query()->where('policy_template_id', $this->template($slug)->id)->sole();

        $cashBack = $profile('vib-cash-back');
        $this->assertSame('899000.00', $cashBack->annual_fee_primary);
        $this->assertSame('599000.00', $cashBack->annual_fee_supplementary);
        $this->assertSame('3.00', (string) $cashBack->foreign_fee_percent);
        $this->assertTrue((bool) $cashBack->online_application);
        $this->assertSame('2026-11-21', substr((string) $cashBack->getRawOriginal('info_checked_at'), 0, 10));
        $this->assertStringContainsString('06/03/2025', (string) $cashBack->note);
        $this->assertStringContainsString('Ẩm thực', (string) $this->template('vib-cash-back')->option_hint);

        $family = $profile('vib-family-link');
        $this->assertSame('2026-12-31', substr((string) $family->getRawOriginal('welcome_offer_until'), 0, 10));
        $this->assertSame($this->categoryId('y-te-benh-vien'), (int) PolicyMccCategoryMap::query()
            ->where('policy_template_id', $family->policy_template_id)->where('mcc', '8062')->where('is_primary', true)->value('category_id'),
            'Nhóm Y tế tự đăng ký được ánh xạ tay.');
        $this->assertSame($this->categoryId('bao-hiem'), (int) PolicyMccCategoryMap::query()
            ->where('policy_template_id', $family->policy_template_id)->where('mcc', '6300')->where('is_primary', true)->value('category_id'));

        $platinum = $profile('seabank-visa-platinum');
        $this->assertSame('990000.00', $platinum->annual_fee_primary);
        $this->assertSame('150000000.00', $platinum->annual_spend_for_annual_fee_waiver);
        $this->assertSame('1.65', (string) $platinum->foreign_fee_percent);

        $signature = $profile('seabank-visa-signature');
        $this->assertSame('3300000.00', $signature->annual_fee_primary);
        $this->assertSame('2.97', (string) $signature->foreign_fee_percent);
        $this->assertNull($signature->lounge_visits_per_year, 'Phòng chờ chỉ tặng theo chi tiêu ⇒ để trống.');
        $this->assertStringContainsString('3501–3546', (string) $signature->note, 'Mã khách sạn chuỗi chưa có trong master được ghi vào note.');
        $this->assertSame($this->categoryId('chi-tieu-khac'), (int) PolicyMccCategoryMap::query()
            ->where('policy_template_id', $signature->policy_template_id)->where('mcc', '5814')->value('category_id'),
            'Đồ ăn nhanh không thuộc lĩnh vực ăn uống của Signature.');

        $lady = $profile('seabank-sealady-cashback');
        $this->assertSame('495000.00', $lady->annual_fee_primary);
        $this->assertSame('3.52', (string) $lady->foreign_fee_percent);
        $this->assertSame(4, $lady->includedRows()->count());

        // Chạy lại: không nhân đôi, không ghi đè chỉnh tay.
        $mapCount = PolicyMccCategoryMap::query()->count();
        $this->template('vib-cash-back')->forceFill(['profile_todo' => 'Đã sửa tay'])->save();
        PolicyMccProfile::query()->whereKey($cashBack->id)->update(['annual_fee_primary' => '1000000']);
        (require base_path(self::BEAUTY_COMBO_MIGRATION))->up();
        (require base_path(self::VIB_SEA_MIGRATION))->up();

        $this->assertSame('Đã sửa tay', $this->template('vib-cash-back')->profile_todo);
        $this->assertSame('1000000.00', (string) $cashBack->refresh()->annual_fee_primary);
        $this->assertSame(5, PolicyMccProfile::query()->whereIn('policy_template_id', PolicyTemplate::query()->whereIn('slug', ['vib-cash-back', 'vib-family-link', 'seabank-visa-platinum', 'seabank-visa-signature', 'seabank-sealady-cashback'])->pluck('id'))->count());
        $this->assertSame($mapCount, PolicyMccCategoryMap::query()->count(), 'Không nhân đôi dòng ánh xạ tay.');
        $this->assertSame(1, CategoryCombo::query()->where('slug', 'combo-cham-soc-sac-dep')->count());
    }

    // ------------------------------------------------------------------
    // Trang "Lưu ý hồ sơ"
    // ------------------------------------------------------------------

    #[Test]
    public function page_lists_missing_info_and_editable_note_per_card_with_menu_item(): void
    {
        $this->seedCardsAndProfiles();
        $exim = $this->template('eximbank-visa-platinum-cashback');

        // Trang cũ chuyển về "Hồ sơ thẻ" (giữ từ khoá tìm); menu chỉ còn mục mới.
        $this->actingAs($this->admin)
            ->get(route('admin.credit-card.profile-notes.index', ['q' => 'eximbank']))
            ->assertRedirect(route('admin.credit-card.profiles.index', ['q' => 'eximbank']));

        $this->actingAs($this->admin)->get(route('admin.credit-card.profiles.index'))
            ->assertOk()
            ->assertSee(route('admin.credit-card.profiles.index'))
            ->assertSee('Eximbank Visa Platinum Cash Back');

        $response = $this->actingAs($this->admin)
            ->get(route('admin.credit-card.profiles.show', $exim))
            ->assertOk()
            ->assertSee('Số lượt phòng chờ sân bay')
            ->assertSee('Mức tối thiểu để hoàn tiền 100.000đ/tháng', false);

        $row = $response->viewData('row');
        $this->assertNotContains('Phí thường niên', $row['gaps'], 'Đã có phí thường niên chính thức.');
        $this->assertContains('Mở thẻ online được không', $row['gaps']);
        $this->assertNotEmpty($response->viewData('gapRow')['hints'], 'Câu "không cấu hình" trong mô tả mẫu được trích ra.');
    }

    #[Test]
    public function complete_cards_get_the_complete_status(): void
    {
        $complete = $this->makeSystemTemplate(['name' => 'Thẻ đủ hồ sơ']);
        $profile = PolicyMccProfile::create([
            'policy_template_id' => $complete->id, 'name' => 'Hồ sơ đủ', 'annual_fee_primary' => '500000',
        ]);
        $profile->forceFill(['foreign_fee_percent' => '3.00', 'lounge_visits_per_year' => 0, 'online_application' => true, 'card_to_card_issuance' => false])->save();
        PolicyMccCategoryMap::create(['policy_template_id' => $complete->id, 'mcc' => '5411', 'category_id' => Category::create(['scope' => 'system', 'owner_user_id' => 0, 'name' => 'Siêu thị test', 'slug' => 'sieu-thi-test'])->id, 'source' => 'admin']);

        $rows = $this->actingAs($this->admin)->get(route('admin.credit-card.profiles.index'))
            ->assertOk()->assertSee('Thẻ đủ hồ sơ')->viewData('rows');

        $this->assertSame('du', $rows->firstWhere('id', $complete->id)['status']);
    }

    #[Test]
    public function admin_can_edit_the_note_and_blank_clears_it(): void
    {
        $template = $this->makeSystemTemplate(['name' => 'Thẻ A']);

        $this->actingAs($this->admin)
            ->patch(route('admin.credit-card.profile-notes.update', $template), ['profile_todo' => "  - Tìm phí ngoại tệ\r\n- Tìm phòng chờ  "])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertSame("- Tìm phí ngoại tệ\n- Tìm phòng chờ", $template->refresh()->profile_todo);

        $this->actingAs($this->admin)
            ->patch(route('admin.credit-card.profile-notes.update', $template), ['profile_todo' => '   ']);

        $this->assertNull($template->refresh()->profile_todo);
    }

    #[Test]
    public function only_managers_can_edit_and_only_system_templates(): void
    {
        $template = $this->makeSystemTemplate();
        $operator = User::factory()->create()->assignRole('Operator');

        $this->actingAs($operator)->get(route('admin.credit-card.profiles.index'))->assertOk();
        $this->actingAs($operator)
            ->patch(route('admin.credit-card.profile-notes.update', $template), ['profile_todo' => 'x'])
            ->assertForbidden();
        $this->assertNull($template->refresh()->profile_todo);

        $userTemplate = PolicyTemplate::create([
            'scope' => PolicyTemplate::SCOPE_USER, 'owner_user_id' => $this->admin->id,
            'name' => 'Của user', 'slug' => 'cua-user', 'is_builtin' => false, 'is_active' => true,
        ]);
        $this->actingAs($this->admin)
            ->patch(route('admin.credit-card.profile-notes.update', $userTemplate), ['profile_todo' => 'x'])
            ->assertNotFound();
    }
}
