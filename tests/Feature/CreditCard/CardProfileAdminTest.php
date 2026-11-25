<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyMccProfileDocument;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\User;
use Database\Seeders\CreditCardSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Trang quản trị "Hồ sơ thẻ" (22/11/2026): gộp Quản lý MCC + Lưu ý hồ sơ; đối chiếu luật ↔ hồ sơ;
 * tài liệu nguồn có loại, ngày ban hành, hiệu lực, trạng thái và căn cứ cho phiên bản luật.
 */
class CardProfileAdminTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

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

        app(CreditCardSeeder::class)->run();
        foreach (['5811', '5812', '5813', '5814', '8211', '6300', '4900', '4814'] as $code) {
            MccCode::query()->firstOrCreate(['mcc' => $code], ['description_vi' => 'MCC '.$code, 'verification_status' => MccCode::STATUS_UNVERIFIED]);
        }
        (require base_path('database/migrations/creditcard/2026_11_21_000003_create_beauty_care_combo.php'))->up();
        (require base_path('database/migrations/creditcard/2026_11_21_000004_seed_vib_seabank_cashback_profiles.php'))->up();
        // Ánh xạ MCC → danh mục như sau `credit-card:mcc-map-build` (dòng Ẩm thực của VIB Cash Back).
        $template = $this->template('vib-cash-back');
        foreach (['5811', '5812', '5813', '5814'] as $mcc) {
            DB::connection('creditcard')->table('credit_card_policy_mcc_category_maps')->insert([
                'policy_template_id' => $template->id, 'mcc' => $mcc, 'is_primary' => true, 'source' => 'profile',
                'category_id' => DB::connection('creditcard')->table('credit_card_categories')->where('slug', 'am-thuc-an-uong')->value('id'),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    private function template(string $slug): PolicyTemplate
    {
        return PolicyTemplate::query()->system()->where('slug', $slug)->firstOrFail();
    }

    private function cashBackProfile(): PolicyMccProfile
    {
        return PolicyMccProfile::query()->where('policy_template_id', $this->template('vib-cash-back')->id)->sole();
    }

    private function setFoodBenefit(string $percent): void
    {
        $row = $this->cashBackProfile()->includedRows()->where('category_name', 'like', 'Ẩm thực%')->sole();
        DB::connection('creditcard')->table('credit_card_policy_mcc_row_benefits')->insert([
            'policy_mcc_row_id' => $row->id, 'tier_order' => 0, 'cashback_percent' => $percent,
            'cap_amount' => '800000', 'cap_period' => 'kỳ sao kê', 'cap_unit' => 'VND', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    #[Test]
    public function list_shows_each_template_with_one_status_and_live_search_without_enter(): void
    {
        $this->setFoodBenefit('5.000');

        $response = $this->actingAs($this->admin)->get(route('admin.credit-card.profiles.index', ['q' => 'vib']))
            ->assertOk()
            ->assertSee('Hồ sơ thẻ')
            ->assertSee('VIB Cash Back')
            ->assertSee('x-model.debounce.150ms="q"', false)
            ->assertDontSee('data-testid="card-profiles-search-form"', false);

        $rows = $response->viewData('rows');
        $row = $rows->firstWhere('id', $this->template('vib-cash-back')->id);
        $this->assertNotSame('lech', $row['status'], 'Tỷ lệ hồ sơ 5% trùng luật 5%/8%/10%.');
        $this->assertStringContainsString('vib cash back', $row['search']);
        $this->assertSame('vib', $response->viewData('initialSearch'));
        $this->assertSame($rows->count(), $response->viewData('counts')['all']);
    }

    #[Test]
    public function a_profile_rate_that_matches_no_rule_rate_is_flagged_as_mismatch(): void
    {
        $this->setFoodBenefit('15.000');
        $template = $this->template('vib-cash-back');

        $row = $this->actingAs($this->admin)->get(route('admin.credit-card.profiles.index'))->viewData('rows')->firstWhere('id', $template->id);
        $this->assertSame('lech', $row['status']);
        $this->assertStringContainsString('15%', $row['reason']);

        $this->actingAs($this->admin)->get(route('admin.credit-card.profiles.show', ['template' => $template->id, 'tab' => 'cashback']))
            ->assertOk()
            ->assertSee('data-result="mismatch"', false)
            ->assertSee('Ẩm thực & Ăn uống 5%');
    }

    #[Test]
    public function rows_rewarded_above_two_percent_on_only_one_side_mark_the_card_as_needs_review(): void
    {
        $template = $this->template('vib-cash-back');
        // Mẫu thường (không phải "chọn nhóm") để nhóm khác không được miễn.
        $template->forceFill(['description' => 'Mẫu thử: hoàn 5% ẩm thực.'])->save();
        $this->setFoodBenefit('5.000');
        $profile = $this->cashBackProfile();
        $addRow = function (string $name, string $percent) use ($profile): void {
            $id = DB::connection('creditcard')->table('credit_card_policy_mcc_rows')->insertGetId([
                'policy_mcc_profile_id' => $profile->id, 'row_type' => 'included', 'category_name' => $name, 'display_order' => 9,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::connection('creditcard')->table('credit_card_policy_mcc_row_benefits')->insert([
                'policy_mcc_row_id' => $id, 'tier_order' => 0, 'cashback_percent' => $percent, 'created_at' => now(), 'updated_at' => now(),
            ]);
        };
        $row = fn () => $this->actingAs($this->admin)->get(route('admin.credit-card.profiles.index'))->viewData('rows')->firstWhere('id', $template->id);

        // Hồ sơ có 1,5% mà luật không có ⇒ không tính (chỉ xét trên 2%).
        $addRow('Ưu đãi đối tác nhỏ', '1.500');
        $this->assertNotSame('xem', $row()['status']);

        // Hồ sơ có 6% mà luật không có ⇒ "Cần xem".
        $addRow('Spa cao cấp', '6.000');
        $this->assertSame('xem', $row()['status']);
        $this->assertSame('Cần xem 1', $row()['label']);
        $this->assertStringContainsString('Hồ sơ hoàn 6%', $row()['reason']);
        $this->actingAs($this->admin)->get(route('admin.credit-card.profiles.index'))->assertSee('data-testid="kpi-xem"', false);

        // Luật có 5% ẩm thực mà hồ sơ không có dòng nào ứng với.
        DB::connection('creditcard')->table('credit_card_policy_mcc_rows')->where('policy_mcc_profile_id', $profile->id)->whereIn('category_name', ['Spa cao cấp', 'Ưu đãi đối tác nhỏ'])->delete();
        DB::connection('creditcard')->table('credit_card_policy_mcc_category_maps')->where('policy_template_id', $template->id)->delete();
        DB::connection('creditcard')->table('credit_card_policy_mcc_rows')->where('policy_mcc_profile_id', $profile->id)->where('category_name', 'like', 'Ẩm thực%')->update(['category_name' => 'Dịch vụ khác lạ']);
        $this->assertSame('xem', $row()['status']);
        $this->assertStringContainsString('Luật hoàn 10% cho danh mục', $row()['reason']); // mức cao nhất của bậc 5/8/10%

        // Hồ sơ không còn dòng được hoàn nào.
        DB::connection('creditcard')->table('credit_card_policy_mcc_rows')->where('policy_mcc_profile_id', $profile->id)->where('row_type', 'included')->delete();
        $this->assertSame('xem', $row()['status']);
        $this->assertStringContainsString('Hồ sơ chưa có dòng được hoàn', $row()['reason']);
    }

    #[Test]
    public function an_active_document_past_its_end_date_marks_the_source_as_stale(): void
    {
        $profile = $this->cashBackProfile();
        PolicyMccProfileDocument::create([
            'policy_mcc_profile_id' => $profile->id, 'disk' => 'local', 'path' => 'x.pdf', 'original_name' => 'the-le-cu.pdf', 'size' => 10,
            'doc_type' => 'terms', 'doc_status' => 'active', 'effective_from' => '2025-01-01', 'effective_to' => '2025-12-31',
        ]);

        $row = $this->actingAs($this->admin)->get(route('admin.credit-card.profiles.index'))->viewData('rows')->firstWhere('id', $profile->policy_template_id);
        $this->assertSame('cu', $row['status']);
        $this->assertSame('the-le-cu.pdf', $row['doc']);
    }

    #[Test]
    public function uploading_a_document_records_issue_date_supersedes_the_old_one_and_links_the_rule_version(): void
    {
        Storage::fake('local');
        $template = $this->template('vib-cash-back');
        $profile = $this->cashBackProfile();
        $old = PolicyMccProfileDocument::create([
            'policy_mcc_profile_id' => $profile->id, 'disk' => 'local', 'path' => 'old.pdf', 'original_name' => 'cu.pdf', 'size' => 10,
            'doc_type' => 'terms', 'doc_status' => 'active',
        ]);

        $this->actingAs($this->admin)->post(route('admin.credit-card.profiles.documents.store', $template->id), [
            'document' => UploadedFile::fake()->create('the-le-moi.pdf', 20, 'application/pdf'),
            'doc_type' => 'terms', 'issued_at' => '2025-02-20', 'effective_from' => '2025-03-06',
            'source_url' => 'https://www.vib.com.vn/vn/the-tin-dung/diem-thuong-hoan-tien', 'checked_at' => '2026-11-21',
            'replace_active' => '1', 'link_current' => '1',
        ])->assertRedirect(route('admin.credit-card.profiles.show', ['template' => $template->id, 'tab' => 'docs']));

        $new = PolicyMccProfileDocument::query()->where('original_name', 'the-le-moi.pdf')->sole();
        $this->assertSame('active', $new->doc_status);
        $this->assertSame('2025-02-20', $new->issued_at->toDateString());
        $this->assertSame('superseded', $old->refresh()->doc_status);
        $this->assertSame($new->id, (int) $template->defaultBlueprint()->source_document_id);
        Storage::disk('local')->assertExists($new->path);

        $this->actingAs($this->admin)->get(route('admin.credit-card.profiles.show', ['template' => $template->id, 'tab' => 'docs']))
            ->assertOk()
            ->assertSee('Ngày ban hành')
            ->assertSee('20/02/2025')
            ->assertSee('Luật phiên bản 1');
    }

    #[Test]
    public function a_card_can_have_several_active_documents_listed_with_issue_dates_and_sorted_by_oldest(): void
    {
        Storage::fake('local');
        $template = $this->template('vib-cash-back');
        $profile = $this->cashBackProfile();
        PolicyMccProfileDocument::create([
            'policy_mcc_profile_id' => $profile->id, 'disk' => 'local', 'path' => 't.pdf', 'original_name' => 'the-le.pdf', 'size' => 1,
            'doc_type' => 'terms', 'doc_status' => 'active', 'issued_at' => '2025-02-20',
        ]);

        // Tải thêm danh sách MCC cùng loại "thể lệ" nhưng KHÔNG tick thay thế ⇒ cả hai cùng đang áp dụng.
        $this->actingAs($this->admin)->post(route('admin.credit-card.profiles.documents.store', $template->id), [
            'document' => UploadedFile::fake()->create('phu-luc-mcc.pdf', 5, 'application/pdf'),
            'doc_type' => 'terms', 'doc_status' => 'active', 'issued_at' => '2023-06-01',
        ])->assertRedirect();
        $this->assertSame(2, PolicyMccProfileDocument::query()->where('policy_mcc_profile_id', $profile->id)->where('doc_status', 'active')->count());

        $response = $this->actingAs($this->admin)->get(route('admin.credit-card.profiles.index', ['sort' => 'oldest']))
            ->assertOk()
            ->assertSee('Ngày ban hành')
            ->assertSee('Ban hành lâu nhất')
            ->assertSee('01/06/2023')
            ->assertSee('20/02/2025')
            ->assertSee('data-issued="2023-06-01"', false);

        $row = $response->viewData('rows')->firstWhere('id', $template->id);
        $this->assertSame(['the-le.pdf', 'phu-luc-mcc.pdf'], collect($row['docs'])->pluck('name')->sort()->reverse()->values()->all());
        $this->assertSame('2023-06-01', $row['issued_min'], 'Sắp "ban hành lâu nhất" theo tài liệu cũ nhất đang áp dụng.');
        $this->assertSame('oldest', $response->viewData('initialSort'));
    }

    #[Test]
    public function document_info_can_be_edited_and_future_issue_dates_are_rejected(): void
    {
        $template = $this->template('vib-cash-back');
        $doc = PolicyMccProfileDocument::create([
            'policy_mcc_profile_id' => $this->cashBackProfile()->id, 'disk' => 'local', 'path' => 'a.pdf', 'original_name' => 'a.pdf', 'size' => 1,
        ]);
        $blueprint = $template->defaultBlueprint();

        $this->actingAs($this->admin)->patch(route('admin.credit-card.profiles.documents.update', [$template->id, $doc->id]), [
            'doc_type' => 'fee', 'doc_status' => 'reference', 'issued_at' => '2026-03-19', 'basis_for' => $blueprint->id,
        ])->assertRedirect();
        $doc->refresh();
        $this->assertSame(['fee', 'reference', '2026-03-19'], [$doc->doc_type, $doc->doc_status, $doc->issued_at->toDateString()]);
        $this->assertSame($doc->id, (int) $blueprint->refresh()->source_document_id);

        $this->actingAs($this->admin)->patch(route('admin.credit-card.profiles.documents.update', [$template->id, $doc->id]), [
            'issued_at' => now()->addDays(3)->toDateString(),
        ])->assertSessionHasErrors('issued_at');

        // Ô ngày nhập dd/mm/yyyy: lưu đúng ngày (không hiểu nhầm thành mm/dd), form hiện lại dd/mm/yyyy.
        $this->actingAs($this->admin)->patch(route('admin.credit-card.profiles.documents.update', [$template->id, $doc->id]), [
            'issued_at' => '05/03/2026', 'effective_from' => '1/4/2026', 'effective_to' => '31/12/2026',
        ])->assertSessionHasNoErrors();
        $doc->refresh();
        $this->assertSame(['2026-03-05', '2026-04-01', '2026-12-31'], [$doc->issued_at->toDateString(), $doc->effective_from->toDateString(), $doc->effective_to->toDateString()]);
        $this->actingAs($this->admin)->get(route('admin.credit-card.profiles.show', [$template->id, 'tab' => 'docs']))
            ->assertOk()->assertSee('value="05/03/2026"', false)->assertSee('placeholder="dd/mm/yyyy"', false)->assertDontSee('type="date"', false);
        $this->actingAs($this->admin)->patch(route('admin.credit-card.profiles.documents.update', [$template->id, $doc->id]), [
            'effective_from' => '31/02/2026',
        ])->assertSessionHasErrors(['effective_from' => 'Ngày hiệu lực phải theo dạng dd/mm/yyyy.']);

        // Tài liệu của hồ sơ khác không sửa qua mẫu này được.
        $other = $this->template('vib-family-link');
        $this->actingAs($this->admin)->patch(route('admin.credit-card.profiles.documents.update', [$other->id, $doc->id]), ['doc_type' => 'web'])
            ->assertNotFound();
    }

    #[Test]
    public function old_pages_redirect_and_only_managers_can_change_documents(): void
    {
        $template = $this->template('vib-cash-back');
        $profile = $this->cashBackProfile();

        $this->actingAs($this->admin)->get(route('admin.credit-card.mcc.index'))->assertRedirect(route('admin.credit-card.profiles.index'));
        $this->actingAs($this->admin)->get(route('admin.credit-card.mcc.show', $profile->id))
            ->assertRedirect(route('admin.credit-card.profiles.show', ['template' => $template->id, 'tab' => 'mcc']));

        $operator = User::factory()->create()->assignRole('Operator');
        $this->actingAs($operator)->get(route('admin.credit-card.profiles.show', ['template' => $template->id, 'tab' => 'docs']))
            ->assertOk()->assertDontSee('Thêm tài liệu');
        $this->actingAs($operator)->post(route('admin.credit-card.profiles.documents.store', $template->id), [])->assertForbidden();

        $member = User::factory()->create();
        $this->actingAs($member)->get(route('admin.credit-card.profiles.index'))->assertForbidden();
    }

    #[Test]
    public function documents_can_be_renamed_have_their_file_replaced_and_be_deleted(): void
    {
        Storage::fake('local');
        $template = $this->template('vib-cash-back');
        $profile = $this->cashBackProfile();
        Storage::disk('local')->put('credit-card-mcc/old.pdf', 'cu');
        $doc = PolicyMccProfileDocument::create([
            'policy_mcc_profile_id' => $profile->id, 'disk' => 'local', 'path' => 'credit-card-mcc/old.pdf', 'original_name' => 'cu.pdf', 'size' => 2,
            'doc_type' => 'terms', 'doc_status' => 'active', 'issued_at' => '2026-01-05',
        ]);
        $blueprint = $template->defaultBlueprint();
        $blueprint->forceFill(['source_document_id' => $doc->id])->save();
        $url = route('admin.credit-card.profiles.documents.update', [$template->id, $doc->id]);

        // Đổi tên, giữ file.
        $this->actingAs($this->admin)->patch($url, ['original_name' => '  The le VIB 2026.pdf ', 'doc_type' => 'terms', 'doc_status' => 'active', 'issued_at' => '05/01/2026', 'basis_for' => $blueprint->id])
            ->assertSessionHasNoErrors();
        $this->assertSame(['The le VIB 2026.pdf', 'credit-card-mcc/old.pdf'], [$doc->refresh()->original_name, $doc->path]);

        // Thay file, ô tên không đổi ⇒ lấy tên file mới; file cũ bị xoá; thông tin nguồn giữ nguyên.
        $this->actingAs($this->admin)->patch($url, [
            'original_name' => 'The le VIB 2026.pdf', 'document' => UploadedFile::fake()->create('the-le-moi.pdf', 30, 'application/pdf'),
            'doc_type' => 'terms', 'doc_status' => 'active', 'issued_at' => '05/01/2026', 'basis_for' => $blueprint->id,
        ])->assertSessionHasNoErrors();
        $doc->refresh();
        $this->assertSame('the-le-moi.pdf', $doc->original_name);
        $this->assertSame('2026-01-05', $doc->issued_at->toDateString());
        $this->assertNotSame('credit-card-mcc/old.pdf', $doc->path);
        Storage::disk('local')->assertMissing('credit-card-mcc/old.pdf');
        Storage::disk('local')->assertExists($doc->path);
        $this->assertSame($doc->id, (int) $blueprint->refresh()->source_document_id);

        $this->actingAs($this->admin)->patch($url, ['original_name' => ''])->assertSessionHasErrors('original_name');

        // Operator không xoá được; tài liệu của hồ sơ khác không xoá qua mẫu này được.
        $operator = User::factory()->create()->assignRole('Operator');
        $destroy = route('admin.credit-card.profiles.documents.destroy', [$template->id, $doc->id]);
        $this->actingAs($operator)->delete($destroy)->assertForbidden();
        $this->actingAs($this->admin)->delete(route('admin.credit-card.profiles.documents.destroy', [$this->template('vib-family-link')->id, $doc->id]))->assertNotFound();

        // Xoá: mất dòng + file, luật bỏ gắn căn cứ.
        $path = $doc->path;
        $this->actingAs($this->admin)->get(route('admin.credit-card.profiles.show', [$template->id, 'tab' => 'docs']))->assertOk()->assertSee('Xoá tài liệu');
        $this->actingAs($this->admin)->delete($destroy)
            ->assertRedirect(route('admin.credit-card.profiles.show', ['template' => $template->id, 'tab' => 'docs']));
        $this->assertNull(PolicyMccProfileDocument::find($doc->id));
        Storage::disk('local')->assertMissing($path);
        $this->assertNull($blueprint->refresh()->source_document_id);
    }
}
