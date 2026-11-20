<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\PolicyMccCategoryMap;
use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\User;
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

    // ------------------------------------------------------------------
    // Trang "Lưu ý hồ sơ"
    // ------------------------------------------------------------------

    #[Test]
    public function page_lists_missing_info_and_editable_note_per_card_with_menu_item(): void
    {
        $this->seedCardsAndProfiles();
        $exim = $this->template('eximbank-visa-platinum-cashback');

        $response = $this->actingAs($this->admin)
            ->get(route('admin.credit-card.profile-notes.index', ['q' => 'eximbank']))
            ->assertOk()
            ->assertSee('Lưu ý hồ sơ')
            ->assertSee(route('admin.credit-card.profile-notes.index'))
            ->assertSee('Eximbank Visa Platinum Cash Back')
            ->assertSee('Số lượt phòng chờ sân bay')
            ->assertSee('Mức tối thiểu để hoàn tiền 100.000đ/tháng', false)
            ->assertDontSee('MSB Visa Travel');

        $row = collect($response->viewData('rows'))->firstWhere(fn ($r) => $r['template']->is($exim));
        $this->assertNotContains('Phí thường niên', $row['gaps'], 'Đã có phí thường niên chính thức.');
        $this->assertContains('Mở thẻ online được không', $row['gaps']);
        $this->assertNotEmpty($row['hints'], 'Câu "không cấu hình" trong mô tả mẫu được trích ra.');
    }

    #[Test]
    public function complete_cards_are_hidden_unless_show_all_is_ticked(): void
    {
        $complete = $this->makeSystemTemplate(['name' => 'Thẻ đủ hồ sơ']);
        $profile = PolicyMccProfile::create([
            'policy_template_id' => $complete->id, 'name' => 'Hồ sơ đủ', 'annual_fee_primary' => '500000',
        ]);
        $profile->forceFill(['foreign_fee_percent' => '3.00', 'lounge_visits_per_year' => 0, 'online_application' => true, 'card_to_card_issuance' => false])->save();
        PolicyMccCategoryMap::create(['policy_template_id' => $complete->id, 'mcc' => '5411', 'category_id' => Category::create(['scope' => 'system', 'owner_user_id' => 0, 'name' => 'Siêu thị test', 'slug' => 'sieu-thi-test'])->id, 'source' => 'admin']);

        $this->actingAs($this->admin)->get(route('admin.credit-card.profile-notes.index'))
            ->assertOk()->assertDontSee('Thẻ đủ hồ sơ');
        $this->actingAs($this->admin)->get(route('admin.credit-card.profile-notes.index', ['all' => 1]))
            ->assertOk()->assertSee('Thẻ đủ hồ sơ');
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

        $this->actingAs($operator)->get(route('admin.credit-card.profile-notes.index'))->assertOk();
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
