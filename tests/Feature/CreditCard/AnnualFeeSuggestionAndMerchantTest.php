<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\MccMerchant;
use App\Models\CreditCard\PolicyMccProfile;
use App\Models\CreditCard\PolicyMccProfileRow;
use App\Models\CreditCard\PolicyMccProfileRowCode;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\RcgvPage;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use App\Services\CreditCard\AnnualFeeSuggestionService;
use App\Services\CreditCard\MccMerchantService;
use App\Services\CreditCard\Rcgv\RcgvFeeParser;
use App\Services\CreditCard\Rcgv\RcgvSyncService;
use App\Services\CreditCard\Rcgv\RcgvTemplateMatcher;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Gợi ý phí thường niên (chính thức → RCGV), điền thẻ đang trống, bảng merchant ↔ MCC,
 * báo cáo đối chiếu RCGV.
 */
class AnnualFeeSuggestionAndMerchantTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();
    }

    public static function feeTexts(): array
    {
        return [
            'miễn năm đầu, lấy số' => ['599.000đ/năm (miễn năm đầu có điều kiện)', 599000],
            'sau năm đầu' => ['Miễn phí năm đầu, sau 825.000đ/năm', 825000],
            'tr' => ['1tr/năm', 1000000],
            'k' => ['999k/năm', 999000],
            'chỉ miễn phí ⇒ trống' => ['Miễn phí', null],
            'chưa VAT ⇒ trống' => ['700.000đ chưa VAT', null],
            'khoảng ⇒ trống' => ['Khoảng 2.500.000đ', null],
            'nhiều mức ⇒ trống' => ['Miễn phí năm đầu. Từ năm thứ 2: thẻ có hạn mức 199.000đ/năm; thẻ không hạn mức 90.000đ/năm', null],
            'triệu' => ['30 triệu đồng/năm', 30000000],
        ];
    }

    #[Test]
    #[DataProvider('feeTexts')]
    public function it_reads_the_year_two_fee_or_leaves_it_blank(string $text, ?int $expected): void
    {
        $this->assertSame($expected, RcgvFeeParser::yearlyFee($text)['value']);
    }

    #[Test]
    public function waiver_spend_is_read_only_when_unambiguous(): void
    {
        $this->assertSame(80000000, RcgvFeeParser::waiverSpend('Chi tiêu từ 80 triệu đồng/năm'));
        $this->assertSame(5000000, RcgvFeeParser::waiverSpend('Miễn năm đầu; năm sau miễn nếu chi tiêu từ 5 triệu/năm'));
        $this->assertNull(RcgvFeeParser::waiverSpend('Miễn cho khách hàng đủ điều kiện phát hành'));
    }

    #[Test]
    public function a_page_contradicting_itself_gives_no_fee(): void
    {
        $r = RcgvFeeParser::fromParsedCard([
            'specs' => ['Phí thường niên' => '300.000đ/năm'],
            'fee_sentence' => '1tr/năm',
        ]);

        $this->assertTrue($r['fee_conflict']);
        $this->assertNull($r['annual_fee']);
    }

    #[Test]
    public function parser_reads_the_key_specs_block_and_fee_sentence(): void
    {
        $html = '<html><body><h1>BIDV Flexi</h1><section class="ncs-premium-specs"><div class="ncs-spec-table">'
            .'<div class="ncs-spec-row"><div><span>Phí thường niên</span><small>x</small></div><strong>300.000đ/năm</strong></div>'
            .'<div class="ncs-spec-row"><div><span>Phí ngoại tệ</span></div><strong>2,1%</strong></div>'
            .'</div></section><p>Phí thường niên của thẻ BIDV Flexi là 1tr/năm. Một số ngân hàng…</p></body></html>';

        $r = RcgvSyncService::parseCard($html);

        $this->assertSame(['Phí thường niên' => '300.000đ/năm', 'Phí ngoại tệ' => '2,1%'], $r['data']['specs']);
        $this->assertSame('1tr/năm', $r['data']['fee_sentence']);
    }

    #[Test]
    public function matcher_requires_the_same_words_regardless_of_order_and_accents(): void
    {
        $this->assertSame(RcgvTemplateMatcher::key('BIDV Cashback Online Visa'), RcgvTemplateMatcher::key('bidv visa cashback online'));
        $this->assertSame(RcgvTemplateMatcher::key('Eximbank Visa Platinum Cash Back'), RcgvTemplateMatcher::key('eximbank-visa-platinum-cashback'));
        $this->assertNotSame(RcgvTemplateMatcher::key('VPBank Lady Mastercard'), RcgvTemplateMatcher::key('VPBank Lady Mastercard Platinum'));
    }

    #[Test]
    public function official_profile_wins_and_rcgv_fills_only_missing_fields(): void
    {
        $official = $this->makeSystemTemplate(['name' => 'VPBank Lady Mastercard']);
        $this->profile($official, ['annual_fee_primary' => 499000, 'annual_spend_for_annual_fee_waiver' => null]);
        $this->rcgvCard('vpbank-lady-mastercard', 'VPBank Lady Mastercard', [
            'specs' => ['Phí thường niên' => '599.000đ/năm'],
            'facts' => ['Miễn phí thường niên năm sau' => 'Tổng chi tiêu từ 120 triệu đồng/năm'],
        ]);
        $rcgvOnly = $this->makeSystemTemplate(['name' => 'VIB Family Link']);
        $this->rcgvCard('vib-family-link', 'VIB Family Link', ['specs' => ['Phí thường niên' => 'Miễn phí năm đầu, sau 899.000đ/năm']]);
        $none = $this->makeSystemTemplate(['name' => 'Không có dữ liệu']);

        $s = app(AnnualFeeSuggestionService::class)->forTemplates(collect([$official, $rcgvOnly, $none]));

        $this->assertSame(['annual_fee' => '499000', 'annual_fee_source' => 'official', 'annual_fee_waiver_spend' => '120000000', 'waiver_source' => 'rcgv'], $s[$official->id]);
        $this->assertSame('899000', $s[$rcgvOnly->id]['annual_fee']);
        $this->assertSame('rcgv', $s[$rcgvOnly->id]['annual_fee_source']);
        $this->assertArrayNotHasKey($none->id, $s);
    }

    #[Test]
    public function two_official_profiles_disagreeing_leave_the_field_blank(): void
    {
        $t = $this->makeSystemTemplate(['name' => 'Thẻ hai hồ sơ']);
        $this->profile($t, ['annual_fee_primary' => 499000]);
        $this->profile($t, ['annual_fee_primary' => 599000, 'name' => 'Hồ sơ 2']);

        $this->assertArrayNotHasKey($t->id, app(AnnualFeeSuggestionService::class)->forTemplates(collect([$t])));
    }

    #[Test]
    public function fill_command_only_fills_blank_cells_and_can_roll_back(): void
    {
        $t = $this->makeSystemTemplate(['name' => 'UOB One']);
        $this->profile($t, ['annual_fee_primary' => 1200000, 'annual_spend_for_annual_fee_waiver' => 60000000]);

        $blank = $this->cardOn($t, ['annual_fee' => null, 'annual_fee_waiver_spend' => null]);
        $userTyped = $this->cardOn($t, ['annual_fee' => 999000, 'annual_fee_waiver_spend' => null]);
        $noPolicy = $this->makeUserCard(User::factory()->create()->id, ['annual_fee' => null]);

        Artisan::call('credit-card:fill-annual-fee', ['--dry-run' => true]);
        $this->assertNull($blank->fresh()->annual_fee);

        Artisan::call('credit-card:fill-annual-fee');

        $this->assertEquals(1200000, (float) $blank->fresh()->annual_fee);
        $this->assertEquals(60000000, (float) $blank->fresh()->annual_fee_waiver_spend);
        $this->assertEquals(999000, (float) $userTyped->fresh()->annual_fee); // không ghi đè
        $this->assertEquals(60000000, (float) $userTyped->fresh()->annual_fee_waiver_spend);
        $this->assertNull($noPolicy->fresh()->annual_fee); // không đoán theo tên

        // Chạy lại: không còn gì để điền (idempotent).
        Artisan::call('credit-card:fill-annual-fee');
        $this->assertStringContainsString('Không có ô nào', Artisan::output());

        // Hoàn tác: user đã sửa một ô sau khi điền ⇒ ô đó giữ nguyên.
        $userTyped->update(['annual_fee_waiver_spend' => 50000000]);
        $file = collect(glob(storage_path('app/backups/credit-card/annual-fee-fill-*.csv')))->sort()->last();
        Artisan::call('credit-card:fill-annual-fee', ['--rollback' => $file]);

        $this->assertNull($blank->fresh()->annual_fee);
        $this->assertNull($blank->fresh()->annual_fee_waiver_spend);
        $this->assertEquals(50000000, (float) $userTyped->fresh()->annual_fee_waiver_spend);
        @unlink($file);
    }

    #[Test]
    public function merchants_sync_from_rcgv_and_are_searchable_without_accents(): void
    {
        MccCode::create(['mcc' => '5411', 'description_vi' => 'Siêu thị']);
        RcgvPage::create([
            'kind' => 'mcc', 'url' => 'https://rcgv.vn/check-mcc/mcc-5411-sieu-thi/', 'url_hash' => hash('sha256', 'm1'),
            'mcc' => '5411', 'status' => 'new', 'parsed' => ['mcc' => '5411', 'name' => 'Siêu thị', 'merchants' => ['Bách Hóa Xanh', 'Circle K']],
        ]);
        $service = app(MccMerchantService::class);

        $this->assertSame(2, $service->syncFromRcgv()['created']);
        $this->assertSame(0, $service->syncFromRcgv()['created']); // idempotent
        $this->assertSame(2, MccMerchant::count());

        $user = User::factory()->create();
        $this->actingAs($user)->getJson(route('credit-cards.lookup.merchant', ['q' => 'bach hoa']))
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Bách Hóa Xanh')
            ->assertJsonPath('data.0.mccs.0.mcc', '5411')
            ->assertJsonPath('data.0.mccs.0.description', 'Siêu thị');

        $this->actingAs($user)->getJson(route('credit-cards.lookup.mcc', ['mcc' => '5411']))
            ->assertOk()
            ->assertJsonPath('data.merchants', [['name' => 'Bách Hóa Xanh', 'note' => null], ['name' => 'Circle K', 'note' => null]]);

        $this->actingAs($user)->getJson(route('credit-cards.lookup.merchant', ['q' => 'x']))->assertUnprocessable();
    }

    #[Test]
    public function report_lists_mcc_gaps_fee_conflicts_and_missing_cards(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Permission::create(['name' => 'credit-cards.view']);
        $viewer = User::factory()->create()->givePermissionTo('credit-cards.view');

        $t = $this->makeSystemTemplate(['name' => 'Eximbank Visa Platinum Cashback']);
        $profile = $this->profile($t, []);
        $row = PolicyMccProfileRow::create(['policy_mcc_profile_id' => $profile->id, 'row_type' => PolicyMccProfileRow::TYPE_EXCLUDED, 'category_name' => 'Loại trừ']);
        PolicyMccProfileRowCode::create(['policy_mcc_row_id' => $row->id, 'mcc' => '6300']);
        $this->rcgvCard('eximbank-visa-platinum-cash-back', 'Eximbank Visa Platinum Cash Back', [
            'specs' => ['Phí thường niên' => '499.000đ/năm'],
            'facts' => ['Phí thường niên' => '800.000đ/năm'],
            'mcc_codes' => ['8062', '6300'],
        ]);
        $this->rcgvCard('the-moi-xyz', 'Thẻ Mới XYZ', ['specs' => ['Phí thường niên' => '199.000đ/năm']]);

        $this->actingAs($viewer)->get(route('admin.credit-card.rcgv-sync.report'))
            ->assertOk()
            ->assertSeeInOrder(['8062', '6300'])          // chưa có / đang loại trừ
            ->assertSee('Bài RCGV tự mâu thuẫn')
            ->assertSee('Thẻ Mới XYZ');
    }

    #[Test]
    public function manage_page_ships_the_fee_suggestion_with_each_template(): void
    {
        $user = User::factory()->create();
        $t = $this->makeSystemTemplate(['name' => 'OCB JCB Platinum']);
        $this->profile($t, ['annual_fee_primary' => 999000, 'annual_spend_for_annual_fee_waiver' => 60000000]);

        // `@js` mã hoá dấu nháy kép (thành chuỗi escape u0022) — so đúng chuỗi đã mã hoá như trên trang.
        $html = $this->actingAs($user)->get(route('credit-cards.manage'))->assertOk()->getContent();
        $quote = chr(92).'u0022'; // dấu nháy kép đã mã hoá (chr(92) = dấu gạch chéo ngược)
        $this->assertSame(1, preg_match('/fee_suggestion\\\\u0022:(\{[^}]*\})/', $html, $m), 'Không thấy fee_suggestion trên trang');
        $this->assertSame([
            'annual_fee' => '999000', 'annual_fee_source' => 'official',
            'annual_fee_waiver_spend' => '60000000', 'waiver_source' => 'official',
        ], json_decode(str_replace($quote, '"', $m[1]), true));
    }

    // ------------------------------------------------------------------ helpers

    private function profile(PolicyTemplate $t, array $attrs): PolicyMccProfile
    {
        return PolicyMccProfile::create(array_merge(['policy_template_id' => $t->id, 'name' => 'Hồ sơ '.$t->name], $attrs));
    }

    private function rcgvCard(string $slug, string $title, array $parsed): RcgvPage
    {
        $url = "https://rcgv.vn/{$slug}/";

        return RcgvPage::create([
            'kind' => 'card', 'url' => $url, 'url_hash' => hash('sha256', $url), 'slug' => $slug,
            'title' => $title, 'status' => 'new', 'parsed' => $parsed + ['facts' => [], 'specs' => []],
        ]);
    }

    private function cardOn(PolicyTemplate $t, array $attrs): UserCard
    {
        $card = $this->makeUserCard(User::factory()->create()->id, $attrs);
        $this->makePolicyForCard($card, [['min' => 0, 'max' => null]], [], ['template_id' => $t->id]);

        return $card->fresh();
    }
}
