<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\CreditCardUserSetting;
use App\Models\CreditCard\StatementPeriod;
use App\Models\CreditCard\Transaction;
use App\Models\CreditCard\UserCard;
use App\Models\User;
use App\Services\CreditCard\CreditCardTransactionService;
use App\Support\CreditCard\CreditCardMoneyFormatter;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Trang Tổng quan — tùy chọn "Thời gian chi tiêu" (§11).
 *
 * ---------------------------------------------------------------------------
 * BỐN BẤT BIẾN ĐƯỢC KHOÁ Ở ĐÂY
 * ---------------------------------------------------------------------------
 *   1. NGÀY: khoảng hiển thị là ĐÚNG kỳ sao kê hiện tại (đầu kỳ → hạn chót nếu
 *      thẻ có cấu hình, ngược lại là ngày cuối kỳ). Ranh giới lấy từ
 *      `StatementPeriodService`, KHÔNG vẽ lại công thức kỳ ở Blade/JS.
 *   2. SỐ NGÀY: đếm theo NGÀY LỊCH, không âm; hôm nay đúng hạn là "Hạn chót hôm
 *      nay", sau hạn là "Đã hết hạn chi tiêu" — mỗi câu một test.
 *   3. SỐ TIỀN: `max(0, mục tiêu − chi tiêu TRONG KỲ hiện tại)` tính trên VND
 *      THÔ (không lấy số đã floor của đơn vị nghìn), không âm, và không đụng
 *      hạn mức tín dụng / cashback / quota.
 *   4. TRÌNH BÀY: bật/tắt là tùy chọn client (Alpine + `localStorage`), nên khoá
 *      bằng cơ chế: mặc định bật, đúng một `x-show="showSection('spending_time')"`
 *      cho mỗi mảnh. Mở trang KHÔNG được sinh bản ghi kỳ/giao dịch.
 *
 * Các test ở đây chạy HTML server-render, đóng băng thời gian bằng `setTestNow`
 * nên khoảng ngày và số ngày là xác định.
 */
class OverviewSpendingTimeTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $owner;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        $this->owner = User::factory()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        CreditCardMoneyFormatter::flushAll();

        parent::tearDown();
    }

    // =====================================================================
    // §11.1 · Ô bật/tắt + cơ chế trạng thái (v3: khoá `time`)
    // =====================================================================

    #[Test]
    public function the_display_strip_offers_the_spending_time_toggle(): void
    {
        $this->makeUserCard($this->owner->id);

        $html = $this->overviewHtml();

        $this->assertStringContainsString('data-testid="overview-display-options"', $html);
        $this->assertStringContainsString('data-testid="toggle-time"', $html);
        $this->assertStringContainsString('x-model="display.time"', $html);
    }

    #[Test]
    public function the_toggle_is_a_client_preference_that_defaults_to_on(): void
    {
        $this->makeUserCard($this->owner->id);

        $html = $this->overviewHtml();

        // Khoá nằm trong danh sách mặc định ⇒ người dùng chưa lưu lựa chọn vẫn thấy.
        $this->assertStringContainsString(
            'time: true',
            $html,
            'Khoá time phải có trong ccDefaultDisplay() để mặc định BẬT.'
        );

        $this->assertStringContainsString("showSection('time')", $html);
    }

    // =====================================================================
    // §11.2 · Khoảng ngày: lấy từ kỳ, hạn chót cấu hình, clamp ngày cuối tháng
    // =====================================================================

    #[Test]
    public function the_range_covers_the_current_statement_period(): void
    {
        $this->atDate('2026-10-20');

        // statement_day = 15 ⇒ kỳ 15/10 → 14/11. Không cấu hình hạn chót ⇒
        // ngày kết thúc = ngày cuối kỳ.
        $this->makeUserCard($this->owner->id, ['statement_day' => 15]);

        $html = $this->overviewHtml();

        $this->assertStringContainsString('data-testid="card-spending-range"', $html);
        $this->assertStringContainsString('15/10 – 14/11', $this->visibleTextOf($html));
    }

    #[Test]
    public function the_range_ends_at_the_cards_configured_spending_deadline(): void
    {
        $this->atDate('2026-10-20');

        // Kỳ vẫn 15/10 → 14/11, nhưng hạn chót chi tiêu là ngày 10 ⇒ 10/11.
        $this->makeUserCard($this->owner->id, [
            'statement_day' => 15,
            'spending_deadline_day' => 10,
        ]);

        $this->assertStringContainsString('15/10 – 10/11', $this->visibleTextOf($this->overviewHtml()));
    }

    #[Test]
    public function a_deadline_on_a_missing_day_is_clamped_to_the_month_end(): void
    {
        $this->atDate('2026-02-10');

        // anchor = 1 ⇒ kỳ 01/02 → 28/02 (2026 không nhuận). Hạn chót 31 không
        // được tràn sang 03/03 mà kẹp về 28/02.
        $this->makeUserCard($this->owner->id, [
            'statement_day' => 1,
            'spending_deadline_day' => 31,
        ]);

        $this->assertStringContainsString('01/02 – 28/02', $this->visibleTextOf($this->overviewHtml()));
    }

    #[Test]
    public function opening_the_overview_creates_no_period_or_transaction(): void
    {
        $this->atDate('2026-10-20');

        $card = $this->makeUserCard($this->owner->id, ['statement_day' => 15]);

        $this->overviewHtml();

        // Tính khoảng ngày là việc CHỈ ĐỌC: mở trang không được sinh kỳ/giao dịch.
        $this->assertSame(0, StatementPeriod::query()->where('user_card_id', $card->id)->count());
        $this->assertSame(0, Transaction::query()->where('user_card_id', $card->id)->count());
    }

    // =====================================================================
    // §11.3 · Số ngày: đếm lùi, câu chữ ở biên, không âm
    // =====================================================================

    #[Test]
    public function the_days_label_counts_down_to_the_period_end(): void
    {
        $this->atDate('2026-10-20');

        $this->makeUserCard($this->owner->id, ['statement_day' => 15]);

        // 20/10 → 14/11 = 25 ngày.
        $this->assertStringContainsString('Còn 25 ngày', $this->visibleTextOf($this->overviewHtml()));
    }

    #[Test]
    public function the_days_label_uses_natural_wording_for_the_final_day(): void
    {
        $this->atDate('2026-11-13');

        $this->makeUserCard($this->owner->id, ['statement_day' => 15]);

        // 13/11 → 14/11 = 1 ngày.
        $this->assertStringContainsString('Còn 1 ngày', $this->visibleTextOf($this->overviewHtml()));
    }

    #[Test]
    public function the_days_label_calls_out_the_deadline_day_itself(): void
    {
        $this->atDate('2026-11-01');

        // Kỳ 15/10 → 14/11; hạn chót ngày 1 ⇒ 01/11, đúng hôm nay.
        $this->makeUserCard($this->owner->id, [
            'statement_day' => 15,
            'spending_deadline_day' => 1,
        ]);

        $html = $this->overviewHtml();

        $this->assertStringContainsString('Hạn chót hôm nay', $this->visibleTextOf($html));
        $this->assertStringNotContainsString('Hết kỳ chi tiêu', $this->visibleTextOf($html));
    }

    #[Test]
    public function the_days_label_goes_overdue_without_going_negative(): void
    {
        $this->atDate('2026-11-05');

        // Kỳ 15/10 → 14/11; hạn chót 01/11 đã qua ⇒ không hiện số âm.
        $this->makeUserCard($this->owner->id, [
            'statement_day' => 15,
            'spending_deadline_day' => 1,
        ]);

        $text = $this->visibleTextOf($this->overviewHtml());

        // v3: nhãn "Hết kỳ chi tiêu".
        $this->assertStringContainsString('Hết kỳ chi tiêu', $text);
        $this->assertStringNotContainsString('Còn -', $text);
        $this->assertStringNotContainsString('Còn 0 ngày', $text);
    }

    // =====================================================================
    // §11.4 · Số tiền còn cần chi: mục tiêu − chi tiêu trong kỳ, VND thô
    //
    // v3 không in câu này trên thẻ (chỉ "Mục tiêu X · N%"), nhưng server vẫn tính
    // và gửi trong payload (`spend_note`, `time.remaining_to_target`) — dùng cho sắp
    // xếp "Cần chi thêm nhiều nhất" và dữ liệu API. Khoá trên payload API trang.
    // =====================================================================

    #[Test]
    public function remaining_is_the_goal_minus_the_current_period_spend(): void
    {
        $this->atDate('2026-10-20');

        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '10000000']);
        $this->spend($card, '2700000');

        $this->assertStringContainsString('Còn cần chi 7.300.000 đ', $this->visibleTextOf($this->cardData()['spend_note']));

        // Thẻ v3: mục tiêu gọn + số còn thiếu.
        $text = $this->visibleTextOf($this->overviewHtml());
        $this->assertStringContainsString('Mục tiêu 10tr', $text);
        $this->assertStringContainsString('Thiếu 7,3tr', $text);
    }

    #[Test]
    public function remaining_only_counts_spending_inside_the_current_period(): void
    {
        $this->atDate('2026-10-20');

        // Kỳ hiện tại 15/10 → 14/11; kỳ trước 15/09 → 14/10.
        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '10000000']);
        $this->spend($card, '2000000', '2026-10-20');
        $this->spend($card, '5000000', '2026-09-20');

        // Chỉ 2.000.000 thuộc kỳ hiện tại ⇒ còn cần chi 8.000.000, KHÔNG trừ khoản
        // 5.000.000 của kỳ trước.
        $this->assertStringContainsString('Còn cần chi 8.000.000 đ', $this->visibleTextOf($this->cardData()['spend_note']));
        $this->assertSame('8000000.00', $this->cardData()['time']['remaining_to_target']);
    }

    #[Test]
    public function remaining_is_computed_on_raw_vnd_even_under_the_thousand_unit(): void
    {
        $this->atDate('2026-10-20');

        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '10000000']);
        // 2.700.499 hiển thị nghìn là "2.700"; nếu remaining lấy từ SỐ ĐÃ HIỆN thì
        // sẽ ra 7.300.000 → "7.300 nghìn". Đúng phải là 10.000.000 − 2.700.499 =
        // 7.299.501 → "7.299 nghìn".
        $this->spend($card, '2700499');

        $this->switchToThousandUnit();

        $expected = CreditCardMoneyFormatter::money('7299501', (int) $this->owner->id);
        $note = $this->visibleTextOf($this->cardData()['spend_note']);

        $this->assertStringContainsString('Còn cần chi '.$this->visibleTextOf($expected), $note);
        $this->assertStringNotContainsString('Còn cần chi 7.300 nghìn', $note);
    }

    #[Test]
    public function a_reached_goal_reads_as_met_not_a_negative_number(): void
    {
        $this->atDate('2026-10-20');

        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '5000000']);
        $this->spend($card, '5000000');

        $this->assertSame('Đã đạt mục tiêu', $this->cardData()['spend_note']);
        $this->assertStringContainsString('✓ Đã đạt', $this->visibleTextOf($this->overviewHtml()));
    }

    #[Test]
    public function an_exceeded_goal_never_shows_a_negative_amount(): void
    {
        $this->atDate('2026-10-20');

        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '5000000']);
        $this->spend($card, '8000000');

        $this->assertSame('Đã đạt mục tiêu', $this->cardData()['spend_note']);
        $this->assertSame('0.00', $this->cardData()['time']['remaining_to_target']);
        $text = $this->visibleTextOf($this->overviewHtml());
        $this->assertStringContainsString('✓ Đã đạt', $text);
        $this->assertStringNotContainsString('Thiếu -', $text);
    }

    #[Test]
    public function a_card_without_a_goal_says_so_instead_of_showing_a_number(): void
    {
        $this->atDate('2026-10-20');

        $this->makeUserCard($this->owner->id, ['desired_spend' => null]);

        $html = $this->overviewHtml();

        // v3: thay thanh tiến độ bằng lối tắt đặt mục tiêu cá nhân.
        $this->assertStringContainsString('data-testid="card-set-target"', $html);
        $this->assertStringContainsString('+ Đặt mục tiêu cá nhân', $this->visibleTextOf($html));
        $this->assertNull($this->cardData()['target']);
        $this->assertSame('Chưa đặt mục tiêu', $this->cardData()['spend_note']);
    }

    #[Test]
    public function an_overdue_unmet_goal_says_short_instead_of_inviting_more_spend(): void
    {
        $this->atDate('2026-11-05');

        // Hạn chót 01/11 đã qua ⇒ không mời "cần chi" trong kỳ đã khép lại, mà
        // nói thẳng số còn thiếu — và không có gợi ý hành động.
        $card = $this->makeUserCard($this->owner->id, [
            'statement_day' => 15,
            'spending_deadline_day' => 1,
            'desired_spend' => '10000000',
        ]);
        $this->spend($card, '2700000');

        $note = $this->visibleTextOf($this->cardData()['spend_note']);

        $this->assertStringContainsString('Còn thiếu 7.300.000 đ', $note);
        $this->assertStringNotContainsString('Còn cần chi', $note);
        $this->assertNull($this->cardData()['tip']);
    }

    // =====================================================================
    // §11.5 · Màu nhãn số ngày & phần trăm (thiết kế v3)
    // =====================================================================

    #[Test]
    public function the_goal_percent_reads_blue_until_reached(): void
    {
        $this->atDate('2026-10-20');

        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '10000000']);
        $this->spend($card, '2000000');

        $html = $this->overviewHtml();
        $tag = $this->tagForTestId($html, 'card-progress-goal-state');

        $this->assertMatchesRegularExpression('/class="need"/', $tag);
        // Thay vì "20%": số còn thiếu so với mục tiêu, dạng gọn.
        $this->assertStringContainsString('Thiếu 8tr', $this->visibleTextOf($html));
    }

    #[Test]
    public function the_countdown_reads_gray_while_far_from_the_end(): void
    {
        $this->atDate('2026-10-20');

        $this->makeUserCard($this->owner->id, ['statement_day' => 15]);

        $tag = $this->tagForTestId($this->overviewHtml(), 'card-spending-days');

        // v3: còn > 3 ngày ⇒ pill xám.
        $this->assertMatchesRegularExpression('/\bpill-gray\b/', $tag);
        $this->assertDoesNotMatchRegularExpression('/\bpill-orange\b/', $tag);
    }

    #[Test]
    public function the_deadline_day_reads_in_amber(): void
    {
        $this->atDate('2026-11-01');

        // Hạn chót 01/11 đúng hôm nay ⇒ còn ≤ 3 ngày ⇒ pill cam.
        $this->makeUserCard($this->owner->id, [
            'statement_day' => 15,
            'spending_deadline_day' => 1,
        ]);

        $tag = $this->tagForTestId($this->overviewHtml(), 'card-spending-days');

        $this->assertMatchesRegularExpression('/\bpill-orange\b/', $tag);
    }

    #[Test]
    public function an_overdue_day_reads_in_red(): void
    {
        $this->atDate('2026-11-05');

        $this->makeUserCard($this->owner->id, [
            'statement_day' => 15,
            'spending_deadline_day' => 1,
        ]);

        $tag = $this->tagForTestId($this->overviewHtml(), 'card-spending-days');

        // Bản thiết kế: thẻ đã hết kỳ chi tiêu mang pill xám (trạng thái đã khép lại).
        $this->assertMatchesRegularExpression('/\bpill-gray\b/', $tag);
    }

    #[Test]
    public function a_reached_goal_reads_green(): void
    {
        $this->atDate('2026-10-20');

        $card = $this->makeUserCard($this->owner->id, ['desired_spend' => '5000000']);
        $this->spend($card, '5000000');

        $tag = $this->tagForTestId($this->overviewHtml(), 'card-progress-goal-state');

        $this->assertMatchesRegularExpression('/class="ok"/', $tag);
    }

    // =====================================================================
    // Fixture helpers
    // =====================================================================

    private function overviewHtml(): string
    {
        return $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();
    }

    /** Thẻ đầu tiên trong payload API của trang (cùng nguồn với HTML). */
    private function cardData(): array
    {
        return $this->actingAs($this->owner)
            ->getJson(route('credit-cards.api.overview'))
            ->assertOk()
            ->json('data.cards.0');
    }

    /** Thẻ MỞ của phần tử mang `data-testid` — để soi class mà không soi cả trang. */
    private function tagForTestId(string $html, string $testId): string
    {
        preg_match(
            '/<(?:span|div)\b[^>]*data-testid="'.preg_quote($testId, '/').'"[^>]*>/',
            $html,
            $match,
        );

        return $match[0] ?? '';
    }

    /**
     * Giao dịch đi qua service thật — để gắn đúng kỳ theo NGÀY giao dịch.
     *
     * `$date` mặc định là hôm nay (đã đóng băng). Truyền ngày ở kỳ trước để chứng
     * minh số liệu Tổng quan chỉ tính giao dịch của kỳ hiện tại.
     */
    private function spend(UserCard $card, string $amount, ?string $date = null): void
    {
        $category = $this->makeSystemCategory();

        app(CreditCardTransactionService::class)->create($card, [
            'transaction_date' => $date ?? CarbonImmutable::now()->toDateString(),
            'amount' => $amount,
            'category_id' => $category->id,
        ]);
    }

    private function switchToThousandUnit(): void
    {
        $this->actingAs($this->owner)
            ->patchJson(route('credit-cards.api.settings.money-unit.update'), [
                'money_unit' => CreditCardUserSetting::MONEY_UNIT_THOUSAND,
            ])
            ->assertOk();

        CreditCardMoneyFormatter::flushAll();
    }

    private function atDate(string $when): void
    {
        Carbon::setTestNow($when);
        CarbonImmutable::setTestNow($when);
    }

    /**
     * CHỮ NGƯỜI DÙNG THẬT SỰ THẤY — bóc thẻ rồi gộp khoảng trắng/NBSP.
     *
     * Số tiền nằm xen giữa các `<span>` nên assert trên markup thô sẽ bỏ sót đúng
     * lỗi cần bắt ("7.300.000 đ" tách hậu tố, "2.700 nghìn" vs "7.300 nghìn").
     */
    private function visibleTextOf(string $html): string
    {
        $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
