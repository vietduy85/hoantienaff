<?php

namespace Tests\Feature\CreditCard;

use App\Models\CreditCard\CreditCardStatement;
use App\Models\CreditCard\StatementPeriod;
use App\Models\User;
use App\Services\CreditCard\CreditCardStatementService;
use App\Services\CreditCard\StatementPeriodService;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\InteractsWithCreditCardDatabase;
use Tests\TestCase;

/**
 * Khối "Sao kê kỳ vừa kết thúc" trên trang Tổng quan (/thetindung).
 *
 * ---------------------------------------------------------------------------
 * BẤT BIẾN ĐƯỢC KHOÁ Ở ĐÂY
 * ---------------------------------------------------------------------------
 *   1. CHỈ ĐỌC. Sao kê là số tiền thực tế trên bảng kê ngân hàng, KHÔNG được
 *      cộng vào tổng chi tiêu, cashback dự kiến, quota hay thanh tiến độ.
 *      Bỏ khối này đi thì các số đó không được đổi một đồng nào.
 *   2. Đọc KỲ ĐÃ KẾT THÚC GẦN NHẤT của chính thẻ đó — suy ra từ
 *      `StatementPeriodService`, không theo tháng lịch và không theo kỳ
 *      hiện tại.
 *   3. Từng thẻ một kỳ riêng: hai thẻ lệch chu kỳ không được dùng chung kỳ.
 *   4. Hạn thanh toán lấy từ KỲ ĐANG ĐỌC, không phải kỳ hiện tại.
 *   5. Mở trang KHÔNG tạo bản ghi kỳ.
 */
class OverviewStatementTest extends TestCase
{
    use InteractsWithCreditCardDatabase;

    private User $owner;

    private User $stranger;

    protected function setUp(): void
    {
        $this->setUpCreditCardTestCase();

        $this->owner = User::factory()->create();
        $this->stranger = User::factory()->create();
    }

    // =====================================================================
    // Tùy chọn hiển thị (v3: khoá `stmt`, nhãn "Sao kê kỳ trước")
    // =====================================================================

    #[Test]
    public function the_display_options_offer_a_statement_toggle_enabled_by_default(): void
    {
        $this->makeUserCard($this->owner->id);

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        $form = $this->inputTagOf($html, 'data-testid="toggle-stmt"');
        $this->assertStringContainsString('checked', $form);
        $this->assertStringContainsString('x-model="display.stmt"', $form);
        $this->assertStringContainsString('Sao kê kỳ trước', $html);
    }

    // =====================================================================
    // Dữ liệu kỳ đã kết thúc gần nhất
    // =====================================================================

    #[Test]
    public function it_shows_the_latest_completed_period_of_the_card(): void
    {
        $card = $this->makeUserCard($this->owner->id);

        $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        [$start, $end] = $this->completedBoundaries($card);

        $this->assertSame(
            "{$start->format('d/m')} – {$end->format('d/m')}",
            $this->textOfTestId($html, 'card-statement-period'),
        );

        // Dư nợ sao kê = 5.000.000 − 250.000, đọc bằng công thức của model.
        $this->assertStringContainsString('Dư nợ 4.750.000', $this->tagOfTestId($html, 'card-statement-payment-status'));
    }

    // =====================================================================
    // Dòng "Sao kê kỳ trước": tổng bảng kê · hoàn · trạng thái + hạn
    // =====================================================================

    /** Thiết kế v3 in tổng chi và tiền hoàn của bảng kê trên một dòng. */
    #[Test]
    public function the_statement_line_shows_the_bank_total_and_reward(): void
    {
        $card = $this->makeUserCard($this->owner->id);

        $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();
        $line = $this->blockOfTestId($html, 'card-statement-values');

        $this->assertStringContainsString('5.000.000', $line);
        $this->assertStringContainsString('hoàn', $line);
        $this->assertStringContainsString('250.000', $line);
    }

