<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use App\Services\CreditCard\CashbackRecordService;
use App\Services\CreditCard\MccEligibilityService;
use App\Services\CreditCard\PolicyCloneService;
use App\Services\CreditCard\PolicyMccProfileService;
use App\Services\CreditCard\StatementPeriodService;
use Carbon\CarbonImmutable;
use Database\Seeders\CreditCardSeeder;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * MCC của giao dịch đối chiếu hồ sơ MCC của chính sách (MccEligibilityService):
 * loại trừ ⇒ không hoàn; ngoài nhóm ưu đãi định nghĩa theo MCC ⇒ mức "còn lại";
 * không có MCC ⇒ tính theo danh mục như cũ.
 */
class TransactionMccEligibilityTest extends TestCase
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

        foreach (['5262', '5399', '8211', '6011', '4829'] as $mcc) {
            MccCode::create(['mcc' => $mcc, 'description_vi' => 'MCC '.$mcc, 'verification_status' => 'verified']);
        }

        // Hồ sơ giống Shinhan Supreme: nhóm ưu đãi định nghĩa hoàn toàn bằng MCC.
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
                // Phạm vi hẹp: chỉ không tính vào chi tiêu tối thiểu ⇒ KHÔNG loại khỏi hoàn tiền.
                ['category_name' => 'Không tính vào chi tiêu tối thiểu', 'codes' => ['4829']],
            ],
        ]);
    }

    #[Test]
    public function engine_applies_mcc_verdicts_and_keeps_category_logic_without_mcc(): void
    {
        $card = $this->makeUserCard($this->user->id, ['statement_day' => 31]);
        app(PolicyCloneService::class)->attachTemplateToCard($card, $this->shinhan, CarbonImmutable::parse('2026-09-01'));
        $period = app(StatementPeriodService::class)->resolvePeriodForDate($card, CarbonImmutable::parse('2026-09-10'));

        $inGroup = $this->txn($card, $period, '1000000', 'san-thuong-mai-dien-tu', '5262');
        $outside = $this->txn($card, $period, '1000000', 'san-thuong-mai-dien-tu', '5399');
        $noMcc = $this->txn($card, $period, '1000000', 'san-thuong-mai-dien-tu', null);
        $excluded = $this->txn($card, $period, '500000', 'am-thuc-an-uong', '6011');
        $scoped = $this->txn($card, $period, '500000', 'am-thuc-an-uong', '4829');

        app(CashbackRecordService::class)->calculatePeriod($card, $period);

        $this->assertSame('12.000', $inGroup->refresh()->cashback_percent_snapshot, 'MCC thuộc nhóm TMĐT ⇒ 12%.');
        $this->assertSame('0.300', $outside->refresh()->cashback_percent_snapshot, 'MCC ngoài mọi nhóm ưu đãi ⇒ mức còn lại.');
        $this->assertSame('3000.00', $outside->cashback_amount_snapshot);
        $this->assertSame('12.000', $noMcc->refresh()->cashback_percent_snapshot, 'Không có MCC ⇒ tính theo danh mục như cũ.');

        $this->assertFalse((bool) $excluded->refresh()->is_eligible);
        $this->assertSame(Transaction::REASON_MCC_EXCLUDED, $excluded->ineligible_reason);
        $this->assertSame('0.00', $excluded->cashback_amount_snapshot);

        $this->assertSame('0.300', $scoped->refresh()->cashback_percent_snapshot, 'Loại trừ phạm vi hẹp không chặn hoàn tiền.');

        // Giao dịch MCC loại trừ không vào tổng kỳ: 1tr × 3 + 0,5tr.
        $this->assertSame('3500000.00', $period->refresh()->total_eligible_spend);
    }

    #[Test]
    public function profile_with_channel_based_group_never_downgrades_by_mcc(): void
    {
        $online = PolicyTemplate::create([
            'scope' => PolicyTemplate::SCOPE_SYSTEM,
            'owner_user_id' => PolicyTemplate::SYSTEM_OWNER_ID,
            'name' => 'Thẻ online (test)',
            'slug' => 'the-online-test',
            'is_builtin' => true,
            'is_active' => true,
        ]);
        app(PolicyMccProfileService::class)->create([
            'policy_template_id' => $online->id,
            'name' => 'Online (test)',
            'included' => [
                ['category_name' => 'Chi tiêu online', 'codes' => []],
                ['category_name' => 'Giáo dục', 'codes' => ['8211']],
            ],
            'excluded' => [['category_name' => 'Rút tiền mặt', 'codes' => ['6011']]],
        ]);

        $service = app(MccEligibilityService::class);

        $this->assertNull($service->verdict($online->id, '5399'), 'Nhóm online không theo MCC ⇒ không đủ căn cứ hạ mức.');
        $this->assertSame(MccEligibilityService::EXCLUDED, $service->verdict($online->id, '6011'));
        $this->assertNull($service->verdict(null, '6011'), 'Chính sách tự tạo ⇒ không xét MCC.');
        $this->assertNull($service->verdict($online->id, null));
        $this->assertNull($service->verdict($online->id, '12a4'));
    }

    #[Test]
    public function hotel_and_fixed_groups_are_special_groups_not_base_rows(): void
    {
        foreach (['7011', '5411', '5999'] as $mcc) {
            MccCode::create(['mcc' => $mcc, 'description_vi' => 'MCC '.$mcc, 'verification_status' => 'verified']);
        }
        $template = PolicyTemplate::create([
            'scope' => PolicyTemplate::SCOPE_SYSTEM,
            'owner_user_id' => PolicyTemplate::SYSTEM_OWNER_ID,
            'name' => 'Cake (test)',
            'slug' => 'cake-test',
            'is_builtin' => true,
            'is_active' => true,
        ]);
        app(PolicyMccProfileService::class)->create([
            'policy_template_id' => $template->id,
            'name' => 'Cake (test)',
            'included' => [
                // "khách sạn" chứa "khác" như một phần chữ — KHÔNG phải dòng "giao dịch khác".
                ['category_name' => 'Nhóm Du lịch, khách sạn, hàng không', 'codes' => ['7011']],
                // "cố định" ở đây là nhóm ưu đãi 20% cố định, không phải mức cơ bản.
                ['category_name' => 'Hoàn tiền cố định', 'codes' => ['5411']],
                ['category_name' => 'Giao dịch khác', 'codes' => []],
            ],
        ]);

        $service = app(MccEligibilityService::class);

        $this->assertNull($service->verdict($template->id, '7011'), 'MCC khách sạn thuộc nhóm ưu đãi.');
        $this->assertNull($service->verdict($template->id, '5411'), 'MCC thuộc nhóm "Hoàn tiền cố định".');
        $this->assertSame(MccEligibilityService::OUTSIDE, $service->verdict($template->id, '5999'));
    }

    #[Test]
    public function api_accepts_optional_four_digit_mcc_and_rejects_others(): void
    {
        $card = $this->makeUserCard($this->user->id);
        $category = Category::query()->where('slug', 'am-thuc-an-uong')->firstOrFail();
        $base = [
            'user_card_id' => $card->id,
            'category_id' => $category->id,
            'transaction_date' => now()->toDateString(),
            'amount' => 100000,
        ];

        $this->actingAs($this->user)
            ->postJson(route('credit-cards.api.transactions.store'), $base + ['mcc' => '12a'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('mcc');

        $id = $this->actingAs($this->user)
            ->postJson(route('credit-cards.api.transactions.store'), $base + ['mcc' => '5812'])
            ->assertSuccessful()
            ->json('data.id') ?? Transaction::query()->latest('id')->value('id');

        $this->assertSame('5812', Transaction::query()->findOrFail($id)->mcc);

        $this->actingAs($this->user)
            ->patchJson(route('credit-cards.api.transactions.update', $id), ['mcc' => null])
            ->assertOk();

        $this->assertNull(Transaction::query()->findOrFail($id)->mcc);
    }

    private function txn(UserCard $card, $period, string $amount, string $slug, ?string $mcc): Transaction
    {
        return Transaction::create([
            'user_card_id' => $card->id,
            'statement_period_id' => $period->id,
            'category_id' => Category::query()->where('scope', Category::SCOPE_SYSTEM)->where('slug', $slug)->value('id'),
            'transaction_date' => '2026-09-05',
            'amount' => $amount,
            'mcc' => $mcc,
            'source' => Transaction::SOURCE_MANUAL,
        ]);
    }
}
