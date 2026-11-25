<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Policy;
use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyMccProfileDocument;
use App\Models\CreditCard\PolicyMccProfileTemplateFee;
use App\Models\CreditCard\PolicyMccProfileTemplateLink;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\PolicyVersion;
use App\Models\User;
use App\Services\CreditCard\CardProductSpecsService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Thông số thẻ 20/11/2026:
 *   - trang "Lưu ý hồ sơ" sửa được thông số (hồ sơ riêng ⇒ ô chung; hồ sơ dùng chung ⇒ ô
 *     riêng của hạng; trống = NULL);
 *   - dữ liệu cho user ở tab "Tìm thẻ theo quyền lợi" có tình trạng phát hành, nguồn, phí
 *     thẻ phụ, ghi chú hạng + chung, ghi chú và tài liệu hồ sơ MCC;
 *   - migration nạp từ nguồn thay thế (MB CDN, VIB, VPBank) chỉ điền ô trống.
 */
class CardSpecsEditingTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private const SEED = 'database/migrations/creditcard/2026_11_20_000004_seed_card_specs_blocked_sources_2026_11_20.php';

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

    private function template(string $slug): PolicyTemplate
    {
        return $this->makeSystemTemplate(['slug' => $slug, 'name' => $slug]);
    }

    private function profile(PolicyTemplate $template, array $attributes = []): PolicyMccProfile
    {
        return PolicyMccProfile::create(['policy_template_id' => $template->id, 'name' => $template->name.' hồ sơ'] + $attributes);
    }

    private function specs(PolicyTemplate $template): array
    {
        return app(CardProductSpecsService::class)->forTemplates([(int) $template->id])[(int) $template->id];
    }

    // ------------------------------------------------------------------
    // Sửa thông số ở trang Lưu ý hồ sơ
    // ------------------------------------------------------------------

    #[Test]
    public function single_card_profile_is_updated_and_blank_means_unknown(): void
    {
        $template = $this->template('the-a');
        $profile = $this->profile($template, ['annual_fee_primary' => '500000']);
        $profile->forceFill(['lounge_visits_per_year' => 2, 'online_application' => true])->save();

        $this->actingAs($this->admin)
            ->patch(route('admin.credit-card.profile-notes.specs', $template), [
                'annual_fee' => '1200000',
                'annual_fee_cycle_months' => '3',
                'annual_fee_supplementary' => '0',
                'foreign_fee_percent' => '2.95',
                'lounge_visits_per_year' => '',
                'online_application' => '',
                'card_to_card_issuance' => '0',
                'welcome_offer' => "  Hoàn 300k\r\n",
                'welcome_offer_until' => '31/12/2026', // ô nhập dd/mm/yyyy
                'availability_note' => 'Ngừng mở mới từ 01/11/2026',
                'info_source_url' => 'https://bank.example/bieu-phi.pdf',
                'info_checked_at' => '2026-11-20',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status');

        $profile->refresh();
        $this->assertSame('1200000.00', $profile->annual_fee_primary);
        $this->assertSame(3, $profile->annual_fee_cycle_months);
        $this->assertSame('0.00', $profile->annual_fee_supplementary, 'Admin nhập 0 rõ ràng ⇒ lưu 0.');
        $this->assertEquals(2.95, (float) $profile->foreign_fee_percent);
        $this->assertNull($profile->lounge_visits_per_year, 'Ô trống ⇒ NULL (chưa rõ), không phải 0.');
        $this->assertNull($profile->online_application);
        $this->assertFalse($profile->card_to_card_issuance);
        $this->assertSame('Hoàn 300k', $profile->welcome_offer);
        $this->assertNull($profile->annual_spend_for_annual_fee_waiver);

        $specs = $this->specs($template);
        $this->assertSame(300000.0, $specs['annual_fee_per_cycle']);
        $this->assertSame('Ngừng mở mới từ 01/11/2026', $specs['availability_note']);
        $this->assertSame('https://bank.example/bieu-phi.pdf', $specs['info_source_url']);
        $this->assertSame('2026-11-20', $specs['info_checked_at']);
        $this->assertSame('2026-12-31', $specs['welcome_offer_until']);
        $this->assertSame(0.0, $specs['supplementary_fee']);
    }

    #[Test]
    public function shared_profile_writes_only_the_tier_row_and_blank_falls_back_to_common(): void
    {
        $gold = $this->template('vib-gold');
        $platinum = $this->template('vib-platinum');
        $profile = $this->profile($gold, ['annual_fee_primary' => '999000']);
        PolicyMccProfileTemplateLink::create(['policy_mcc_profile_id' => $profile->id, 'policy_template_id' => $platinum->id]);
        $profile->forceFill(['foreign_fee_percent' => '3.50', 'lounge_visits_per_year' => 0])->save();

        $this->actingAs($this->admin)
            ->patch(route('admin.credit-card.profile-notes.specs', $platinum), [
                'annual_fee' => '1999000',
                'annual_fee_cycle_months' => '',
                'foreign_fee_percent' => '3',
                'lounge_visits_per_year' => '',
                'annual_fee_note' => 'Riêng Platinum',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        // Ô chung KHÔNG đổi; ô riêng của hạng có giá trị mới.
        $profile->refresh();
        $this->assertSame('999000.00', $profile->annual_fee_primary);
        $this->assertEquals(3.5, (float) $profile->foreign_fee_percent);

        $row = PolicyMccProfileTemplateFee::query()->where('policy_template_id', $platinum->id)->sole();
        $this->assertSame('1999000.00', $row->annual_fee);
        $this->assertNull($row->annual_fee_cycle_months);
        $this->assertNull($row->lounge_visits_per_year);

        $plat = $this->specs($platinum);
        $this->assertSame(1999000.0, $plat['annual_fee']);
        $this->assertSame(3.0, $plat['foreign_fee_percent']);
        $this->assertSame(0, $plat['lounge_visits_per_year'], 'Trống ở hạng ⇒ dùng giá trị chung.');

        $this->assertSame(999000.0, $this->specs($gold)['annual_fee'], 'Hạng khác không bị ảnh hưởng.');
    }

    #[Test]
    public function page_shows_specs_form_with_shared_hint_and_validation_errors(): void
    {
        $gold = $this->template('vib-gold');
        $platinum = $this->template('vib-platinum');
        $profile = $this->profile($gold);
        PolicyMccProfileTemplateLink::create(['policy_mcc_profile_id' => $profile->id, 'policy_template_id' => $platinum->id]);
        $noProfile = $this->template('chua-co-ho-so');

        $this->actingAs($this->admin)
            ->get(route('admin.credit-card.profiles.show', $platinum))
            ->assertOk()
            ->assertSee('Sửa thông số')
            ->assertSee('riêng của hạng này', false);
        $this->actingAs($this->admin)
            ->get(route('admin.credit-card.profiles.show', $noProfile))
            ->assertOk()
            ->assertSee('Chưa có hồ sơ MCC nên chưa nhập được thông số');

        $this->actingAs($this->admin)
            ->from(route('admin.credit-card.profiles.show', $gold))
            ->patch(route('admin.credit-card.profile-notes.specs', $gold), [
                'foreign_fee_percent' => '150',
                'info_source_url' => 'javascript:alert(1)',
                'online_application' => 'maybe',
            ])
            ->assertSessionHasErrors(['foreign_fee_percent', 'info_source_url', 'online_application']);

        $this->assertNull($profile->refresh()->foreign_fee_percent);
    }

    #[Test]
    public function only_managers_can_edit_specs_and_cards_without_profile_are_rejected(): void
    {
        $template = $this->template('the-b');
        $profile = $this->profile($template);
        $operator = User::factory()->create()->assignRole('Operator');

        $this->actingAs($operator)
            ->patch(route('admin.credit-card.profile-notes.specs', $template), ['foreign_fee_percent' => '1'])
            ->assertForbidden();
        $this->assertNull($profile->refresh()->foreign_fee_percent);

        $orphan = $this->template('khong-ho-so');
        $this->actingAs($this->admin)
            ->patch(route('admin.credit-card.profile-notes.specs', $orphan), ['foreign_fee_percent' => '1'])
            ->assertStatus(422);
    }

    // ------------------------------------------------------------------
    // Dữ liệu cho user (tab Tìm thẻ theo quyền lợi)
    // ------------------------------------------------------------------

    #[Test]
    public function catalog_exposes_availability_notes_and_profile_documents_without_storage_paths(): void
    {
        $user = User::factory()->create();
        $card = $this->makeCardWithPolicy('Thẻ C');
        $profile = $this->profile($card, ['note' => 'Hoàn 5% siêu thị; loại trừ MCC 6011.', 'annual_fee_supplementary' => '0']);
        $profile->forceFill(['availability_note' => 'Dừng phát hành mới từ 07/01/2026', 'annual_fee_note' => 'Ghi chú chung.'])->save();
        PolicyMccProfileDocument::create([
            'policy_mcc_profile_id' => $profile->id, 'disk' => 'local', 'path' => 'secret/dir/bieu-phi.pdf',
            'original_name' => 'Biểu phí.pdf', 'mime' => 'application/pdf', 'extension' => 'pdf', 'size' => 2048,
        ]);

        $row = collect($this->actingAs($user)->getJson(route('credit-cards.compare.benefits'))->assertOk()->json('data.cards'))
            ->firstWhere('template_id', $card->id);

        $this->assertSame('Dừng phát hành mới từ 07/01/2026', $row['specs']['availability_note']);
        $this->assertSame(0.0, (float) $row['specs']['supplementary_fee']);
        $this->assertSame('Ghi chú chung.', $row['specs']['note']);
        $this->assertArrayNotHasKey('profile_ids', $row['specs']);
        $this->assertSame(['Hoàn 5% siêu thị; loại trừ MCC 6011.'], $row['profile']['notes']);
        $this->assertCount(1, $row['profile']['documents']);
        $this->assertSame('Biểu phí.pdf', $row['profile']['documents'][0]['name']);
        $this->assertStringContainsString('/tra-cuu/tai-lieu/'.$profile->id.'/', $row['profile']['documents'][0]['url']);
        $this->assertStringNotContainsString('secret/dir', json_encode($row));
    }

    #[Test]
    public function tier_note_is_combined_with_the_shared_note(): void
    {
        $gold = $this->template('vib-gold');
        $platinum = $this->template('vib-platinum');
        $profile = $this->profile($gold);
        PolicyMccProfileTemplateLink::create(['policy_mcc_profile_id' => $profile->id, 'policy_template_id' => $platinum->id]);
        $profile->forceFill(['annual_fee_note' => 'Phòng chờ có điều kiện.'])->save();
        PolicyMccProfileTemplateFee::create(['policy_mcc_profile_id' => $profile->id, 'policy_template_id' => $platinum->id, 'annual_fee_note' => 'Phí ngoại tệ 3%.']);

        $this->assertSame('Phí ngoại tệ 3%. Phòng chờ có điều kiện.', $this->specs($platinum)['note']);
        $this->assertSame('Phòng chờ có điều kiện.', $this->specs($gold)['note']);
    }

    // ------------------------------------------------------------------
    // Migration nạp 20/11/2026
    // ------------------------------------------------------------------

    #[Test]
    public function seed_fills_blocked_source_data_flags_discontinued_cards_and_is_idempotent(): void
    {
        $mb = $this->profile($this->template('mb-ultimate-jcb'));
        $shopee = $this->profile($this->template('vpbank-super-shopee-platinum-visa'), ['annual_fee_primary' => '499000']);
        $shopee->forceFill([
            'foreign_fee_percent' => '3.00',
            'annual_fee_note' => 'Miễn phí năm tiếp theo nếu chi tiêu 100 triệu/năm. Phí ngoại tệ 3% (tối thiểu 10.000đ) theo biểu phí VPBank 27/11/2025, chưa VAT.',
        ])->save();
        $flex = $this->profile($this->template('vpbank-flex'), ['annual_fee_primary' => '359000']);
        $flex->forceFill(['foreign_fee_percent' => '3.50', 'availability_note' => 'Admin đã ghi'])->save();

        $gold = $this->template('vib-one-card-visa-gold');
        $signature = $this->template('vib-one-card-visa-signature');
        $vib = $this->profile($gold);
        PolicyMccProfileTemplateLink::create(['policy_mcc_profile_id' => $vib->id, 'policy_template_id' => $signature->id]);

        $starter = $this->template('vib-max-card-visa-starter');
        $plus = $this->template('vib-max-card-visa-plus');
        $max = $this->profile($starter);
        PolicyMccProfileTemplateLink::create(['policy_mcc_profile_id' => $max->id, 'policy_template_id' => $plus->id]);
        PolicyMccProfileTemplateFee::create(['policy_mcc_profile_id' => $max->id, 'policy_template_id' => $plus->id, 'annual_fee' => '1200000']);

        $seed = fn () => (require base_path(self::SEED))->up();
        $seed();
        $seed();

        $mb->refresh();
        $this->assertEquals(1.5, (float) $mb->foreign_fee_percent);
        $this->assertStringContainsString('pilotwebcdn.mbbank.com.vn', $mb->info_source_url);
        $this->assertSame('2026-11-20', $mb->info_checked_at->toDateString());
        $this->assertSame(1, substr_count((string) $mb->annual_fee_note, 'xử lý GD nước ngoài'));

        // Ngừng phát hành + VPBank ghi đè theo biểu phí 19/10/2026, bỏ câu ghi chú biểu phí cũ.
        $shopee->refresh();
        $this->assertStringContainsString('07/01/2026', $shopee->availability_note);
        $this->assertSame('599000.00', $shopee->annual_fee_primary);
        $this->assertEquals(3.5, (float) $shopee->foreign_fee_percent);
        $this->assertSame(
            'Miễn phí năm tiếp theo nếu chi tiêu 100 triệu/năm. Phí thường niên 599.000đ, phí ngoại tệ 3,5% theo cập nhật biểu phí VPBank 19/10/2026.',
            $shopee->annual_fee_note,
        );
        $this->assertNull(PolicyTemplate::query()->whereKey($shopee->policy_template_id)->value('profile_todo'));

        $this->assertSame('Admin đã ghi', $flex->refresh()->availability_note);
        $this->assertSame('359000.00', $flex->annual_fee_primary);

        // VIB Max Starter 0đ ở ô riêng của gói; ô chung + gói Plus giữ nguyên.
        $this->assertSame(0.0, $this->specs($starter)['annual_fee']);
        $this->assertSame(1200000.0, $this->specs($plus)['annual_fee']);
        $this->assertNull($max->refresh()->annual_fee_primary);
        $this->assertNull(PolicyTemplate::query()->whereKey($mb->policy_template_id)->value('profile_todo'), 'Phòng chờ MB để trống, không thêm lưu ý.');
        $this->assertNull($mb->lounge_visits_per_year);

        // VIB: ô riêng từng hạng; hạng chưa có dòng thì tạo mới.
        $sig = PolicyMccProfileTemplateFee::query()->where('policy_template_id', $signature->id)->sole();
        $this->assertEquals(1.0, (float) $sig->foreign_fee_percent);
        $this->assertSame(4, $sig->lounge_visits_per_year);
        $this->assertEquals(3.5, $this->specs($gold)['foreign_fee_percent']);
        $this->assertNull($vib->refresh()->foreign_fee_percent, 'Ô chung của hồ sơ dùng chung không bị ghi phí theo hạng.');
        $this->assertSame(2, DB::connection('creditcard')->table('credit_card_policy_mcc_profile_template_fees')->where('policy_mcc_profile_id', $vib->id)->count());
    }

    private function makeCardWithPolicy(string $name): PolicyTemplate
    {
        $template = $this->makeSystemTemplate(['name' => $name]);
        $version = PolicyVersion::create([
            'user_card_id' => null,
            'template_id' => $template->id,
            'version_no' => 1,
            'status' => Policy::STATUS_ACTIVE,
            'name' => $name,
            'effective_from' => '2000-01-01',
            'min_total_spend' => 0,
            'rounding_mode' => 'round',
        ]);
        $version->forceFill(['root_policy_id' => $version->id])->save();
        $template->forceFill(['default_version_id' => $version->id])->save();

        return $template;
    }
}
