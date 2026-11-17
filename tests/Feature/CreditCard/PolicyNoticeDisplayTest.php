<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\Category;
use App\Models\CreditCard\MccCode;
use App\Models\CreditCard\PolicyTemplate;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use App\Services\CreditCard\CashbackRecordService;
use App\Services\CreditCard\PolicyCloneService;
use App\Services\CreditCard\PolicyMccProfileService;
use App\Services\CreditCard\PolicyNoticeService;
use App\Services\CreditCard\StatementPeriodService;
use Carbon\CarbonImmutable;
use Database\Seeders\CreditCardSeeder;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Nút "Lưu ý" cam + popup (Tổng quan, form nhập giao dịch, Gợi ý thẻ) và ⚠ lý do
 * MCC ở Lịch sử giao dịch.
 */
class PolicyNoticeDisplayTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $user;

    private PolicyTemplate $template;

    private UserCard $card;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        app(CreditCardSeeder::class)->run();
        $this->user = User::factory()->create();

        $this->template = PolicyTemplate::query()->system()->where('slug', 'shinhan-supreme-visa')->firstOrFail();
        // Không dấu: dữ liệu trang được nhúng JSON (`@js`) nên ký tự có dấu bị escape.
        $this->template->forceFill(['user_notice' => 'Notice: MCC 6011 khong hoan tien'])->save();

        $this->card = $this->makeUserCard($this->user->id, ['name' => 'Shinhan Supreme test', 'statement_day' => 31]);
        app(PolicyCloneService::class)->attachTemplateToCard($this->card, $this->template, CarbonImmutable::parse('2026-09-01'));
    }

    #[Test]
    public function notice_service_maps_user_cards_to_their_template_notice(): void
    {
        $other = $this->makeUserCard($this->user->id, ['name' => 'The khong co chinh sach']);

        $notices = app(PolicyNoticeService::class)->forUser($this->user->id);

        $this->assertArrayHasKey($this->card->id, $notices);
        $this->assertSame('Notice: MCC 6011 khong hoan tien', $notices[$this->card->id]['notice']);
        $this->assertStringContainsString('Shinhan Supreme Visa', $notices[$this->card->id]['title']);
        $this->assertArrayNotHasKey($other->id, $notices, 'Thẻ không có chính sách/lưu ý ⇒ không có nút.');
        $this->assertSame([], app(PolicyNoticeService::class)->forUser(User::factory()->create()->id));
    }

    #[Test]
    public function overview_ships_modal_notice_button_and_display_toggle(): void
    {
        $this->actingAs($this->user)
            ->get(route('credit-cards.index'))
            ->assertOk()
            ->assertSee('data-testid="policy-notice-modal"', false)
            ->assertSee('data-testid="policy-notice-button"', false)
            ->assertSee('Notice: MCC 6011 khong hoan tien')
            ->assertSee('data-testid="toggle-notice"', false)
            ->assertSee('Lưu ý chính sách')
            // Nút trên thẻ chỉ hiện khi bật ô "Lưu ý chính sách"; nút ở form theo thẻ đang chọn.
            // Blade escape dấu nháy trong thuộc tính — trình duyệt giải mã lại khi Alpine đọc.
            ->assertSee('showSection(&#039;notice&#039;)', false)
            ->assertSee('ccHasNotice(form.user_card_id)', false)
            // Popup phải nổi TRÊN form nhập giao dịch toàn màn hình (z-[9999]) — lỗi mobile.
            ->assertSee('z-index:10050', false);
    }

    #[Test]
    public function compare_page_has_notice_button_for_suggested_cards(): void
    {
        $this->actingAs($this->user)
            ->get(route('credit-cards.compare'))
            ->assertOk()
            ->assertSee('data-testid="policy-notice-modal"', false)
            ->assertSee('ccShowNotice(row.card_id)', false)
            ->assertSee('ccShowNotice(bestMine().card_id)', false);
    }

    #[Test]
    public function history_shows_mcc_warning_for_excluded_and_downgraded_transactions(): void
    {
        foreach (['5262', '5399', '6011'] as $mcc) {
            MccCode::create(['mcc' => $mcc, 'description_vi' => 'MCC '.$mcc, 'verification_status' => 'verified']);
        }
        app(PolicyMccProfileService::class)->create([
            'policy_template_id' => $this->template->id,
            'name' => 'Shinhan Supreme (test)',
            'included' => [['category_name' => 'Thương mại điện tử', 'codes' => ['5262']]],
            'excluded' => [['category_name' => 'Rút tiền mặt', 'codes' => ['6011']]],
        ]);

        $period = app(StatementPeriodService::class)->resolvePeriodForDate($this->card, CarbonImmutable::parse('2026-09-10'));
        $category = Category::query()->where('slug', 'san-thuong-mai-dien-tu')->value('id');
        $make = fn (string $amount, ?string $mcc) => Transaction::create([
            'user_card_id' => $this->card->id,
            'statement_period_id' => $period->id,
            'category_id' => $category,
            'transaction_date' => '2026-09-05',
            'amount' => $amount,
            'mcc' => $mcc,
            'source' => Transaction::SOURCE_MANUAL,
        ]);

        $outside = $make('2000000', '5399');
        $excluded = $make('500000', '6011');
        $normal = $make('2000000', '5262');

        app(CashbackRecordService::class)->calculatePeriod($this->card, $period);

        $this->assertSame('outside', $outside->refresh()->calc_meta['mcc']['verdict'] ?? null);
        $this->assertStringContainsString('không thuộc nhóm ưu đãi', (string) $outside->mccWarning());
        $this->assertStringContainsString('danh sách loại trừ', (string) $excluded->refresh()->mccWarning());
        $this->assertNull($normal->refresh()->mccWarning());

        $this->actingAs($this->user)
            ->get(route('credit-cards.transactions', ['userCard' => $this->card->id, 'period' => $period->id]))
            ->assertOk()
            ->assertSee('data-testid="transaction-mcc-warning"', false)
            ->assertSee('MCC 5399 không thuộc nhóm ưu đãi')
            ->assertSee('MCC 6011 thuộc danh sách loại trừ');
    }
}
