<?php

namespace Tests\Feature\Admin;

use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\MccMerchant;
use App\Models\CreditCard\RcgvPage;
use App\Models\User;
use App\Services\CreditCard\MccMerchantService;
use App\Services\CreditCard\Rcgv\RcgvMerchantFaqParser;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * "Quản trị → Merchant ↔ MCC": hỏi đáp RCGV ⇒ cặp + ghi chú, đồng bộ không ghi đè admin,
 * thêm/sửa/xoá/khôi phục, tra cứu hai chiều cho user.
 */
class MccMerchantAdminTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $viewer;

    private User $manager;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::create(['name' => 'credit-cards.view']);
        Permission::create(['name' => 'credit-cards.manage']);
        $this->viewer = User::factory()->create()->givePermissionTo('credit-cards.view');
        $this->manager = User::factory()->create()->givePermissionTo(['credit-cards.view', 'credit-cards.manage']);
    }

    private function faqHtml(): string
    {
        $qa = [
            ['Shopee, Lazada, TikTok Shop thuộc MCC nào?', 'Mua sắm online qua Shopee thường ra MCC 7278 hoặc 5262; Lazada hay ra 5411 hoặc 4814; TikTok Shop thường là 5399 hoặc 7311. Kiểm tra T&C thẻ.'],
            ['Highlands Coffee, Starbucks thuộc MCC nào?', 'Tất cả đều là MCC 5814 (Đồ ăn nhanh) — không phải 5812 (Nhà hàng).'],
            ['ShopeeFood, GrabFood, Baemin giao đồ ăn thuộc MCC nào?', 'ShopeeFood (Foody) thường là MCC 5812, GrabFood hay ra MCC 4121 (vận tải) hoặc 5814 tùy loại dịch vụ.'],
            ['WinMart, Circle K thuộc MCC nào?', 'Các chuỗi siêu thị phần lớn dùng MCC 5411: WinMart, Circle K, Big C. FPT Shop thường ra MCC 5732.'],
            ['MCC là gì?', 'Mã 4 số.'],
        ];
        $html = '';
        foreach ($qa as [$q, $a]) {
            $html .= "<details><summary>{$q}</summary><p>{$a}</p></details>";
        }

        return "<html><body>{$html}</body></html>";
    }

    #[Test]
    public function faq_answers_become_merchant_mcc_pairs_with_the_case_as_note(): void
    {
        $entries = RcgvMerchantFaqParser::entries($this->faqHtml());
        $this->assertCount(4, $entries); // câu "MCC là gì?" không có thương hiệu

        $pairs = collect(RcgvMerchantFaqParser::mappings($entries))->groupBy('name')->map(fn ($g) => $g->pluck('mcc')->all());

        $this->assertSame(['7278', '5262'], $pairs['Shopee']);
        $this->assertSame(['5411', '4814'], $pairs['Lazada']);
        $this->assertSame(['5814'], $pairs['Highlands Coffee']);   // "không phải 5812" bị loại
        $this->assertSame(['5812'], $pairs['ShopeeFood']);          // không ăn mã của GrabFood
        $this->assertSame(['4121', '5814'], $pairs['GrabFood']);
        $this->assertSame(['5411'], $pairs['WinMart']);             // tên đứng sau mã
        $this->assertArrayNotHasKey('Baemin', $pairs->all());       // không được nhắc ⇒ không đoán

        $shopee = collect(RcgvMerchantFaqParser::mappings($entries))->firstWhere('name', 'Shopee');
        $this->assertSame('Mua sắm online qua Shopee thường ra MCC 7278 hoặc 5262', $shopee['note']);
    }

    #[Test]
    public function sync_never_overrides_admin_edits_or_resurrects_deleted_rows(): void
    {
        RcgvPage::create([
            'kind' => RcgvPage::KIND_MCC_FAQ, 'url' => 'https://rcgv.vn/check-mcc/', 'url_hash' => hash('sha256', 'faq'),
            'status' => 'new', 'parsed' => ['entries' => RcgvMerchantFaqParser::entries($this->faqHtml())],
        ]);
        $service = app(MccMerchantService::class);
        $service->syncFromRcgv();

        $shopee = MccMerchant::where('name', 'Shopee')->where('mcc', '7278')->first();
        $this->actingAs($this->manager)->patch(route('admin.credit-card.mcc-merchants.update', $shopee), [
            'name' => 'Shopee', 'mcc' => '7278', 'note' => 'Thanh toán thẻ trên app Shopee',
        ])->assertRedirect();
        $lazada = MccMerchant::where('name', 'Lazada')->where('mcc', '4814')->first();
        $this->actingAs($this->manager)->delete(route('admin.credit-card.mcc-merchants.destroy', $lazada))->assertRedirect();

        $stats = $service->syncFromRcgv();

        $this->assertSame(0, $stats['created']);
        $this->assertSame('Thanh toán thẻ trên app Shopee', $shopee->fresh()->note);
        $this->assertTrue($shopee->fresh()->edited_by_admin);
        $this->assertNull(MccMerchant::where('name', 'Lazada')->where('mcc', '4814')->first()); // vẫn đã xoá

        $this->actingAs($this->manager)->post(route('admin.credit-card.mcc-merchants.restore', $lazada->id))->assertRedirect();
        $this->assertNotNull(MccMerchant::where('name', 'Lazada')->where('mcc', '4814')->first());
    }

    private function faqPage(string $shopeeAnswer = 'Mua sắm online qua Shopee thường ra MCC 7278 hoặc 5262.'): RcgvPage
    {
        $html = "<html><body><details><summary>Shopee thuộc MCC nào?</summary><p>{$shopeeAnswer}</p></details></body></html>";
        $page = RcgvPage::query()->firstOrNew(['url_hash' => hash('sha256', 'faq')]);
        $page->fill([
            'kind' => RcgvPage::KIND_MCC_FAQ, 'url' => 'https://rcgv.vn/check-mcc/', 'status' => 'new',
            'parsed' => ['entries' => RcgvMerchantFaqParser::entries($html)],
        ])->save();

        return $page;
    }

    #[Test]
    public function rcgv_change_to_an_admin_row_waits_for_approval_and_is_not_proposed_twice(): void
    {
        $this->faqPage();
        $service = app(MccMerchantService::class);
        $service->syncFromRcgv();
        $row = MccMerchant::where('name_key', 'shopee')->where('mcc', '7278')->first();
        $this->actingAs($this->manager)->patch(route('admin.credit-card.mcc-merchants.update', $row), [
            'name' => 'Shopee', 'mcc' => '7278', 'note' => 'Ghi chú của admin',
        ]);

        // RCGV đổi câu trả lời ⇒ chờ duyệt, KHÔNG ghi đè.
        $this->faqPage('Shopee nay thường ra MCC 7278 khi thanh toán thẻ trực tiếp.');
        $this->assertSame(1, $service->syncFromRcgv()['pending']);
        $row->refresh();
        $this->assertSame('Ghi chú của admin', $row->note);
        $this->assertSame('Shopee nay thường ra MCC 7278 khi thanh toán thẻ trực tiếp.', $row->pending_note);

        $this->actingAs($this->viewer)->get(route('admin.credit-card.mcc-merchants.index'))
            ->assertOk()->assertSee('chờ duyệt')->assertSee('mm-pending-banner', false);

        // Bỏ qua ⇒ lần đồng bộ sau không đề xuất lại đúng nội dung đó.
        $this->actingAs($this->manager)->post(route('admin.credit-card.mcc-merchants.review', $row), ['action' => 'reject'])->assertRedirect();
        $this->assertNull($row->fresh()->pending_note);
        $this->assertSame(0, $service->syncFromRcgv()['pending']);
        $this->assertSame('Ghi chú của admin', $row->fresh()->note);

        // RCGV đổi tiếp ⇒ đề xuất mới; Duyệt ⇒ áp ghi chú RCGV.
        $this->faqPage('Shopee ra MCC 7278 với thẻ Visa.');
        $service->syncFromRcgv();
        $this->actingAs($this->manager)->post(route('admin.credit-card.mcc-merchants.review', $row), ['action' => 'approve']);
        $this->assertSame('Shopee ra MCC 7278 với thẻ Visa.', $row->fresh()->note);
        $this->assertNull($row->fresh()->pending_note);
    }

    #[Test]
    public function a_manually_added_pair_is_never_changed_and_rcgv_info_waits_for_approval(): void
    {
        $this->actingAs($this->manager)->post(route('admin.credit-card.mcc-merchants.store'), [
            'name' => 'Shopee', 'mcc' => '7278', 'note' => 'Tôi tự thêm',
        ]);
        $this->faqPage();

        $stats = app(MccMerchantService::class)->syncFromRcgv();

        $manual = MccMerchant::where('name_key', 'shopee')->where('mcc', '7278')->first();
        $this->assertSame('Tôi tự thêm', $manual->note);
        $this->assertSame('admin', $manual->source);
        $this->assertNotNull($manual->pending_note);

        // Mã MỚI 5262 cho cửa hàng admin quản lý ⇒ chờ duyệt, ẩn với user.
        $new = MccMerchant::where('name_key', 'shopee')->where('mcc', '5262')->first();
        $this->assertSame(MccMerchant::REVIEW_PENDING_NEW, $new->review_status);
        $this->assertSame(2, $stats['pending']);

        $user = User::factory()->create();
        $this->actingAs($user)->getJson(route('credit-cards.lookup.merchant', ['q' => 'shopee']))
            ->assertOk()->assertJsonCount(1, 'data.0.mccs')->assertJsonPath('data.0.mccs.0.mcc', '7278');

        $this->actingAs($this->manager)->post(route('admin.credit-card.mcc-merchants.review', $new), ['action' => 'approve']);
        $this->actingAs($user)->getJson(route('credit-cards.lookup.merchant', ['q' => 'shopee']))
            ->assertOk()->assertJsonCount(2, 'data.0.mccs');
    }

    #[Test]
    public function saving_from_the_table_returns_json_without_a_page_reload(): void
    {
        MccCode::create(['mcc' => '5262', 'description_vi' => 'Sàn thương mại điện tử']);
        $row = MccMerchant::create(['name' => 'Shopee', 'name_key' => 'shopee', 'mcc' => '7278', 'source' => 'rcgv-faq']);

        $this->actingAs($this->manager)
            ->patchJson(route('admin.credit-card.mcc-merchants.update', $row), ['name' => 'Shopee', 'mcc' => '5262', 'note' => 'Mua trên app'])
            ->assertOk()
            ->assertJsonPath('row.mcc', '5262')
            ->assertJsonPath('row.note', 'Mua trên app')
            ->assertJsonPath('row.description', 'Sàn thương mại điện tử')
            ->assertJsonPath('row.edited_by_admin', true);
        $this->assertTrue($row->fresh()->edited_by_admin);

        // Lỗi kiểm tra ⇒ 422 JSON (hiện ngay trên dòng), không đổi dữ liệu.
        $this->actingAs($this->manager)
            ->patchJson(route('admin.credit-card.mcc-merchants.update', $row), ['name' => 'Shopee', 'mcc' => '52'])
            ->assertStatus(422)->assertJsonValidationErrors('mcc');
        $this->assertSame('5262', $row->fresh()->mcc);

        $this->actingAs($this->viewer)
            ->patchJson(route('admin.credit-card.mcc-merchants.update', $row), ['name' => 'X', 'mcc' => '1111'])
            ->assertForbidden();
    }

    #[Test]
    public function columns_sort_by_name_or_mcc_and_rows_offer_duplicate(): void
    {
        foreach ([['Zara', '5651'], ['Apple', '5732'], ['Mixue', '5812']] as [$name, $mcc]) {
            MccMerchant::create(['name' => $name, 'name_key' => MccMerchantService::key($name), 'mcc' => $mcc, 'source' => 'admin']);
        }

        $this->actingAs($this->manager)->get(route('admin.credit-card.mcc-merchants.index'))
            ->assertOk()->assertSeeInOrder(['Apple', 'Mixue', 'Zara'])->assertSee('Duplicate');
        $this->actingAs($this->manager)->get(route('admin.credit-card.mcc-merchants.index', ['sort' => 'name', 'dir' => 'desc']))
            ->assertSeeInOrder(['Zara', 'Mixue', 'Apple']);
        $this->actingAs($this->manager)->get(route('admin.credit-card.mcc-merchants.index', ['sort' => 'mcc', 'dir' => 'desc']))
            ->assertSeeInOrder(['5812', '5732', '5651']);
    }

    #[Test]
    public function an_existing_page_row_gets_the_faq_note_when_it_has_none(): void
    {
        MccMerchant::create(['name' => 'Circle K', 'name_key' => 'circlek', 'mcc' => '5411', 'source' => 'rcgv.vn']);
        RcgvPage::create([
            'kind' => RcgvPage::KIND_MCC_FAQ, 'url' => 'https://rcgv.vn/check-mcc/', 'url_hash' => hash('sha256', 'faq'),
            'status' => 'new', 'parsed' => ['entries' => RcgvMerchantFaqParser::entries($this->faqHtml())],
        ]);

        app(MccMerchantService::class)->syncFromRcgv();

        $this->assertStringContainsString('phần lớn dùng MCC 5411', (string) MccMerchant::where('name_key', 'circlek')->where('mcc', '5411')->value('note'));
    }

    #[Test]
    public function admin_can_add_and_duplicates_are_rejected(): void
    {
        $this->actingAs($this->manager)->post(route('admin.credit-card.mcc-merchants.store'), [
            'name' => 'Shopee', 'mcc' => '4829', 'note' => 'Thanh toán qua ví ShopeePay',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $row = MccMerchant::where('mcc', '4829')->first();
        $this->assertSame('admin', $row->source);
        $this->assertTrue($row->edited_by_admin);

        // "S hopee" cùng khoá với "Shopee" ⇒ trùng.
        $this->actingAs($this->manager)->post(route('admin.credit-card.mcc-merchants.store'), ['name' => 'S hopee', 'mcc' => '4829'])
            ->assertSessionHasErrors('name');
        $this->actingAs($this->manager)->post(route('admin.credit-card.mcc-merchants.store'), ['name' => 'X', 'mcc' => '48'])
            ->assertSessionHasErrors('mcc');
    }

    #[Test]
    public function viewers_can_look_and_search_both_ways_but_not_edit(): void
    {
        MccCode::create(['mcc' => '5262', 'description_vi' => 'Sàn thương mại điện tử']);
        $row = MccMerchant::create(['name' => 'Shopee', 'name_key' => 'shopee', 'mcc' => '5262', 'note' => 'Mua hàng trên sàn', 'source' => 'admin']);
        MccMerchant::create(['name' => 'Tiki', 'name_key' => 'tiki', 'mcc' => '5311', 'source' => 'admin']);

        $this->actingAs($this->viewer)->get(route('admin.credit-card.mcc-merchants.index', ['q' => 'shop']))
            ->assertOk()->assertSee('Mua hàng trên sàn')->assertDontSee('Tiki');
        $this->actingAs($this->viewer)->get(route('admin.credit-card.mcc-merchants.index', ['q' => '5262']))
            ->assertOk()->assertSee('Shopee');
        $this->actingAs($this->viewer)->patch(route('admin.credit-card.mcc-merchants.update', $row), ['name' => 'X', 'mcc' => '1111'])
            ->assertForbidden();
        $this->actingAs(User::factory()->create())->get(route('admin.credit-card.mcc-merchants.index'))->assertForbidden();

        // User: tên ⇒ MCC + ghi chú; MCC ⇒ cửa hàng + ghi chú.
        $user = User::factory()->create();
        $this->actingAs($user)->getJson(route('credit-cards.lookup.merchant', ['q' => 'shopee']))
            ->assertOk()->assertJsonPath('data.0.mccs.0.note', 'Mua hàng trên sàn');
        $this->actingAs($user)->getJson(route('credit-cards.lookup.mcc', ['mcc' => '5262']))
            ->assertOk()->assertJsonPath('data.merchants.0', ['name' => 'Shopee', 'note' => 'Mua hàng trên sàn']);
    }
}