    /** Dư nợ sao kê (và tối thiểu khi đã nhập) nằm trong nhãn hạn thanh toán. */
    #[Test]
    public function statement_only_shows_closing_balance(): void
    {
        $card = $this->makeUserCard($this->owner->id);

        $statement = $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));
        app(CreditCardStatementService::class)->upsert($card, $statement->statementPeriod, ['minimum_payment' => '237500']);

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();
        $tag = $this->tagOfTestId($html, 'card-statement-payment-status');

        $this->assertStringContainsString('Dư nợ 4.750.000', $tag);
        $this->assertStringContainsString('tối thiểu 237.500', $tag);
    }

    /** Hạn thanh toán của kỳ vẫn hiện, lấy đúng ngày hạn của kỳ đó. */
    #[Test]
    public function statement_only_shows_payment_due_date(): void
    {
        $card = $this->cardWithDueDate('2026-10-22');
        $this->at('2026-10-17');

        $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        $this->assertStringContainsString('Hạn TT 22/10', $this->textOfTestId($html, 'card-statement-payment-status'));
        $this->assertStringContainsString('hạn 22/10/2026', $this->tagOfTestId($html, 'card-statement-payment-status'));
    }

    /** Trạng thái thanh toán của kỳ hiện ra, kể cả khi chưa có dòng sao kê. */
    #[Test]
    public function statement_only_shows_payment_status(): void
    {
        $card = $this->cardWithDueDate('2026-10-22');
        $this->at('2026-10-17');

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        $this->assertStringStartsWith('Hạn TT', $this->textOfTestId($html, 'card-statement-payment-status'));

        $statement = $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));
        $this->markPaid($statement);

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        $this->assertStringStartsWith('✓ Đã TT 22/10', $this->textOfTestId($html, 'card-statement-payment-status'));
    }

    /** Kỳ đã trả thì không còn trong khối "Sắp đến hạn thanh toán". */
    #[Test]
    public function statement_paid_does_not_show_overdue_warning(): void
    {
        $card = $this->cardWithDueDate('2026-10-22');
        $this->at('2026-10-25');

        $statement = $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));
        $this->markPaid($statement);

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="overview-due-row"', $html);
        $this->assertStringNotContainsString('Quá hạn 3 ngày', $html);
    }

    /** Kỳ CHƯA trả mà quá hạn thì khối đến hạn báo quá hạn. */
    #[Test]
    public function statement_unpaid_overdue_shows_overdue_warning(): void
    {
        $card = $this->cardWithDueDate('2026-10-22');
        $this->at('2026-10-25');

        $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="overview-due-row"', $html);
        $this->assertStringContainsString('Quá hạn 3 ngày', $html);
    }

    /** Kỳ CHƯA trả mà đang trong cửa sổ nhắc thì khối đến hạn báo còn N ngày. */
    #[Test]
    public function statement_unpaid_reminder_shows_reminder(): void
    {
        $card = $this->cardWithDueDate('2026-10-22');
        $this->at('2026-10-17');

        $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));
        $this->setReminder(5);

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="overview-due-row"', $html);
        $this->assertStringContainsString('Còn 5 ngày', $html);
    }

    /** Bật/ tắt khối sao kê KHÔNG được đụng vào tổng của Tổng quan. */
    #[Test]
    public function statement_only_does_not_change_overview_totals(): void
    {
        $card = $this->cardWithDueDate('2026-10-22');
        $this->at('2026-10-17');

        // Ghi một dòng sao kê vào kỳ ĐÃ CHỐT, không giao dịch nào ở kỳ hiện tại.
        $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));

        $totals = $this->summaryOf('/thetindung');

        // Tổng của Tổng quan là của KỲ HIỆN TẠI, nên dòng sao kê 5.000.000 của
        // kỳ đã chốt không được lọt vào ô tổng.
        $this->assertStringStartsWith('0', $totals['stat-total-spend']);
        $this->assertStringStartsWith('0', $totals['stat-expected-cashback']);
    }

    /** Tùy chọn "Sao kê kỳ trước" độc lập với "Đã chi & mục tiêu cá nhân". */
    #[Test]
    public function statement_display_preference_is_independent_from_spend_display(): void
    {
        $this->makeUserCard($this->owner->id);

        $html = $this->overviewHtml();

        $spend = $this->inputTagOf($html, 'data-testid="toggle-spent"');
        $statement = $this->inputTagOf($html, 'data-testid="toggle-stmt"');

        $this->assertStringContainsString('x-model="display.spent"', $spend);
        $this->assertStringContainsString('x-model="display.stmt"', $statement);
        $this->assertStringContainsString('checked', $spend);
        $this->assertStringContainsString('checked', $statement);

        $this->assertStringContainsString("showSection('spent')", $html);
        $this->assertStringContainsString("showSection('stmt')", $html);
    }

    /** Tùy chọn "Sao kê kỳ trước" độc lập với "Cashback dự kiến"; lưu key `cc-display-v3`. */
    #[Test]
    public function statement_display_preference_is_independent_from_cashback_display(): void
    {
        $this->makeUserCard($this->owner->id);

        $html = $this->overviewHtml();

        $cashback = $this->inputTagOf($html, 'data-testid="toggle-cb"');
        $statement = $this->inputTagOf($html, 'data-testid="toggle-stmt"');

        $this->assertStringContainsString('x-model="display.cb"', $cashback);
        $this->assertStringContainsString('x-model="display.stmt"', $statement);
        $this->assertStringContainsString("showSection('cb')", $html);
        $this->assertStringContainsString("showSection('stmt')", $html);

        $this->assertStringContainsString(
            'spent: true, cb: true, quota: true, policy: true, stmt: true, time: true, tip: true',
            $html,
        );
        $this->assertStringContainsString("'cc-display-v3'", $html);
    }

    /**
     * Mở Tổng quan KHÔNG được sinh thêm một lần tải trang.
     *
     * Không có hạ tầng test trình duyệt trong dự án nên kiểm bằng đọc mã. Đây từng
     * là nguồn `GET /thetindung` thứ HAI: `ccSortPicker.init()` tự điều hướng để áp
     * lại chế độ đã nhớ, trong khi server chỉ đọc `?sort=` nên request đầu luôn về
     * mặc định. Nay server đọc cookie nên request đầu đã render đúng.
     *
     * So khớp trong THÂN HÀM, không so cả trang: trang này vốn có chữ giải thích
     * nhắc tới `location.replace`, và khẳng định "không được xuất hiện ở bất kỳ
     * đâu" sẽ đỏ vì chính dòng chú thích giải thích lý do.
     */
    #[Test]
    public function the_overview_does_not_navigate_a_second_time_on_load(): void
    {
        $html = $this->overviewHtml();

        $sortPicker = $this->stripJsComments($this->bodyOfFunction($html, 'ccSortPicker'));
        $persist = $this->stripJsComments($this->bodyOfFunction($html, 'creditCardOverview'));

        // KHÔNG điều hướng bằng `replace`/`reload`/`assign`/`href` — đây chính là
        // request thứ hai mà mỗi lần vào trang đều bắn ra.
        foreach (['location.replace', 'location.reload', 'location.assign', 'location.href ='] as $navigation) {
            $this->assertStringNotContainsString(
                $navigation,
                $sortPicker,
                "`{$navigation}` trong `ccSortPicker` sẽ khiến trang tải 2 lần.",
            );
        }

        // Đọc `location.href` để biết URL có `?sort=` hay không thì được; gán nó
        // thì không. Kiểm chứng đúng bằng cách đọc `href` nhưng không gán.
        $this->assertStringContainsString('window.location.href', $sortPicker);
        $this->assertStringNotContainsString('window.location.href =', $sortPicker);

        // Chế độ đã nhớ giờ đi qua cookie để server đọc được ở request đầu.
        $this->assertStringContainsString('rememberMode', $sortPicker);
        $this->assertStringContainsString('document.cookie', $sortPicker);

        // Tùy chọn hiển thị chỉ ghi `localStorage`, không điều hướng.
        $this->assertStringContainsString('persistDisplay', $persist);
        $this->assertStringNotContainsString('location', $persist);

        // Server đọc chế độ đã nhớ từ cookie nên không cần `?sort=`.
        $this->assertStringContainsString(
            "\$request->query('sort') ?? \$request->cookie('credit-card-overview-sort')",
            file_get_contents(app_path('Http/Controllers/CreditCard/CreditCardController.php')),
        );
    }

    /** Chế độ sắp xếp đã nhớ vẫn được tôn trọng, và đúng ngay ở request đầu. */
    #[Test]
    public function the_overview_honours_the_remembered_sort_mode_without_a_query_param(): void
    {
        // Thẻ nợ gần hạn nhất phải lên trước khi sắp theo "còn thiếu nhiều nhất".
        $this->makeUserCard($this->owner->id, ['credit_limit' => '10000000', 'desired_spend' => '20000000']);
        $this->makeUserCard($this->owner->id, ['credit_limit' => '50000000', 'desired_spend' => '50000000']);

        $byQuery = $this->orderOfCards(
            $this->actingAs($this->owner)->get('/thetindung?sort=min_spend')->assertOk()->getContent()
        );

        $byCookie = $this->orderOfCards(
            $this->actingAs($this->owner)
                ->withCookie('credit-card-overview-sort', 'min_spend')
                ->get('/thetindung')
                ->assertOk()
                ->getContent()
        );

        $this->assertNotEmpty($byCookie);
        $this->assertSame(
            $byQuery,
            $byCookie,
            'Cookie phải cho ra đúng thứ tự như `?sort=` đưa ra, ngay ở request đầu.',
        );
    }

    /** Nội dung trang Tổng quan. */
    private function overviewHtml(): string
    {
        return $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();
    }

    /** Thứ tự id thẻ theo thứ tự xuất hiện trên trang. */
    private function orderOfCards(string $html): array
    {
        preg_match_all('/data-testid="card-row"\s+data-card-id="(\d+)"/', $html, $matches);

        return array_map('intval', $matches[1]);
    }

    /**
     * Thân một hàm JS trong HTML, cắt theo cặp ngoặc đầu tiên sau `function`.
     *
     * Cần khi muốn khẳng định về MÃ CHẠY CHỨ KHÔNG PHẢI về chữi giải thích: các
     * bình luận trong mã thường phải nhắc tên chính thứ đó để giải thích vì sao nó
     * bị bỏ, và khẳng định "không xuất hiện ở đâu cả" sẽ đỏ oang vì chính dòng
     * giải thích ấy.
     */
    private function bodyOfFunction(string $html, string $function): string
    {
        $start = strpos($html, 'function '.$function);

        $this->assertNotFalse($start, "Không tìm thấy hàm JS {$function}.");

        $open = strpos($html, '{', $start);

        $this->assertNotFalse($open);

        $depth = 0;
        $length = strlen($html);

        for ($i = $open; $i < $length; $i++) {
            if ($html[$i] === '{') {
                $depth++;
            } elseif ($html[$i] === '}') {
                $depth--;

                if ($depth === 0) {
                    return substr($html, $start, $i - $start + 1);
                }
            }
        }

        $this->fail("Hàm JS {$function} không cân bằng ngoặc.");
    }

    /**
     * Bỏ chú thích JS khỏi một đoạn mã trước khi khẳng định về nó.
     *
     * Bình luận trong mã PHẢI nhắc tên chính thứ của thứ đã bị bỏ — đó là cách
     * người sau không vô tình thêm lại. Nên khẳng định "không được xuất hiện ở đâu
     * cả" mà quét cả bình luận thì luôn đỏ, đúng cái giá của việc viết tốt.
     * Ở đây chỉ quan tâm MÃ CHẠY.
     */
    private function stripJsComments(string $code): string
    {
        $withoutBlocks = preg_replace('#/\*.*?\*/#s', '', $code);

        // `//` đứng ngay sau `:` là trong URL (`https://`), không phải chú thích.
        return preg_replace('#(?<!:)//[^\n]*#', '', (string) $withoutBlocks);
    }

    #[Test]
    public function it_never_uses_a_calendar_month_instead_of_the_card_cycle(): void
    {
        $card = $this->makeUserCard($this->owner->id, [
            'statement_period_start' => '2026-01-05',
            'statement_day' => 5,
        ]);

        $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card->refresh()));

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        [$start, $end] = $this->completedBoundaries($card->refresh());

        // Ranh giới do service suy ra: [clamp(5, M), clamp(5, M+1) − 1] — mở ngày 5,
        // kết thúc ngày 4. Không phải [01, 30] của tháng lịc.
        $this->assertSame('05', $start->format('d'), 'Kỳ phải mở theo anchor, không theo ngày 1.');
        $this->assertSame('04', $end->format('d'), 'Kỳ phải kết thúc ngày trước anchor, không theo ngày cuối tháng.');
        $this->assertSame(
            "{$start->format('d/m')} – {$end->format('d/m')}",
            $this->textOfTestId($html, 'card-statement-period'),
        );
    }

    #[Test]
    public function a_card_without_a_statement_reads_as_not_entered_rather_than_zero(): void
    {
        $card = $this->makeUserCard($this->owner->id);

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        $this->assertStringContainsString('Chưa nhập', $this->blockOfTestId($html, 'card-statement-empty'));
        $this->assertStringContainsString('Nhập sao kê', $this->blockOfTestId($html, 'card-statement-empty'));
        // Vẫn nói rõ kỳ nào là "kỳ vừa kết thúc" — nếu không, người dùng
        // không biết đang thiếu số của kỳ nào.
        [$start] = $this->completedBoundaries($card);
        $this->assertStringStartsWith($start->format('d/m'), $this->textOfTestId($html, 'card-statement-period'));
    }

    #[Test]
    public function a_statement_in_the_current_period_does_not_stand_in_for_the_completed_one(): void
    {
        $card = $this->makeUserCard($this->owner->id);

        $this->writeStatement($card, '5000000', '250000', $this->currentPeriodStart($card));

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        // Kỳ hiện tại chưa kết thúc ⇒ không phải sao kê "vừa kết thúc".
        $this->assertStringContainsString('data-testid="card-statement-empty"', $html);
        $this->assertStringNotContainsString('4.750.000', $html);
    }

    #[Test]
    public function each_card_shows_its_own_latest_completed_period(): void
    {
        $cardA = $this->makeUserCard($this->owner->id, [
            'name' => 'Thẻ A',
            'statement_period_start' => '2026-01-05',
            'statement_day' => 5,
        ]);
        $cardB = $this->makeUserCard($this->owner->id, [
            'name' => 'Thẻ B',
            'statement_period_start' => '2026-01-20',
            'statement_day' => 20,
        ]);

        $this->writeStatement($cardA, '1000000', '100000', $this->completedPeriodStart($cardA));
        $this->writeStatement($cardB, '7000000', '700000', $this->completedPeriodStart($cardB->refresh()));

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        // Hai kỳ khác nhau, hai dòng số khác nhau — dùng chung một kỳ sẽ gộp
        // số của thẻ này vào thẻ kia.
        [$startA, $endA] = $this->completedBoundaries($cardA);
        [$startB, $endB] = $this->completedBoundaries($cardB->refresh());

        $this->assertStringContainsString("{$startA->format('d/m')} – {$endA->format('d/m')}", $html);
        $this->assertStringContainsString("{$startB->format('d/m')} – {$endB->format('d/m')}", $html);
        $this->assertNotSame($startA->toDateString(), $startB->toDateString());

        $this->assertStringContainsString('Dư nợ 900.000', $html);   // 1.000.000 − 100.000
        $this->assertStringContainsString('Dư nợ 6.300.000', $html); // 7.000.000 − 700.000
    }

    #[Test]
    public function the_payment_due_date_comes_from_the_period_being_shown(): void
    {
        $card = $this->makeUserCard($this->owner->id, [
            'statement_period_start' => '2026-01-05',
            'statement_day' => 5,
            'payment_due_day' => 12,
        ]);

        $periodStart = $this->completedPeriodStart($card);
        $this->writeStatement($card, '5000000', '250000', $periodStart);

        $period = StatementPeriod::query()
            ->where('user_card_id', $card->id)
            ->whereDate('period_start', $periodStart)
            ->firstOrFail();

        // Hạn của kỳ vừa kết thúc: chốt ngày 04, hạn ngày 12 > 04 ⇒ ngày 12 CÙNG tháng
        // chốt (quy tắc `paymentDueDateFor()`), không phải tháng sau.
        $expectedDue = $period->period_end->day(12);

        $this->assertSame(
            $expectedDue->toDateString(),
            $period->payment_due_date?->toDateString(),
            'Bản ghi kỳ lưu hạn theo kỳ của nó, không theo kỳ hiện tại.',
        );

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        $this->assertStringContainsString("hạn {$expectedDue->format('d/m/Y')}", $this->tagOfTestId($html, 'card-statement-payment-status'));
    }

    // =====================================================================
    // Chỉ đọc — không động vào số liệu khác
    // =====================================================================

    #[Test]
    public function the_statement_is_not_counted_into_the_overview_totals(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['credit_limit' => '10000000']);

        $before = $this->summaryOf('/thetindung');

        // Ghi một kỳ đã kết thúc với số tiền rất lớn.
        $this->writeStatement($card, '8000000', '400000', $this->completedPeriodStart($card));

        $after = $this->summaryOf('/thetindung');

        // Sao kê là tiền ĐÃ CHI theo bảng kê, không phải giao dịch trong kỳ
        // hiện tại — nên tổng chi tiêu, cashback dự kiến và hạn mức không đổi.
        $this->assertSame($before, $after, 'Khối Sao kê chỉ đọc, không được cộng vào chỉ số Tổng quan.');
    }

    #[Test]
    public function the_statement_block_has_no_write_controls(): void
    {
        $card = $this->makeUserCard($this->owner->id);

        $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        // Khối này CHỈ hiển thị: nhập/sửa/xoá thuộc trang Sao kê. Nếu có nút
        // ghi ở đây thì đã mở đường sửa tiền ngoài phạm vi.
        $this->assertStringNotContainsString('data-testid="statement-edit-', $html);
        $this->assertStringNotContainsString('data-testid="statement-delete-', $html);
        $this->assertStringNotContainsString('name="actual_spend"', $html);
        $this->assertStringNotContainsString('name="actual_reward"', $html);
    }

    #[Test]
    public function opening_the_overview_never_creates_a_statement_period(): void
    {
        $this->makeUserCard($this->owner->id);
        $this->makeUserCard($this->owner->id, ['name' => 'Thẻ B']);

        $this->assertSame(0, StatementPeriod::query()->count());

        $this->actingAs($this->owner)->get('/thetindung')->assertOk();

        $this->assertSame(
            0,
            StatementPeriod::query()->count(),
            'Chỉ đọc thì không được sinh bản ghi kỳ.',
        );
    }

    #[Test]
    public function it_never_shows_another_users_statement(): void
    {
        $mine = $this->makeUserCard($this->owner->id);
        $theirs = $this->makeUserCard($this->stranger->id);

        $this->writeStatement($theirs, '9000000', '0', $this->completedPeriodStart($theirs));

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        $this->assertStringNotContainsString('9.000.000', $html);
        $this->assertStringContainsString('data-testid="card-statement-empty"', $html);

        // Thẻ của chính mình vẫn bình thường.
        $this->writeStatement($mine, '1000000', '0', $this->completedPeriodStart($mine));

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();
        $this->assertStringContainsString('1.000.000', $html);
        $this->assertStringNotContainsString('9.000.000', $html);
    }

    #[Test]
    public function the_block_renders_the_closing_balance_from_the_server(): void
    {
        $card = $this->makeUserCard($this->owner->id);

        $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        // Số "còn phải trả" đọc bằng công thức của model, không phải cột do
        // client gửi lên — không có ô nhập nào trong khối này.
        $this->assertStringContainsString('4.750.000', $html);
        $this->assertStringNotContainsString('name="actual_spend"', $html);
        $this->assertStringNotContainsString('name="actual_reward"', $html);
    }

    // =====================================================================
    // Trạng thái thanh toán + nhắc trên Tổng quan
    // =====================================================================

    #[Test]
    public function an_unpaid_statement_reads_as_unpaid_on_the_overview(): void
    {
        $card = $this->cardWithDueDate('2026-10-22');
        $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="card-statement-payment-status"', $html);
        $this->assertStringContainsString('Hạn TT', $this->textOfTestId($html, 'card-statement-payment-status'));
        $this->assertStringNotContainsString('Đã TT', $this->textOfTestId($html, 'card-statement-payment-status'));
    }

    #[Test]
    public function a_paid_statement_reads_as_paid_on_the_overview(): void
    {
        $card = $this->cardWithDueDate('2026-10-22');
        $statement = $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));

        $this->markPaid($statement);

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        $this->assertStringContainsString('✓ Đã TT', $this->textOfTestId($html, 'card-statement-payment-status'));
        $this->assertStringNotContainsString('Hạn TT', $this->textOfTestId($html, 'card-statement-payment-status'));
    }

    #[Test]
    public function an_active_reminder_warns_on_the_overview(): void
    {
        // Hạn 22/10, nhắc trước 5 ngày ⇒ ngưỡng 17/10.
        $card = $this->cardWithDueDate('2026-10-22');
        $this->at('2026-10-17');

        $statement = $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));
        $this->setReminder(5);

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        $this->assertAlertVisible($html);
        $this->assertStringContainsString('Còn 5 ngày', $html);
    }

    #[Test]
    public function a_paid_statement_never_warns_on_the_overview(): void
    {
        $card = $this->cardWithDueDate('2026-10-22');
        $this->at('2026-10-17');

        $statement = $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));
        $this->setReminder(5);
        $this->markPaid($statement);

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        $this->assertAlertHidden($html);
    }

    #[Test]
    public function an_overdue_statement_warns_as_overdue_on_the_overview(): void
    {
        $card = $this->cardWithDueDate('2026-10-22');
        $this->at('2026-10-25');

        $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        $this->assertAlertVisible($html);
        $this->assertStringContainsString('Quá hạn 3 ngày', $html);
    }

    #[Test]
    public function the_overview_warns_about_the_completed_period_not_the_current_one(): void
    {
        // Chốt ngày 1, hạn ngày 22: kỳ 01/09–30/09 có hạn 22/10. Kỳ hiện tại
        // (tháng 10) có hạn 22/11 — nếu controller lỡ lấy kỳ hiện tại thì hôm
        // 17/10 sẽ không có cảnh báo nào, và test này bắt đúng lỗi đó.
        $card = $this->cardWithDueDate('2026-10-22');
        $this->at('2026-10-17');

        $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));
        $this->setReminder(5);

        $html = $this->actingAs($this->owner)->get('/thetindung')->assertOk()->getContent();

        $this->assertAlertVisible($html);
        $this->assertStringContainsString('22/10/2026', $this->blockOfTestId($html, 'overview-due-row'));
    }

    #[Test]
    public function marking_paid_does_not_move_the_overview_totals(): void
    {
        $card = $this->makeUserCard($this->owner->id, ['credit_limit' => '10000000']);
        $this->writeStatement($card, '5000000', '250000', $this->completedPeriodStart($card));

        $before = $this->summaryOf('/thetindung');

        $this->markPaid($this->statementOf($card));

        $this->assertSame(
            $before,
            $this->summaryOf('/thetindung'),
            'Đánh dấu đã trả là thao tác trạng thái, không được đụng chỉ số.',
        );
    }

    // =====================================================================
    // Helper
    // =====================================================================

    /**
     * Thẻ chốt ngày 1, hạn trả ngày 22 — kỳ 01/09–30/09 có hạn 22/10/2026.
     */
    private function cardWithDueDate(string $expectedDue): \App\Models\CreditCard\UserCard
    {
        $card = $this->makeUserCard($this->owner->id, [
            'statement_period_start' => '2026-01-01',
            'statement_day' => 1,
            'payment_due_day' => 22,
        ]);

        // Khoá giả định của fixture: nếu `StatementPeriodService` đổi cách suy ra
        // hạn thì các test này phải đỏ, chứ không âm thầm kiểm tra nhầm ngày khác.
        $this->at('2026-10-17');
        $this->writeStatement($card, '1', '0', $this->completedPeriodStart($card));

        $period = StatementPeriod::query()
            ->where('user_card_id', $card->id)
            ->whereDate('period_start', $this->completedPeriodStart($card))
            ->firstOrFail();

        $this->assertSame($expectedDue, $period->payment_due_date?->toDateString());

        return $card;
    }

    private function at(string $today): void
    {
        $this->travelTo(CarbonImmutable::parse($today.' 09:00:00'));
    }

    private function statementOf($card, ?string $periodStart = null): CreditCardStatement
    {
        return CreditCardStatement::query()
            ->where('user_card_id', $card->id)
            ->whereHas('statementPeriod', fn ($query) => $query->whereDate(
                'period_start',
                $periodStart ?? $this->completedPeriodStart($card),
            ))
            ->firstOrFail();
    }

    private function markPaid(CreditCardStatement $statement): void
    {
        $this->actingAs($this->owner)->patchJson(
            route('credit-cards.api.statements.payment.update', ['statement' => $statement->fresh()->id]),
            ['payment_status' => 'paid'],
        )->assertOk();
    }

    /**
     * Số ngày nhắc thuộc USER nên đổi qua endpoint thiết lập chung, không gửi kèm
     * lúc đánh dấu kỳ đã trả — nếu không thì màn Tổng quan sẽ cảnh báo theo một
     * con số mà màn Sao kê không lưu.
     */
    private function setReminder(int $days): void
    {
        $this->actingAs($this->owner)->patchJson(
            route('credit-cards.api.settings.payment-reminder.update'),
            ['payment_reminder_days' => $days],
        )->assertOk();
    }

    /**
     * v3: cảnh báo hạn thanh toán nằm ở khối "Sắp đến hạn thanh toán" (một dòng mỗi
     * thẻ chưa trả đã vào cửa sổ nhắc), không còn khung cảnh báo trong từng thẻ.
     */
    private function assertAlertVisible(string $html): void
    {
        $this->assertStringContainsString('data-testid="overview-due-row"', $html, 'Thẻ phải nằm trong khối sắp đến hạn.');
    }

    private function assertAlertHidden(string $html): void
    {
        $this->assertStringNotContainsString('data-testid="overview-due-row"', $html, 'Thẻ không được nằm trong khối sắp đến hạn.');
    }

    /** Toàn bộ nội dung (đã bỏ thẻ HTML) của phần tử mang testid, tới thẻ đóng cùng tên. */
    private function blockOfTestId(string $html, string $testId): string
    {
        $tag = $this->tagOfTestId($html, $testId);
        preg_match('/^<([a-z0-9]+)/i', $tag, $m);
        $start = strpos($html, $tag);
        $end = strpos($html, '</'.$m[1].'>', $start);

        $text = html_entity_decode(strip_tags(substr($html, $start, $end - $start)), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function tagOfTestId(string $html, string $testId): string
    {
        $needle = "data-testid=\"{$testId}\"";

        $position = strpos($html, $needle);

        $this->assertNotFalse($position, "Không tìm thấy {$needle}");

        $tagStart = strrpos(substr($html, 0, $position), '<');
        $tagEnd = strpos($html, '>', $position);

        return substr($html, (int) $tagStart, (int) $tagEnd - (int) $tagStart + 1);
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function completedBoundaries($card): array
    {
        return app(StatementPeriodService::class)->completedBoundaries($card, CarbonImmutable::now());
    }

    private function completedPeriodStart($card): string
    {
        [$start] = $this->completedBoundaries($card);

        return $start->toDateString();
    }

    private function currentPeriodStart($card): string
    {
        [$start] = app(StatementPeriodService::class)->currentBoundaries($card, CarbonImmutable::now());

        return $start->toDateString();
    }

    private function writeStatement($card, string $spend, string $reward, string $periodStart): CreditCardStatement
    {
        return app(CreditCardStatementService::class)->upsertForPeriodStart($card, $periodStart, [
            'actual_spend' => $spend,
            'actual_reward' => $reward,
        ]);
    }

    /**
     * Bốn chỉ số của trang Tổng quan, dạng mảng để so sánh nguyên tử.
     *
     * @return array<string, string>
     */
    private function summaryOf(string $url): array
    {
        $html = $this->actingAs($this->owner)->get($url)->assertOk()->getContent();

        $values = [];

        foreach ([
            'stat-total-cards',
            'stat-total-limit',
            'stat-total-spend',
            'stat-expected-cashback',
        ] as $testId) {
            $values[$testId] = $this->textOfTestId($html, $testId);
        }

        return $values;
    }

    private function textOfTestId(string $html, string $testId): string
    {
        $this->assertStringContainsString("data-testid=\"{$testId}\"", $html);

        $start = strpos($html, "data-testid=\"{$testId}\"");
        $tagEnd = strpos($html, '>', $start);
        $close = strpos($html, '</', $tagEnd);
        $raw = substr($html, $tagEnd + 1, $close - $tagEnd - 1);

        $text = html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    private function inputTagOf(string $html, string $needle): string
    {
        $position = strpos($html, $needle);

        $this->assertNotFalse($position, "Không tìm thấy {$needle}");

        $tagStart = strrpos(substr($html, 0, $position), '<');
        $tagEnd = strpos($html, '>', $position);

        return substr($html, (int) $tagStart, $tagEnd - $tagStart + 1);
    }
}
