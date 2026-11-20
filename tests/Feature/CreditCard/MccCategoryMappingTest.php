<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\PolicyMccCategoryMap;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\StatementPeriod;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use App\Services\CreditCard\CardPolicyTemplateMatch;
use App\Services\CreditCard\CashbackCalculator;
use App\Services\CreditCard\CashbackRecordService;
use App\Services\CreditCard\CreditCardTransactionService;
use App\Services\CreditCard\MccCategoryResolver;
use App\Services\CreditCard\PolicyCloneService;
use App\Services\CreditCard\PolicyMccCategoryMapBuilder;
use App\Services\CreditCard\PolicyMccCategoryMapPresenter;
use App\Services\CreditCard\PolicyMccProfileService;
use App\Services\CreditCard\SpendCategoryTreatment;
use App\Services\CreditCard\SystemCategoryService;
use App\Services\CreditCard\TransactionLine;
use Carbon\CarbonImmutable;
use Database\Seeders\CreditCardSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Quy tắc chốt 19/11/2026: MCC của giao dịch được quy về danh mục theo bảng ánh xạ của
 * chính sách lúc LƯU; engine chỉ tính theo danh mục. Ba danh mục hệ thống mới:
 * Chi tiêu khác (mức danh mục còn lại), Chi tiêu không hoàn tiền (vẫn tính doanh số),
 * Chi tiêu không tính doanh số (không hoàn, không tính doanh số).
 */
class MccCategoryMappingTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $user;

    private PolicyTemplate $shinhan;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        app(CreditCardSeeder::class)->run();
        $this->user = User::factory()->create();
        $this->shinhan = PolicyTemplate::query()->system()->where('slug', 'shinhan-supreme-visa')->firstOrFail();

        foreach (['5262', '5399', '8211', '6011', '4829', '5311'] as $mcc) {
            MccCode::create(['mcc' => $mcc, 'description_vi' => 'MCC '.$mcc, 'verification_status' => 'verified']);
        }

        app(PolicyMccProfileService::class)->create([
            'policy_template_id' => $this->shinhan->id,
            'name' => 'Shinhan Supreme (test)',
            'included' => [
                ['category_name' => 'Thương mại điện tử', 'codes' => ['5262']],
                ['category_name' => 'Giáo dục', 'codes' => ['8211']],
                ['category_name' => 'Giao dịch khác', 'codes' => []],
            ],
            'excluded' => [
                ['category_name' => 'Rút tiền mặt', 'codes' => ['6011']],
                ['category_name' => 'Không tính vào chi tiêu tối thiểu', 'codes' => ['4829']],
                ['category_name' => 'Loại trừ khi hoàn tiền tại Shopee', 'codes' => ['5311']],
            ],
        ]);
    }

    #[Test]
    public function migration_adds_the_three_special_system_categories(): void
    {
        $names = Category::query()->system()->whereIn('slug', SpendCategoryTreatment::SLUGS)->pluck('name', 'slug')->all();

        $this->assertSame([
            'chi-tieu-khac' => 'Chi tiêu khác',
            'chi-tieu-khong-hoan-tien' => 'Chi tiêu không hoàn tiền',
            'chi-tieu-khong-tinh-doanh-so' => 'Chi tiêu không tính doanh số',
        ], collect($names)->sortKeys()->all());
    }

    #[Test]
    public function builder_maps_profile_rows_to_policy_categories(): void
    {
        $result = app(PolicyMccCategoryMapBuilder::class)->build($this->shinhan, write: true);
        $statuses = collect($result['report'])->pluck('status', 'row')->all();

        $this->assertSame('matched_name', $statuses['Thương mại điện tử']);
        $this->assertSame('matched_name', $statuses['Giáo dục']);
        $this->assertSame('no_codes', $statuses['Giao dịch khác']);
        $this->assertSame(SpendCategoryTreatment::SLUG_NO_CASHBACK, $statuses['Rút tiền mặt']);
        $this->assertSame(SpendCategoryTreatment::SLUG_NO_SPEND, $statuses['Không tính vào chi tiêu tối thiểu']);
        $this->assertSame('skipped_scoped', $statuses['Loại trừ khi hoàn tiền tại Shopee']);

        $this->assertSame([$this->id('san-thuong-mai-dien-tu')], $this->maps('5262')->pluck('category_id')->all());
        $this->assertTrue($this->maps('5262')->first()->is_primary);
        $this->assertSame([$this->id('giao-duc-hoc-phi')], $this->maps('8211')->pluck('category_id')->all());
        $this->assertSame([$this->id(SpendCategoryTreatment::SLUG_NO_CASHBACK)], $this->maps('6011')->pluck('category_id')->all());
        $this->assertSame([$this->id(SpendCategoryTreatment::SLUG_NO_SPEND)], $this->maps('4829')->pluck('category_id')->all());
        $this->assertCount(0, $this->maps('5311'));
    }

    #[Test]
    public function name_matching_prefers_the_longest_phrase_and_falls_back_to_platform_categories(): void
    {
        $builder = app(PolicyMccCategoryMapBuilder::class);
        $aliasIds = (new \ReflectionMethod($builder, 'aliasIds'))->getClosure($builder);
        $tmdt = $this->id('san-thuong-mai-dien-tu');
        $dienMay = $this->id('dien-may') ?: Category::create([
            'scope' => 'system', 'owner_user_id' => 0, 'name' => 'Điện máy', 'slug' => 'dien-may', 'is_active' => true,
        ])->id;

        // Lỗi đã gặp trên dữ liệu thật: "Thương mại điện tử" bị ghép thêm "điện tử" ⇒ Điện máy.
        $this->assertSame([$tmdt], $aliasIds('Thương mại điện tử', [$tmdt => true, $dienMay => true]));
        $this->assertSame([$dienMay], $aliasIds('Nhóm Đồ điện tử, điện máy', [$tmdt => true, $dienMay => true]));

        // Chính sách không có "Sàn TMĐT" mà có rule riêng từng sàn (MSB Online) ⇒ ánh xạ vào các sàn.
        $shopee = $this->id('shopee');
        $lazada = $this->id('lazada');
        $this->assertSame([$shopee, $lazada], $aliasIds('Thương mại điện tử', [$shopee => true, $lazada => true]));
    }

    #[Test]
    public function rebuilding_keeps_rows_added_by_admin(): void
    {
        PolicyMccCategoryMap::create([
            'policy_template_id' => $this->shinhan->id, 'mcc' => '5399',
            'category_id' => $this->id('bao-hiem'), 'source' => PolicyMccCategoryMap::SOURCE_ADMIN,
        ]);

        app(PolicyMccCategoryMapBuilder::class)->build($this->shinhan, write: true);
        app(PolicyMccCategoryMapBuilder::class)->build($this->shinhan, write: true);

        $this->assertSame([$this->id('bao-hiem')], $this->maps('5399')->pluck('category_id')->all());
        $this->assertCount(1, $this->maps('8211'), 'Chạy lại không nhân đôi dòng sinh từ hồ sơ.');
    }

    #[Test]
    public function builder_dry_run_writes_nothing(): void
    {
        Artisan::call('credit-card:mcc-map-build', ['--template' => [$this->shinhan->id]]);

        $this->assertSame(0, PolicyMccCategoryMap::query()->count());
    }

    #[Test]
    public function saving_a_transaction_moves_it_to_the_category_of_its_mcc(): void
    {
        $card = $this->shinhanCard();

        // Chọn sai danh mục ⇒ đổi theo MCC + giữ lại danh mục user chọn + thông báo.
        $wrong = $this->create($card, 'am-thuc-an-uong', '5262');
        $this->assertSame($this->id('san-thuong-mai-dien-tu'), $wrong->category_id);
        $this->assertSame($this->id('am-thuc-an-uong'), $wrong->user_category_id);
        $this->assertSame(MccCategoryResolver::CHANGED, $wrong->mcc_resolution);
        $this->assertStringContainsString('đã đổi danh mục', (string) $wrong->mccWarning());
        $this->assertSame('12.000', $wrong->cashback_percent_snapshot);

        // Chọn đúng danh mục của MCC ⇒ giữ nguyên, không thông báo.
        $kept = $this->create($card, 'san-thuong-mai-dien-tu', '5262');
        $this->assertSame($this->id('san-thuong-mai-dien-tu'), $kept->category_id);
        $this->assertSame(MccCategoryResolver::KEPT, $kept->mcc_resolution);
        $this->assertNull($kept->user_category_id);
        $this->assertNull($kept->mccWarning());

        // Chưa chọn danh mục ⇒ lấy theo MCC.
        $this->assertSame($this->id('giao-duc-hoc-phi'), $this->create($card, null, '8211')->category_id);
    }

    #[Test]
    public function store_api_asks_for_confirmation_before_changing_the_category_by_mcc(): void
    {
        $card = $this->shinhanCard();
        $before = Transaction::query()->count();
        $payload = [
            'user_card_id' => $card->id,
            'transaction_date' => '2026-09-05',
            'amount' => '100000',
            'category_id' => $this->id('am-thuc-an-uong'),
            'mcc' => '5262',
        ];

        // Lần đầu: chưa lưu, trả 409 kèm danh mục user chọn + danh mục theo ngân hàng.
        $this->actingAs($this->user)->postJson(route('credit-cards.api.transactions.store'), $payload)
            ->assertStatus(409)
            ->assertJsonPath('mcc_confirm', true)
            ->assertJsonPath('mcc_check.status', MccCategoryResolver::CHANGED)
            ->assertJsonPath('mcc_check.chosen_category.id', $this->id('am-thuc-an-uong'))
            ->assertJsonPath('mcc_check.target_category.id', $this->id('san-thuong-mai-dien-tu'));
        $this->assertSame($before, Transaction::query()->count());

        // MCC không có trong bảng ánh xạ ⇒ cũng hỏi lại.
        $this->actingAs($this->user)->postJson(route('credit-cards.api.transactions.store'), ['mcc' => '5399'] + $payload)
            ->assertStatus(409)
            ->assertJsonPath('mcc_check.status', MccCategoryResolver::UNMAPPED);

        // MCC khớp danh mục / không có MCC ⇒ lưu luôn, không hỏi.
        $this->actingAs($this->user)->postJson(route('credit-cards.api.transactions.store'), ['category_id' => $this->id('san-thuong-mai-dien-tu')] + $payload)
            ->assertCreated();
        $this->actingAs($this->user)->postJson(route('credit-cards.api.transactions.store'), ['mcc' => null, 'amount' => '120000'] + $payload)
            ->assertCreated()
            ->assertJsonPath('data.category_id', $this->id('am-thuc-an-uong'));

        // Đồng ý ⇒ lưu, danh mục theo chính sách ngân hàng.
        $this->actingAs($this->user)->postJson(route('credit-cards.api.transactions.store'), ['mcc_ack' => true, 'amount' => '130000'] + $payload)
            ->assertCreated()
            ->assertJsonPath('data.category_id', $this->id('san-thuong-mai-dien-tu'));
    }

    #[Test]
    public function store_api_keeps_the_chosen_category_when_the_user_asks_and_flags_it(): void
    {
        $card = $this->shinhanCard();
        $payload = [
            'user_card_id' => $card->id,
            'transaction_date' => '2026-09-05',
            'amount' => '100000',
            'category_id' => $this->id('am-thuc-an-uong'),
            'mcc' => '5262',
        ];

        // "Giữ danh mục bạn chọn" ⇒ lưu luôn (không hỏi lại), danh mục user chọn, MCC giữ nguyên.
        $id = $this->actingAs($this->user)->postJson(route('credit-cards.api.transactions.store'), ['mcc_keep' => true] + $payload)
            ->assertCreated()
            ->assertJsonPath('data.category_id', $this->id('am-thuc-an-uong'))
            ->json('data.id');

        $kept = Transaction::query()->findOrFail($id);
        $this->assertSame('5262', $kept->mcc);
        $this->assertSame(MccCategoryResolver::USER_KEPT, $kept->mcc_resolution);
        $this->assertNull($kept->user_category_id);
        $this->assertStringContainsString('Bạn giữ danh mục "Ẩm thực & Ăn uống"', (string) $kept->mccWarning());
        $this->assertFalse(CashbackRecordService::usesLegacyMccRule($kept), 'Đã đối chiếu ⇒ không rơi về cách tính cũ.');

        // Tính tiền như giao dịch cùng danh mục không có MCC.
        $plain = $this->create($card, 'am-thuc-an-uong', null);
        $this->assertSame($plain->cashback_percent_snapshot, $kept->cashback_percent_snapshot);

        // MCC không có trong bảng ánh xạ ⇒ danh mục vốn đã giữ nguyên, không gắn `user_kept`.
        $unmapped = $this->actingAs($this->user)->postJson(route('credit-cards.api.transactions.store'), ['mcc_keep' => true, 'mcc' => '5399', 'amount' => '110000'] + $payload)
            ->assertCreated()->json('data.id');
        $this->assertSame(MccCategoryResolver::UNMAPPED, Transaction::query()->findOrFail($unmapped)->mcc_resolution);
    }

    #[Test]
    public function unmapped_mcc_goes_to_other_spend_or_keeps_the_chosen_category_with_a_warning(): void
    {
        $card = $this->shinhanCard();

        $other = $this->create($card, null, '5399');
        $this->assertSame($this->id(SpendCategoryTreatment::SLUG_OTHER), $other->category_id);
        $this->assertSame(MccCategoryResolver::OTHER, $other->mcc_resolution);
        $this->assertSame('0.300', $other->cashback_percent_snapshot, 'Chi tiêu khác ⇒ mức danh mục còn lại.');

        $chosen = $this->create($card, 'giao-duc-hoc-phi', '5399');
        $this->assertSame($this->id('giao-duc-hoc-phi'), $chosen->category_id);
        $this->assertSame(MccCategoryResolver::UNMAPPED, $chosen->mcc_resolution);
        $this->assertStringContainsString('kiểm tra lại danh mục', (string) $chosen->mccWarning());
        $this->assertSame('12.000', $chosen->cashback_percent_snapshot, 'Giữ danh mục user chọn ⇒ tính theo danh mục đó.');
    }

    #[Test]
    public function no_cashback_spend_counts_toward_the_period_total_but_no_spend_does_not(): void
    {
        $card = $this->shinhanCard();

        $noCashback = $this->create($card, 'am-thuc-an-uong', '6011', '200000');
        $this->assertSame($this->id(SpendCategoryTreatment::SLUG_NO_CASHBACK), $noCashback->category_id);
        $this->assertFalse((bool) $noCashback->is_eligible);
        $this->assertSame(Transaction::REASON_NO_CASHBACK_CATEGORY, $noCashback->ineligible_reason);
        $this->assertSame('0.00', $noCashback->cashback_amount_snapshot);

        $noSpend = $this->create($card, 'am-thuc-an-uong', '4829', '300000');
        $this->assertSame($this->id(SpendCategoryTreatment::SLUG_NO_SPEND), $noSpend->category_id);
        $this->assertSame(Transaction::REASON_MCC_EXCLUDED, $noSpend->ineligible_reason);
        $this->assertSame('0.00', $noSpend->cashback_amount_snapshot);

        // Tổng kỳ = 3tr (giao dịch nền) + 200k "không hoàn tiền"; 300k "không tính doanh số" bị loại.
        $this->assertSame('3200000.00', $noSpend->statementPeriod->refresh()->total_eligible_spend);
    }

    #[Test]
    public function calculator_counts_no_cashback_lines_toward_minimum_spend(): void
    {
        $rules = [[
            'id' => 1, 'category_id' => null, 'combo_id' => null, 'scope_type' => 'other',
            'spend_from' => 0.0, 'spend_to' => null, 'cashback_percent' => 1.0,
            'max_cashback_per_transaction' => null, 'max_cashback_per_category_per_period' => null,
            'min_transaction_amount' => null,
        ]];
        $normal = new TransactionLine(1, '2026-09-01', 99, '600000', false, false);

        $met = (new CashbackCalculator)->calculate($rules, [$normal, new TransactionLine(2, '2026-09-02', 98, '500000', false, true)], 1000000.0, null);
        $this->assertTrue($met[0]->isEligible, '600k + 500k không hoàn tiền ≥ mốc 1 triệu.');
        $this->assertSame(CashbackCalculator::REASON_NO_CASHBACK_CATEGORY, $met[1]->ineligibleReason);

        $notMet = (new CashbackCalculator)->calculate($rules, [$normal, new TransactionLine(2, '2026-09-02', 98, '500000', true, false)], 1000000.0, null);
        $this->assertSame(CashbackCalculator::REASON_BELOW_MINIMUM_SPEND, $notMet[0]->ineligibleReason, 'Không tính doanh số ⇒ chỉ 600k < mốc.');
    }

    #[Test]
    public function editing_the_transaction_re_resolves_and_clearing_the_mcc_restores_the_users_category(): void
    {
        $card = $this->shinhanCard();
        $service = app(CreditCardTransactionService::class);
        $t = $this->create($card, 'am-thuc-an-uong', '5262');

        $t = $service->update($this->user->id, $t->id, ['mcc' => '8211']);
        $this->assertSame($this->id('giao-duc-hoc-phi'), $t->category_id);

        $t = $service->update($this->user->id, $t->id, ['mcc' => null]);
        $this->assertSame($this->id('am-thuc-an-uong'), $t->category_id);
        $this->assertNull($t->mcc_resolution);
        $this->assertNull($t->user_category_id);
    }

    #[Test]
    public function card_without_mapping_keeps_the_chosen_category(): void
    {
        $card = $this->shinhanCard(build: false);

        $t = $this->create($card, 'am-thuc-an-uong', '5262');

        $this->assertSame($this->id('am-thuc-an-uong'), $t->category_id);
        $this->assertNull($t->mcc_resolution, 'Chưa có ánh xạ ⇒ giữ cách tính cũ, chờ xử lý lại.');
        $this->assertTrue(CashbackRecordService::usesLegacyMccRule($t));
    }

    #[Test]
    public function recategorize_command_previews_then_applies_to_legacy_transactions(): void
    {
        $card = $this->shinhanCard();
        $legacy = $this->legacyTransaction($card, 'am-thuc-an-uong', '5262');
        $cashbackBefore = $legacy->cashback_amount_snapshot;

        Artisan::call('credit-card:mcc-recategorize');
        $this->assertNull($legacy->refresh()->mcc_resolution, 'Chạy thử không ghi.');
        $this->assertSame($this->id('am-thuc-an-uong'), $legacy->category_id);

        // Mặc định KHÔNG đổi tiền: đổi Ẩm thực → Sàn TMĐT làm đổi cashback ⇒ kỳ giữ nguyên.
        Artisan::call('credit-card:mcc-recategorize', ['--write' => true]);
        $legacy->refresh();
        $this->assertNull($legacy->mcc_resolution);
        $this->assertSame($this->id('am-thuc-an-uong'), $legacy->category_id);
        $this->assertSame($cashbackBefore, $legacy->cashback_amount_snapshot);

        Artisan::call('credit-card:mcc-recategorize', ['--write' => true, '--allow-cashback-change' => true]);
        $legacy->refresh();
        $this->assertSame(MccCategoryResolver::CHANGED, $legacy->mcc_resolution);
        $this->assertSame($this->id('san-thuong-mai-dien-tu'), $legacy->category_id);
        $this->assertSame($this->id('am-thuc-an-uong'), $legacy->user_category_id);
    }

    #[Test]
    public function recategorize_applies_when_cashback_is_unchanged(): void
    {
        $card = $this->shinhanCard();
        // Đã đúng danh mục của MCC ⇒ chỉ ghi nhận đối chiếu, tiền không đổi ⇒ được áp dụng.
        $legacy = $this->legacyTransaction($card, 'san-thuong-mai-dien-tu', '5262');
        $before = $legacy->cashback_amount_snapshot;

        Artisan::call('credit-card:mcc-recategorize', ['--write' => true]);

        $legacy->refresh();
        $this->assertSame(MccCategoryResolver::KEPT, $legacy->mcc_resolution);
        $this->assertSame($before, $legacy->cashback_amount_snapshot);
    }

    #[Test]
    public function card_whose_policy_was_customized_does_not_use_the_mapping(): void
    {
        $card = $this->shinhanCard();
        $this->assertSame($this->shinhan->id, app(MccCategoryResolver::class)->templateIdFor($card));

        // User đổi tỷ lệ một quy tắc ⇒ lệch mẫu ⇒ không áp bảng ánh xạ, giữ danh mục user chọn.
        $ruleId = DB::connection('creditcard')->table('credit_card_policy_tier_categories')
            ->whereIn('tier_id', DB::connection('creditcard')->table('credit_card_policy_tiers')
                ->where('policy_id', $card->current_policy_id)->pluck('id'))
            ->value('id');
        DB::connection('creditcard')->table('credit_card_policy_tier_categories')
            ->where('id', $ruleId)->update(['cashback_percent' => '1.234']);
        $this->app->forgetScopedInstances();

        $card = UserCard::query()->findOrFail($card->id);
        $this->assertSame(CardPolicyTemplateMatch::CUSTOMIZED, app(CardPolicyTemplateMatch::class)->classify($card)['status']);
        $this->assertNull(app(MccCategoryResolver::class)->templateIdFor($card));

        $t = $this->create($card, 'am-thuc-an-uong', '5262');
        $this->assertSame($this->id('am-thuc-an-uong'), $t->category_id);
        $this->assertNull($t->mcc_resolution, 'Thẻ đã chỉnh ⇒ giữ cách tính cũ.');
    }

    #[Test]
    public function exclusion_wording_is_shown_under_the_two_exclusion_categories(): void
    {
        app(PolicyMccCategoryMapBuilder::class)->build($this->shinhan, write: true);

        $ordered = app(PolicyMccCategoryMapPresenter::class)->present($this->shinhan, false)['groups'];
        // Hai danh mục loại trừ luôn nằm dưới cùng: không hoàn tiền rồi không tính doanh số.
        $this->assertSame(['no_cashback', 'no_spend'], array_slice(array_column($ordered, 'kind'), -2));
        $this->assertNotContains('no_cashback', array_slice(array_column($ordered, 'kind'), 0, -2));
        $groups = collect($ordered)->keyBy('kind');

        $noCashback = collect($groups['no_cashback']['texts'])->pluck('text')->all();
        $this->assertContains('Rút tiền mặt', $noCashback);
        $this->assertSame(['6011'], collect($groups['no_cashback']['texts'])->firstWhere('text', 'Rút tiền mặt')['codes']);
        $this->assertSame(['Không tính vào chi tiêu tối thiểu'], collect($groups['no_spend']['texts'])->pluck('text')->all());

        // Dòng loại trừ KHÔNG ghi mã vẫn hiện chữ (nhóm có thể chưa có MCC nào).
        PolicyMccCategoryMap::query()->where('policy_template_id', $this->shinhan->id)
            ->where('category_id', $this->id(SpendCategoryTreatment::SLUG_NO_SPEND))->delete();
        $groups = collect(app(PolicyMccCategoryMapPresenter::class)->present($this->shinhan, false)['groups'])->keyBy('kind');
        $this->assertSame([], $groups['no_spend']['mccs']);
        $this->assertNotEmpty($groups['no_spend']['texts']);
    }

    #[Test]
    public function card_level_decision_overrides_the_automatic_template_match(): void
    {
        $card = $this->shinhanCard();
        DB::connection('creditcard')->table('credit_card_policy_tier_categories')
            ->whereIn('tier_id', DB::connection('creditcard')->table('credit_card_policy_tiers')->where('policy_id', $card->current_policy_id)->pluck('id'))
            ->limit(1)->update(['cashback_percent' => '1.234']);
        $this->app->forgetScopedInstances();
        $card = UserCard::query()->findOrFail($card->id);
        $this->assertNull(app(MccCategoryResolver::class)->templateIdFor($card), 'Đã chỉnh + tự động ⇒ không áp.');

        $this->actingAs($this->user)->getJson(route('credit-cards.api.mcc-maps.card', $card->id))->assertJsonPath('data.applies', false);

        $card->forceFill(['mcc_mapping_enabled' => true])->save();
        $this->assertSame($this->shinhan->id, app(MccCategoryResolver::class)->templateIdFor($card), 'Bật riêng ⇒ áp cả thẻ đã chỉnh.');
        $this->actingAs($this->user)->getJson(route('credit-cards.api.mcc-maps.card', $card->id))->assertJsonPath('data.applies', true);

        $card->forceFill(['mcc_mapping_enabled' => false])->save();
        $this->assertNull(app(MccCategoryResolver::class)->templateIdFor($card), 'Tắt riêng ⇒ không áp.');
    }

    #[Test]
    public function rollout_enables_users_without_changes_and_reports_users_with_changes(): void
    {
        // User A: chưa nhập MCC ⇒ áp.
        $quiet = $this->shinhanCard();
        // User B: có giao dịch cũ Ẩm thực + MCC 5262 (Sàn TMĐT) ⇒ chuyển quy tắc làm đổi tiền ⇒ giữ nguyên.
        $this->user = User::factory()->create();
        $busy = $this->shinhanCard();
        $legacy = $this->legacyTransaction($busy, 'am-thuc-an-uong', '5262');
        $cashback = $legacy->cashback_amount_snapshot;

        Artisan::call('credit-card:mcc-mapping-rollout');
        $this->assertNull($quiet->refresh()->mcc_mapping_enabled, 'Chạy thử không ghi.');

        Artisan::call('credit-card:mcc-mapping-rollout', ['--write' => true]);
        $this->assertTrue($quiet->refresh()->mcc_mapping_enabled);
        $this->assertNull($busy->refresh()->mcc_mapping_enabled, 'Có thay đổi ⇒ chờ Admin quyết.');
        $legacy->refresh();
        $this->assertNull($legacy->mcc_resolution);
        $this->assertSame($cashback, $legacy->cashback_amount_snapshot);
    }

    #[Test]
    public function rollout_can_target_named_users_and_accept_warning_only_changes(): void
    {
        $this->user->forceFill(['name' => 'chi-canh-bao'])->save();
        $warnCard = $this->shinhanCard();
        // MCC không có trong bảng ánh xạ ⇒ giữ danh mục user chọn, chỉ thêm cảnh báo.
        $warnTx = $this->legacyTransaction($warnCard, 'am-thuc-an-uong', '9399');
        $warnCashback = $warnTx->cashback_amount_snapshot;

        $this->user = User::factory()->create(['name' => 'doi-tien']);
        $moneyCard = $this->shinhanCard();
        $moneyTx = $this->legacyTransaction($moneyCard, 'am-thuc-an-uong', '5262');
        $moneyCashback = $moneyTx->cashback_amount_snapshot;

        $this->user = User::factory()->create(['name' => 'nguoi-khac']);
        $otherCard = $this->shinhanCard();

        $this->assertSame(1, Artisan::call('credit-card:mcc-mapping-rollout', ['--write' => true, '--user' => ['khong-ton-tai']]));

        Artisan::call('credit-card:mcc-mapping-rollout', [
            '--write' => true, '--accept-warnings' => true, '--user' => ['chi-canh-bao', 'doi-tien'],
        ]);

        $this->assertTrue($warnCard->refresh()->mcc_mapping_enabled, 'Chỉ đổi cảnh báo + --accept-warnings ⇒ áp.');
        $warnTx->refresh();
        $this->assertNotNull($warnTx->mcc_resolution);
        $this->assertSame($warnCashback, $warnTx->cashback_amount_snapshot);

        $this->assertNull($moneyCard->refresh()->mcc_mapping_enabled, 'Đổi tiền ⇒ vẫn giữ nguyên.');
        $this->assertSame($moneyCashback, $moneyTx->refresh()->cashback_amount_snapshot);

        $this->assertNull($otherCard->refresh()->mcc_mapping_enabled, 'Không có tên trong --user ⇒ không đụng tới.');

        // Phải nêu tên User khi chấp nhận đổi tiền / bỏ qua giao dịch cũ.
        $this->assertSame(1, Artisan::call('credit-card:mcc-mapping-rollout', ['--write' => true, '--accept-changes' => true]));

        // --skip-old: bật ánh xạ, giao dịch cũ giữ nguyên cách tính cũ.
        Artisan::call('credit-card:mcc-mapping-rollout', ['--write' => true, '--skip-old' => true, '--user' => ['doi-tien']]);
        $this->assertTrue($moneyCard->refresh()->mcc_mapping_enabled);
        $moneyTx->refresh();
        $this->assertNull($moneyTx->mcc_resolution);
        $this->assertSame($moneyCashback, $moneyTx->cashback_amount_snapshot);

        // --accept-changes: Admin đã duyệt ⇒ chuyển giao dịch cũ dù đổi tiền.
        Artisan::call('credit-card:mcc-mapping-rollout', ['--write' => true, '--accept-changes' => true, '--user' => ['doi-tien']]);
        $moneyTx->refresh();
        $this->assertSame(MccCategoryResolver::CHANGED, $moneyTx->mcc_resolution);
        $this->assertSame($this->id('san-thuong-mai-dien-tu'), $moneyTx->category_id);
        $this->assertNotSame($moneyCashback, $moneyTx->cashback_amount_snapshot);
    }

    #[Test]
    public function special_categories_cannot_be_deleted_or_have_their_slug_changed(): void
    {
        $other = Category::query()->system()->where('slug', SpendCategoryTreatment::SLUG_OTHER)->firstOrFail();

        try {
            app(SystemCategoryService::class)->update($other, ['slug' => 'khac']);
            $this->fail('Phải chặn đổi slug.');
        } catch (InvalidArgumentException) {
        }

        $this->expectException(LogicException::class);
        app(SystemCategoryService::class)->deleteSystemCategory($other);
    }

    private function shinhanCard(bool $build = true): UserCard
    {
        if ($build) {
            app(PolicyMccCategoryMapBuilder::class)->build($this->shinhan, write: true);
        }

        $card = $this->makeUserCard($this->user->id, ['statement_day' => 31]);
        app(PolicyCloneService::class)->attachTemplateToCard($card, $this->shinhan, CarbonImmutable::parse('2026-09-01'));

        // Giao dịch nền 3 triệu (Chi tiêu khác) ⇒ kỳ ở bậc 2 (12%), không chạm trần kỳ.
        $this->create($card, SpendCategoryTreatment::SLUG_OTHER, null, '3000000');

        return $card->refresh();
    }

    private function create(UserCard $card, ?string $slug, ?string $mcc, string $amount = '100000'): Transaction
    {
        return app(CreditCardTransactionService::class)->create($card, [
            'transaction_date' => '2026-09-05',
            'amount' => $amount,
            'category_id' => $slug === null ? null : $this->id($slug),
            'mcc' => $mcc,
        ])->refresh();
    }

    /** Giao dịch CŨ (trước quy tắc ánh xạ: `mcc_resolution` NULL) trong kỳ của giao dịch nền, đã tính tiền. */
    private function legacyTransaction(UserCard $card, string $slug, string $mcc): Transaction
    {
        $periodId = Transaction::query()->where('user_card_id', $card->id)->value('statement_period_id');
        $legacy = Transaction::create([
            'user_card_id' => $card->id, 'statement_period_id' => $periodId, 'category_id' => $this->id($slug),
            'transaction_date' => '2026-09-06', 'amount' => '100000', 'mcc' => $mcc,
            'source' => Transaction::SOURCE_MANUAL,
        ]);
        app(CashbackRecordService::class)->calculatePeriod($card, StatementPeriod::query()->findOrFail($periodId));

        return $legacy->refresh();
    }

    private function maps(string $mcc)
    {
        return PolicyMccCategoryMap::query()->where('policy_template_id', $this->shinhan->id)->where('mcc', $mcc)->orderBy('id')->get();
    }

    private function id(string $slug): int
    {
        return (int) Category::query()->system()->where('slug', $slug)->value('id');
    }
}
